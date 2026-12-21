<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\Supplier;
use App\Models\User;
use App\Services\CreditNoteService;
use App\Services\DocumentService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** TVA is posted to its own accounts; revenue and stock are HT. */
class LedgerVatTest extends TestCase
{
    use RefreshDatabase;

    private function bal(string $key): float
    {
        $code = in_array($key, ['1200', '4000', '5000', '1100', '2000'], true) ? $key : AccountMap::code($key);

        return (float) DB::table('journal_entry_lines')->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('accounts.code', $code)->sum(DB::raw('debit - credit'));
    }

    public function test_receipt_sale_and_return_split_the_vat(): void
    {
        AccountMap::flush();
        $u = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $p = Product::create(['sku' => 'P', 'name' => 'P', 'sale_price' => 0, 'cost_price' => 0, 'unit' => 'pcs']);

        // Buy 10 at 11.900 TTC (19 %): stock 100 HT, TVA déductible 19, supplier 119.
        $po = PurchaseOrder::create(['number' => 'PO-1', 'supplier_id' => Supplier::create(['name' => 'S'])->id,
            'status' => PurchaseOrder::STATUS_CONFIRMED, 'order_date' => now()->toDateString(), 'created_by' => $u->id]);
        PurchaseOrderLine::create(['purchase_order_id' => $po->id, 'product_id' => $p->id, 'quantity' => 10, 'unit_price' => 11.9, 'tax_rate' => 19]);
        DocumentService::receivePurchase($po->fresh(), $u);

        $this->assertEqualsWithDelta(100, $this->bal('1200'), 0.001);
        $this->assertEqualsWithDelta(19, $this->bal('vat_deductible'), 0.001);
        $this->assertEqualsWithDelta(-119, $this->bal('2000'), 0.001);
        $this->assertEqualsWithDelta(10, (float) $p->fresh()->avg_cost, 0.0001);   // HT unit cost

        // Sell 2 at 23.800 TTC (19 %): revenue 40 HT, TVA collectée 7.6, COGS 20 HT.
        $sale = Sale::create(['number' => 'SO-1', 'customer_id' => Customer::create(['name' => 'C'])->id,
            'sale_date' => now()->toDateString(), 'created_by' => $u->id]);
        SaleLine::create(['sale_id' => $sale->id, 'product_id' => $p->id, 'quantity' => 2, 'unit_price' => 23.8, 'tax_rate' => 19]);
        $sale->load('lines')->recomputeTotal();
        DocumentService::confirmSale($sale->fresh(), $u);

        $this->assertEqualsWithDelta(-40, $this->bal('4000'), 0.001);
        $this->assertEqualsWithDelta(-7.6, $this->bal('vat_collected'), 0.001);
        $this->assertEqualsWithDelta(20, $this->bal('5000'), 0.001);

        // Return one: revenue −20 HT, TVA −3.8.
        CreditNoteService::createFromSale($sale->fresh('lines'), [['product' => $p->id, 'quantity' => 1, 'unit_price' => 23.8]], false, 'r', $u);
        $this->assertEqualsWithDelta(-20, $this->bal('4000'), 0.001);
        $this->assertEqualsWithDelta(-3.8, $this->bal('vat_collected'), 0.001);

        foreach (JournalEntry::with('lines')->get() as $e) {
            $this->assertEqualsWithDelta($e->lines->sum('debit'), $e->lines->sum('credit'), 0.0005);
        }
    }
}
