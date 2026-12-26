<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\DocumentService;
use App\Services\PosService;
use App\Services\ProfitabilityService;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The dashboard revenue must agree with the profitability view: both count
 * confirmed sales plus paid POS tickets minus customer returns.
 */
class DashboardRevenueTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_revenue_matches_the_ledger_based_profitability(): void
    {
        $manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $product = Product::create(['sku' => 'P-1', 'name' => 'P', 'sale_price' => 22, 'cost_price' => 10]);
        StockService::recordMovement(productId: $product->id, movementType: StockMovement::TYPE_IN, quantity: 50, user: $manager, reason: 'seed');

        $sale = Sale::create([
            'number' => DocumentService::nextNumber('SO', Sale::class),
            'customer_id' => Customer::create(['name' => 'C'])->id,
            'sale_date' => now()->toDateString(),
            'created_by' => $manager->id,
        ]);
        SaleLine::create(['sale_id' => $sale->id, 'product_id' => $product->id, 'quantity' => 4, 'unit_price' => 22]);
        $sale->load('lines')->recomputeTotal();
        DocumentService::confirmSale($sale->refresh(), $manager);                    // 88.000

        $session = PosService::openSession($manager, 0);
        PosService::checkout($session, [['product' => $product->id, 'quantity' => 1, 'unit_price' => 2.4]],
            [['method' => 'cash', 'amount' => 2.4]], null, $manager);               // +2.400

        $this->actingAs($manager, 'api')->postJson("/api/v1/sales/{$sale->id}/credit-notes", [
            'lines' => [['product' => $product->id, 'quantity' => 1, 'unit_price' => 0.6]],
            'reason' => 'retour',
        ])->assertCreated();                                                         // -0.600

        $today = now()->toDateString();
        $stats = $this->actingAs($manager, 'api')
            ->getJson("/api/v1/dashboard/stats?from={$today}&to={$today}")
            ->assertOk()->json();

        // Revenue is HT: the sale line has no TVA, the POS ticket carries the
        // default 19 % (2.4 TTC → 2.017 HT); TTC total kept alongside.
        $this->assertEqualsWithDelta(89.417, $stats['revenue'], 0.0005);
        $this->assertEqualsWithDelta(89.8, $stats['revenue_incl_vat'], 0.0005);
        $this->assertEqualsWithDelta(88.0, $stats['revenue_breakdown']['sales'], 0.0005);
        $this->assertEqualsWithDelta(2.017, $stats['revenue_breakdown']['pos'], 0.0005);
        $this->assertEqualsWithDelta(0.6, $stats['revenue_breakdown']['returns'], 0.0005);

        $owner = ProfitabilityService::summary($today, $today);
        $this->assertEqualsWithDelta($owner['revenue'], $stats['revenue'], 0.0005);
    }

    public function test_chart_goes_by_day_then_by_month(): void
    {
        $this->travelTo('2026-04-10 10:00:00');
        $manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $get = fn (string $from, string $to) => $this->actingAs($manager, 'api')->getJson("/api/v1/dashboard/stats?from={$from}&to={$to}")->assertOk()->json();

        $month = $get('2026-03-01', '2026-03-31');
        $this->assertSame('day', $month['series_by']);
        $this->assertCount(31, $month['series']);

        $year = $get('2026-01-01', '2026-12-31');
        $this->assertSame('month', $year['series_by']);
        $this->assertCount(4, $year['series']);   // the months to come are left out
    }
}
