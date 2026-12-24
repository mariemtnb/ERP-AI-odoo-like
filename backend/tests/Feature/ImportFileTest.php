<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\ImportFile;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\VendorBill;
use App\Services\CorporateTaxService;
use App\Services\DocumentService;
use App\Services\StockService;
use App\Services\TaxDeclarationService;
use App\Services\VatService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Import files: landed cost, customs TVA and income-tax advance, foreign bills and exchange differences. */
class ImportFileTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private Product $a;
    private Product $b;
    private Supplier $foreign;
    private Supplier $carrier;
    private BankAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        $this->travelTo('2026-03-20 10:00:00');
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->a = Product::create(['sku' => 'A', 'name' => 'Moteur', 'sale_price' => 100, 'cost_price' => 0, 'unit' => 'pcs', 'tax_rate' => 19]);
        $this->b = Product::create(['sku' => 'B', 'name' => 'Pompe', 'sale_price' => 100, 'cost_price' => 0, 'unit' => 'pcs', 'tax_rate' => 19]);
        $this->foreign = Supplier::create(['name' => 'Lyon Industrie']);
        $this->carrier = Supplier::create(['name' => 'Transit Rades', 'tax_id' => '1234567/A/A/M/000']);
        $this->bank = BankAccount::create(['label' => 'BIAT', 'bank_id' => \App\Models\Bank::firstOrFail()->id, 'current_balance' => 100000]);
    }

    /** 10 A at 30 and 10 B at 90 dinars, estimated, received. */
    private function receivedOrder(float $rate = 0): PurchaseOrder
    {
        $po = PurchaseOrder::create(['number' => 'PO-T', 'supplier_id' => $this->foreign->id, 'status' => 'confirmed',
            'order_date' => '2026-03-01', 'total_amount' => 1200, 'created_by' => $this->manager->id]);
        $po->lines()->create(['product_id' => $this->a->id, 'quantity' => 10, 'unit_price' => 30, 'tax_rate' => $rate]);
        $po->lines()->create(['product_id' => $this->b->id, 'quantity' => 10, 'unit_price' => 90, 'tax_rate' => $rate]);
        DocumentService::receivePurchase($po->fresh('lines'), $this->manager);

        return $po->fresh('lines');
    }

    /** 10 € and 30 € a piece at 3.4: goods 1 360; duties 100; TVA 277.4; advance 140; transport 80 HT by weight. */
    private function payload(PurchaseOrder $po, array $over = []): array
    {
        return $over + [
            'purchase_order_id' => $po->id, 'invoice_ref' => 'FR-99', 'invoice_date' => '2026-03-05',
            'currency_code' => 'eur', 'exchange_rate' => 3.4,
            'declaration_number' => 'D-1234', 'declaration_date' => '2026-03-12', 'customs_office' => 'Radès',
            'customs_value' => 1360, 'customs_duties' => 90, 'other_taxes' => 10,
            'vat_base' => 1460, 'vat_amount' => 277.4, 'income_tax_advance' => 140,
            'lines' => [
                ['purchase_order_line_id' => $po->lines[0]->id, 'foreign_unit_price' => 10, 'weight' => 300],
                ['purchase_order_line_id' => $po->lines[1]->id, 'foreign_unit_price' => 30, 'weight' => 100],
            ],
            'charges' => [[
                'kind' => 'transport', 'supplier_id' => $this->carrier->id, 'invoice_ref' => 'T-7', 'invoice_date' => '2026-03-13',
                'amount_ht' => 80, 'tax_rate' => 19, 'basis' => 'weight',
            ]],
        ];
    }

    private function api(string $method, string $uri, array $data = [])
    {
        return $this->actingAs($this->manager, 'api')->json($method, "/api/v1/{$uri}", $data);
    }

    private function validated(?PurchaseOrder $po = null, array $over = []): int
    {
        $id = $this->api('POST', 'import-files', $this->payload($po ?? $this->receivedOrder(), $over))->assertCreated()->json('id');
        $this->api('POST', "import-files/{$id}/validate")->assertOk();

        return $id;
    }

    private function balance(string $key): float
    {
        return round((float) DB::table('journal_entry_lines')->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('accounts.code', AccountMap::code($key))->sum(DB::raw('debit - credit')), 3);
    }

    public function test_landed_cost_is_spread_and_previewed_before_anything_is_posted(): void
    {
        $po = $this->receivedOrder();
        $entries = DB::table('journal_entries')->count();
        $landed = $this->api('POST', 'import-files', $this->payload($po))->assertCreated()
            ->assertJsonPath('status', 'draft')->assertJsonPath('currency_code', 'EUR')->json('landed');

        // Duties 100 by value (340 / 1 020), transport 80 by weight (300 / 100).
        $this->assertEqualsWithDelta(340 + 25 + 60, $landed['lines'][0]['landed_total'], 0.001);
        $this->assertEqualsWithDelta(1020 + 75 + 20, $landed['lines'][1]['landed_total'], 0.001);
        $this->assertEqualsWithDelta(400, $landed['foreign_total'], 0.001);
        $this->assertEqualsWithDelta(19, $landed['vat_effective_rate'], 0.001);
        $this->assertSame($entries, DB::table('journal_entries')->count());
        $this->assertEqualsWithDelta(30, (float) $this->a->fresh()->avg_cost, 0.001);
    }

    public function test_validation_updates_costs_books_and_bills(): void
    {
        $id = $this->validated();

        $this->assertEqualsWithDelta(42.5, (float) $this->a->fresh()->avg_cost, 0.001);
        $this->assertEqualsWithDelta(111.5, (float) $this->b->fresh()->avg_cost, 0.001);
        $this->assertEqualsWithDelta(1540, $this->balance('inventory'), 0.001);
        $this->assertEqualsWithDelta(-(1360 + 95.2), $this->balance('payable'), 0.001);
        $this->assertEqualsWithDelta(277.4 + 15.2, $this->balance('vat_deductible'), 0.001);
        $this->assertEqualsWithDelta(140, $this->balance('withholding_receivable'), 0.001);
        $this->assertEqualsWithDelta(-517.4, $this->balance('customs_payable'), 0.001);

        $bills = VendorBill::where('import_file_id', $id)->orderBy('id')->get();
        $this->assertCount(2, $bills);
        $this->assertSame('EUR', $bills[0]->currency_code);
        $this->assertEqualsWithDelta(1360, (float) $bills[0]->total_amount, 0.001);
        $this->assertEqualsWithDelta(95.2, (float) $bills[1]->total_amount, 0.001);
        // The bill opens normally, without false alerts on its price.
        $this->assertSame([], $this->api('GET', "vendor-bills/{$bills[0]->id}")->assertOk()->json('match.0.flags'));
        $this->api('GET', "vendor-bills/{$bills[1]->id}")->assertOk()->assertJsonPath('lines.0.product', null);

        // Final: no change, no second validation.
        $this->api('POST', "import-files/{$id}/validate")->assertStatus(422);
        $this->api('DELETE', "import-files/{$id}")->assertStatus(422);
    }

    public function test_units_already_sold_send_their_share_to_cost_of_goods_sold(): void
    {
        $po = $this->receivedOrder();
        StockService::recordMovement(productId: $this->a->id, movementType: StockMovement::TYPE_OUT, quantity: 4, user: $this->manager, reason: 'sold');
        $cogs = $this->balance('cogs');
        $this->validated($po);

        // A was corrected by 125 in all: 6/10 stays in stock, 4/10 follows the sold units.
        $this->assertEqualsWithDelta(50, $this->balance('cogs') - $cogs, 0.001);
        $this->assertEqualsWithDelta(42.5, (float) $this->a->fresh()->avg_cost, 0.001);
    }

    public function test_local_tva_booked_on_the_receipt_is_undone(): void
    {
        $this->validated($this->receivedOrder(19));

        $this->assertEqualsWithDelta(277.4 + 15.2, $this->balance('vat_deductible'), 0.001);
        $this->assertEqualsWithDelta(1540, $this->balance('inventory'), 0.001);
        $this->assertEqualsWithDelta(-1455.2, $this->balance('payable'), 0.001);
        $this->assertEqualsWithDelta(42.5, (float) $this->a->fresh()->avg_cost, 0.002);
    }

    public function test_customs_tva_reaches_the_declaration_and_the_advance_the_is(): void
    {
        $this->validated();

        $v = VatService::forPeriod('2026-03-01', '2026-03-31');
        $this->assertEqualsWithDelta(277.4, $v['imports']['vat'], 0.001);
        $this->assertEqualsWithDelta(277.4 + 15.2, $v['input_vat'], 0.001);
        $this->assertEqualsWithDelta(80, array_sum(array_column($v['bills']['by_rate'], 'base')), 0.001);   // not the foreign goods
        $this->assertEqualsWithDelta(292.6, VatService::creditBefore('2026-04-01'), 0.001);
        $this->assertEqualsWithDelta(140, CorporateTaxService::withholdingsSuffered('2026-01-01', '2026-12-31'), 0.001);

        $d = TaxDeclarationService::compute('2026-03');
        $this->assertEqualsWithDelta(292.6, $d['vat']['deductible'], 0.001);
        $this->api('GET', 'reports/vat?from=2026-03-01&to=2026-03-31')->assertOk()
            ->assertJsonPath('imports.vat', 277.4)->assertJsonPath('purchases_net', 1540);
    }

    public function test_paying_customs_once(): void
    {
        $id = $this->validated();
        $pay = ['paid_at' => '2026-03-14', 'payment_method' => 'bank_transfer', 'bank_account_id' => $this->bank->id, 'receipt' => 'Q-55'];
        $this->api('POST', "import-files/{$id}/pay-customs", $pay)->assertOk()->assertJsonPath('customs_paid_at', '2026-03-14');

        $this->assertEqualsWithDelta(0, $this->balance('customs_payable'), 0.001);
        $this->assertEqualsWithDelta(100000 - 517.4, (float) $this->bank->fresh()->current_balance, 0.001);
        $this->api('POST', "import-files/{$id}/pay-customs", $pay)->assertStatus(422);
    }

    public function test_exchange_difference_when_paying_the_foreign_bill(): void
    {
        $id = $this->validated();
        $bill = VendorBill::where('import_file_id', $id)->where('currency_code', 'EUR')->first();
        $charges = 95.2;
        $pay = fn (array $x) => $this->api('POST', 'payments', $x + ['direction' => 'outbound', 'method' => 'bank_transfer',
            'bank_account_id' => $this->bank->id, 'payment_date' => '2026-03-18', 'reference_type' => 'vendor_bill', 'reference_id' => $bill->id]);

        // Dinars alone, too much, or a retenue are refused.
        $pay(['amount' => 1360])->assertStatus(422);
        $pay(['foreign_amount' => 401, 'exchange_rate' => 3.4])->assertStatus(422);
        $pay(['foreign_amount' => 100, 'exchange_rate' => 3.4, 'withholding_amount' => 5])->assertStatus(422);

        // 150 € at 3.5: 15 lost. 250 € at 3.38: 5 gained.
        $pay(['foreign_amount' => 150, 'exchange_rate' => 3.5])->assertCreated()->assertJsonPath('exchange_difference', 15);
        $this->assertSame('approved', $bill->fresh()->status);
        $this->assertEqualsWithDelta(250, $bill->fresh()->foreignRemaining(), 0.001);
        $pay(['foreign_amount' => 250, 'exchange_rate' => 3.38])->assertCreated()->assertJsonPath('exchange_difference', -5);

        $this->assertSame('paid', $bill->fresh()->status);
        $this->assertEqualsWithDelta(15, $this->balance('exchange_loss'), 0.001);
        $this->assertEqualsWithDelta(-5, $this->balance('exchange_gain'), 0.001);
        $this->assertEqualsWithDelta(-$charges, $this->balance('payable'), 0.001);
        $this->assertEqualsWithDelta(100000 - 525 - 845, (float) $this->bank->fresh()->current_balance, 0.001);
    }

    public function test_guards(): void
    {
        $po = $this->receivedOrder();
        // Weight basis without weights: saved, reported, and refused at validation.
        $p = $this->payload($po);
        $p['lines'][0]['weight'] = $p['lines'][1]['weight'] = 0;
        $id = $this->api('POST', 'import-files', $p)->assertCreated()->json('id');
        $this->assertNotNull($this->api('GET', "import-files/{$id}")->json('landed.error'));
        $this->api('POST', "import-files/{$id}/validate")->assertStatus(422);
        $this->assertSame('draft', ImportFile::find($id)->status);

        $this->api('POST', 'import-files', $this->payload($po))->assertStatus(422);                                // second file
        $this->api('PUT', "import-files/{$id}", $this->payload($po, ['currency_code' => 'TND']))->assertStatus(422);
        $this->api('PUT', "import-files/{$id}", $this->payload($po, ['declaration_number' => '']))->assertOk();
        $this->api('POST', "import-files/{$id}/validate")->assertStatus(422);                                      // no declaration number
        $this->api('DELETE', "import-files/{$id}")->assertNoContent();
        $this->assertCount(1, $this->api('GET', 'import-files/candidates')->assertOk()->json('results'));

        $staff = User::create(['email' => 's@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->actingAs($staff, 'api')->getJson('/api/v1/import-files')->assertForbidden();
    }
}
