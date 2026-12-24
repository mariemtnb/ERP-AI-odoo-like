<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\InventoryCount;
use App\Models\InventoryCountLine;
use App\Models\Journal;
use App\Models\Product;
use App\Models\StockLot;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Support\AccountMap;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Physical inventory (inventaire physique), required at least once a year
 * at closing (loi 96-112, système comptable des entreprises).
 *
 * 1. start: the book quantity of each product in the warehouse is captured
 *    (and of each lot for products tracked by lot); those products are
 *    frozen there — sales, receipts, transfers are refused until the end;
 * 2. count: counted quantities are typed in (in several passes if needed);
 * 3. validate: each difference becomes a stock adjustment, and their value
 *    at average cost (HT) is posted against 603 Variation des stocks:
 *      surplus  Dr Stock / Cr Variation des stocks
 *      shortage Dr Variation des stocks / Cr Stock
 *    Lots take their counted quantity.
 * Or cancel: nothing changes and the products are released.
 */
class InventoryCountService
{
    /** Number of the open count freezing this product in this warehouse, if any. */
    public static function frozenBy(int $productId, int $warehouseId): ?string
    {
        return DB::table('inventory_counts as c')
            ->join('inventory_count_lines as l', 'l.inventory_count_id', '=', 'c.id')
            ->where('c.status', InventoryCount::COUNTING)
            ->where('c.warehouse_id', $warehouseId)
            ->where('l.product_id', $productId)
            ->value('c.number');
    }

    /**
     * Open a count.
     *
     * @param  int[]  $productIds   scope "selection": these products …
     * @param  int[]  $categoryIds  … and/or every product of these categories
     */
    public static function start(int $warehouseId, string $date, array $productIds, array $categoryIds, string $notes, User $user): InventoryCount
    {
        $warehouse = Warehouse::findOrFail($warehouseId);
        if (InventoryCount::where('warehouse_id', $warehouse->id)->where('status', InventoryCount::COUNTING)->exists()) {
            throw new InvalidTransition("A count is already open in {$warehouse->name}: validate or cancel it first.");
        }

        $selection = $productIds || $categoryIds;
        $products = Product::where('is_active', true)
            ->when($selection, fn ($q) => $q->where(fn ($w) => $w->whereIn('id', $productIds)->orWhereIn('category_id', $categoryIds)))
            ->orderBy('name')->get();
        if ($products->isEmpty()) {
            throw new InvalidTransition('No product to count.');
        }

        return DB::transaction(function () use ($warehouse, $date, $products, $selection, $notes, $user) {
            $count = InventoryCount::create([
                'number' => DocumentService::nextNumber('INVT', InventoryCount::class),
                'warehouse_id' => $warehouse->id,
                'count_date' => $date,
                'scope' => $selection ? 'selection' : 'all',
                'notes' => $notes,
                'started_by' => $user->id,
            ]);
            $stock = WarehouseStock::where('warehouse_id', $warehouse->id)->whereIn('product_id', $products->pluck('id'))
                ->pluck('quantity', 'product_id');
            $lots = StockLot::where('warehouse_id', $warehouse->id)->whereIn('product_id', $products->pluck('id'))
                ->where('quantity', '>', 0)->orderBy('expiry_date')->get()->groupBy('product_id');

            foreach ($products as $p) {
                InventoryCountLine::create(['inventory_count_id' => $count->id, 'product_id' => $p->id,
                    'book_qty' => (float) ($stock[$p->id] ?? 0)]);
                foreach ($lots[$p->id] ?? [] as $lot) {
                    InventoryCountLine::create(['inventory_count_id' => $count->id, 'product_id' => $p->id,
                        'stock_lot_id' => $lot->id, 'book_qty' => (float) $lot->quantity]);
                }
            }

            return $count;
        });
    }

    /**
     * Type in counted quantities.
     *
     * @param  array<int,array{id: int, counted_qty: float|string|null, note?: string}>  $entries
     */
    public static function record(InventoryCount $count, array $entries, User $user): InventoryCount
    {
        self::mustBeOpen($count);
        $lines = $count->lines()->get()->keyBy('id');
        DB::transaction(function () use ($entries, $lines, $user) {
            foreach ($entries as $e) {
                $line = $lines[(int) $e['id']] ?? null;
                if (! $line) {
                    throw new InvalidTransition("Line {$e['id']} is not part of this count.");
                }
                $qty = $e['counted_qty'];
                if ($qty !== null && $qty !== '' && (float) $qty < 0) {
                    throw new InvalidTransition('A counted quantity cannot be negative.');
                }
                $line->update([
                    'counted_qty' => $qty === null || $qty === '' ? null : round((float) $qty, 3),
                    'note' => array_key_exists('note', $e) ? (string) $e['note'] : $line->note,
                    'counted_by' => $user->id,
                    'counted_at' => now(),
                ]);
            }
        });

        return $count->fresh();
    }

    /** Post the differences and close the count. */
    public static function validate(InventoryCount $count, User $user, bool $zeroUncounted = false): InventoryCount
    {
        self::mustBeOpen($count);
        $lines = $count->lines()->with('product')->get();
        $productLines = $lines->whereNull('stock_lot_id');
        $missing = $productLines->whereNull('counted_qty');
        if ($missing->isNotEmpty() && ! $zeroUncounted) {
            throw new InvalidTransition("{$missing->count()} product(s) not counted yet. Count them, or confirm that uncounted products are at zero.");
        }

        return DB::transaction(function () use ($count, $user, $lines, $productLines) {
            $gain = 0.0;
            $loss = 0.0;
            foreach ($productLines as $line) {
                $counted = $line->counted_qty === null ? 0.0 : (float) $line->counted_qty;
                $onHand = (float) (WarehouseStock::where('warehouse_id', $count->warehouse_id)
                    ->where('product_id', $line->product_id)->value('quantity') ?? 0);
                $diff = round($counted - $onHand, 3);
                $unit = InventoryValuationService::unitCost($line->product);
                $value = round($diff * $unit, Money::SCALE);

                if (abs($diff) > 0.0004) {
                    StockService::recordMovement(
                        productId: $line->product_id,
                        movementType: StockMovement::TYPE_ADJUSTMENT,
                        quantity: $diff,
                        user: $user,
                        reason: "Inventaire {$count->number}",
                        referenceType: 'inventory_count',
                        referenceId: $count->id,
                        warehouseId: $count->warehouse_id,
                        fromCount: true,
                    );
                }
                $line->update(['counted_qty' => $counted, 'difference' => $diff, 'unit_cost' => $unit, 'value' => $value]);
                if ($value > 0) {
                    $gain += $value;
                } else {
                    $loss -= $value;
                }
            }

            // Lots take their counted quantity (uncounted lots are left as they are).
            foreach ($lines->whereNotNull('stock_lot_id') as $line) {
                if ($line->counted_qty === null) {
                    continue;
                }
                $lot = StockLot::find($line->stock_lot_id);
                if ($lot) {
                    $line->update(['difference' => round((float) $line->counted_qty - (float) $lot->quantity, 3)]);
                    $lot->update(['quantity' => (float) $line->counted_qty]);
                }
            }

            $gain = round($gain, Money::SCALE);
            $loss = round($loss, Money::SCALE);
            $entry = null;
            if ($gain > 0 || $loss > 0) {
                $label = "Inventaire {$count->number}";
                $stockAcc = AccountMap::code('inventory');
                $variation = AccountMap::code('inventory_variation');
                $entryLines = [];
                if ($gain > 0) {
                    $entryLines[] = ['account' => $stockAcc, 'debit' => $gain, 'label' => "{$label} — excédents"];
                    $entryLines[] = ['account' => $variation, 'credit' => $gain, 'label' => "{$label} — excédents"];
                }
                if ($loss > 0) {
                    $entryLines[] = ['account' => $variation, 'debit' => $loss, 'label' => "{$label} — manquants"];
                    $entryLines[] = ['account' => $stockAcc, 'credit' => $loss, 'label' => "{$label} — manquants"];
                }
                $entry = AccountingService::post(
                    lines: $entryLines, user: $user, memo: $label,
                    referenceType: 'inventory_count', referenceId: $count->id,
                    date: $count->count_date->toDateString(), journalCode: Journal::MISC,
                );
            }

            $count->update([
                'status' => InventoryCount::VALIDATED,
                'total_gain' => $gain,
                'total_loss' => $loss,
                'journal_entry_id' => $entry?->id,
                'validated_by' => $user->id,
                'validated_at' => now(),
            ]);

            return $count->fresh();
        });
    }

    public static function cancel(InventoryCount $count): InventoryCount
    {
        self::mustBeOpen($count);
        $count->update(['status' => InventoryCount::CANCELLED]);

        return $count->fresh();
    }

    private static function mustBeOpen(InventoryCount $count): void
    {
        if ($count->status !== InventoryCount::COUNTING) {
            throw new InvalidTransition("Count {$count->number} is {$count->status}.");
        }
    }
}
