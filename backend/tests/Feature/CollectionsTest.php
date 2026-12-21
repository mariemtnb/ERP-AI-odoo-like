<?php

namespace Tests\Feature;

use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\Installment;
use App\Models\InstallmentPlan;
use App\Models\Notification;
use App\Models\PaymentInstrument;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\CustomerCreditService;
use App\Services\DocumentService;
use App\Services\InstrumentService;
use App\Services\NotificationScanner;
use App\Services\PaymentService;
use App\Services\StockService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Credit control, late interest, aged balance, relances, doubtful customers, bounced cheques. */
class CollectionsTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private Customer $customer;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        $this->travelTo('2026-06-15 10:00:00');
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        CompanyProfile::current()->update(['default_payment_terms_days' => 30, 'late_payment_grace_days' => 0,
            'late_interest_rate' => 12, 'dunning_days' => [7, 30, 60], 'legal_name' => 'Test SARL']);
        $this->customer = Customer::create(['name' => 'Société Client', 'email' => 'client@ex.tn', 'phone' => '+21620000000']);
        $this->product = Product::create(['sku' => 'P', 'name' => 'P', 'sale_price' => 0, 'cost_price' => 0, 'unit' => 'u']);
        StockService::recordMovement(productId: $this->product->id, movementType: StockMovement::TYPE_IN, quantity: 100, user: $this->manager, reason: 'seed');
    }

    private function api(?User $u = null): static
    {
        return $this->actingAs($u ?? $this->manager, 'api');
    }

    private function draftSale(float $gross, string $date): Sale
    {
        $s = Sale::create(['number' => 'SO-'.uniqid(), 'customer_id' => $this->customer->id, 'sale_date' => $date, 'created_by' => $this->manager->id]);
        SaleLine::create(['sale_id' => $s->id, 'product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => $gross, 'tax_rate' => 19]);
        $s->load('lines')->recomputeTotal();

        return $s->fresh();
    }

    /** March invoice of 1 190 (500 paid), June invoice of 595 (not yet due). */
    private function history(): void
    {
        DocumentService::confirmSale($this->draftSale(1190, '2026-03-01'), $this->manager);
        DocumentService::confirmSale($this->draftSale(595, '2026-06-01'), $this->manager, true, 'setup');
        PaymentService::record(['direction' => 'inbound', 'method' => 'cash', 'customer_id' => $this->customer->id,
            'amount' => 500, 'payment_date' => '2026-04-01'], $this->manager);
    }

    private function bal(string $key): float
    {
        return (float) DB::table('journal_entry_lines')->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('accounts.code', AccountMap::code($key))->sum(DB::raw('debit - credit'));
    }

    public function test_open_items_allocate_payments_to_the_oldest_and_age_them(): void
    {
        $this->history();
        $items = CustomerCreditService::openItems($this->customer);
        $this->assertCount(2, $items);
        $this->assertEqualsWithDelta(690, $items[0]['open'], 0.001);   // 1190 − 500
        $this->assertSame(76, $items[0]['days_overdue']);              // due 31 March
        $this->assertSame(0, $items[1]['days_overdue']);

        $row = collect($this->api()->getJson('/api/v1/collections/aging')->assertOk()->json('rows'))->firstWhere('customer_id', $this->customer->id);
        $this->assertEqualsWithDelta(690, $row['d61_90'], 0.001);
        $this->assertEqualsWithDelta(595, $row['not_due'], 0.001);
    }

    public function test_credit_control_blocks_and_a_manager_overrides_with_a_reason(): void
    {
        $this->history();
        $this->customer->update(['credit_limit' => 1500]);
        $sale = $this->draftSale(500, '2026-06-15');

        $res = $this->api()->postJson("/api/v1/sales/{$sale->id}/confirm")->assertStatus(409);
        $this->assertEqualsCanonicalizing(['overdue', 'limit'], array_column($res->json('credit_issues'), 'code'));

        $employee = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->api($employee)->postJson("/api/v1/sales/{$sale->id}/confirm", ['override_credit' => true, 'override_reason' => 'x'])->assertStatus(409);
        $this->api()->postJson("/api/v1/sales/{$sale->id}/confirm", ['override_credit' => true])->assertStatus(409);   // reason required
        $this->api()->postJson("/api/v1/sales/{$sale->id}/confirm", ['override_credit' => true, 'override_reason' => 'Client historique, accord du gérant'])
            ->assertOk()->assertJsonPath('status', 'confirmed');
        $this->assertSame($this->manager->id, $sale->fresh()->credit_override_by);

        // A customer on hold is blocked even without arrears.
        $other = Customer::create(['name' => 'Bloqué', 'credit_hold' => true]);
        $s2 = Sale::create(['number' => 'SO-H', 'customer_id' => $other->id, 'sale_date' => '2026-06-15', 'created_by' => $this->manager->id]);
        SaleLine::create(['sale_id' => $s2->id, 'product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 10, 'tax_rate' => 19]);
        $this->api()->postJson("/api/v1/sales/{$s2->id}/confirm")->assertStatus(409)->assertJsonPath('credit_issues.0.code', 'hold');
    }

    public function test_late_interest_is_billed_as_a_debit_note(): void
    {
        $plan = InstallmentPlan::create(['number' => 'PLAN-1', 'reference_type' => 'manual', 'reference_id' => 0, 'customer_id' => $this->customer->id,
            'total_amount' => 1000, 'down_payment' => 0, 'installment_count' => 1, 'frequency' => 'monthly', 'start_date' => '2026-03-01', 'created_by' => $this->manager->id]);
        Installment::create(['plan_id' => $plan->id, 'sequence' => 1, 'due_date' => '2026-03-01', 'amount' => 1000]);

        // 1 000 × 12 % × 106 days / 365.
        $note = $this->api()->postJson("/api/v1/collections/plans/{$plan->id}/interest")->assertCreated()->json();
        $this->assertEqualsWithDelta(34.849, $note['amount'], 0.001);
        $this->assertEqualsWithDelta(1034.849, (float) $plan->fresh()->total_amount, 0.001);
        $this->assertTrue(Installment::where('plan_id', $plan->id)->where('is_interest', true)->exists());
        $this->assertEqualsWithDelta(-34.849, $this->bal('late_interest_income'), 0.001);
        $this->api()->get("/api/v1/collections/interest-notes/{$note['id']}/pdf")->assertOk();

        // Already charged up to today: nothing more.
        $this->api()->postJson("/api/v1/collections/plans/{$plan->id}/interest")->assertStatus(422);
    }

    public function test_relances_by_level_and_channel(): void
    {
        $this->history();
        $cand = collect($this->api()->getJson('/api/v1/collections/dunning')->assertOk()->json('candidates'))->firstWhere('customer_id', $this->customer->id);
        $this->assertSame(3, $cand['level']);   // 76 days ≥ 60
        $this->assertTrue($cand['due']);

        $r = $this->api()->postJson("/api/v1/collections/customers/{$this->customer->id}/reminders")->assertCreated()->json();
        $this->assertEqualsWithDelta(690, $r['amount_overdue'], 0.001);
        $this->api()->get("/api/v1/collections/reminders/{$r['id']}/letter")->assertOk();

        Mail::fake();
        $this->api()->postJson("/api/v1/collections/reminders/{$r['id']}/send", ['channels' => ['email', 'letter']])->assertOk();
        Mail::assertSent(\App\Mail\ReminderMail::class, fn ($m) => $m->hasTo('client@ex.tn'));

        // SMS needs a gateway.
        $this->api()->postJson("/api/v1/collections/reminders/{$r['id']}/send", ['channels' => ['sms']])->assertStatus(422);
        CompanyProfile::current()->update(['sms_gateway_url' => 'https://sms.example.test/send?to={to}&text={message}']);
        Http::fake(['sms.example.test/*' => Http::response('OK', 200)]);
        $this->api()->postJson("/api/v1/collections/reminders/{$r['id']}/send", ['channels' => ['sms']])->assertOk()
            ->assertJson(fn ($j) => $j->has('channels.email')->has('channels.sms')->has('channels.letter')->etc());
        Http::assertSent(fn ($req) => str_contains($req->url(), 'to=%2B21620000000'));

        // Just sent at this level: no longer due.
        $cand = collect($this->api()->getJson('/api/v1/collections/dunning')->json('candidates'))->firstWhere('customer_id', $this->customer->id);
        $this->assertFalse($cand['due']);
    }

    public function test_doubtful_customer_provision_payment_and_write_off(): void
    {
        $this->history();   // owes 1 285
        $this->api()->postJson("/api/v1/collections/customers/{$this->customer->id}/doubtful", ['provision_percent' => 50])->assertOk();
        $this->assertEqualsWithDelta(1285, $this->bal('doubtful_receivable'), 0.001);
        $this->assertEqualsWithDelta(-642.5, $this->bal('provision_doubtful'), 0.001);

        // Money from a doubtful customer clears 416.
        PaymentService::record(['direction' => 'inbound', 'method' => 'cash', 'customer_id' => $this->customer->id, 'amount' => 285, 'payment_date' => '2026-06-15'], $this->manager);
        $this->assertEqualsWithDelta(1000, $this->bal('doubtful_receivable'), 0.001);

        $this->api()->postJson("/api/v1/collections/customers/{$this->customer->id}/write-off", ['amount' => 1000])->assertOk();
        $this->assertEqualsWithDelta(0, $this->bal('doubtful_receivable'), 0.001);
        $this->assertEqualsWithDelta(1000, $this->bal('bad_debt_expense'), 0.001);
        $this->assertEqualsWithDelta(0, $this->bal('provision_doubtful'), 0.001);      // released
        $this->assertSame([], CustomerCreditService::openItems($this->customer->fresh()));

        // A doubtful customer can no longer buy on credit.
        $this->api()->postJson("/api/v1/sales/{$this->draftSale(10, '2026-06-15')->id}/confirm")->assertStatus(409);
    }

    public function test_bounced_cheque_follow_up_and_deadlines(): void
    {
        $bank = BankAccount::create(['bank_id' => Bank::where('code', 'BIAT')->value('id'), 'label' => 'CC', 'currency' => 'TND']);
        $i = InstrumentService::create(['kind' => PaymentInstrument::KIND_CHEQUE, 'direction' => PaymentInstrument::DIRECTION_IN,
            'instrument_reference' => '777', 'amount' => 300, 'issue_date' => '2026-06-10', 'customer_id' => $this->customer->id,
            'bank_account_id' => $bank->id], $this->manager);
        InstrumentService::deposit($i->refresh(), $this->manager, $bank->id);
        InstrumentService::bounce($i->refresh(), $this->manager, 'Sans provision', 0, '2026-06-12');

        $i->refresh();
        $this->assertSame('notice', $i->followup_status);
        $this->assertSame('2026-06-23', \Carbon\Carbon::parse($i->cnp_expected_at)->toDateString());   // 7 working days

        $this->travelTo('2026-06-25 10:00:00');
        NotificationScanner::scan();
        $this->assertTrue(Notification::where('type', 'cheque.followup')->where('dedupe_key', "cheque_followup:{$i->id}:cnp")->exists());

        $this->api()->postJson("/api/v1/collections/instruments/{$i->id}/followup", ['step' => 'cnp', 'date' => '2026-06-24'])
            ->assertOk()->assertJsonPath('followup_status', 'cnp')->assertJsonPath('regularisation_deadline', '2027-03-24');
        $this->api()->getJson('/api/v1/collections/bounced')->assertOk()->assertJsonCount(1, 'results');
    }
}
