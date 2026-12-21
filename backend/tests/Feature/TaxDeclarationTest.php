<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\TaxDeclaration;
use App\Models\User;
use App\Services\CreditNoteService;
use App\Services\DocumentService;
use App\Services\PaymentService;
use App\Services\StockService;
use App\Services\TaxDeclarationService;
use App\Services\VendorBillService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Déclaration mensuelle: figures from the books, lifecycle, month lock, payment. */
class TaxDeclarationTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $admin;
    private Product $product;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        $this->travelTo('2026-04-10 10:00:00');
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->admin = User::create(['email' => 'a@t.t', 'password' => 'x', 'role' => 'admin']);
        $this->product = Product::create(['sku' => 'P1', 'name' => 'Item', 'sale_price' => 10, 'cost_price' => 0, 'unit' => 'pcs']);
        $this->supplier = Supplier::create(['name' => 'Cabinet', 'tax_id' => '111/A']);
        StockService::recordMovement(productId: $this->product->id, movementType: StockMovement::TYPE_IN,
            quantity: 1000, user: $this->manager, reason: 'seed');
        CompanyProfile::current()->update([
            'legal_name' => 'Test SARL', 'tax_id' => '7654321',
            'stamp_duty_enabled' => true, 'stamp_duty_amount' => 1,
            'tfp_rate' => 2, 'foprolos_rate' => 1, 'tcl_rate' => 0.2, 'fodec_rate' => 0,
        ]);
    }

    private function sale(float $gross, string $date): Sale
    {
        $c = Customer::firstOrCreate(['name' => 'Client'], ['payment_terms_days' => 3650]);
        $s = Sale::create(['number' => 'SO-'.uniqid(), 'customer_id' => $c->id, 'sale_date' => $date, 'created_by' => $this->manager->id]);
        SaleLine::create(['sale_id' => $s->id, 'product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => $gross, 'tax_rate' => 19]);
        $s->load('lines')->recomputeTotal();

        return DocumentService::confirmSale($s->fresh(), $this->manager)->fresh();
    }

    private function bill(float $gross, string $date)
    {
        $po = PurchaseOrder::create(['number' => 'PO-'.uniqid(), 'supplier_id' => $this->supplier->id,
            'status' => PurchaseOrder::STATUS_RECEIVED, 'order_date' => $date, 'received_date' => $date, 'created_by' => $this->manager->id]);
        PurchaseOrderLine::create(['purchase_order_id' => $po->id, 'product_id' => $this->product->id,
            'quantity' => 1, 'received_qty' => 1, 'unit_price' => $gross, 'tax_rate' => 19]);
        $po->load('lines')->recomputeTotal();

        return VendorBillService::record($this->supplier, $po->load('lines'),
            [['product' => $this->product->id, 'quantity' => 1, 'unit_price' => $gross]], $date, $this->manager);
    }

    private function payroll(string $month): void
    {
        $emp = Employee::create(['code' => 'E-'.uniqid(), 'first_name' => 'Ali', 'last_name' => 'B', 'base_salary' => 2000]);
        $run = PayrollRun::create(['number' => 'PR-'.uniqid(), 'period_month' => "{$month}-01",
            'status' => PayrollRun::STATUS_APPROVED, 'gross_total' => 2000, 'net_total' => 1600, 'created_by' => $this->manager->id]);
        Payslip::create(['payroll_run_id' => $run->id, 'employee_id' => $emp->id, 'base_salary' => 2000,
            'earnings_total' => 0, 'deductions_total' => 0, 'advance_recovered' => 0, 'gross_pay' => 2000,
            'cnss_employee' => 183.6, 'cnss_employer' => 330, 'taxable_base' => 1500, 'irpp' => 120, 'css' => 7.5, 'net_pay' => 1588.9]);
    }

    /** March 2026: the books every test declares. */
    private function marchActivity(): void
    {
        $this->sale(1190, '2026-03-05');          // TVA 190, timbre 1
        $this->sale(119, '2026-03-06');           // TVA 19, timbre 1
        $this->bill(595, '2026-03-07');           // TVA déductible 95
        $this->payroll('2026-03');                // IRPP 120, CSS 7.5, gross 2000
        PaymentService::record(['direction' => 'outbound', 'method' => 'cash', 'payment_date' => '2026-03-20',
            'supplier_id' => $this->supplier->id, 'gross_amount' => 500, 'withholding_code' => 'fees_real'], $this->manager); // RS 15, line 6
    }

    private function api(): static
    {
        return $this->actingAs($this->manager, 'api');
    }

    public function test_every_section_is_filled_from_the_books(): void
    {
        $this->marchActivity();

        $d = $this->api()->postJson('/api/v1/tax-declarations', ['period' => '2026-03'])->assertCreated()->json();
        $data = $d['data'];

        // Retenues: payroll lines 1 and 3, supplier honoraires on line 6.
        $lines = collect($data['withholding']['lines'])->keyBy('line');
        $this->assertEqualsWithDelta(120, $lines['1']['amount'], 0.001);
        $this->assertEqualsWithDelta(7.5, $lines['3']['amount'], 0.001);
        $this->assertEqualsWithDelta(15, $lines['6']['amount'], 0.001);
        $this->assertEqualsWithDelta(500, $lines['6']['base'], 0.001);
        $this->assertEqualsWithDelta(142.5, $data['withholding']['total'], 0.001);

        // TFP 2 % and FOPROLOS 1 % of gross salaries.
        $this->assertEqualsWithDelta(40, $data['tfp']['amount'], 0.001);
        $this->assertEqualsWithDelta(20, $data['foprolos']['amount'], 0.001);

        // TVA: 209 collected − 95 deductible = 114.
        $this->assertEqualsWithDelta(209, $data['vat']['collected'], 0.001);
        $this->assertEqualsWithDelta(95, $data['vat']['deductible'], 0.001);
        $this->assertEqualsWithDelta(114, $data['vat']['due'], 0.001);

        // Timbre: 2 invoices × 1 TND. TCL: 0.2 % of 1309 TTC.
        $this->assertSame(2, $data['stamp']['documents']);
        $this->assertEqualsWithDelta(2, $data['stamp']['amount'], 0.001);
        $this->assertEqualsWithDelta(2.618, $data['tcl']['amount'], 0.001);

        // 142.5 + 40 + 20 + 114 + 2 + 2.618
        $this->assertEqualsWithDelta(321.118, $d['total_due'], 0.001);
        $this->assertSame('2026-04-28', $d['due_date']);
        $this->assertFalse($d['is_late']);
    }

    public function test_credit_notes_are_deducted_and_a_credit_is_carried(): void
    {
        $sale = $this->sale(119, '2026-03-05');            // TVA 19
        $this->bill(1190, '2026-03-06');                   // TVA 190 → credit 171
        $this->travelTo('2026-03-25 09:00:00');
        $note = CreditNoteService::createFromSale($sale->fresh('lines'),
            [['product' => $this->product->id, 'quantity' => 1, 'unit_price' => 119]], false, 'retour', $this->manager); // −19
        // created_at comes from the database clock, which travelTo does not move.
        DB::table('credit_notes')->where('id', $note->id)->update(['created_at' => '2026-03-25 09:00:00']);
        $this->travelTo('2026-04-10 10:00:00');

        $march = $this->api()->postJson('/api/v1/tax-declarations', ['period' => '2026-03'])->json();
        $this->assertEqualsWithDelta(19, $march['data']['vat']['credit_notes_vat'], 0.001);
        $this->assertEqualsWithDelta(190, $march['vat_credit_out'], 0.001);   // 19 − (190 + 19)

        $this->api()->postJson("/api/v1/tax-declarations/{$march['id']}/lock")->assertOk();
        // The declared credit feeds the VAT report of the next month.
        $this->api()->getJson('/api/v1/reports/vat?from=2026-04-01&to=2026-04-30')
            ->assertJsonPath('credit_carried', 190);
    }

    public function test_lifecycle_lock_file_pay_posts_the_payment(): void
    {
        $this->marchActivity();
        $id = $this->api()->postJson('/api/v1/tax-declarations', ['period' => '2026-03'])->json('id');

        // Manual amounts on the draft.
        $this->api()->postJson("/api/v1/tax-declarations/{$id}/refresh", ['adjustments' => ['consumption_duty' => 10, 'penalties' => 5]])
            ->assertOk()->assertJsonPath('total_due', 336.118);

        $this->api()->postJson("/api/v1/tax-declarations/{$id}/pay", ['paid_at' => '2026-04-20', 'payment_method' => 'cash', 'receipt_number' => 'Q1'])
            ->assertStatus(422);   // must be locked first
        $this->api()->postJson("/api/v1/tax-declarations/{$id}/lock")->assertOk()->assertJsonPath('status', 'locked');
        $this->api()->postJson("/api/v1/tax-declarations/{$id}/file", ['filed_at' => '2026-04-20', 'filing_reference' => 'ED-55'])
            ->assertOk()->assertJsonPath('status', 'filed');
        $paid = $this->api()->postJson("/api/v1/tax-declarations/{$id}/pay", [
            'paid_at' => '2026-04-20', 'payment_method' => 'cash', 'receipt_number' => 'Q-2026-000123', 'recette_name' => 'Tunis Belvédère',
        ])->assertOk()->assertJsonPath('status', 'paid')->assertJsonPath('receipt_number', 'Q-2026-000123')->json();

        $this->assertNotNull($paid['payment_entry_number']);
        // The withheld retenues and the stamp leave their liability accounts.
        $bal = fn ($key) => (float) DB::table('journal_entry_lines')->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('accounts.code', AccountMap::code($key))->sum(DB::raw('debit - credit'));
        $this->assertEqualsWithDelta(0, $bal('withholding_payable'), 0.001);
        // TVA: liquidated at lock (Dr collectée 209 / Cr déductible 95 / Cr à payer 114), then paid.
        $this->assertEqualsWithDelta(0, $bal('vat_collected'), 0.001);
        $this->assertEqualsWithDelta(0, $bal('vat_payable'), 0.001);
        $this->assertEqualsWithDelta(0, $bal('stamp_duty'), 0.001);
        $this->assertEqualsWithDelta(5, $bal('tax_penalties'), 0.001);
        // TFP + FOPROLOS clear the payroll accrual (this test's run skipped approval, so 60 debit remains);
        // consumption duty + TCL go to the taxes expense.
        $this->assertEqualsWithDelta(60, $bal('payroll_taxes_payable'), 0.001);
        $this->assertEqualsWithDelta(12.618, $bal('taxes_expense'), 0.001);   // 10 + 2.618

        // Receipt scan and PDF.
        Storage::fake('local');
        $this->api()->post("/api/v1/tax-declarations/{$id}/receipt", ['file' => UploadedFile::fake()->create('q.pdf', 20, 'application/pdf')])
            ->assertOk()->assertJsonPath('has_receipt_scan', true);
        $pdf = $this->api()->get("/api/v1/tax-declarations/{$id}/pdf")->assertOk();
        $this->assertStringContainsString('pdf', strtolower((string) $pdf->headers->get('content-type')));
    }

    public function test_a_declared_month_is_closed_to_changes(): void
    {
        $this->marchActivity();
        $id = $this->api()->postJson('/api/v1/tax-declarations', ['period' => '2026-03'])->json('id');
        $this->api()->postJson("/api/v1/tax-declarations/{$id}/lock")->assertOk();

        $c = Customer::firstOrCreate(['name' => 'Client'], ['payment_terms_days' => 3650]);
        $late = Sale::create(['number' => 'SO-late', 'customer_id' => $c->id, 'sale_date' => '2026-03-28', 'created_by' => $this->manager->id]);
        SaleLine::create(['sale_id' => $late->id, 'product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 10, 'tax_rate' => 19]);
        $this->api()->postJson("/api/v1/sales/{$late->id}/confirm")->assertStatus(409);

        $this->expectException(\App\Exceptions\InvalidTransition::class);
        $this->bill(100, '2026-03-30');
    }

    public function test_only_an_admin_reopens_a_locked_month_and_drafts_recompute(): void
    {
        $this->sale(119, '2026-03-05');
        $id = $this->api()->postJson('/api/v1/tax-declarations', ['period' => '2026-03'])->json('id');
        $this->api()->postJson("/api/v1/tax-declarations/{$id}/lock")->assertOk();

        $this->api()->postJson("/api/v1/tax-declarations/{$id}/unlock")->assertForbidden();
        $this->actingAs($this->admin, 'api')->postJson("/api/v1/tax-declarations/{$id}/unlock")->assertOk()->assertJsonPath('status', 'draft');
        // Reopening reverses the TVA liquidation.
        $vat = (float) DB::table('journal_entry_lines')->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('accounts.code', AccountMap::code('vat_collected'))->sum(DB::raw('debit - credit'));
        $this->assertEqualsWithDelta(-19, $vat, 0.001);

        // Reopened: a forgotten sale can be confirmed and the draft picks it up.
        $this->sale(1190, '2026-03-29');
        $this->api()->postJson("/api/v1/tax-declarations/{$id}/refresh")->assertOk()
            ->assertJsonPath('data.vat.collected', 209);
    }

    public function test_one_spontaneous_declaration_per_month_and_late_flag(): void
    {
        $this->api()->postJson('/api/v1/tax-declarations', ['period' => '2026-02'])->assertCreated()
            ->assertJsonPath('is_late', true);      // due 28 March, today is 10 April
        $this->api()->postJson('/api/v1/tax-declarations', ['period' => '2026-02'])->assertStatus(422);
        $this->api()->postJson('/api/v1/tax-declarations', ['period' => '2026-05'])->assertStatus(422);   // not started

        $months = $this->api()->getJson('/api/v1/tax-declarations?year=2026')->assertOk()->json('months');
        $this->assertSame('2026-04', $months[0]['period']);
        $this->assertCount(4, $months);
    }

    public function test_employees_cannot_see_declarations(): void
    {
        $emp = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->actingAs($emp, 'api')->getJson('/api/v1/tax-declarations')->assertForbidden();
    }
}
