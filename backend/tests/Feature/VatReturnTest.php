<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\VendorBill;
use App\Services\CreditNoteService;
use App\Services\PosService;
use App\Services\StockService;
use App\Services\VendorBillService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The VAT return (TVA): sales + POS − credit notes on the output side, accepted
 * vendor bills on the input side, and the credit carried from earlier months.
 */
class VatReturnTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->product = Product::create(['sku' => 'P1', 'name' => 'Item', 'sale_price' => 10, 'cost_price' => 0, 'unit' => 'pcs']);
        CompanyProfile::current()->update(['default_vat_rate' => 19]);
    }

    /** A confirmed sale of one line at `$gross` (VAT-inclusive) at `$rate` %. */
    private function sale(float $gross, float $rate, string $date): Sale
    {
        $c = Customer::firstOrCreate(['name' => 'C']);
        $s = Sale::create(['number' => 'SO-'.uniqid(), 'customer_id' => $c->id,
            'status' => Sale::STATUS_CONFIRMED, 'sale_date' => $date, 'created_by' => $this->manager->id]);
        SaleLine::create(['sale_id' => $s->id, 'product_id' => $this->product->id,
            'quantity' => 1, 'unit_price' => $gross, 'tax_rate' => $rate]);
        $s->load('lines')->recomputeTotal();

        return $s;
    }

    /** A received purchase order (no bill yet). */
    private function receivedPo(float $gross, float $rate, string $date): PurchaseOrder
    {
        $sup = Supplier::firstOrCreate(['name' => 'S']);
        $p = PurchaseOrder::create(['number' => 'PO-'.uniqid(), 'supplier_id' => $sup->id,
            'status' => PurchaseOrder::STATUS_RECEIVED, 'order_date' => $date, 'received_date' => $date,
            'created_by' => $this->manager->id]);
        PurchaseOrderLine::create(['purchase_order_id' => $p->id, 'product_id' => $this->product->id,
            'quantity' => 1, 'received_qty' => 1, 'unit_price' => $gross, 'tax_rate' => $rate]);
        $p->load('lines')->recomputeTotal();

        return $p;
    }

    /** A received purchase and the supplier's bill for it, matching the order. */
    private function billedPurchase(float $gross, float $rate, string $date, ?float $billedPrice = null): VendorBill
    {
        $po = $this->receivedPo($gross, $rate, $date);

        return VendorBillService::record($po->supplier, $po->load('lines'),
            [['product' => $this->product->id, 'quantity' => 1, 'unit_price' => $billedPrice ?? $gross]],
            $date, $this->manager);
    }

    private function vat(string $query)
    {
        return $this->actingAs($this->manager, 'api')->getJson('/api/v1/reports/vat?'.$query)->assertOk();
    }

    public function test_output_minus_input_across_mixed_rates(): void
    {
        // 1190 incl. 19% → VAT 190; 107 incl. 7% → VAT 7. Output = 197.
        $this->sale(1190, 19, '2026-03-10');
        $this->sale(107, 7, '2026-03-11');
        // Bill of 595 incl. 19% → input VAT 95.
        $this->billedPurchase(595, 19, '2026-03-12');
        // Out of period, excluded.
        $this->sale(1190, 19, '2026-04-01');

        $res = $this->vat('from=2026-03-01&to=2026-03-31')
            ->assertJsonPath('output_vat', 197)
            ->assertJsonPath('input_vat', 95)
            ->assertJsonPath('net_vat_due', 102)
            ->assertJsonPath('vat_credit', 0);

        $rates = collect($res->json('output_by_rate'))->pluck('vat', 'rate');
        $this->assertEqualsWithDelta(190, $rates[19] ?? $rates['19'], 0.01);
        $this->assertEqualsWithDelta(7, $rates[7] ?? $rates['7'], 0.01);
    }

    public function test_more_input_than_output_yields_a_credit(): void
    {
        $this->sale(119, 19, '2026-05-05');            // output 19
        $this->billedPurchase(1190, 19, '2026-05-06'); // input 190

        $this->vat('from=2026-05-01&to=2026-05-31')
            ->assertJsonPath('net_vat_due', 0)
            ->assertJsonPath('vat_credit', 171);
    }

    public function test_pos_tickets_add_output_vat(): void
    {
        StockService::recordMovement(productId: $this->product->id, movementType: StockMovement::TYPE_IN,
            quantity: 10, user: $this->manager, reason: 'seed');
        $session = PosService::openSession($this->manager, 0);
        // Default rate 19 %: 2 × 59.5 = 119 → VAT 19. Explicit 7 %: 107 → VAT 7.
        $a = PosService::checkout($session, [['product' => $this->product->id, 'quantity' => 2, 'unit_price' => 59.5]],
            [['method' => 'cash', 'amount' => 119]], null, $this->manager);
        $b = PosService::checkout($session, [['product' => $this->product->id, 'quantity' => 1, 'unit_price' => 107, 'tax_rate' => 7]],
            [['method' => 'cash', 'amount' => 107]], null, $this->manager);
        DB::table('pos_orders')->whereIn('id', [$a->id, $b->id])->update(['created_at' => '2026-06-15 10:00:00']);

        $this->assertEquals(19.0, (float) $a->lines->first()->tax_rate);

        $this->vat('from=2026-06-01&to=2026-06-30')
            ->assertJsonPath('pos.count', 2)
            ->assertJsonPath('pos.vat', 26)
            ->assertJsonPath('output_vat', 26);
    }

    public function test_credit_notes_reverse_vat_at_the_original_sale_rate(): void
    {
        $sale = $this->sale(214, 7, '2026-07-02');      // 2 × 107 at 7 % → output 14
        $sale->lines->first()->update(['quantity' => 2, 'unit_price' => 107]);
        $note = CreditNoteService::createFromSale($sale->fresh('lines'),
            [['product' => $this->product->id, 'quantity' => 1, 'unit_price' => 107]], false, 'damaged', $this->manager);
        DB::table('credit_notes')->where('id', $note->id)->update(['created_at' => '2026-07-20 09:00:00']);

        $this->assertEquals(7.0, (float) $note->lines->first()->tax_rate);

        $this->vat('from=2026-07-01&to=2026-07-31')
            ->assertJsonPath('sales.vat', 14)
            ->assertJsonPath('credit_notes.vat', 7)
            ->assertJsonPath('output_vat', 7)
            ->assertJsonPath('sales_gross', 107);
    }

    public function test_input_vat_comes_from_bills_not_purchase_orders(): void
    {
        $this->sale(1190, 19, '2026-08-01');
        // Received but never billed: reported, not deducted.
        $this->receivedPo(595, 19, '2026-08-03');
        // Billed at a different price than ordered → exception: reported as pending, not deducted.
        $exception = $this->billedPurchase(119, 19, '2026-08-04', 238);
        $this->assertSame(VendorBill::STATUS_EXCEPTION, $exception->status);
        // Clean bill: deducted. Rate copied from the PO line.
        $ok = $this->billedPurchase(107, 7, '2026-08-05');
        $this->assertEquals(7.0, (float) $ok->lines->first()->tax_rate);

        $this->vat('from=2026-08-01&to=2026-08-31')
            ->assertJsonPath('input_vat', 7)
            ->assertJsonPath('bills.count', 1)
            ->assertJsonPath('pending_bills.count', 1)
            ->assertJsonPath('pending_bills.vat', 38)
            ->assertJsonPath('unbilled_receipts.count', 1)
            ->assertJsonPath('unbilled_receipts.vat', 95)
            ->assertJsonPath('net_vat_due', 183);
    }

    public function test_credit_from_earlier_months_is_carried_forward(): void
    {
        // January: credit 171. February: due 38 → credit left 133. March: due 95 → credit left 38.
        $this->sale(119, 19, '2026-01-05');
        $this->billedPurchase(1190, 19, '2026-01-06');
        $this->sale(238, 19, '2026-02-10');
        $this->sale(595, 19, '2026-03-10');
        // April: output 190.
        $this->sale(1190, 19, '2026-04-10');

        $this->vat('from=2026-04-01&to=2026-04-30')
            ->assertJsonPath('credit_carried_source', 'computed')
            ->assertJsonPath('credit_carried', 38)
            ->assertJsonPath('vat_before_credit', 190)
            ->assertJsonPath('net_vat_due', 152)
            ->assertJsonPath('vat_credit', 0);
    }

    public function test_carried_credit_can_be_given_from_the_last_declaration(): void
    {
        $this->sale(1190, 19, '2026-04-10'); // output 190

        $this->vat('from=2026-04-01&to=2026-04-30&credit_carried=250')
            ->assertJsonPath('credit_carried_source', 'manual')
            ->assertJsonPath('credit_carried', 250)
            ->assertJsonPath('net_vat_due', 0)
            ->assertJsonPath('vat_credit', 60);
    }

    public function test_it_needs_a_manager(): void
    {
        $employee = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->actingAs($employee, 'api')->getJson('/api/v1/reports/vat')->assertStatus(403);
    }
}
