<?php

namespace Tests\Feature;

use App\Models\Equipment;
use App\Models\MaintenancePlan;
use App\Models\MaintenanceRequest;
use App\Models\Notification;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Models\VendorBill;
use App\Models\VendorBillLine;
use App\Services\MaintenanceService;
use App\Services\NotificationScanner;
use App\Services\StockService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MaintenanceTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $driver;
    private User $mechanic;
    private Equipment $van;

    protected function setUp(): void
    {
        parent::setUp();
        AccountMap::flush();
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->driver = User::create(['email' => 'd@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->mechanic = User::create(['email' => 'g@t.t', 'password' => 'x', 'role' => 'employee']);
        $id = $this->as($this->manager)->postJson('/api/v1/equipment', ['name' => 'Camionnette', 'purchase_cost' => 1000, 'category' => null])->assertCreated()->json('id');
        $this->van = Equipment::findOrFail($id);
    }

    private function as(User $u): self
    {
        return $this->actingAs($u, 'api');
    }

    private function breakdown(array $extra = []): int
    {
        return $this->as($this->driver)->postJson('/api/v1/maintenance', ['equipment' => $this->van->id, 'title' => 'Ne démarre plus', 'stopped' => true] + $extra)->assertCreated()->json('id');
    }

    private function balance(string $key): float
    {
        return round((float) DB::table('journal_entry_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('a.code', AccountMap::code($key))->sum(DB::raw('l.debit - l.credit')), 3);
    }

    public function test_a_breakdown_from_report_to_repair(): void
    {
        $id = $this->breakdown();
        $this->assertSame(1, Notification::where('user_id', $this->manager->id)->where('type', 'maintenance.breakdown')->count());
        $this->getJson('/api/v1/equipment')->assertOk()->assertJsonPath('results.0.is_down', true)->assertJsonMissingPath('results.0.purchase_cost');
        $this->postJson("/api/v1/maintenance/{$id}/start")->assertForbidden(); // the driver is not the mechanic

        $this->as($this->manager)->postJson("/api/v1/maintenance/{$id}/assign", ['user' => $this->mechanic->id, 'supplier' => null, 'due_date' => null])->assertOk();
        $this->assertSame(1, Notification::where('user_id', $this->mechanic->id)->count());

        $this->as($this->mechanic)->postJson("/api/v1/maintenance/{$id}/start")->assertOk()->assertJsonPath('status', 'in_progress')->assertJsonMissingPath('costs');
        $this->postJson("/api/v1/maintenance/{$id}/start")->assertStatus(409);
        $this->travel(2)->days();
        $this->postJson("/api/v1/maintenance/{$id}/finish", ['resolution' => 'Batterie changée'])->assertOk()->assertJsonPath('status', 'done');
        $this->postJson("/api/v1/maintenance/{$id}/finish")->assertStatus(409);
        $this->assertSame(1, Notification::where('user_id', $this->driver->id)->where('type', 'maintenance.done')->count());

        $this->as($this->manager)->getJson("/api/v1/equipment/{$this->van->id}")->assertOk()->assertJsonPath('is_down', false)
            ->assertJsonPath('summary.breakdowns', 1)->assertJsonPath('summary.days_stopped', 2);
        $this->as($this->driver)->getJson("/api/v1/equipment/{$this->van->id}")->assertOk()->assertJsonPath('summary', null);
    }

    public function test_costs_come_from_notes_bills_and_stock_without_double_booking(): void
    {
        $id = $this->breakdown();
        $url = "/api/v1/maintenance/{$id}/costs";
        $this->postJson($url, ['label' => 'x', 'amount' => 1])->assertForbidden();
        $this->as($this->manager)->postJson($url, ['amount' => 50])->assertStatus(409); // no description
        $this->postJson($url, ['label' => "Main d'œuvre", 'amount' => 50])->assertOk()->assertJsonPath('total_cost', 50);
        $this->assertSame(0, DB::table('journal_entries')->count()); // only a note

        // A bill of 119 TTC is 100 without TVA, and cannot be counted twice.
        $bill = VendorBill::create(['number' => 'VB-1', 'supplier_id' => Supplier::create(['name' => 'Garage'])->id, 'bill_date' => now(), 'total_amount' => 119, 'created_by' => $this->manager->id]);
        VendorBillLine::create(['vendor_bill_id' => $bill->id, 'quantity' => 1, 'unit_price' => 119, 'tax_rate' => 19, 'description' => 'Réparation']);
        $this->getJson('/api/v1/maintenance/options')->assertOk()->assertJsonPath('bills.0.left', 100);
        $this->postJson($url, ['vendor_bill' => $bill->id, 'amount' => 101])->assertStatus(409);
        $this->postJson($url, ['vendor_bill' => $bill->id])->assertOk()->assertJsonPath('total_cost', 150);
        $this->postJson($url, ['vendor_bill' => $bill->id])->assertStatus(409);
        $this->assertSame(0, DB::table('journal_entries')->count()); // the bill has its own entry

        // Two filters from stock at 10 each.
        $part = Product::create(['sku' => 'F', 'name' => 'Filtre', 'sale_price' => 20, 'cost_price' => 10]);
        StockService::recordMovement($part->id, 'in', 3, $this->manager, 'seed');
        $this->postJson($url, ['product' => $part->id, 'quantity' => 4])->assertStatus(409);
        $res = $this->postJson($url, ['product' => $part->id, 'quantity' => 2])->assertOk()->assertJsonPath('total_cost', 170);
        $this->assertSame([-20.0, 20.0], [$this->balance('inventory'), $this->balance('inventory_variation')]);
        $this->assertEquals(1, $part->refresh()->quantity_in_stock);
        $this->getJson("/api/v1/equipment/{$this->van->id}")->assertJsonPath('summary.cost_ratio', 17);

        $this->postJson("/api/v1/maintenance/{$id}/cancel")->assertStatus(409); // has costs
        $cost = collect($res->json('costs'))->firstWhere('product', $part->id);
        $this->deleteJson("/api/v1/maintenance/costs/{$cost['id']}")->assertOk()->assertJsonPath('total_cost', 150);
        $this->assertSame([0.0, 0.0], [$this->balance('inventory'), $this->balance('inventory_variation')]);
        $this->assertEquals(3, $part->refresh()->quantity_in_stock);
        $this->assertEqualsWithDelta(10, (float) $part->avg_cost, 0.001);
    }

    public function test_a_planned_service_opens_itself_and_comes_back(): void
    {
        $this->travelTo('2026-03-01 09:00:00');
        $plan = $this->as($this->manager)->postJson("/api/v1/equipment/{$this->van->id}/plans",
            ['name' => 'Vidange', 'every' => 6, 'unit' => 'month', 'next_date' => '2026-03-20', 'remind_days' => 10])->assertCreated()->json('id');
        NotificationScanner::scan();
        $this->assertSame(0, MaintenanceRequest::count()); // too early

        $this->travelTo('2026-03-10 09:00:00');
        NotificationScanner::scan();
        NotificationScanner::scan();
        $request = MaintenanceRequest::sole();
        $this->assertSame(['service', '2026-03-20'], [$request->kind, $request->due_date->format('Y-m-d')]);
        $this->assertSame(1, Notification::where('user_id', $this->manager->id)->where('type', 'maintenance.service')->count());

        // Late: one alert, not repeated once read.
        $this->travelTo('2026-03-25 09:00:00');
        NotificationScanner::scan();
        Notification::query()->update(['read_at' => now()]);
        NotificationScanner::scan();
        $this->assertSame(1, Notification::where('user_id', $this->manager->id)->where('type', 'maintenance.late')->count());

        $this->postJson("/api/v1/maintenance/{$request->id}/finish")->assertOk();
        $this->assertSame('2026-09-25', MaintenancePlan::find($plan)->next_date->format('Y-m-d')); // from the day it was done

        // Skipping one moves to the next date.
        $this->travelTo('2026-09-20 09:00:00');
        NotificationScanner::scan();
        $skipped = MaintenanceRequest::where('status', 'reported')->sole();
        $this->postJson("/api/v1/maintenance/{$skipped->id}/cancel")->assertOk();
        $this->assertSame('2027-03-25', MaintenancePlan::find($plan)->next_date->format('Y-m-d'));
    }

    public function test_warranty_alert_and_retirement(): void
    {
        $this->as($this->manager)->patchJson("/api/v1/equipment/{$this->van->id}", ['warranty_until' => now('Africa/Tunis')->addDays(20)->toDateString()])->assertOk()->assertJsonPath('under_warranty', true);
        NotificationScanner::scan();
        $this->assertSame(1, Notification::where('user_id', $this->manager->id)->where('type', 'maintenance.warranty')->count());

        $id = $this->breakdown();
        $this->as($this->manager)->postJson("/api/v1/equipment/{$this->van->id}/retire")->assertStatus(409);
        $this->postJson("/api/v1/maintenance/{$id}/cancel")->assertOk();
        $this->van->plans()->create(['name' => 'Vidange', 'every' => 1, 'unit' => 'month', 'next_date' => now()->toDateString()]);
        $this->postJson("/api/v1/equipment/{$this->van->id}/retire")->assertOk()->assertJsonPath('status', 'retired');
        $this->assertSame(0, MaintenanceService::openDueServices());
        $this->postJson('/api/v1/maintenance', ['equipment' => $this->van->id, 'title' => 'x'])->assertStatus(409);
        $this->getJson('/api/v1/equipment')->assertJsonCount(0, 'results');
        $this->getJson('/api/v1/equipment?status=retired&search=CAMION')->assertJsonCount(1, 'results');
    }

    public function test_staff_cannot_manage_equipment(): void
    {
        $this->as($this->driver)->postJson('/api/v1/equipment', ['name' => 'X'])->assertForbidden();
        $this->patchJson("/api/v1/equipment/{$this->van->id}", ['name' => 'X'])->assertForbidden();
        $this->getJson('/api/v1/maintenance/options')->assertForbidden();
        \App\Models\FeatureFlag::where('key', 'maintenance')->update(['enabled' => false]);
        \App\Models\FeatureFlag::flush();
        $this->getJson('/api/v1/equipment')->assertNotFound();
        \App\Models\FeatureFlag::flush();
    }
}
