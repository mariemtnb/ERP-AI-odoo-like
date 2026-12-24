<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\PosSession;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\CashPaymentService;
use App\Services\CorporateTaxService;
use App\Services\StockService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Cash payments from 5 000 TND: client identity on receipts, fine on expenses, yearly listing. */
class CashPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        $this->travelTo('2026-05-10 10:00:00');
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
    }

    private function receive(array $body)
    {
        return $this->actingAs($this->manager, 'api')->postJson('/api/v1/payments', $body + [
            'direction' => 'inbound', 'method' => 'cash', 'payment_date' => '2026-05-10', 'is_advance' => true,
        ]);
    }

    public function test_large_cash_receipt_needs_an_identified_client(): void
    {
        $anon = Customer::create(['name' => 'Client de passage']);
        $known = Customer::create(['name' => 'Société Connue', 'tax_id' => '1234567/A/A/M/000']);

        $this->receive(['customer_id' => $anon->id, 'amount' => 4999.999])->assertCreated();        // under the limit
        $this->receive(['customer_id' => $anon->id, 'amount' => 6000])->assertStatus(422)
            ->assertJson(fn ($j) => $j->where('detail', fn ($d) => str_contains($d, '480,000'))->etc());   // 8 % at risk
        $this->receive(['customer_id' => $anon->id, 'amount' => 6000, 'payer_name' => 'Ali Ben Salah', 'payer_identity' => 'CIN 01234567'])
            ->assertCreated()->assertJsonPath('payer_identity', 'CIN 01234567');
        $this->receive(['customer_id' => $known->id, 'amount' => 7000])->assertCreated();
        $this->receive(['customer_id' => $anon->id, 'amount' => 8000, 'identity_override' => true])->assertCreated()->assertJsonPath('identity_override', true);

        $l = CashPaymentService::listing(2026);
        $this->assertCount(3, $l['customers']);
        $missing = collect($l['customers'])->firstWhere('identified', false);
        $this->assertEqualsWithDelta(8000, $missing['amount'], 0.001);
        $this->assertEqualsWithDelta(640, $missing['penalty'], 0.001);
        $this->assertEqualsWithDelta(640, $l['penalties_total'], 0.001);
    }

    public function test_expenses_paid_in_cash_carry_the_fine_and_reach_the_is_return(): void
    {
        $s = Supplier::create(['name' => 'Fournisseur']);
        $pay = fn (float $a) => $this->actingAs($this->manager, 'api')->postJson('/api/v1/payments', [
            'direction' => 'outbound', 'method' => 'cash', 'payment_date' => '2026-05-10', 'supplier_id' => $s->id, 'amount' => $a, 'is_advance' => true,
        ])->assertCreated();
        $pay(3000);      // under the limit: nothing
        $pay(6000);      // 20 % = 1 200 → minimum 2 000
        $pay(15000);     // 20 % = 3 000

        $l = CashPaymentService::listing(2026);
        $this->assertCount(2, $l['suppliers']);
        $this->assertEqualsWithDelta(21000, $l['suppliers_total'], 0.001);
        $this->assertEqualsWithDelta(5000, $l['fines_total'], 0.001);

        $is = CorporateTaxService::compute(2026);
        $this->assertSame(2, $is['cash_payments']['count']);
        $this->assertEqualsWithDelta(5000, $is['cash_payments']['fine'], 0.001);

        CompanyProfile::current()->update(['cash_limit' => 10000]);   // only the 15 000 payment is left
        $this->assertCount(1, CashPaymentService::listing(2026)['suppliers']);

        $this->actingAs($this->manager, 'api')->get('/api/v1/cash-payments?year=2026&format=csv')->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=utf-8');
        $employee = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->actingAs($employee, 'api')->getJson('/api/v1/cash-payments')->assertForbidden();
    }

    public function test_pos_ticket_paid_in_cash_from_the_limit_needs_the_payer(): void
    {
        $p = Product::create(['sku' => 'TV', 'name' => 'Téléviseur', 'sale_price' => 6000, 'cost_price' => 0, 'unit' => 'pcs']);
        StockService::recordMovement(productId: $p->id, movementType: StockMovement::TYPE_IN, quantity: 10, user: $this->manager, reason: 'seed');
        PosSession::create(['user_id' => $this->manager->id, 'opening_float' => 0, 'status' => PosSession::STATUS_OPEN, 'opened_at' => now()]);
        $basket = ['lines' => [['product' => $p->id, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 6000]]];
        $api = $this->actingAs($this->manager, 'api');

        $api->postJson('/api/v1/pos/orders', $basket)->assertStatus(409);
        $api->postJson('/api/v1/pos/orders', $basket + ['payer_name' => 'Mme Trabelsi', 'payer_identity' => 'CIN 09876543'])->assertCreated();
        // Paid by card: no control.
        $api->postJson('/api/v1/pos/orders', ['lines' => $basket['lines'], 'payments' => [['method' => 'card', 'amount' => 6000]]])->assertCreated();

        $l = CashPaymentService::listing(2026);
        $this->assertCount(1, $l['customers']);
        $this->assertTrue($l['customers'][0]['identified']);
        $this->assertSame('pos', $l['customers'][0]['kind']);
    }
}
