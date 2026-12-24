<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Customer;
use App\Models\Deferral;
use App\Models\FiscalYear;
use App\Models\Notification;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\DeferralService;
use App\Services\DocumentService;
use App\Services\NotificationScanner;
use App\Services\ShippingService;
use App\Services\StockService;
use App\Services\YearEndService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BudgetDeferralTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-03-16 10:00:00');
        $this->admin = User::create(['email' => 'a@t.t', 'password' => 'x', 'role' => 'admin']);
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->actingAs($this->manager, 'api');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function id(string $code): int
    {
        return (int) Account::where('code', $code)->value('id');
    }

    private function balance(string $code, ?string $to = null): float
    {
        return round((float) DB::table('journal_entry_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->when($to, fn ($q) => $q->whereDate('e.entry_date', '<=', $to))
            ->where('a.code', $code)->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) as b')->value('b'), 3);
    }

    private function spend(float $amount, string $date, string $code = '6000'): void
    {
        AccountingService::post([['account' => $code, 'debit' => $amount], ['account' => '1000', 'credit' => $amount]], $this->manager, 'x', date: $date);
    }

    private function deferral(array $o = []): array
    {
        return $o + ['kind' => 'expense', 'label' => 'Assurance', 'account_id' => $this->id('6000'), 'amount' => 1200,
            'recorded_on' => '2026-01-10', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'method' => 'months'];
    }

    public function test_chart_follows_the_tunisian_numbers(): void
    {
        $this->assertSame('461', AccountMap::code('suspense'));
        $this->assertSame("Compte d'attente", Account::where('code', '461')->value('name'));
        $this->assertSame("Charges constatées d'avance", Account::where('code', '471')->value('name'));
        $this->assertSame('income', Account::where('code', '756')->value('type'));
        $this->assertSame(0, Account::whereNotIn('type', Account::TYPES)->count());
    }

    public function test_expense_is_spread_and_past_months_are_posted(): void
    {
        $this->spend(1200, '2026-01-10');
        $d = $this->postJson('/api/v1/deferrals', $this->deferral())->assertCreated()->assertJsonCount(12, 'lines')->json();
        // January and February are over on 16 March.
        $this->assertEquals(200, $this->balance('6000'));
        $this->assertEquals(1000, $this->balance('471'));
        $this->assertEquals(1000, $d['remaining']);

        Carbon::setTestNow('2026-04-01 00:30:00');
        $this->artisan('deferrals:post')->assertSuccessful();
        $this->artisan('deferrals:post')->assertSuccessful();   // no double posting
        $this->assertEquals(300, $this->balance('6000'));

        $this->postJson("/api/v1/deferrals/{$d['id']}/stop")->assertOk()->assertJsonPath('status', 'stopped');
        $this->assertEquals(0, $this->balance('471'));
        $this->assertEquals(1200, $this->balance('6000'));
        $this->postJson("/api/v1/deferrals/{$d['id']}/stop")->assertStatus(422);
    }

    public function test_shares_add_up_and_follow_the_method(): void
    {
        foreach (['months', 'days'] as $method) {
            $rows = DeferralService::schedule(1000, '2026-01-15', '2027-01-14', $method, '2026-01-15');
            $this->assertCount(13, $rows);
            $this->assertEquals(1000, round(array_sum(array_column($rows, 'amount')), 3));
        }
        // Full months are equal with "months", and follow the calendar with "days".
        $m = DeferralService::schedule(1200, '2026-01-01', '2026-12-31', 'months', '2026-01-01');
        $this->assertEquals([100.0], array_values(array_unique(array_column($m, 'amount'))));
        $d = DeferralService::schedule(365, '2026-01-01', '2026-12-31', 'days', '2026-01-01');
        $this->assertEquals(28, $d[1]['amount']);
        // Months before the invoice are recognised on its date.
        $late = DeferralService::schedule(1200, '2026-01-01', '2026-12-31', 'months', '2026-03-10');
        $this->assertSame(['2026-03-10', '2026-03-10', '2026-03-31'], array_slice(array_column($late, 'due_on'), 0, 3));
    }

    public function test_income_is_spread_and_the_account_kind_is_checked(): void
    {
        $this->postJson('/api/v1/deferrals', $this->deferral(['kind' => 'income']))->assertStatus(422);
        $this->postJson('/api/v1/deferrals', $this->deferral(['kind' => 'income', 'account_id' => $this->id('4000'), 'recorded_on' => '2026-03-01',
            'starts_on' => '2026-03-01', 'ends_on' => '2027-02-28']))->assertCreated();
        $this->assertEquals(-1200, $this->balance('472'));
        $this->assertEquals(1200, $this->balance('4000'));
    }

    public function test_closing_the_year_posts_its_shares_first(): void
    {
        $fy = FiscalYear::firstOrCreate(['name' => '2026'], ['starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $this->spend(1200, '2026-10-01');
        DeferralService::create($this->deferral(['recorded_on' => '2026-10-01', 'starts_on' => '2026-10-01', 'ends_on' => '2027-09-30']), $this->manager);
        YearEndService::close($fy, $this->admin);
        $this->assertEquals(900, $this->balance('471'));
        $this->assertEquals(300, $this->balance('13'));
        $this->assertSame(3, Deferral::first()->lines()->where('status', 'posted')->count());
        // A share falling in a closed year is refused, not lost.
        $this->postJson('/api/v1/deferrals', $this->deferral())->assertStatus(422);
        $this->assertSame(1, Deferral::count());
    }

    private function stagedSale(): Sale
    {
        $product = Product::create(['sku' => 'P-1', 'name' => 'P', 'sale_price' => 11.9, 'cost_price' => 6]);
        StockService::recordMovement($product->id, StockMovement::TYPE_IN, 50, $this->manager, 'seed');
        $sale = Sale::create(['number' => 'SO-1', 'customer_id' => Customer::create(['name' => 'C'])->id,
            'sale_date' => now()->toDateString(), 'created_by' => $this->manager->id]);
        SaleLine::create(['sale_id' => $sale->id, 'product_id' => $product->id, 'quantity' => 10, 'unit_price' => 11.9, 'tax_rate' => 19]);
        $sale->load('lines')->recomputeTotal();

        return DocumentService::confirmSale($sale->refresh(), $this->manager, staged: true)->refresh();
    }

    public function test_undelivered_part_of_a_sale_leaves_the_income_of_the_period(): void
    {
        $sale = $this->stagedSale();                       // 100 HT + 19 TVA
        $s = ShippingService::create($sale->id, null, 'X', '', $this->manager);
        ShippingService::ship($s, null, $this->manager, [$s->lines->first()->id => 4], true);
        $vat = $this->balance(AccountMap::code('vat_collected'));

        $this->postJson('/api/v1/delivery-cutoffs', ['date' => '2026-03-31'])->assertStatus(422);   // not over yet
        Carbon::setTestNow('2026-04-05 09:00:00');
        // Shipped after the closing date: still undelivered on 31 March.
        ShippingService::ship(\App\Models\Shipment::where('status', 'pending')->firstOrFail(), null, $this->manager);
        $this->getJson('/api/v1/delivery-cutoffs/preview?date=2026-04-05')->assertOk()->assertJsonPath('total', 0);
        $c = $this->postJson('/api/v1/delivery-cutoffs', ['date' => '2026-03-31'])->assertCreated()->json();
        $this->assertEquals(60, $c['amount']);
        $this->assertEquals(-40, $this->balance('4000', '2026-03-31'));
        $this->assertEquals(-60, $this->balance('472', '2026-03-31'));
        $this->assertEquals(-100, $this->balance('4000'));
        $this->assertEquals(0, $this->balance('472'));
        $this->assertEquals($vat, $this->balance(AccountMap::code('vat_collected')));

        $this->postJson('/api/v1/delivery-cutoffs', ['date' => '2026-03-31'])->assertStatus(422);   // once only
        $this->postJson("/api/v1/delivery-cutoffs/{$c['id']}/cancel")->assertOk();
        $this->assertEquals(-100, $this->balance('4000', '2026-03-31'));
        $this->assertEquals(-100, $this->balance('4000'));
    }

    public function test_remainder_closed_before_the_date_is_not_deferred(): void
    {
        $sale = $this->stagedSale();
        $s = ShippingService::create($sale->id, null, 'X', '', $this->manager);
        ShippingService::ship($s, null, $this->manager, [$s->lines->first()->id => 4]);
        $this->getJson('/api/v1/delivery-cutoffs/preview?date=2026-03-16')->assertJsonPath('total', 60);
        ShippingService::closeRemainder($sale, $this->manager);
        \App\Models\CreditNote::query()->update(['created_at' => '2026-03-16 11:00:00']);
        $this->getJson('/api/v1/delivery-cutoffs/preview?date=2026-03-16')->assertJsonPath('total', 0);
        \App\Models\CreditNote::query()->update(['created_at' => '2026-03-20 11:00:00']);
        $this->getJson('/api/v1/delivery-cutoffs/preview?date=2026-03-16')->assertJsonPath('total', 60);
    }

    public function test_manager_is_told_about_undelivered_sales_of_a_finished_year(): void
    {
        FiscalYear::query()->delete();
        FiscalYear::create(['company_id' => \App\Models\Company::value('id'), 'name' => 'T1', 'starts_on' => '2026-01-01', 'ends_on' => '2026-03-31']);
        $this->stagedSale();
        NotificationScanner::scan();
        $this->assertSame(0, Notification::where('type', 'year_end.undelivered')->count());
        Carbon::setTestNow('2026-04-02 09:00:00');
        NotificationScanner::scan();
        $this->assertGreaterThan(0, Notification::where('type', 'year_end.undelivered')->count());
    }

    public function test_budget_is_compared_with_the_ledger(): void
    {
        $b = $this->postJson('/api/v1/budgets', ['name' => 'B 2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'])
            ->assertCreated()->assertJsonCount(12, 'months')->json();
        $this->postJson("/api/v1/budgets/{$b['id']}/approve")->assertForbidden();
        $lines = ['lines' => [['account_id' => $this->id('6000'), 'amounts' => ['2026-01' => 100, '2026-02' => 100, '2026-03' => 310]]]];
        $this->putJson("/api/v1/budgets/{$b['id']}", $lines)->assertOk();
        $this->putJson("/api/v1/budgets/{$b['id']}", ['lines' => [['account_id' => $this->id('1000'), 'amounts' => []]]])->assertStatus(422);
        $this->putJson("/api/v1/budgets/{$b['id']}", ['lines' => [['account_id' => $this->id('6000'), 'amounts' => ['2027-01' => 5]]]])->assertStatus(422);

        $this->spend(150, '2026-01-20');
        $this->spend(80, '2026-02-20');
        $r = $this->getJson("/api/v1/budgets/{$b['id']}")->assertOk()->json();
        $row = $r['rows'][0];
        $this->assertEquals(510, $row['budget']);
        $this->assertEquals(360, $row['planned']);         // 200 + 310 × 16/31
        $this->assertEquals(230, $row['actual']);
        $this->assertEquals(130, $row['variance']);
        $this->assertEquals(-230, $r['totals']['result']['actual']);

        $this->actingAs($this->admin, 'api')->postJson("/api/v1/budgets/{$b['id']}/approve")->assertOk()->assertJsonPath('status', 'approved');
        $this->putJson("/api/v1/budgets/{$b['id']}", $lines)->assertStatus(422);
        $this->deleteJson("/api/v1/budgets/{$b['id']}")->assertStatus(422);
        NotificationScanner::scan();
        $this->assertSame(0, Notification::where('type', 'budget.exceeded')->count());
        $this->spend(300, '2026-03-10');
        NotificationScanner::scan();
        $this->assertGreaterThan(0, Notification::where('type', 'budget.exceeded')->count());
    }

    public function test_budget_starts_from_last_year(): void
    {
        $this->spend(100, '2025-05-12');
        $b = $this->postJson('/api/v1/budgets', ['name' => 'B', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'])->json();
        $this->getJson("/api/v1/budgets/{$b['id']}/previous-year?pct=10")->assertOk()
            ->assertJsonPath('lines.0.account_id', $this->id('6000'))->assertJsonPath('lines.0.amounts.2026-05', 110);
        $this->actingAs(User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']), 'api')
            ->getJson('/api/v1/budgets')->assertForbidden();
    }
}
