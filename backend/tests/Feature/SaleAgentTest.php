<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Who made a sale and when, and the criteria of the sales list. */
class SaleAgentTest extends TestCase
{
    use RefreshDatabase;

    public function test_agent_time_and_filters(): void
    {
        \App\Models\FeatureFlag::flush();
        \App\Support\AccountMap::flush();
        $manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $seller = User::create(['email' => 's@t.t', 'password' => 'x', 'role' => 'employee', 'first_name' => 'Sami', 'last_name' => 'Ben Ali']);
        $customer = Customer::create(['name' => 'Client']);
        $product = Product::create(['sku' => 'A', 'name' => 'A', 'sale_price' => 119, 'unit' => 'kg']);
        $body = ['customer' => $customer->id, 'sale_date' => '2026-12-24', 'lines' => [['product' => $product->id, 'quantity' => 1, 'unit_price' => 119, 'tax_rate' => 19, 'discount_pct' => 10]]];

        $sale = $this->actingAs($manager, 'api')->postJson('/api/v1/sales', $body + ['agent' => $seller->id, 'sold_at' => '2026-12-24T09:30:00+01:00'])
            ->assertCreated()->assertJsonPath('agent_name', 'Sami Ben Ali')->assertJsonPath('sold_at', '2026-12-24T08:30:00.000000Z')
            ->assertJsonPath('ht_total', '90.000')->assertJsonPath('lines.0.unit', 'kg')->json('id');
        $own = $this->actingAs($seller, 'api')->postJson('/api/v1/sales', ['sale_date' => '2026-12-26'] + $body)->assertCreated()->assertJsonPath('agent', $seller->id)->json('id');
        $this->actingAs($seller, 'api')->postJson('/api/v1/sales', $body + ['agent' => $manager->id])->assertForbidden();

        $ids = fn (string $q) => array_column($this->actingAs($seller, 'api')->getJson("/api/v1/sales?{$q}")->assertOk()->json('results'), 'id');
        $this->assertSame([$own, $sale], $ids("agent={$seller->id}"));
        $this->assertSame([], $ids("agent={$manager->id}"));
        $this->assertSame([$sale], $ids('to=2026-12-25'));
        $this->assertSame([$own], $ids('from=2026-12-25&to=2026-12-26'));
        $this->actingAs($seller, 'api')->getJson('/api/v1/sales/agents')->assertOk()->assertJsonCount(3); // with the built-in super admin
    }
}
