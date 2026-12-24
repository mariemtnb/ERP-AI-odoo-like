<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\DocumentService;
use App\Services\EInvoice\TeifBuilder;
use App\Services\EInvoice\TeifValidator;
use App\Services\StockService;
use App\Services\TaxDeclarationService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Suspension and exemption of TVA, TVA retenue by public bodies, TVA on bad debts, FODEC and droit de consommation. */
class SpecialVatTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        $this->travelTo('2026-03-20 10:00:00');
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->product = Product::create(['sku' => 'P1', 'name' => 'Article', 'sale_price' => 10, 'cost_price' => 0, 'unit' => 'pcs', 'tax_rate' => 19]);
        StockService::recordMovement(productId: $this->product->id, movementType: StockMovement::TYPE_IN, quantity: 1000, user: $this->manager, reason: 'seed');
        CompanyProfile::current()->update(['legal_name' => 'Société Test SARL', 'address' => '1 rue de Carthage', 'city' => 'Tunis', 'postal_code' => '1000',
            'tax_id' => '7654321B', 'vat_code' => 'A', 'category_code' => 'M', 'establishment_code' => '000', 'trade_register' => 'B123', 'fodec_rate' => 1]);
    }

    private function customer(array $attrs = []): Customer
    {
        return Customer::create($attrs + ['name' => 'Client SA', 'tax_id' => '1234567/A/A/M/000', 'address' => 'Sfax', 'payment_terms_days' => 3650]);
    }

    /** A sale created through the API (rates come from the product), then confirmed. */
    private function sale(Customer $c, float $unitPrice, bool $confirm = true)
    {
        $res = $this->actingAs($this->manager, 'api')->postJson('/api/v1/sales', [
            'customer' => $c->id, 'sale_date' => '2026-03-10',
            'lines' => [['product' => $this->product->id, 'quantity' => 1, 'unit_price' => $unitPrice]],
        ])->assertCreated();
        $sale = Sale::findOrFail($res->json('id'));

        return $confirm ? $this->actingAs($this->manager, 'api')->postJson("/api/v1/sales/{$sale->id}/confirm") : $sale;
    }

    private function balance(string $key): float
    {
        return (float) DB::table('journal_entry_lines')->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('accounts.code', AccountMap::code($key))->sum(DB::raw('journal_entry_lines.debit - journal_entry_lines.credit'));
    }

    public function test_sale_in_suspension_charges_no_tva_and_shows_it_on_the_declaration(): void
    {
        $c = $this->customer(['vat_regime' => 'suspension', 'vat_document_number' => 'BCV-2026-0042', 'vat_document_valid_until' => '2026-12-31']);
        $this->sale($c, 1190)->assertOk()->assertJsonPath('vat_regime', 'suspension');
        $sale = Sale::with('lines')->latest('id')->first();
        $line = $sale->lines->first();
        $this->assertEqualsWithDelta(1000, (float) $line->unit_price, 0.0001);      // price before TVA kept
        $this->assertEqualsWithDelta(0, (float) $line->tax_rate, 0.0001);
        $this->assertEqualsWithDelta(19, (float) $line->suspended_rate, 0.0001);
        $this->assertEqualsWithDelta(190, (float) $sale->suspended_vat, 0.0001);
        $this->assertEqualsWithDelta(1000, (float) $sale->total_amount, 0.0001);
        $this->assertEqualsWithDelta(0, $this->balance('vat_collected'), 0.0001);
        $this->assertStringContainsString('BCV-2026-0042', \App\Services\SaleVatRegimeService::mention($sale));

        $d = TaxDeclarationService::compute('2026-03');
        $this->assertEqualsWithDelta(1000, $d['vat']['suspension']['base'], 0.0001);
        $this->assertEqualsWithDelta(190, $d['vat']['suspension']['suspended_vat'], 0.0001);
        $this->assertEqualsWithDelta(0, $d['vat']['collected'], 0.0001);

        $this->actingAs($this->manager, 'api')->get("/api/v1/sales/{$sale->id}/invoice")->assertOk();
    }

    public function test_expired_or_missing_document_blocks_the_sale_and_exempt_sales_are_listed(): void
    {
        $expired = $this->customer(['name' => 'Exportateur', 'vat_regime' => 'suspension', 'vat_document_number' => 'BCV-1', 'vat_document_valid_until' => '2026-02-28']);
        $this->sale($expired, 1190)->assertStatus(409)->assertJson(fn ($j) => $j->where('detail', fn ($d) => str_contains($d, 'expired'))->etc());
        $missing = $this->customer(['name' => 'Sans visa', 'vat_regime' => 'suspension']);
        $this->sale($missing, 1190)->assertStatus(409);

        $exempt = $this->customer(['name' => 'Ambassade', 'vat_regime' => 'exempt', 'vat_document_number' => 'ATT-77']);
        $this->sale($exempt, 595)->assertOk()->assertJsonPath('vat_regime', 'exempt')->assertJsonPath('suspended_vat', '0.000');
        $d = TaxDeclarationService::compute('2026-03');
        $this->assertEqualsWithDelta(500, $d['vat']['exempt']['base'], 0.0001);
        $this->assertSame(0, $d['vat']['suspension']['count']);
    }

    public function test_public_body_withholds_a_quarter_of_the_tva(): void
    {
        $c = $this->customer(['name' => 'Municipalité de Sfax', 'is_public_body' => true]);
        $saleId = $this->sale($c, 1190)->assertOk()->json('id');

        $pay = $this->actingAs($this->manager, 'api')->postJson('/api/v1/payments', [
            'direction' => 'inbound', 'method' => 'cash', 'payment_date' => '2026-03-25', 'customer_id' => $c->id,
            'gross_amount' => 1190, 'reference_type' => 'sale', 'reference_id' => $saleId, 'apply_vat_withholding' => true,
        ])->assertCreated();
        $this->assertEqualsWithDelta(47.5, (float) $pay->json('vat_withholding_amount'), 0.0001);   // 25 % of 190
        $this->assertEqualsWithDelta(1142.5, (float) $pay->json('amount'), 0.0001);
        $this->assertEqualsWithDelta(1190, (float) $pay->json('gross_amount'), 0.0001);
        $this->assertEqualsWithDelta(0, $this->balance('receivable'), 0.0001);                  // invoice fully settled
        $this->assertEqualsWithDelta(47.5, $this->balance('vat_deductible'), 0.0001);

        $d = TaxDeclarationService::compute('2026-03');
        $this->assertEqualsWithDelta(47.5, $d['vat']['vat_withheld'], 0.0001);
        $this->assertEqualsWithDelta(190 - 47.5, $d['vat']['due'], 0.0001);

        // Not a public body, or a supplier payment: refused.
        $other = $this->customer(['name' => 'Privé']);
        $otherSale = $this->sale($other, 1190)->json('id');
        $this->actingAs($this->manager, 'api')->postJson('/api/v1/payments', [
            'direction' => 'inbound', 'method' => 'cash', 'customer_id' => $other->id, 'gross_amount' => 1190,
            'reference_type' => 'sale', 'reference_id' => $otherSale, 'apply_vat_withholding' => true,
        ])->assertStatus(422);
        $this->actingAs($this->manager, 'api')->postJson('/api/v1/payments', [
            'direction' => 'outbound', 'method' => 'cash', 'amount' => 100, 'vat_withholding_amount' => 5,
        ])->assertStatus(422);
    }

    public function test_no_tva_retenue_below_the_threshold(): void
    {
        $c = $this->customer(['name' => 'Lycée public', 'is_public_body' => true]);
        $saleId = $this->sale($c, 595)->json('id');
        $this->actingAs($this->manager, 'api')->postJson('/api/v1/payments', [
            'direction' => 'inbound', 'method' => 'cash', 'customer_id' => $c->id, 'gross_amount' => 595,
            'reference_type' => 'sale', 'reference_id' => $saleId, 'apply_vat_withholding' => true,
        ])->assertCreated()->assertJsonPath('vat_withholding_amount', '0.000')->assertJson(fn ($j) => $j->where('amount', fn ($v) => abs((float) $v - 595) < 0.0005)->etc());
    }

    public function test_tva_is_recovered_when_a_bad_debt_is_written_off_with_proof(): void
    {
        $c = $this->customer(['name' => 'Débiteur défaillant']);
        $this->sale($c, 1190)->assertOk();
        $api = $this->actingAs($this->manager, 'api');
        $api->postJson("/api/v1/collections/customers/{$c->id}/doubtful", ['provision_percent' => 0])->assertOk();

        $api->postJson("/api/v1/collections/customers/{$c->id}/write-off", ['amount' => 1190, 'recover_vat' => true])->assertStatus(422);
        $api->postJson("/api/v1/collections/customers/{$c->id}/write-off", [
            'amount' => 1190, 'recover_vat' => true, 'vat_justification' => 'Jugement de liquidation n° 123/2026',
        ])->assertOk();

        $this->assertEqualsWithDelta(1000, $this->balance('bad_debt_expense'), 0.0001);   // the loss is HT
        $this->assertEqualsWithDelta(190, $this->balance('vat_deductible'), 0.0001);
        $this->assertDatabaseHas('vat_adjustments', ['customer_id' => $c->id, 'justification' => 'Jugement de liquidation n° 123/2026']);
        $d = TaxDeclarationService::compute('2026-03');
        $this->assertEqualsWithDelta(190, $d['vat']['vat_adjustments'], 0.0001);
    }

    public function test_fodec_and_consumption_duty_per_product(): void
    {
        // HT 1 000, FODEC 1 % = 10, DC 10 % = 100, TVA 19 % on 1 110 = 210.900 → TTC 1 320.900.
        $this->product->update(['fodec' => true, 'consumption_duty_rate' => 10]);
        $c = $this->customer();
        $res = $this->sale($c, 1320.9)->assertOk()
            ->assertJsonPath('ht_total', '1000.000')->assertJsonPath('fodec_total', '10.000')->assertJsonPath('duty_total', '100.000');
        $this->assertEqualsWithDelta(210.9, (float) $res->json('vat_total'), 0.001);

        $this->assertEqualsWithDelta(-10, $this->balance('fodec_payable'), 0.0001);
        $this->assertEqualsWithDelta(-100, $this->balance('consumption_duty_payable'), 0.0001);
        $this->assertEqualsWithDelta(-210.9, $this->balance('vat_collected'), 0.0001);
        $this->assertEqualsWithDelta(-1000, $this->balance('revenue'), 0.0001);

        $d = TaxDeclarationService::compute('2026-03');
        $this->assertEqualsWithDelta(10, $d['other_turnover']['fodec']['amount'], 0.0001);
        $this->assertEqualsWithDelta(1000, $d['other_turnover']['fodec']['base'], 0.0001);
        $this->assertEqualsWithDelta(100, $d['consumption']['invoiced'], 0.0001);

        // TEIF: FODEC (I-162) and droit de consommation (I-161) at invoice level, totals consistent.
        $sale = Sale::latest('id')->first();
        $invoice = DocumentService::generateInvoice($sale);
        $xml = TeifBuilder::forInvoice($invoice->fresh());
        $this->assertSame([], TeifValidator::errors($xml));
        $this->assertStringContainsString('code="I-162"', $xml);
        $this->assertStringContainsString('code="I-161"', $xml);
    }

    public function test_product_without_fodec_keeps_the_plain_breakdown(): void
    {
        $this->sale($this->customer(), 119)->assertOk()->assertJsonPath('fodec_total', '0.000')->assertJsonPath('ht_total', '100.000');
        $this->assertSame(0.0, TaxDeclarationService::compute('2026-03')['other_turnover']['fodec']['amount']);
    }
}
