<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SaleLine;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ReorderService;
use App\Services\StockService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A product's own TVA rate is used on every new line that does not give one. */
class ProductVatRateTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        CompanyProfile::current()->update(['default_vat_rate' => 19]);
    }

    private function api(): static
    {
        return $this->actingAs($this->manager, 'api');
    }

    public function test_product_rate_is_saved_and_cleared(): void
    {
        $id = $this->api()->postJson('/api/v1/products/', ['sku' => 'MED', 'name' => 'Médicament', 'tax_rate' => 7])
            ->assertCreated()->assertJsonPath('tax_rate', '7.00')->json('id');
        $this->api()->patchJson("/api/v1/products/{$id}/", ['tax_rate' => null])->assertOk()->assertJsonPath('tax_rate', null);
        $this->api()->patchJson("/api/v1/products/{$id}/", ['tax_rate' => 120])->assertStatus(422);
    }

    public function test_sales_purchases_pos_and_reorders_take_the_product_rate(): void
    {
        $reduced = Product::create(['sku' => 'R', 'name' => 'Reduced', 'sale_price' => 10, 'cost_price' => 5, 'unit' => 'u', 'tax_rate' => 7, 'min_stock_level' => 5]);
        $standard = Product::create(['sku' => 'S', 'name' => 'Standard', 'sale_price' => 10, 'cost_price' => 5, 'unit' => 'u']);
        StockService::recordMovement(productId: $reduced->id, movementType: StockMovement::TYPE_IN, quantity: 1, user: $this->manager, reason: 'seed');
        StockService::recordMovement(productId: $standard->id, movementType: StockMovement::TYPE_IN, quantity: 50, user: $this->manager, reason: 'seed');
        $customer = Customer::create(['name' => 'C']);
        $supplier = Supplier::create(['name' => 'F']);

        $sale = $this->api()->postJson('/api/v1/sales/', ['customer' => $customer->id, 'sale_date' => '2026-12-21', 'lines' => [
            ['product' => $reduced->id, 'quantity' => 1, 'unit_price' => 10],
            ['product' => $standard->id, 'quantity' => 1, 'unit_price' => 10],
            ['product' => $standard->id, 'quantity' => 1, 'unit_price' => 10, 'tax_rate' => 13],    // a line's own rate wins
        ]])->assertCreated()->json();
        $this->assertSame(['7.000', '19.000', '13.000'], SaleLine::where('sale_id', $sale['id'])->orderBy('id')->pluck('tax_rate')->all());

        $po = $this->api()->postJson('/api/v1/purchases', ['supplier' => $supplier->id, 'order_date' => '2026-12-21', 'lines' => [
            ['product' => $reduced->id, 'quantity' => 1, 'unit_price' => 5],
        ]])->assertCreated()->json();
        $this->assertEquals(7, (float) \App\Models\PurchaseOrderLine::where('purchase_order_id', $po['id'])->value('tax_rate'));

        $session = \App\Services\PosService::openSession($this->manager, 0);
        $pos = \App\Services\PosService::checkout($session, [['product' => $reduced->id, 'quantity' => 1, 'unit_price' => 10]],
            [['method' => 'cash', 'amount' => 10]], null, $this->manager);
        $this->assertEquals(7, (float) $pos->lines()->value('tax_rate'));

        // Reorders used to get 0 %: they now carry the product's rate too.
        \App\Models\ReorderRule::create(['product_id' => $reduced->id, 'supplier_id' => $supplier->id, 'min_qty' => 5, 'reorder_qty' => 10,
            'is_active' => true, 'created_by' => $this->manager->id]);
        $orders = ReorderService::generateDraftPurchaseOrders($this->manager)['orders'];
        $this->assertNotEmpty($orders);
        $this->assertEquals(7, (float) $orders[0]->lines()->where('product_id', $reduced->id)->value('tax_rate'));
    }
}
