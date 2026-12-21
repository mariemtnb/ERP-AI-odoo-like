<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\VendorBill;
use App\Services\DocumentService;
use App\Services\StockService;
use App\Services\VendorBillService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Timbre fiscal on invoices, retenue à la source on payments. */
class StampAndWithholdingTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private Product $product;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->product = Product::create(['sku' => 'P1', 'name' => 'Item', 'sale_price' => 10, 'cost_price' => 0, 'unit' => 'pcs']);
        $this->supplier = Supplier::create(['name' => 'Cabinet Ben Salah', 'tax_id' => '1234567/A/M/000', 'address' => 'Sfax']);
        StockService::recordMovement(productId: $this->product->id, movementType: StockMovement::TYPE_IN,
            quantity: 1000, user: $this->manager, reason: 'seed');
        CompanyProfile::current()->update(['legal_name' => 'Société Test SARL', 'tax_id' => '7654321', 'city' => 'Tunis']);
    }

    private function enableStamp(float $amount = 1.0, ?array $brackets = null): void
    {
        CompanyProfile::current()->update(['stamp_duty_enabled' => true, 'stamp_duty_amount' => $amount, 'stamp_duty_brackets' => $brackets]);
    }

    private function confirmedSale(float $gross, ?Customer $customer = null): Sale
    {
        $customer ??= Customer::firstOrCreate(['name' => 'Client'], ['payment_terms_days' => 3650]);
        $sale = Sale::create(['number' => 'SO-'.uniqid(), 'customer_id' => $customer->id,
            'sale_date' => '2026-03-10', 'created_by' => $this->manager->id]);
        SaleLine::create(['sale_id' => $sale->id, 'product_id' => $this->product->id,
            'quantity' => 1, 'unit_price' => $gross, 'tax_rate' => 19]);
        $sale->load('lines')->recomputeTotal();

        return DocumentService::confirmSale($sale->fresh(), $this->manager)->fresh();
    }

    /** Balance (debit − credit) of the account a mapping key points to. */
    private function balance(string $key): float
    {
        return (float) DB::table('journal_entry_lines')
            ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('accounts.code', AccountMap::code($key))
            ->sum(DB::raw('journal_entry_lines.debit - journal_entry_lines.credit'));
    }

    private function bill(float $gross): VendorBill
    {
        $po = PurchaseOrder::create(['number' => 'PO-'.uniqid(), 'supplier_id' => $this->supplier->id,
            'status' => PurchaseOrder::STATUS_RECEIVED, 'order_date' => '2026-03-01', 'received_date' => '2026-03-01',
            'created_by' => $this->manager->id]);
        PurchaseOrderLine::create(['purchase_order_id' => $po->id, 'product_id' => $this->product->id,
            'quantity' => 1, 'received_qty' => 1, 'unit_price' => $gross, 'tax_rate' => 19]);
        $po->load('lines')->recomputeTotal();

        return VendorBillService::record($this->supplier, $po->load('lines'),
            [['product' => $this->product->id, 'quantity' => 1, 'unit_price' => $gross]], '2026-03-02', $this->manager);
    }

    private function pay(array $body)
    {
        return $this->actingAs($this->manager, 'api')->postJson('/api/v1/payments', $body + [
            'method' => 'cash', 'payment_date' => '2026-03-15',
        ]);
    }

    // ---------------- timbre fiscal ----------------

    public function test_no_stamp_when_disabled(): void
    {
        $sale = $this->confirmedSale(119);
        $this->assertEquals(0.0, (float) $sale->stamp_duty);
        $this->assertEquals(119.0, (float) $sale->total_amount);
    }

    public function test_flat_stamp_is_added_to_the_invoice_and_posted_apart_from_revenue(): void
    {
        $this->enableStamp(1.0);
        $sale = $this->confirmedSale(119);

        $this->assertEquals(1.0, (float) $sale->stamp_duty);
        $this->assertEquals(120.0, (float) $sale->total_amount);
        $this->assertEqualsWithDelta(-1.0, $this->balance('stamp_duty'), 0.0001);   // owed to the State
        $this->assertEqualsWithDelta(-100.0, $this->balance('revenue'), 0.0001);     // revenue is HT: no stamp, no TVA
        $this->assertEqualsWithDelta(-19.0, $this->balance('vat_collected'), 0.0001);
        $this->assertEqualsWithDelta(120.0, $this->balance('receivable') ?: (float) DB::table('journal_entry_lines')
            ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('accounts.code', \App\Models\Account::RECEIVABLE)
            ->sum(DB::raw('debit - credit')), 0.0001);
    }

    public function test_stamp_brackets_follow_the_invoice_amount(): void
    {
        $this->enableStamp(1.0, [['from' => 0, 'amount' => 1], ['from' => 50, 'amount' => 1.5], ['from' => 100, 'amount' => 2]]);

        $this->assertEquals(1.0, (float) $this->confirmedSale(30)->stamp_duty);
        $this->assertEquals(1.5, (float) $this->confirmedSale(80)->stamp_duty);
        $this->assertEquals(2.0, (float) $this->confirmedSale(150)->stamp_duty);
    }

    public function test_exempt_customer_pays_no_stamp(): void
    {
        $this->enableStamp(1.0);
        $exempt = Customer::create(['name' => 'Exportateur', 'stamp_exempt' => true]);

        $this->assertEquals(0.0, (float) $this->confirmedSale(119, $exempt)->stamp_duty);
    }

    public function test_invoice_pdf_renders_with_stamp(): void
    {
        $this->enableStamp(1.0);
        $sale = $this->confirmedSale(119);

        $res = $this->actingAs($this->manager, 'api')->get("/api/v1/sales/{$sale->id}/invoice");
        $res->assertOk();
        $this->assertStringContainsString('pdf', strtolower((string) $res->headers->get('content-type')));
    }

    // ---------------- retenue à la source ----------------

    public function test_paying_a_bill_withholds_and_issues_a_certificate(): void
    {
        $bill = $this->bill(1190);

        $res = $this->pay(['direction' => 'outbound', 'gross_amount' => 1190, 'withholding_code' => 'purchases',
            'reference_type' => 'vendor_bill', 'reference_id' => $bill->id])
            ->assertCreated()
            ->assertJson(fn ($j) => $j->where('amount', fn ($v) => abs((float) $v - 1172.150) < 0.0005)->etc())        // net paid
            ->assertJson(fn ($j) => $j->where('withholding_amount', fn ($v) => abs((float) $v - 17.850) < 0.0005)->etc())
            ->assertJson(fn ($j) => $j->where('gross_amount', fn ($v) => abs((float) $v - 1190.000) < 0.0005)->etc());

        $this->assertMatchesRegularExpression('/^RS-\d{4}-\d{4}$/', $res->json('certificate_number'));
        $this->assertSame(VendorBill::STATUS_PAID, $bill->fresh()->status);
        $this->assertEqualsWithDelta(-17.85, $this->balance('withholding_payable'), 0.0001);

        $id = $res->json('id');
        $pdf = $this->actingAs($this->manager, 'api')->get("/api/v1/payments/{$id}/certificate");
        $pdf->assertOk();
        $this->assertStringContainsString('pdf', strtolower((string) $pdf->headers->get('content-type')));
    }

    public function test_no_retenue_below_the_purchase_threshold(): void
    {
        $bill = $this->bill(595);

        $this->pay(['direction' => 'outbound', 'gross_amount' => 595, 'withholding_code' => 'purchases',
            'reference_type' => 'vendor_bill', 'reference_id' => $bill->id])
            ->assertCreated()
            ->assertJson(fn ($j) => $j->where('amount', fn ($v) => abs((float) $v - 595.000) < 0.0005)->etc())
            ->assertJson(fn ($j) => $j->where('withholding_amount', fn ($v) => abs((float) $v - 0.000) < 0.0005)->etc())
            ->assertJsonPath('certificate_number', '');
    }

    public function test_fees_have_no_threshold(): void
    {
        $this->pay(['direction' => 'outbound', 'supplier_id' => $this->supplier->id,
            'gross_amount' => 500, 'withholding_code' => 'fees_real'])
            ->assertCreated()
            ->assertJson(fn ($j) => $j->where('withholding_amount', fn ($v) => abs((float) $v - 15.000) < 0.0005)->etc())
            ->assertJson(fn ($j) => $j->where('amount', fn ($v) => abs((float) $v - 485.000) < 0.0005)->etc());
    }

    public function test_a_bill_in_exception_cannot_be_paid(): void
    {
        $po = PurchaseOrder::create(['number' => 'PO-X', 'supplier_id' => $this->supplier->id,
            'status' => PurchaseOrder::STATUS_RECEIVED, 'order_date' => '2026-03-01', 'created_by' => $this->manager->id]);
        PurchaseOrderLine::create(['purchase_order_id' => $po->id, 'product_id' => $this->product->id,
            'quantity' => 1, 'received_qty' => 1, 'unit_price' => 100]);
        $bill = VendorBillService::record($this->supplier, $po->load('lines'),
            [['product' => $this->product->id, 'quantity' => 1, 'unit_price' => 150]], '2026-03-02', $this->manager);
        $this->assertSame(VendorBill::STATUS_EXCEPTION, $bill->status);

        $this->pay(['direction' => 'outbound', 'gross_amount' => 150, 'reference_type' => 'vendor_bill', 'reference_id' => $bill->id])
            ->assertStatus(422);
    }

    public function test_retenue_suffered_from_a_customer_is_a_receivable_from_the_state(): void
    {
        $customer = Customer::create(['name' => 'Ministère', 'tax_id' => '0000001/A']);

        $this->pay(['direction' => 'inbound', 'customer_id' => $customer->id, 'amount' => 985,
            'withholding_amount' => 15, 'certificate_number' => 'C-77'])
            ->assertCreated()
            ->assertJson(fn ($j) => $j->where('gross_amount', fn ($v) => abs((float) $v - 1000.000) < 0.0005)->etc())
            ->assertJsonPath('certificate_number', 'C-77');

        $this->assertEqualsWithDelta(15.0, $this->balance('withholding_receivable'), 0.0001);

        // We did not withhold, so there is no certificate of ours to print.
        $id = Payment::first()->id;
        $this->actingAs($this->manager, 'api')->get("/api/v1/payments/{$id}/certificate")->assertNotFound();
    }

    public function test_yearly_listing_and_csv_export(): void
    {
        $this->pay(['direction' => 'outbound', 'supplier_id' => $this->supplier->id, 'gross_amount' => 500, 'withholding_code' => 'fees_real']);
        $this->pay(['direction' => 'outbound', 'supplier_id' => $this->supplier->id, 'gross_amount' => 1000, 'withholding_code' => 'rent',
            'payment_date' => '2026-04-02']);

        $this->actingAs($this->manager, 'api')->getJson('/api/v1/withholdings?year=2026&direction=outbound')
            ->assertOk()
            ->assertJsonPath('total_withholding', 115)
            ->assertJsonPath('by_month.2.withholding', 15)    // March
            ->assertJsonPath('by_month.3.withholding', 100)   // April
            ->assertJsonPath('by_party.0.party_tax_id', '1234567/A/M/000');

        $csv = $this->actingAs($this->manager, 'api')->get('/api/v1/withholdings/export?year=2026&direction=outbound');
        $csv->assertOk();
        $this->assertStringContainsString('Cabinet Ben Salah', $csv->getContent());
    }

    public function test_only_admins_edit_the_rate_table(): void
    {
        $this->actingAs($this->manager, 'api')->getJson('/api/v1/withholding-rates')
            ->assertOk()->assertJsonCount(5, 'results');

        $id = \App\Models\WithholdingRate::where('code', 'purchases')->value('id');
        $this->actingAs($this->manager, 'api')->patchJson("/api/v1/withholding-rates/{$id}", ['rate' => 1])->assertForbidden();

        $admin = User::create(['email' => 'a@t.t', 'password' => 'x', 'role' => 'admin']);
        $this->actingAs($admin, 'api')->patchJson("/api/v1/withholding-rates/{$id}", ['rate' => 1])
            ->assertOk()->assertJsonPath('rate', '1.00');
    }
}
