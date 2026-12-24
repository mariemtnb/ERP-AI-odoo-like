<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\Shipment;
use App\Models\StockTask;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Services\DocumentService;
use App\Services\StockService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Receiving and delivering in several steps. */
class StockRouteTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $worker;
    private Product $product;
    private Warehouse $main;

    protected function setUp(): void
    {
        parent::setUp();
        AccountMap::flush();
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->worker = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->product = Product::create(['sku' => 'P1', 'name' => 'Vis', 'sale_price' => 20, 'cost_price' => 10]);
        $this->main = Warehouse::defaultWarehouse();
    }

    private function steps(int $reception, int $delivery): void
    {
        $this->actingAs($this->manager, 'api')->patchJson("/api/v1/warehouses/{$this->main->id}", ['reception_steps' => $reception, 'delivery_steps' => $delivery])->assertOk();
        $this->main->refresh();
    }

    /** An order of 10 at 11.900 TTC (10 HT + 19 %), received in full. */
    private function receive(): PurchaseOrder
    {
        $po = PurchaseOrder::create(['number' => 'PO-'.uniqid(), 'supplier_id' => Supplier::firstOrCreate(['name' => 'S'])->id,
            'status' => PurchaseOrder::STATUS_CONFIRMED, 'order_date' => now()->toDateString(), 'created_by' => $this->manager->id]);
        PurchaseOrderLine::create(['purchase_order_id' => $po->id, 'product_id' => $this->product->id, 'quantity' => 10, 'unit_price' => 11.9, 'tax_rate' => 19]);
        $po->load('lines')->recomputeTotal();
        $this->actingAs($this->manager, 'api')->postJson("/api/v1/purchases/{$po->id}/receive")->assertOk();

        return $po->refresh();
    }

    private function sale(float $qty): Sale
    {
        $sale = Sale::create(['number' => DocumentService::nextNumber('SO', Sale::class), 'customer_id' => Customer::firstOrCreate(['name' => 'C'])->id,
            'sale_date' => now()->toDateString(), 'created_by' => $this->manager->id]);
        SaleLine::create(['sale_id' => $sale->id, 'product_id' => $this->product->id, 'quantity' => $qty, 'unit_price' => 20]);
        $sale->load('lines')->recomputeTotal();
        $this->actingAs($this->manager, 'api')->postJson("/api/v1/sales/{$sale->id}/confirm")->assertOk();

        return $sale->refresh();
    }

    /** Stock on the shelves (null) or in a zone. */
    private function at(?string $zone): float
    {
        $id = $zone ? Warehouse::where('parent_id', $this->main->id)->where('zone', $zone)->value('id') : $this->main->id;

        return (float) WarehouseStock::where('warehouse_id', $id)->where('product_id', $this->product->id)->value('quantity');
    }

    private function task(string $kind): ?StockTask
    {
        return StockTask::with('lines')->where('kind', $kind)->where('status', 'open')->latest('id')->first();
    }

    private function complete(StockTask $task, array $line = [], array $extra = [])
    {
        return $this->actingAs($this->worker, 'api')->postJson("/api/v1/stock-tasks/{$task->id}/complete",
            ($line ? ['lines' => [['line' => $task->lines->first()->id] + $line]] : []) + $extra);
    }

    private function balance(string $key): float
    {
        return round((float) DB::table('journal_entry_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('a.code', AccountMap::code($key))->sum(DB::raw('l.debit - l.credit')), 3);
    }

    public function test_one_step_changes_nothing(): void
    {
        $this->receive();
        $sale = $this->sale(4);
        $this->assertSame(6.0, $this->at(null));
        $this->assertFalse($sale->staged_delivery);
        $this->assertSame(0, StockTask::count());
        $this->assertSame(0, Warehouse::whereNotNull('parent_id')->count());
    }

    public function test_received_goods_are_checked_then_stored_before_they_can_be_sold(): void
    {
        $this->steps(3, 1);
        $this->receive();
        $this->assertSame([0.0, 10.0], [$this->at(null), $this->at('reception')]);
        $this->assertSame(100.0, $this->balance('inventory')); // owned as soon as received

        // Not on the shelves: cannot be sold.
        $sale = Sale::create(['number' => 'SO-X', 'customer_id' => Customer::create(['name' => 'X'])->id, 'sale_date' => now(), 'created_by' => $this->manager->id]);
        SaleLine::create(['sale_id' => $sale->id, 'product_id' => $this->product->id, 'quantity' => 1, 'unit_price' => 20]);
        $this->postJson("/api/v1/sales/{$sale->id}/confirm")->assertStatus(409)->assertJsonFragment(['detail' => 'Insufficient stock for P1: requested 1, available 0']);

        // 6 good, 3 rejected, 1 not looked at yet.
        $this->complete($this->task('check'), ['done' => 9, 'rejected' => 3])->assertStatus(409);
        $this->complete($this->task('check'), ['done' => 6, 'rejected' => 3, 'note' => 'Cassé'])->assertOk()->assertJsonPath('status', 'done');
        $this->assertSame([7.0, 3.0], [$this->at('reception'), $this->at('reject')]);
        $this->assertSame('1.000', (string) $this->task('check')->lines->first()->quantity);

        $this->complete($store = $this->task('store'), ['done' => 4])->assertOk();
        $this->assertSame(4.0, $this->at(null));
        $this->complete($store)->assertStatus(409); // done once
        $this->complete($this->task('store'))->assertOk();
        $this->assertSame([6.0, 1.0], [$this->at(null), $this->at('reception')]);
        $this->assertEquals(10, $this->product->refresh()->quantity_in_stock);
        $this->getJson('/api/v1/stock-tasks')->assertOk()->assertJsonPath('counts.check', 1)->assertJsonPath('counts.reject', 1);
    }

    public function test_rejects_are_returned_scrapped_or_accepted(): void
    {
        $this->steps(3, 1);
        $po = $this->receive();
        $this->complete($this->task('check'), ['done' => 4, 'rejected' => 6])->assertOk();
        $line = StockTask::where('kind', 'check')->first()->lines->first();
        $url = "/api/v1/stock-tasks/rejects/{$line->id}/settle";

        $this->actingAs($this->worker, 'api')->postJson($url, ['action' => 'scrap', 'quantity' => 1])->assertForbidden();
        $this->actingAs($this->manager, 'api')->postJson($url, ['action' => 'scrap', 'quantity' => 7])->assertStatus(409);
        $this->postJson($url, ['action' => 'release', 'quantity' => 1])->assertOk();
        $this->postJson($url, ['action' => 'scrap', 'quantity' => 2])->assertOk();
        $this->assertSame([80.0, 20.0], [$this->balance('inventory'), $this->balance('inventory_variation')]);

        // Sent back: no longer owed, and the order waits for them again.
        $this->postJson($url, ['action' => 'return', 'quantity' => 3])->assertOk()->assertJsonPath('pending_reject', 0);
        $this->assertSame([50.0, -83.3, 13.3], [$this->balance('inventory'), $this->balance('payable'), $this->balance('vat_deductible')]);
        $this->assertSame([PurchaseOrder::STATUS_PARTIAL, 3.0], [$po->refresh()->status, $po->lines()->first()->remaining()]);
        $this->assertEquals(5, $this->product->refresh()->quantity_in_stock);
        $this->assertEqualsWithDelta(10, (float) $this->product->avg_cost, 0.001);
        $this->getJson('/api/v1/stock-tasks/rejects')->assertOk()->assertJsonCount(0, 'results');
    }

    public function test_a_billed_order_cannot_take_goods_back(): void
    {
        $this->steps(3, 1);
        $po = $this->receive();
        $this->complete($this->task('check'), ['done' => 0, 'rejected' => 10])->assertOk();
        \App\Models\VendorBill::forceCreate(['number' => 'VB-1', 'supplier_id' => $po->supplier_id, 'purchase_order_id' => $po->id,
            'bill_date' => now()->toDateString(), 'status' => 'matched', 'total_amount' => 119, 'created_by' => $this->manager->id]);
        $line = StockTask::where('kind', 'check')->first()->lines->first();
        $this->actingAs($this->manager, 'api')->postJson("/api/v1/stock-tasks/rejects/{$line->id}/settle", ['action' => 'return', 'quantity' => 1])->assertStatus(409);
        $this->assertSame(10.0, $this->at('reject'));
    }

    public function test_a_sale_is_picked_packed_and_shipped(): void
    {
        StockService::recordMovement($this->product->id, 'in', 10, $this->manager, 'seed');
        $this->steps(1, 3);
        $sale = $this->sale(8);
        $this->assertTrue($sale->staged_delivery);
        $shipment = Shipment::sole();
        $ship = fn (array $in = []) => $this->actingAs($this->manager, 'api')->postJson("/api/v1/shipments/{$shipment->id}/ship", $in);
        $ship()->assertStatus(409); // nothing prepared

        $this->complete($this->task('pick'), ['done' => 6])->assertOk();
        $this->assertSame([4.0, 6.0], [$this->at(null), $this->at('shipping')]); // reserved
        $ship()->assertStatus(409); // picked, not packed
        $this->complete($this->task('pack'), ['done' => 5], ['packages' => 2, 'weight' => 3.5])->assertOk();

        $line = $shipment->lines()->first()->id;
        $ship(['lines' => [['line' => $line, 'quantity' => 6]]])->assertStatus(409); // more than packed
        $ship(['backorder' => true, 'carrier' => 'Aramex'])->assertOk()->assertJsonPath('status', 'shipped')
            ->assertJsonPath('packages', 2)->assertJsonPath('carrier', 'Aramex');

        // 5 left, the 6th picked went back to the shelf, 3 wait on a backorder with its own picking.
        $this->assertSame([5.0, 0.0], [$this->at(null), $this->at('shipping')]);
        $this->assertSame(1, StockTask::where('status', 'open')->count());
        $this->assertSame('3.000', (string) $this->task('pick')->lines->first()->quantity);
        $this->assertEquals(5, $sale->lines()->first()->delivered_qty);
        $this->get("/api/v1/shipments/{$shipment->id}/note")->assertOk();

        // Cancelling the one that left puts the goods on the shelves, not in the shipping zone.
        $this->postJson("/api/v1/shipments/{$shipment->id}/cancel")->assertOk();
        $this->assertSame([10.0, 0.0], [$this->at(null), $this->at('shipping')]);
    }

    public function test_cancelling_a_picked_sale_puts_the_goods_back(): void
    {
        StockService::recordMovement($this->product->id, 'in', 10, $this->manager, 'seed');
        $this->steps(1, 2);
        $sale = $this->sale(8);
        $this->complete($this->task('pick'), ['done' => 5])->assertOk();
        $this->actingAs($this->manager, 'api')->postJson("/api/v1/sales/{$sale->id}/cancel")->assertOk();
        $this->assertSame([10.0, 0.0], [$this->at(null), $this->at('shipping')]);
        $this->assertSame(0, StockTask::where('status', 'open')->count());
        $this->assertSame(0.0, $this->balance('receivable'));
    }

    public function test_zones_stay_out_of_everyday_choices(): void
    {
        $this->steps(2, 1);
        $this->receive();
        $zone = Warehouse::where('zone', 'reception')->sole();
        $this->getJson('/api/v1/warehouses')->assertOk()->assertJsonMissing(['name' => $zone->name]);
        $this->getJson('/api/v1/warehouses?zones=1')->assertJsonFragment(['name' => $zone->name]);
        $this->postJson('/api/v1/warehouses/transfer', ['product' => $this->product->id, 'from_warehouse' => $zone->id, 'to_warehouse' => $this->main->id, 'quantity' => 1])->assertStatus(422);
        $this->patchJson("/api/v1/warehouses/{$zone->id}", ['name' => 'X'])->assertStatus(409);
        $this->patchJson("/api/v1/warehouses/{$this->main->id}", ['name' => 'Tunis'])->assertOk();
        $this->assertSame('Tunis — Réception', $zone->refresh()->name);
    }
}
