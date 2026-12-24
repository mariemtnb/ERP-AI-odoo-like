<?php

namespace Tests\Feature;

use App\Exceptions\InvalidTransition;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\Shipment;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Services\CreditNoteService;
use App\Services\DocumentService;
use App\Services\ShippingService;
use App\Services\StockService;
use App\Services\VatService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PartialDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Product $product;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->product = Product::create(['sku' => 'P-1', 'name' => 'P', 'sale_price' => 10, 'cost_price' => 6]);
        $this->customer = Customer::create(['name' => 'C']);
        StockService::recordMovement($this->product->id, StockMovement::TYPE_IN, 6, $this->manager, 'seed');
    }

    private function draft(float $qty = 10, float $discount = 0): Sale
    {
        $sale = Sale::create(['number' => DocumentService::nextNumber('SO', Sale::class), 'customer_id' => $this->customer->id,
            'sale_date' => now()->toDateString(), 'created_by' => $this->manager->id]);
        SaleLine::create(['sale_id' => $sale->id, 'product_id' => $this->product->id, 'quantity' => $qty, 'unit_price' => 10, 'discount_pct' => $discount]);
        $sale->load('lines')->recomputeTotal();

        return $sale->refresh();
    }

    private function staged(float $qty = 10, float $discount = 0): Sale
    {
        return DocumentService::confirmSale($this->draft($qty, $discount), $this->manager, staged: true)->refresh();
    }

    private function stock(): float
    {
        return (float) $this->product->refresh()->quantity_in_stock;
    }

    private function balance(string $key): float
    {
        return round((float) DB::table('journal_entry_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('a.code', AccountMap::code($key))->selectRaw('COALESCE(SUM(l.debit - l.credit), 0) as b')->value('b'), 3);
    }

    public function test_sale_larger_than_stock_is_delivered_in_two_parts(): void
    {
        // Ordinary confirmation still refuses to oversell.
        $draft = $this->draft();
        $this->actingAs($this->manager, 'api')->postJson("/api/v1/sales/{$draft->id}/confirm")->assertStatus(409);
        $this->postJson("/api/v1/sales/{$draft->id}/confirm", ['staged_delivery' => true])
            ->assertOk()->assertJsonPath('delivery_status', 'pending');
        $this->assertEquals(6.0, $this->stock());
        $this->assertEquals(0.0, $this->balance('cogs'));
        $this->assertGreaterThan(0, $this->balance('receivable'));

        $s = $this->postJson('/api/v1/shipments', ['sale' => $draft->id, 'carrier' => 'Aramex'])->assertCreated()->json();
        $this->assertEquals(10, (float) $s['lines'][0]['quantity']);
        // 10 are planned but only 6 are in stock.
        $this->postJson("/api/v1/shipments/{$s['id']}/ship", [])->assertStatus(409);
        $this->postJson("/api/v1/shipments/{$s['id']}/ship", ['backorder' => true, 'lines' => [['line' => $s['lines'][0]['id'], 'quantity' => 6]]])
            ->assertOk()->assertJsonPath('status', 'shipped');

        $this->assertEquals(0.0, $this->stock());
        $this->assertEquals(36.0, $this->balance('cogs'));
        $this->assertEquals(-36.0, $this->balance('inventory'));
        $d = $this->getJson("/api/v1/sales/{$draft->id}/deliveries")->assertOk()->assertJsonPath('delivery_status', 'partial')->json();
        $this->assertCount(2, $d['shipments']);
        $this->assertEquals($s['number'], $d['shipments'][1]['backorder_of']);
        $this->assertEquals(4, (float) $d['shipments'][1]['lines'][0]['quantity']);
        $this->assertEquals(0, $d['unplanned'][$draft->lines[0]->id]);

        StockService::recordMovement($this->product->id, StockMovement::TYPE_IN, 4, $this->manager, 'restock');
        $this->postJson("/api/v1/shipments/{$d['shipments'][1]['id']}/ship", [])->assertOk();
        $this->getJson("/api/v1/sales/{$draft->id}")->assertJsonPath('delivery_status', 'complete');
        $this->assertEquals(60.0, $this->balance('cogs'));
    }

    public function test_cannot_plan_more_than_ordered_across_shipments(): void
    {
        $sale = $this->staged();
        $line = $sale->lines[0]->id;
        ShippingService::create($sale->id, null, 'A', '', $this->manager, [$line => 7]);
        try {
            ShippingService::create($sale->id, null, 'A', '', $this->manager, [$line => 4]);
            $this->fail('Over-planned.');
        } catch (InvalidTransition) {
        }
        $rest = ShippingService::create($sale->id, null, 'A', '', $this->manager);
        $this->assertEquals(3.0, (float) $rest->lines[0]->quantity);
        $this->expectException(InvalidTransition::class);
        ShippingService::create($sale->id, null, 'A', '', $this->manager);
    }

    public function test_cancelling_a_shipped_shipment_restores_stock_cost_and_warehouse(): void
    {
        $sale = $this->staged(5);
        $other = Warehouse::create(['name' => 'Sfax']);
        StockService::recordMovement($this->product->id, StockMovement::TYPE_IN, 5, $this->manager, 'seed', warehouseId: $other->id);
        $s = ShippingService::create($sale->id, null, 'A', '', $this->manager, warehouseId: $other->id);
        ShippingService::ship($s, null, $this->manager);
        $inSfax = fn () => (float) WarehouseStock::where('warehouse_id', $other->id)->where('product_id', $this->product->id)->value('quantity');
        $this->assertEquals(0.0, $inSfax());

        // A sale whose goods left cannot be cancelled before they are back.
        try {
            DocumentService::cancelSale($sale->refresh(), $this->manager);
            $this->fail('Cancelled a shipped sale.');
        } catch (InvalidTransition) {
        }
        ShippingService::cancel($s->refresh(), $this->manager);
        $this->assertEquals(5.0, $inSfax());
        $this->assertEquals(0.0, $this->balance('cogs'));
        $this->assertEquals('pending', $sale->refresh()->load('lines')->deliveryStatus());

        $pending = ShippingService::create($sale->id, null, 'A', '', $this->manager);
        DocumentService::cancelSale($sale->refresh(), $this->manager);
        $this->assertEquals(Shipment::STATUS_CANCELLED, $pending->refresh()->status);
        $this->assertEquals(11.0, $this->stock()); // nothing restocked twice
        $this->assertEquals(0.0, $this->balance('receivable'));
        $this->assertEquals(0.0, $this->balance('revenue'));
    }

    public function test_only_delivered_goods_can_be_returned(): void
    {
        $sale = $this->staged();
        $s = ShippingService::create($sale->id, null, 'A', '', $this->manager, [$sale->lines[0]->id => 4]);
        $this->assertEquals([$this->product->id => 0.0], CreditNoteService::returnable($sale->load('lines')));
        ShippingService::ship($s, null, $this->manager);
        $sale = $sale->refresh()->load('lines');
        $this->assertEquals([$this->product->id => 4.0], CreditNoteService::returnable($sale));

        CreditNoteService::createFromSale($sale, [['product' => $this->product->id, 'quantity' => 1, 'unit_price' => 10]], true, '', $this->manager);
        $this->expectExceptionMessage('already returned');
        ShippingService::cancel($s->refresh(), $this->manager);
    }

    public function test_closing_the_remainder_credits_the_customer(): void
    {
        $sale = $this->staged(10, 20); // 10 x 10 less 20 % = 80
        $url = "/api/v1/sales/{$sale->id}/close-remainder";
        $this->actingAs($this->manager, 'api')->postJson($url)->assertStatus(409); // nothing delivered: cancel instead
        ShippingService::ship(ShippingService::create($sale->id, null, 'A', '', $this->manager, [$sale->lines[0]->id => 6]), null, $this->manager);
        $pending = ShippingService::create($sale->id, null, 'A', '', $this->manager);

        $employee = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->actingAs($employee, 'api')->postJson($url)->assertForbidden();
        $receivable = $this->balance('receivable');
        $this->actingAs($this->manager, 'api')->postJson($url)->assertOk()->assertJsonPath('delivery_status', 'complete');

        $note = CreditNote::sole();
        $this->assertEquals(32.0, (float) $note->total_amount);
        $this->assertFalse((bool) $note->restocked);
        $this->assertEquals($receivable - 32.0, $this->balance('receivable'));
        $this->assertEquals(0.0, $this->stock());
        $this->assertEquals(36.0, $this->balance('cogs'));
        $this->assertEquals(Shipment::STATUS_CANCELLED, $pending->refresh()->status);
        // The 6 delivered can still come back; the 4 closed can't.
        $this->assertEquals([$this->product->id => 6.0], CreditNoteService::returnable($sale->refresh()->load('lines')));
        $this->postJson($url)->assertStatus(409);
    }

    public function test_ordinary_sale_is_unchanged_and_its_shipments_carry_no_goods(): void
    {
        $sale = DocumentService::confirmSale($this->draft(5), $this->manager);
        $this->assertEquals(1.0, $this->stock());
        $this->assertNull($sale->deliveryStatus());
        $s = ShippingService::create($sale->id, null, 'A', '', $this->manager);
        ShippingService::ship($s, null, $this->manager);
        $this->assertEquals(1.0, $this->stock());
        $this->assertEquals(30.0, $this->balance('cogs'));
    }

    public function test_delivery_note_and_picking_list_pdfs(): void
    {
        $sale = $this->staged();
        $s = ShippingService::create($sale->id, null, 'A', '', $this->manager, [$sale->lines[0]->id => 6]);
        $this->actingAs($this->manager, 'api');
        foreach (['picking', 'note'] as $doc) {
            $this->assertStringStartsWith('%PDF', $this->get("/api/v1/shipments/{$s->id}/{$doc}")->assertOk()->getContent());
        }
        $bare = ShippingService::create(null, $this->customer->id, 'A', '', $this->manager);
        $this->getJson("/api/v1/shipments/{$bare->id}/note")->assertStatus(409);
    }

    public function test_closing_a_partly_received_purchase(): void
    {
        $po = PurchaseOrder::create(['number' => 'PO-1', 'supplier_id' => Supplier::create(['name' => 'S'])->id, 'order_date' => now()->toDateString(),
            'status' => PurchaseOrder::STATUS_CONFIRMED, 'created_by' => $this->manager->id]);
        $line = PurchaseOrderLine::create(['purchase_order_id' => $po->id, 'product_id' => $this->product->id, 'quantity' => 10, 'unit_price' => 5]);
        $po->load('lines')->recomputeTotal();
        $this->actingAs($this->manager, 'api')->postJson("/api/v1/purchases/{$po->id}/close")->assertStatus(409);
        $this->postJson("/api/v1/purchases/{$po->id}/receive", ['lines' => [['line' => $line->id, 'quantity' => 7]]])->assertOk();

        $today = now()->toDateString();
        $this->assertEquals(35.0, VatService::forPeriod($today, $today)['unbilled_receipts']['gross']); // received, not ordered
        $res = $this->postJson("/api/v1/purchases/{$po->id}/close")->assertOk()->assertJsonPath('status', 'received')->json();
        $this->assertEquals(35.0, (float) $res['total_amount']);
        $this->assertEquals(0, (float) $res['lines'][0]['remaining']);
        $this->assertEquals(35.0, VatService::forPeriod($today, $today)['unbilled_receipts']['gross']);
        $this->postJson("/api/v1/purchases/{$po->id}/receive")->assertStatus(409);
    }
}
