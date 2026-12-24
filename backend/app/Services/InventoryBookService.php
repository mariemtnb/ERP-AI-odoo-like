<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\DepreciationEntry;
use App\Models\FixedAsset;
use App\Models\InventoryCount;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Livre d'inventaire: the yearly statement of what the company owns and owes
 * at a date (stocks, fixed assets, receivables and payables), followed by the
 * balance of the accounts — one of the legal books with the journal and the
 * grand livre.
 *
 * Stock quantities at the date are rebuilt from the movements since; they are
 * valued at the current average cost (HT), which is the cost at the date as
 * long as nothing was received after it (print it at closing).
 */
class InventoryBookService
{
    public static function compute(string $asOf): array
    {
        $date = Carbon::parse($asOf)->toDateString();
        $end = Carbon::parse($date)->endOfDay();

        // ---- stocks: quantity now minus what moved after the date
        $after = StockMovement::where('created_at', '>', $end)
            ->selectRaw("product_id, SUM(CASE WHEN movement_type = 'out' THEN -quantity ELSE quantity END) as delta")
            ->groupBy('product_id')->pluck('delta', 'product_id');
        $stocks = Product::orderBy('name')->get()->map(function (Product $p) use ($after) {
            $qty = round((float) $p->quantity_in_stock - (float) ($after[$p->id] ?? 0), 3);
            $unit = InventoryValuationService::unitCost($p);

            return ['sku' => $p->sku, 'name' => $p->name, 'unit' => $p->unit, 'quantity' => $qty,
                'unit_cost' => round($unit, 4), 'value' => round($qty * $unit, Money::SCALE)];
        })->filter(fn ($r) => abs($r['quantity']) > 0.0004)->values();

        // ---- fixed assets owned at the date, depreciation booked up to it
        $assets = FixedAsset::where('acquisition_date', '<=', $date)
            ->where(fn ($q) => $q->whereNull('disposed_date')->orWhere('disposed_date', '>', $date))
            ->orderBy('acquisition_date')->get()
            ->map(function (FixedAsset $a) use ($date) {
                $dep = (float) DepreciationEntry::where('fixed_asset_id', $a->id)->where('period', '<=', $date)->sum('amount');
                $cost = (float) $a->acquisition_cost;

                return ['name' => $a->name, 'category' => $a->category, 'acquired' => $a->acquisition_date?->format('Y-m-d'),
                    'cost' => round($cost, Money::SCALE), 'depreciation' => round($dep, Money::SCALE), 'net' => round($cost - $dep, Money::SCALE)];
            })->values();

        // ---- receivables and payables by third party (ledger lines carrying a partner)
        $balances = DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->whereNotNull('l.partner_type')->where('e.entry_date', '<=', $date)
            ->groupBy('l.partner_type', 'l.partner_id')
            ->get(['l.partner_type', 'l.partner_id', DB::raw('SUM(l.debit) - SUM(l.credit) as balance')]);
        $names = [
            'customer' => Customer::whereIn('id', $balances->where('partner_type', 'customer')->pluck('partner_id'))->pluck('name', 'id'),
            'supplier' => Supplier::whereIn('id', $balances->where('partner_type', 'supplier')->pluck('partner_id'))->pluck('name', 'id'),
        ];
        $third = fn (string $type, int $sign) => $balances->where('partner_type', $type)
            ->map(fn ($b) => ['name' => $names[$type][$b->partner_id] ?? "#{$b->partner_id}", 'balance' => round($sign * (float) $b->balance, Money::SCALE)])
            ->filter(fn ($r) => abs($r['balance']) > 0.0004)->sortBy('name')->values();
        $customers = $third('customer', 1);   // debit balance = owed to us
        $suppliers = $third('supplier', -1);  // credit balance = owed by us

        $balance = AccountingService::trialBalance(null, $date);

        $counts = InventoryCount::with('warehouse')->where('status', InventoryCount::VALIDATED)
            ->whereBetween('count_date', [Carbon::parse($date)->startOfYear()->toDateString(), $date])
            ->orderBy('count_date')->get()
            ->map(fn ($c) => ['number' => $c->number, 'warehouse' => $c->warehouse?->name, 'date' => $c->count_date?->format('Y-m-d'),
                'gain' => (float) $c->total_gain, 'loss' => (float) $c->total_loss])->values();

        return [
            'as_of' => $date,
            'counts' => $counts->all(),
            'stocks' => $stocks->all(),
            'stocks_total' => round($stocks->sum('value'), Money::SCALE),
            'assets' => $assets->all(),
            'assets_total' => ['cost' => round($assets->sum('cost'), Money::SCALE), 'depreciation' => round($assets->sum('depreciation'), Money::SCALE),
                'net' => round($assets->sum('net'), Money::SCALE)],
            'customers' => $customers->all(),
            'customers_total' => round($customers->sum('balance'), Money::SCALE),
            'suppliers' => $suppliers->all(),
            'suppliers_total' => round($suppliers->sum('balance'), Money::SCALE),
            'balance' => $balance,
        ];
    }
}
