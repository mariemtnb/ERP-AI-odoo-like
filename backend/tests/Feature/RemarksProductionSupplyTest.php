<?php

namespace Tests\Feature;

use App\Models\BillOfMaterials;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\JournalEntryLine;
use App\Models\Notification;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\VendorBill;
use App\Models\WorkOrder;
use App\Services\ActivityReportService;
use App\Services\DocumentService;
use App\Services\StockService;
use App\Services\VatService;
use App\Support\AccountMap;
use App\Support\ActivityLabels;
use App\Support\PrintLang;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Remarks, planned production with costs, purchase requests, supplier returns and activity reports. */
class RemarksProductionSupplyTest extends TestCase
{
    use RefreshDatabase;

    private User $boss;

    private User $worker;

    private Product $table;

    private Product $wood;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->boss = User::create(['email' => 'boss@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->worker = User::create(['email' => 'w@t.t', 'password' => 'x', 'role' => 'employee', 'first_name' => 'Ali']);
        $this->table = Product::create(['sku' => 'TAB', 'name' => 'Table', 'sale_price' => 100, 'cost_price' => 0]);
        $this->wood = Product::create(['sku' => 'WOOD', 'name' => 'Bois', 'sale_price' => 10, 'cost_price' => 5]);
        $this->supplier = Supplier::create(['name' => 'Scierie']);
    }

    private function as(User $u): self
    {
        return $this->actingAs($u, 'api');
    }

    private function stock(Product $p): float
    {
        return (float) $p->refresh()->quantity_in_stock;
    }

    private function balance(string $key): float
    {
        $id = \App\Models\Account::where('code', AccountMap::code($key))->value('id');

        return round((float) JournalEntryLine::where('account_id', $id)->sum('debit') - (float) JournalEntryLine::where('account_id', $id)->sum('credit'), 3);
    }

    /** A received order: 10 wood at 11.9 with TVA 19 % = 10 without. */
    private function received(float $qty = 10): PurchaseOrder
    {
        $id = $this->as($this->boss)->postJson('/api/v1/purchases', ['supplier' => $this->supplier->id, 'order_date' => now()->toDateString(), 'expected_date' => now()->toDateString(),
            'lines' => [['product' => $this->wood->id, 'quantity' => $qty, 'unit_price' => 11.9, 'tax_rate' => 19]]])->assertCreated()->assertJsonPath('expected_date', now()->toDateString())->json('id');
        $po = PurchaseOrder::find($id);
        DocumentService::confirmPurchase($po, $this->boss);
        if ($po->refresh()->status === PurchaseOrder::STATUS_PENDING_APPROVAL) {
            DocumentService::approvePurchase($po, $this->boss);
        }

        return DocumentService::receivePurchase($po->refresh(), $this->boss)->refresh();
    }

    private function bom(): BillOfMaterials
    {
        $id = $this->as($this->boss)->postJson('/api/v1/boms', ['product' => $this->table->id, 'output_quantity' => 1, 'labour_cost' => 6, 'overhead_cost' => 2,
            'steps' => [['name' => 'Coupe', 'minutes' => 20], ['name' => 'Vernis']], 'components' => [['component' => $this->wood->id, 'quantity' => 2]]])->assertCreated()->json('id');

        return BillOfMaterials::find($id);
    }

    // ---------------- remarks ----------------

    public function test_complaint_is_followed_to_its_answer(): void
    {
        $c = Customer::create(['name' => 'Client A']);
        $id = $this->as($this->worker)->postJson('/api/v1/remarks', ['subject_type' => 'customer', 'subject_id' => $c->id, 'kind' => 'complaint', 'title' => 'Livraison abîmée',
            'due_date' => now()->subDay()->toDateString()])->assertCreated()->assertJsonPath('subject_name', 'Client A')->assertJsonPath('late', true)->json('id');
        $this->assertSame(1, Notification::where('user_id', $this->boss->id)->where('type', 'remark.new')->count());

        // Its author cannot close it; a manager must say what was done.
        $this->postJson("/api/v1/remarks/{$id}/status", ['status' => 'resolved', 'resolution' => 'ok'])->assertForbidden();
        $this->as($this->boss)->postJson("/api/v1/remarks/{$id}/status", ['status' => 'resolved'])->assertStatus(422);
        $this->postJson("/api/v1/remarks/{$id}/status", ['status' => 'resolved', 'resolution' => 'Remplacé'])->assertOk()->assertJsonPath('late', false);
        $this->assertSame(1, Notification::where('user_id', $this->worker->id)->where('type', 'remark.resolved')->count());
        $this->getJson('/api/v1/remarks?kind=complaint&status=resolved')->assertJsonCount(1, 'results');
        $this->getJson('/api/v1/remarks?subject_type=supplier')->assertJsonCount(0, 'results');
    }

    public function test_remarks_about_staff_stay_with_managers(): void
    {
        $ali = Employee::create(['code' => 'E1', 'first_name' => 'Ali', 'user_id' => $this->worker->id]);
        $sami = Employee::create(['code' => 'E2', 'first_name' => 'Sami']);
        $this->as($this->boss)->postJson('/api/v1/remarks', ['subject_type' => 'employee', 'subject_id' => $ali->id, 'kind' => 'remark', 'title' => 'Souvent en retard'])->assertCreated();

        $this->as($this->worker)->getJson('/api/v1/remarks')->assertJsonCount(0, 'results');
        $this->getJson('/api/v1/remarks/subjects?type=employee')->assertJsonCount(1, 'results')->assertJsonPath('results.0.name', 'Ali');
        $this->postJson('/api/v1/remarks', ['subject_type' => 'employee', 'subject_id' => $sami->id, 'kind' => 'report', 'title' => 'x'])->assertForbidden();
        $this->postJson('/api/v1/remarks', ['subject_type' => 'employee', 'subject_id' => $ali->id, 'kind' => 'remark', 'title' => 'x'])->assertForbidden();
        $id = $this->postJson('/api/v1/remarks', ['subject_type' => 'employee', 'subject_id' => $ali->id, 'kind' => 'report', 'title' => '12 tables vernies'])->assertCreated()->json('id');
        $this->patchJson("/api/v1/remarks/{$id}", ['kind' => 'praise', 'title' => '13 tables vernies'])->assertOk()->assertJsonPath('kind', 'report');
        $this->getJson('/api/v1/remarks')->assertJsonCount(1, 'results');
        $this->as($this->boss)->getJson('/api/v1/remarks?subject_type=employee')->assertJsonCount(2, 'results');
    }

    // ---------------- production ----------------

    public function test_production_in_several_runs_carries_its_cost(): void
    {
        $this->received(); // 10 wood at 10
        $inventory = $this->balance('inventory');
        $bom = $this->bom();
        $wo = $this->postJson('/api/v1/work-orders', ['bom' => $bom->id, 'quantity' => 4, 'planned_start' => now()->subDays(3)->toDateString(), 'planned_end' => now()->subDay()->toDateString(),
            'priority' => 'high', 'workshop' => 'Atelier 1'])->assertCreated()->assertJsonPath('late', true)->assertJsonCount(2, 'steps')->assertJsonPath('standard.unit', 28)->json('id');
        $this->getJson('/api/v1/production/needs')->assertJsonPath('results.0.needed', 8)->assertJsonPath('results.0.missing', 0);
        $this->postJson("/api/v1/work-orders/{$wo}/steps/0")->assertOk()->assertJsonPath('status', 'in_progress')->assertJsonPath('steps.1.done_at', null);

        // 2 good and 1 scrapped: 6 wood = 60, plus 18 of labour and 6 of overheads, for 2 tables.
        $r = $this->postJson("/api/v1/work-orders/{$wo}/produce", ['good_qty' => 2, 'scrap_qty' => 1, 'hours' => 3])->assertOk()->json();
        $this->assertSame('in_progress', $r['status']);
        $this->assertEquals([60, 18, 6, 84, 42], array_values($r['costs']));
        $this->assertEquals([4, 2], [$this->stock($this->wood), $this->stock($this->table)]);
        $this->assertEquals(42, (float) $this->table->avg_cost);
        // Labour and overheads entered the stock account: it equals what the stock is worth.
        $this->assertEquals($inventory + 24, $this->balance('inventory'));
        $this->assertEquals(4 * 10 + 2 * 42, $this->balance('inventory'));

        $this->postJson("/api/v1/work-orders/{$wo}/cancel")->assertStatus(409);
        $this->postJson("/api/v1/work-orders/{$wo}/produce", ['good_qty' => 3])->assertStatus(409); // wood for 2 only
        $this->assertEquals(4, $this->stock($this->wood));
        $this->patchJson("/api/v1/work-orders/{$wo}", ['quantity' => 2])->assertStatus(409);
        $this->postJson("/api/v1/work-orders/{$wo}/complete")->assertOk()->assertJsonPath('status', 'done')->assertJsonPath('progress', 100);
        $this->patchJson("/api/v1/work-orders/{$wo}", ['notes' => 'x'])->assertStatus(409);

        $report = $this->getJson('/api/v1/production/report?from='.now()->startOfMonth()->toDateString().'&to='.now()->endOfMonth()->toDateString())->assertOk()->json();
        $this->assertEquals([4, 1, 20], [$report['totals']['good'], $report['totals']['scrap'], $report['totals']['scrap_rate']]);
    }

    public function test_a_run_with_nothing_good_is_a_loss_and_the_order_can_be_closed(): void
    {
        $this->received();
        $before = $this->balance('inventory');
        $wo = $this->as($this->boss)->postJson('/api/v1/work-orders', ['bom' => $this->bom()->id, 'quantity' => 4])->json('id');
        $this->postJson("/api/v1/work-orders/{$wo}/close")->assertStatus(409);
        $this->postJson("/api/v1/work-orders/{$wo}/produce", ['good_qty' => 0, 'scrap_qty' => 0])->assertStatus(409);
        $this->postJson("/api/v1/work-orders/{$wo}/produce", ['good_qty' => 0, 'scrap_qty' => 1])->assertOk();
        $this->assertEquals($before - 20, $this->balance('inventory'));
        $this->postJson("/api/v1/work-orders/{$wo}/close")->assertOk()->assertJsonPath('status', 'done');
    }

    public function test_bill_of_materials_can_be_changed(): void
    {
        $bom = $this->bom();
        $this->putJson("/api/v1/boms/{$bom->id}", ['output_quantity' => 2, 'is_active' => false, 'components' => [['component' => $this->wood->id, 'quantity' => 5]]])
            ->assertOk()->assertJsonPath('components.0.quantity', '5.000')->assertJsonPath('is_active', false);
        $this->putJson("/api/v1/boms/{$bom->id}", ['components' => [['component' => $this->table->id, 'quantity' => 5]]])->assertStatus(422);
        $this->as($this->worker)->putJson("/api/v1/boms/{$bom->id}", [])->assertForbidden();
    }

    // ---------------- purchase requests ----------------

    public function test_request_is_approved_then_ordered(): void
    {
        $id = $this->as($this->worker)->postJson('/api/v1/purchase-requests', ['reason' => 'Stock bas', 'needed_by' => now()->addWeek()->toDateString(), 'lines' => [['product' => $this->wood->id, 'quantity' => 7]]])->assertCreated()->json('id');
        $this->postJson("/api/v1/purchase-requests/{$id}/decide", ['approve' => true])->assertForbidden();
        $this->as($this->boss)->postJson("/api/v1/purchase-requests/{$id}/order", ['supplier' => $this->supplier->id])->assertStatus(409);
        $this->postJson("/api/v1/purchase-requests/{$id}/decide", ['approve' => false])->assertStatus(422);
        $this->postJson("/api/v1/purchase-requests/{$id}/decide", ['approve' => true])->assertOk()->assertJsonPath('status', 'approved');
        $this->postJson("/api/v1/purchase-requests/{$id}/order", ['supplier' => $this->supplier->id])->assertOk()->assertJsonPath('status', 'ordered');
        $po = PurchaseOrder::with('lines')->first();
        $this->assertSame(['draft', now()->addWeek()->toDateString(), 7.0, 5.0], [$po->status, $po->expected_date->toDateString(), (float) $po->lines[0]->quantity, (float) $po->lines[0]->unit_price]);
        $this->postJson("/api/v1/purchase-requests/{$id}/cancel")->assertStatus(409);

        $other = User::create(['email' => 'o@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->as($other)->getJson('/api/v1/purchase-requests')->assertJsonCount(0, 'results');
        $this->get("/api/v1/purchase-requests/{$id}/pdf")->assertForbidden();
    }

    // ---------------- supplier returns ----------------

    public function test_return_before_the_bill_corrects_the_order(): void
    {
        $po = $this->received();
        $send = fn (float $q, bool $replace) => $this->as($this->boss)->postJson('/api/v1/supplier-returns', ['purchase_order' => $po->id, 'return_date' => now()->toDateString(), 'reason' => 'Bois fendu',
            'replacement' => $replace, 'lines' => [['line' => $po->lines[0]->id, 'quantity' => $q]]]);
        $send(11, false)->assertStatus(409);
        $send(2, true)->assertCreated()->assertJsonPath('total_amount', '23.800');
        $this->assertSame('partial', $po->refresh()->status);
        $this->assertEquals([8, 80, -95.2], [$this->stock($this->wood), $this->balance('inventory'), $this->balance('payable')]);
        $send(8, false)->assertCreated();
        $this->assertSame('confirmed', $po->refresh()->status); // the 2 replacements are still expected
        $this->assertEquals([0, 0, 0], [$this->balance('inventory'), $this->balance('payable'), $this->balance('vat_deductible')]);
        $this->assertEquals(23.8, (float) $po->total_amount);
    }

    public function test_return_after_the_bill_lowers_what_is_owed_and_the_vat(): void
    {
        $po = $this->received();
        $bill = $this->as($this->boss)->postJson('/api/v1/vendor-bills', ['supplier' => $this->supplier->id, 'purchase_order' => $po->id, 'bill_date' => now()->toDateString(),
            'lines' => [['product' => $this->wood->id, 'quantity' => 10, 'unit_price' => 11.9]]])->assertCreated()->assertJsonPath('status', 'matched')->json('id');
        $month = [now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString()];
        $this->assertEquals(19, VatService::forPeriod(...$month)['input_vat']);
        $this->postJson('/api/v1/supplier-returns', ['purchase_order' => $po->id, 'return_date' => now()->toDateString(), 'reason' => 'Bois fendu', 'lines' => [['line' => $po->lines[0]->id, 'quantity' => 4]]])
            ->assertCreated()->assertJsonPath('vat_amount', '7.600');
        $this->assertEquals(11.4, VatService::forPeriod(...$month)['input_vat']);
        $this->getJson("/api/v1/vendor-bills/{$bill}")->assertJsonPath('to_pay', 71.4)->assertJsonPath('match.0.flags', []);
        $this->assertSame('received', $po->refresh()->status);

        // Paying what is left settles the bill.
        $this->postJson('/api/v1/payments', ['direction' => 'outbound', 'method' => 'cash', 'amount' => 71.4, 'payment_date' => now()->toDateString(), 'supplier_id' => $this->supplier->id,
            'reference_type' => 'vendor_bill', 'reference_id' => $bill])->assertSuccessful();
        $this->assertSame(VendorBill::STATUS_PAID, VendorBill::find($bill)->status);
        $this->assertEquals(0, $this->balance('payable'));
    }

    // ---------------- reports ----------------

    public function test_demand_plans_from_past_sales(): void
    {
        $c = Customer::create(['name' => 'Client A']);
        foreach ([1, 2, 3] as $m) {
            $s = Sale::create(['number' => "SO-{$m}", 'customer_id' => $c->id, 'status' => 'confirmed', 'sale_date' => now()->startOfMonth()->subMonths($m)->addDays(3)->toDateString(), 'created_by' => $this->boss->id]);
            SaleLine::create(['sale_id' => $s->id, 'product_id' => $this->wood->id, 'quantity' => 30, 'unit_price' => 10]);
        }
        StockService::recordMovement(productId: $this->wood->id, movementType: StockMovement::TYPE_IN, quantity: 20, user: $this->boss);
        $row = $this->as($this->boss)->getJson('/api/v1/supply-chain/demand?past=3&ahead=2')->assertOk()->json('rows.0');
        $this->assertEquals([30, 60, 20, 20, 40, 'buy'], [$row['monthly'], $row['forecast'], $row['in_stock'], $row['coverage'], $row['to_get'], $row['how']]);
    }

    public function test_every_report_opens_and_prints(): void
    {
        $this->received();
        $wo = $this->as($this->boss)->postJson('/api/v1/work-orders', ['bom' => $this->bom()->id, 'quantity' => 1])->json('id');
        $this->postJson("/api/v1/work-orders/{$wo}/complete")->assertOk();
        $this->postJson('/api/v1/remarks', ['subject_type' => 'supplier', 'subject_id' => $this->supplier->id, 'kind' => 'complaint', 'title' => 'Retard'])->assertCreated();
        $q = 'from='.now()->startOfMonth()->toDateString().'&to='.now()->endOfMonth()->toDateString();
        foreach (ActivityReportService::KINDS as $kind) {
            $r = $this->getJson("/api/v1/reports/activity/{$kind}?{$q}")->assertOk()->json();
            foreach ($r['columns'] as $col) {
                $this->assertArrayHasKey($col['key'], ActivityLabels::COLUMNS, $kind);
                foreach ($r['rows'] as $row) {
                    $this->assertArrayHasKey($col['key'], $row, $kind);
                }
            }
            foreach ($r['cards'] as [$key]) {
                $this->assertArrayHasKey($key, ActivityLabels::WORDS['card'], $kind);
            }
            $this->assertStringStartsWith('%PDF', $this->get("/api/v1/reports/activity/{$kind}?{$q}&export=pdf&print_lang=both")->assertOk()->getContent());
            $this->get("/api/v1/reports/activity/{$kind}?{$q}&export=csv")->assertOk();
        }
        foreach (["work-orders/{$wo}/pdf", "remarks/pdf?{$q}"] as $url) {
            $this->assertStringStartsWith('%PDF', $this->get("/api/v1/{$url}")->assertOk()->getContent());
        }
        $supplier = $this->getJson("/api/v1/reports/activity/suppliers?{$q}")->json('rows.0');
        $this->assertEquals([1, 100, 1], [$supplier['orders'], $supplier['on_time'], $supplier['complaints']]);
        $this->getJson('/api/v1/reports/activity/customers')->assertStatus(422);
        $this->as($this->worker)->getJson("/api/v1/reports/activity/kpi?{$q}")->assertForbidden();
    }

    public function test_report_words_have_an_arabic_version(): void
    {
        $this->assertSame([], array_values(array_filter(ActivityLabels::all(), fn ($l) => ! isset(PrintLang::dictionary()[$l]))));
    }
}
