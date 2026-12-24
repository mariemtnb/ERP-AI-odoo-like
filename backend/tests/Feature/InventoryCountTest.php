<?php

namespace Tests\Feature;

use App\Exceptions\StockFrozen;
use App\Models\FixedAsset;
use App\Models\InventoryCount;
use App\Models\Product;
use App\Models\StockLot;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Services\LotService;
use App\Services\StockService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Physical inventory: freeze, count, post the differences; livre d'inventaire. */
class InventoryCountTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private Warehouse $main;
    private Product $a;
    private Product $b;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->main = Warehouse::where('is_default', true)->first() ?? Warehouse::create(['name' => 'Principal', 'is_default' => true]);
        $this->a = Product::create(['sku' => 'A', 'name' => 'Article A', 'sale_price' => 20, 'cost_price' => 10, 'avg_cost' => 10, 'unit' => 'pcs']);
        $this->b = Product::create(['sku' => 'B', 'name' => 'Article B', 'sale_price' => 8, 'cost_price' => 2.5, 'avg_cost' => 2.5, 'unit' => 'pcs']);
        StockService::recordMovement(productId: $this->a->id, movementType: StockMovement::TYPE_IN, quantity: 100, user: $this->manager, reason: 'seed');
        StockService::recordMovement(productId: $this->b->id, movementType: StockMovement::TYPE_IN, quantity: 40, user: $this->manager, reason: 'seed');
    }

    private function api()
    {
        return $this->actingAs($this->manager, 'api');
    }

    private function start(array $extra = [])
    {
        return $this->api()->postJson('/api/v1/inventory-counts', ['warehouse_id' => $this->main->id, 'count_date' => '2026-12-31'] + $extra);
    }

    private function line(array $count, Product $p, ?int $lotId = null): array
    {
        return collect($count['lines'])->first(fn ($l) => $l['product_id'] === $p->id && $l['lot_id'] === $lotId);
    }

    private function balance(string $key): float
    {
        return (float) DB::table('journal_entry_lines')->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('accounts.code', AccountMap::code($key))
            ->sum(DB::raw('journal_entry_lines.debit - journal_entry_lines.credit'));
    }

    public function test_count_freezes_stock_and_validation_posts_the_differences(): void
    {
        $count = $this->start()->assertCreated()->assertJsonPath('status', 'counting')->json();
        $this->assertMatchesRegularExpression('/^INVT-\d{4}-\d{4}$/', $count['number']);
        $this->assertEquals(100, $this->line($count, $this->a)['book_qty']);

        // Frozen: no movement of a counted product in this warehouse.
        try {
            StockService::recordMovement(productId: $this->a->id, movementType: StockMovement::TYPE_OUT, quantity: 1, user: $this->manager);
            $this->fail('A counted product moved.');
        } catch (StockFrozen $e) {
            $this->assertStringContainsString($count['number'], $e->getMessage());
        }
        $this->api()->postJson('/api/v1/stock/movements', ['product' => $this->a->id, 'movement_type' => 'out', 'quantity' => 1])->assertStatus(400);

        // A counted 97 (3 missing at 10), B counted 44 (4 extra at 2.5).
        $this->api()->postJson("/api/v1/inventory-counts/{$count['id']}/lines", ['lines' => [
            ['id' => $this->line($count, $this->a)['id'], 'counted_qty' => 97, 'note' => 'casse'],
            ['id' => $this->line($count, $this->b)['id'], 'counted_qty' => 44],
        ]])->assertOk()->assertJsonPath('counted_count', 2);

        $done = $this->api()->postJson("/api/v1/inventory-counts/{$count['id']}/validate")->assertOk()
            ->assertJsonPath('status', 'validated')->json();
        $this->assertEqualsWithDelta(10.0, (float) $done['total_gain'], 0.0001);
        $this->assertEqualsWithDelta(30.0, (float) $done['total_loss'], 0.0001);

        $this->assertEqualsWithDelta(97, (float) $this->a->fresh()->quantity_in_stock, 0.0001);
        $this->assertEqualsWithDelta(44, (float) WarehouseStock::where('product_id', $this->b->id)->value('quantity'), 0.0001);
        $this->assertSame(2, StockMovement::where('reference_type', 'inventory_count')->count());
        // Net: stock −20, variation +20 (expense).
        $this->assertEqualsWithDelta(20.0, $this->balance('inventory_variation'), 0.0001);
        $this->assertEqualsWithDelta(-20.0, $this->balance('inventory'), 0.0001); // manual seed movements post nothing

        // Released.
        StockService::recordMovement(productId: $this->a->id, movementType: StockMovement::TYPE_OUT, quantity: 1, user: $this->manager);
        $this->assertEqualsWithDelta(96, (float) $this->a->fresh()->quantity_in_stock, 0.0001);
    }

    public function test_validation_needs_every_product_counted_unless_zero_is_confirmed(): void
    {
        $count = $this->start()->json();
        $this->api()->postJson("/api/v1/inventory-counts/{$count['id']}/lines", ['lines' => [
            ['id' => $this->line($count, $this->a)['id'], 'counted_qty' => 100],
        ]])->assertOk();
        $this->api()->postJson("/api/v1/inventory-counts/{$count['id']}/validate")->assertStatus(422);

        $this->api()->postJson("/api/v1/inventory-counts/{$count['id']}/validate", ['zero_uncounted' => true])->assertOk();
        $this->assertEqualsWithDelta(0, (float) $this->b->fresh()->quantity_in_stock, 0.0001);
        $this->assertEqualsWithDelta(100.0, $this->balance('inventory_variation'), 0.0001); // 40 × 2.5
    }

    public function test_selection_lots_one_open_count_per_warehouse_and_cancel(): void
    {
        $lot = LotService::receive($this->b->id, $this->main->id, 'L-01', '2027-06-30', 10, $this->manager);
        $count = $this->start(['product_ids' => [$this->b->id]])->assertCreated()->assertJsonPath('scope', 'selection')->json();
        $this->assertCount(2, $count['lines']);                     // product + its lot
        $this->assertNull(collect($count['lines'])->firstWhere('product_id', $this->a->id));
        $this->start()->assertStatus(422);                         // already one open here

        // A is not in the count: it still moves.
        StockService::recordMovement(productId: $this->a->id, movementType: StockMovement::TYPE_OUT, quantity: 1, user: $this->manager);

        $this->api()->post("/api/v1/inventory-counts/{$count['id']}/sheet?blind=1")->assertStatus(405);
        $this->api()->get("/api/v1/inventory-counts/{$count['id']}/sheet?blind=1")->assertOk();

        $this->api()->postJson("/api/v1/inventory-counts/{$count['id']}/lines", ['lines' => [
            ['id' => $this->line($count, $this->b)['id'], 'counted_qty' => 50],
            ['id' => $this->line($count, $this->b, $lot->id)['id'], 'counted_qty' => 8],
        ]])->assertOk();
        $this->api()->postJson("/api/v1/inventory-counts/{$count['id']}/validate")->assertOk();
        $this->assertEqualsWithDelta(8, (float) StockLot::find($lot->id)->quantity, 0.0001);
        $this->assertEqualsWithDelta(50, (float) $this->b->fresh()->quantity_in_stock, 0.0001);

        $other = $this->start()->json();
        $this->api()->postJson("/api/v1/inventory-counts/{$other['id']}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
        StockService::recordMovement(productId: $this->b->id, movementType: StockMovement::TYPE_OUT, quantity: 1, user: $this->manager);
        $this->api()->postJson("/api/v1/inventory-counts/{$other['id']}/validate")->assertStatus(422);
        $this->assertSame(InventoryCount::CANCELLED, InventoryCount::find($other['id'])->status);
    }

    public function test_livre_d_inventaire_rebuilds_stock_at_the_date(): void
    {
        $this->travelTo('2027-01-05 10:00:00');
        StockService::recordMovement(productId: $this->a->id, movementType: StockMovement::TYPE_OUT, quantity: 30, user: $this->manager);
        FixedAsset::create(['name' => 'Camionnette', 'category' => 'vehicle', 'acquisition_date' => '2026-01-01',
            'acquisition_cost' => 60000, 'useful_life_months' => 60, 'method' => 'straight_line', 'created_by' => $this->manager->id]);

        $d = $this->api()->getJson('/api/v1/inventory-book?as_of=2026-12-31')->assertOk()->json();
        $a = collect($d['stocks'])->firstWhere('sku', 'A');
        $this->assertEqualsWithDelta(100, $a['quantity'], 0.0001);  // the January sale is after the date
        $this->assertEqualsWithDelta(1000 + 100, $d['stocks_total'], 0.001); // 100 × 10 + 40 × 2.5
        $this->assertSame('Camionnette', $d['assets'][0]['name']);
        $this->assertArrayHasKey('rows', $d['balance']);

        $pdf = $this->api()->get('/api/v1/inventory-book?as_of=2026-12-31&format=pdf')->assertOk();
        $this->assertStringContainsString('pdf', strtolower((string) $pdf->headers->get('content-type')));
    }

    public function test_only_managers_handle_counts(): void
    {
        $employee = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->actingAs($employee, 'api')->postJson('/api/v1/inventory-counts', ['warehouse_id' => $this->main->id, 'count_date' => '2026-12-31'])
            ->assertForbidden();
    }
}
