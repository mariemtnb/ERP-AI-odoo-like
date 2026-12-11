<?php

namespace Tests\Feature;

use App\Exceptions\UnbalancedEntry;
use App\Models\Account;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\DocumentService;
use App\Services\PosService;
use App\Services\StockService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The dinar has 1000 millimes: amounts such as 0.125 TND must survive
 * storage, totals, journal entries, POS and the API without being rounded
 * to the centime.
 */
class MillimePrecisionTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->product = Product::create([
            'sku' => 'M-1', 'name' => 'Stylo', 'sale_price' => 0.125, 'cost_price' => 0.075,
        ]);
        StockService::recordMovement(
            productId: $this->product->id,
            movementType: StockMovement::TYPE_IN,
            quantity: 100,
            user: $this->manager,
            reason: 'seed',
        );
    }

    public function test_money_helper_rounds_to_the_millime(): void
    {
        $this->assertSame(3, Money::SCALE);
        $this->assertSame(0.125, Money::round(0.1249999));
        $this->assertSame(1.001, Money::round(1.0005));
        $this->assertTrue(Money::equals(0.125, 0.1252));
        $this->assertFalse(Money::equals(0.125, 0.126));
    }

    public function test_product_prices_keep_three_decimals(): void
    {
        $p = $this->product->refresh();

        $this->assertSame('0.125', $p->sale_price);
        $this->assertSame('0.075', $p->cost_price);
        $this->assertEqualsWithDelta(0.125, (float) DB::table('products')->where('id', $p->id)->value('sale_price'), 1e-9);
    }

    public function test_sale_total_and_journal_entry_keep_millimes(): void
    {
        $sale = Sale::create([
            'number' => DocumentService::nextNumber('SO', Sale::class),
            'customer_id' => Customer::create(['name' => 'C'])->id,
            'sale_date' => now()->toDateString(),
            'created_by' => $this->manager->id,
        ]);
        SaleLine::create([
            'sale_id' => $sale->id, 'product_id' => $this->product->id,
            'quantity' => 3, 'unit_price' => 0.125,
        ]);
        $sale->load('lines')->recomputeTotal();
        $this->assertSame('0.375', $sale->refresh()->total_amount);

        DocumentService::confirmSale($sale, $this->manager);

        $entry = JournalEntry::where('reference_type', 'sale')->where('reference_id', $sale->id)->firstOrFail();
        $revenue = $entry->lines()->whereHas('account', fn ($q) => $q->where('code', Account::REVENUE))->first();
        $this->assertNotNull($revenue);
        $this->assertSame('0.375', $revenue->credit);
        $this->assertEqualsWithDelta(
            (float) $entry->lines->sum('debit'),
            (float) $entry->lines->sum('credit'),
            Money::EPSILON,
        );
    }

    public function test_an_entry_off_by_one_millime_is_rejected(): void
    {
        $this->expectException(UnbalancedEntry::class);

        AccountingService::post([
            ['account' => Account::CASH, 'debit' => 0.125],
            ['account' => Account::REVENUE, 'credit' => 0.124],
        ], $this->manager, 'off by one millime');
    }

    public function test_a_millime_entry_balances_and_is_stored_exactly(): void
    {
        $entry = AccountingService::post([
            ['account' => Account::CASH, 'debit' => 0.125],
            ['account' => Account::REVENUE, 'credit' => 0.125],
        ], $this->manager, 'one stylo');

        $this->assertSame(['0.125'], $entry->lines->pluck('debit')->filter(fn ($v) => (float) $v > 0)->values()->all());
        $this->assertSame(['0.125'], $entry->lines->pluck('credit')->filter(fn ($v) => (float) $v > 0)->values()->all());
    }

    public function test_pos_checkout_keeps_millimes_in_total_and_change(): void
    {
        $session = PosService::openSession($this->manager, 0.5);

        $order = PosService::checkout(
            $session,
            [['product' => $this->product->id, 'quantity' => 3, 'unit_price' => 0.125]],
            [['method' => 'cash', 'amount' => 1]],
            null,
            $this->manager,
        );

        $this->assertSame('0.375', $order->total_amount);
        $this->assertSame('0.625', $order->change_due);
        $this->assertSame('0.500', $session->refresh()->opening_float);
    }

    public function test_api_returns_three_decimals(): void
    {
        $this->actingAs($this->manager, 'api')
            ->getJson("/api/v1/products/{$this->product->id}")
            ->assertOk()
            ->assertJsonPath('sale_price', '0.125');
    }
}
