<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\FiscalObligationFiling;
use App\Models\Product;
use App\Models\ProvisionalInstallment;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\DocumentService;
use App\Services\PaymentService;
use App\Services\StockService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** IS: computation, acomptes provisionnels, liquidation and postings. */
class CorporateTaxTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        $this->travelTo('2026-02-15 10:00:00');
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
    }

    private function api(): static
    {
        return $this->actingAs($this->manager, 'api');
    }

    private function bal(string $key): float
    {
        return (float) DB::table('journal_entry_lines')->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('accounts.code', AccountMap::code($key))->sum(DB::raw('debit - credit'));
    }

    /** 2025: revenue 10 000 HT, a 100 TND tax penalty, a customer retenue of 150. */
    private function year2025(): void
    {
        $p = Product::create(['sku' => 'S', 'name' => 'Service', 'sale_price' => 0, 'cost_price' => 0, 'unit' => 'u']);
        StockService::recordMovement(productId: $p->id, movementType: StockMovement::TYPE_IN, quantity: 10, user: $this->manager, reason: 'seed');
        $c = Customer::create(['name' => 'Ministère', 'tax_id' => '0001238L/A/P/000']);   // identified: large cash receipts need it
        $s = Sale::create(['number' => 'SO-1', 'customer_id' => $c->id, 'sale_date' => '2025-05-10', 'created_by' => $this->manager->id]);
        SaleLine::create(['sale_id' => $s->id, 'product_id' => $p->id, 'quantity' => 1, 'unit_price' => 11900, 'tax_rate' => 19]);
        $s->load('lines')->recomputeTotal();
        DocumentService::confirmSale($s->fresh(), $this->manager);

        AccountingService::post(lines: [
            ['account' => AccountMap::code('tax_penalties'), 'debit' => 100, 'label' => 'Pénalité'],
            ['account' => AccountMap::code('cash'), 'credit' => 100, 'label' => 'Pénalité'],
        ], user: $this->manager, memo: 'Pénalité', date: '2025-07-01');

        PaymentService::record(['direction' => 'inbound', 'method' => 'cash', 'customer_id' => $c->id, 'payment_date' => '2025-06-10',
            'amount' => 11750, 'withholding_amount' => 150, 'certificate_number' => 'C-1'], $this->manager);
    }

    public function test_full_year_acomptes_return_and_settlement(): void
    {
        $this->year2025();

        // Acomptes 2025 on a 2024 tax of 1 200 (not in the ERP): 3 × 360.
        $rows = $this->api()->postJson('/api/v1/corporate-tax/installments', ['fiscal_year' => 2025, 'base_tax' => 1200])
            ->assertCreated()->json('results');
        $this->assertCount(3, $rows);
        $this->assertEqualsWithDelta(360, $rows[0]['amount'], 0.001);
        $this->assertSame('2025-06-30', $rows[0]['due_date']);   // 28 June 2025 is a Saturday

        // #1: the 150 retenue is imputed → 210 cash. #2: 360 cash. #3 never paid.
        $this->api()->postJson("/api/v1/corporate-tax/installments/{$rows[0]['id']}/pay", ['paid_at' => '2025-06-25', 'payment_method' => 'cash', 'receipt_number' => 'Q1'])
            ->assertOk()->assertJsonPath('withholdings_imputed', 150)->assertJsonPath('paid_amount', 210);
        $this->api()->postJson("/api/v1/corporate-tax/installments/{$rows[1]['id']}/pay", ['paid_at' => '2025-09-20', 'payment_method' => 'cash'])
            ->assertOk()->assertJsonPath('paid_amount', 360);
        $this->assertTrue(FiscalObligationFiling::where('due_month', '2025-06')->exists());   // ticked in the calendar

        // Return 2025.
        $id = $this->api()->postJson('/api/v1/corporate-tax', ['fiscal_year' => 2025])->assertCreated()->json('id');
        $r = $this->api()->postJson("/api/v1/corporate-tax/returns/{$id}/refresh", ['adjustments' => [
            'add_backs' => [], 'deductions' => [['label' => 'Plus-value exonérée', 'amount' => 500]],
        ]])->assertOk()->json();
        $d = $r['data'];
        $this->assertEqualsWithDelta(9900, $d['accounting_result'], 0.001);     // 10 000 − 100
        $this->assertEqualsWithDelta(100, $d['add_backs'][0]['amount'], 0.001); // penalty added back
        $this->assertEqualsWithDelta(9500, $d['taxable_result'], 0.001);
        $this->assertEqualsWithDelta(1900, $d['corporate_tax'], 0.001);          // 20 %
        $this->assertEqualsWithDelta(500, $d['minimum_tax'], 0.001);
        $this->assertEqualsWithDelta(400, $d['css'], 0.001);                     // 3 % = 285 < minimum 400
        $this->assertEqualsWithDelta(570, $d['installments_paid'], 0.001);
        $this->assertEqualsWithDelta(150, $d['withholdings'], 0.001);
        $this->assertEqualsWithDelta(1180, $d['balance'], 0.001);                // 1900 − 570 − 150
        $this->assertEqualsWithDelta(1580, $r['to_pay'], 0.001);                 // + CSS
        $this->assertSame('2026-03-25', $r['due_date']);

        // Lock books the tax; paying clears every account.
        $this->api()->postJson("/api/v1/corporate-tax/returns/{$id}/lock")->assertOk()->assertJsonPath('status', 'locked');
        $this->assertEqualsWithDelta(-2300, $this->bal('corporate_tax_payable'), 0.001);
        $this->api()->postJson("/api/v1/corporate-tax/returns/{$id}/pay", ['paid_at' => '2026-03-20', 'payment_method' => 'cash', 'receipt_number' => 'Q-IS'])
            ->assertOk()->assertJsonPath('status', 'paid');
        foreach (['corporate_tax_payable', 'provisional_tax', 'withholding_receivable'] as $key) {
            $this->assertEqualsWithDelta(0, $this->bal($key), 0.001, $key);
        }
        $this->api()->get("/api/v1/corporate-tax/returns/{$id}/pdf")->assertOk();

        // 2026 acomptes come from the 2025 tax: 3 × 570.
        $next = $this->api()->postJson('/api/v1/corporate-tax/installments', ['fiscal_year' => 2026])->assertCreated()->json('results');
        $this->assertEqualsWithDelta(570, $next[0]['amount'], 0.001);
        $this->assertSame(['2026-06-29', '2026-09-28', '2026-12-28'], array_column($next, 'due_date'));
    }

    public function test_a_loss_pays_the_minimum_tax(): void
    {
        AccountingService::post(lines: [
            ['account' => AccountMap::code('taxes_expense'), 'debit' => 3000, 'label' => 'Charges'],
            ['account' => AccountMap::code('cash'), 'credit' => 3000, 'label' => 'Charges'],
        ], user: $this->manager, memo: 'Charges', date: '2025-04-01');

        $r = $this->api()->postJson('/api/v1/corporate-tax', ['fiscal_year' => 2025])->assertCreated()->json();
        $this->assertEqualsWithDelta(0, $r['data']['taxable_result'], 0.001);
        $this->assertTrue($r['data']['minimum_applies']);
        $this->assertEqualsWithDelta(500, $r['tax_due'], 0.001);
        $this->assertEqualsWithDelta(900, $r['to_pay'], 0.001);   // minimum 500 + CSS minimum 400
    }

    public function test_guards(): void
    {
        $this->api()->postJson('/api/v1/corporate-tax', ['fiscal_year' => 2026])->assertStatus(422);   // year not over
        $this->api()->postJson('/api/v1/corporate-tax', ['fiscal_year' => 2025])->assertCreated();
        $this->api()->postJson('/api/v1/corporate-tax', ['fiscal_year' => 2025])->assertStatus(422);   // once per year
        // No 2024 return in the ERP and no base given.
        $this->api()->postJson('/api/v1/corporate-tax/installments', ['fiscal_year' => 2025])->assertStatus(422);
        $this->assertSame(0, ProvisionalInstallment::count());

        $emp = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->actingAs($emp, 'api')->getJson('/api/v1/corporate-tax/2025')->assertForbidden();
    }
}
