<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\Journal;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\Shipment;
use App\Models\StockMovement;
use App\Models\StockTask;
use App\Models\StockTaskLine;
use App\Models\User;
use App\Models\VendorBill;
use App\Models\Warehouse;
use App\Support\AccountMap;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Multi-step stock routes.
 *
 * Reception: 2 steps = receive, store; 3 steps = receive, check, store.
 * Delivery:  2 steps = pick, ship;     3 steps = pick, pack, ship.
 *
 * Between steps the goods sit in a zone of the warehouse. They are owned and
 * valued from the moment they are received, but only shelves can be sold from.
 */
class StockRouteService
{
    private const ZONE_NAMES = ['reception' => 'Réception', 'shipping' => 'Expédition', 'reject' => 'Rebuts'];

    public static function zone(Warehouse $warehouse, string $zone): Warehouse
    {
        return Warehouse::firstOrCreate(
            ['parent_id' => $warehouse->id, 'zone' => $zone],
            ['name' => self::zoneName($warehouse->name, $zone)],
        );
    }

    public static function zoneName(string $warehouse, string $zone): string
    {
        return mb_substr($warehouse, 0, 80).' — '.self::ZONE_NAMES[$zone];
    }

    // ---------------- reception ----------------

    /** Where received goods are put down. */
    public static function landing(Warehouse $warehouse): Warehouse
    {
        return $warehouse->reception_steps > 1 ? self::zone($warehouse, 'reception') : $warehouse;
    }

    /** @param array<int,array{product_id:int, purchase_order_line_id:int, quantity:float}> $lines what just arrived */
    public static function received(PurchaseOrder $po, Warehouse $warehouse, array $lines): ?StockTask
    {
        if ($warehouse->reception_steps < 2 || $lines === []) {
            return null;
        }

        return self::open($warehouse->reception_steps > 2 ? StockTask::CHECK : StockTask::STORE, $warehouse->id, $lines, purchaseOrderId: $po->id);
    }

    // ---------------- delivery ----------------

    /** Ask the warehouse to pick a new shipment, when it delivers in several steps. */
    public static function planned(Shipment $shipment, Warehouse $warehouse): void
    {
        if ($warehouse->delivery_steps < 2) {
            return;
        }
        $shipment->update(['route_steps' => $warehouse->delivery_steps, 'warehouse_id' => $warehouse->id]);
        self::open(StockTask::PICK, $warehouse->id, $shipment->lines()->get()->map(fn ($l) => [
            'product_id' => $l->product_id, 'shipment_line_id' => $l->id, 'quantity' => (float) $l->quantity,
        ])->all(), shipmentId: $shipment->id);
    }

    /**
     * What is prepared and may leave, or null when the shipment has no steps.
     *
     * @return array<int,float>|null [shipment_line_id => qty]
     */
    public static function ready(Shipment $shipment): ?array
    {
        if ($shipment->route_steps === null) {
            return null;
        }
        $last = $shipment->route_steps > 2 ? StockTask::PACK : StockTask::PICK;
        $done = self::doneLines($shipment, $last)->groupBy('shipment_line_id')->map(fn ($g) => round($g->sum(fn ($l) => (float) $l->done_qty), 3));

        return $shipment->lines->mapWithKeys(fn ($l) => [$l->id => (float) ($done[$l->id] ?? 0)])->all();
    }

    /**
     * The shipment left, or will not leave: drop its open tasks and put what was
     * picked but did not leave back on the shelves.
     *
     * @param  array<int,float>  $shipped  [product_id => qty that left]
     */
    public static function finish(Shipment $shipment, User $user, array $shipped = []): void
    {
        if ($shipment->route_steps === null) {
            return;
        }
        StockTask::where('shipment_id', $shipment->id)->where('status', StockTask::OPEN)->get()
            ->each(fn ($t) => $t->update(['status' => StockTask::CANCELLED]));
        $warehouse = Warehouse::findOrFail($shipment->warehouse_id);
        foreach (self::doneLines($shipment, StockTask::PICK)->groupBy('product_id') as $productId => $lines) {
            $back = round($lines->sum(fn ($l) => (float) $l->done_qty) - ($shipped[$productId] ?? 0), 3);
            if ($back > 0) {
                StockService::transfer($productId, self::zone($warehouse, 'shipping')->id, $warehouse->id, $back, $user, "Remise en rayon {$shipment->number}");
            }
        }
    }

    /** Close the open shipments of a sale that will not be delivered any further. */
    public static function dropPending(Sale $sale, User $user): void
    {
        Shipment::where('sale_id', $sale->id)->where('status', Shipment::STATUS_PENDING)->lockForUpdate()->get()
            ->each(function (Shipment $s) use ($user) {
                self::finish($s, $user);
                $s->update(['status' => Shipment::STATUS_CANCELLED]);
            });
    }

    // ---------------- doing a task ----------------

    /**
     * Validate a step. Whatever is not handled now stays on a new task.
     *
     * @param  array<int,array{done:float, rejected?:float, note?:?string}>|null  $entries  [task_line_id => …]; null does all of it
     */
    public static function complete(StockTask $task, ?array $entries, User $user, ?int $packages = null, ?float $weight = null): StockTask
    {
        return DB::transaction(function () use ($task, $entries, $user, $packages, $weight) {
            // The shipment is locked first, as when it is shipped or cancelled.
            if ($task->shipment_id && Shipment::lockForUpdate()->findOrFail($task->shipment_id)->status !== Shipment::STATUS_PENDING) {
                throw new InvalidTransition('This shipment has already left or was cancelled.');
            }
            $task = StockTask::lockForUpdate()->findOrFail($task->id)->load('lines.product', 'warehouse', 'shipment', 'purchaseOrder');
            if ($task->status !== StockTask::OPEN) {
                throw new InvalidTransition("Task {$task->number} is already {$task->status}.");
            }
            foreach (array_keys($entries ?? []) as $id) {
                if (! $task->lines->contains('id', $id)) {
                    throw new InvalidTransition("Line {$id} is not on task {$task->number}.");
                }
            }

            $next = [];
            $rest = [];
            foreach ($task->lines as $line) {
                $plan = (float) $line->quantity;
                $done = $entries === null ? $plan : round((float) ($entries[$line->id]['done'] ?? 0), 3);
                $rejected = $task->kind === StockTask::CHECK ? round((float) ($entries[$line->id]['rejected'] ?? 0), 3) : 0.0;
                if ($done < 0 || $rejected < 0 || $done + $rejected > $plan + 0.0005) {
                    throw new InvalidTransition("Too much {$line->product?->name}: {$plan} expected on this task.");
                }
                $line->update(['done_qty' => $done, 'rejected_qty' => $rejected, 'note' => mb_substr((string) ($entries[$line->id]['note'] ?? ''), 0, 255)]);
                self::move($task, $line, $done, $rejected, $user);

                $link = ['product_id' => $line->product_id, 'purchase_order_line_id' => $line->purchase_order_line_id, 'shipment_line_id' => $line->shipment_line_id];
                if ($done > 0) {
                    $next[] = $link + ['quantity' => $done];
                }
                if (($left = round($plan - $done - $rejected, 3)) > 0) {
                    $rest[] = $link + ['quantity' => $left];
                }
            }
            if ($next === [] && $task->lines->sum(fn ($l) => (float) $l->rejected_qty) <= 0) {
                throw new InvalidTransition('Nothing was handled: enter a quantity for at least one line.');
            }
            $task->update([
                'status' => StockTask::DONE, 'done_by' => $user->id, 'done_at' => now(),
                'packages' => $task->kind === StockTask::PACK ? $packages : null,
                'weight' => $task->kind === StockTask::PACK ? $weight : null,
            ]);

            $follow = match (true) {
                $task->kind === StockTask::CHECK => StockTask::STORE,
                $task->kind === StockTask::PICK && $task->shipment->route_steps > 2 => StockTask::PACK,
                default => null,
            };
            if ($follow && $next !== []) {
                self::open($follow, $task->warehouse_id, $next, $task->purchase_order_id, $task->shipment_id);
            }
            if ($rest !== []) {
                self::open($task->kind, $task->warehouse_id, $rest, $task->purchase_order_id, $task->shipment_id);
            }

            return $task->refresh();
        });
    }

    private static function move(StockTask $task, StockTaskLine $line, float $done, float $rejected, User $user): void
    {
        $w = $task->warehouse;
        $go = fn (string|Warehouse $from, string|Warehouse $to, float $qty) => $qty > 0 ? StockService::transfer(
            $line->product_id,
            is_string($from) ? self::zone($w, $from)->id : $from->id,
            is_string($to) ? self::zone($w, $to)->id : $to->id,
            $qty, $user, "{$task->number} · ".($task->purchaseOrder?->number ?? $task->shipment?->number),
        ) : null;

        match ($task->kind) {
            StockTask::CHECK => $go('reception', 'reject', $rejected), // what passed is stored by the next task
            StockTask::STORE => $go('reception', $w, $done),
            StockTask::PICK => $go($w, 'shipping', $done),
            default => null, // packing moves nothing
        };
    }

    // ---------------- rejected goods ----------------

    /** @param string $action release (into stock) | return (to the supplier) | scrap */
    public static function settleReject(StockTaskLine $line, string $action, float $qty, User $user): StockTaskLine
    {
        return DB::transaction(function () use ($line, $action, $qty, $user) {
            $line = StockTaskLine::lockForUpdate()->findOrFail($line->id)->load('product', 'task.warehouse');
            $qty = round($qty, 3);
            if ($qty <= 0 || $qty > $line->pendingReject() + 0.0005) {
                throw new InvalidTransition("Only {$line->pendingReject()} rejected of {$line->product->name} are waiting for a decision.");
            }
            $warehouse = $line->task->warehouse;
            $zone = self::zone($warehouse, 'reject');
            match ($action) {
                'release' => StockService::transfer($line->product_id, $zone->id, $warehouse->id, $qty, $user, "{$line->task->number} · accepté après contrôle"),
                'scrap' => self::scrap($line, $qty, $zone, $user),
                'return' => self::returnToSupplier($line, $qty, $zone, $user),
            };
            $line->update(['settled_qty' => round((float) $line->settled_qty + $qty, 3)]);

            return $line;
        });
    }

    /** Destroyed: the loss is booked like a shortage found by a stock count. */
    private static function scrap(StockTaskLine $line, float $qty, Warehouse $zone, User $user): void
    {
        $value = round($qty * InventoryValuationService::unitCost($line->product->fresh()), Money::SCALE);
        $label = "Mise au rebut {$line->task->number} — {$line->product->name}";
        self::takeOut($line, $qty, $zone, $user, $label);
        if ($value > 0) {
            AccountingService::post(
                lines: [
                    ['account' => AccountMap::code('inventory_variation'), 'debit' => $value, 'label' => $label],
                    ['account' => AccountMap::code('inventory'), 'credit' => $value, 'label' => $label],
                ],
                user: $user, memo: $label, referenceType: 'stock_task', referenceId: $line->stock_task_id, journalCode: Journal::MISC,
            );
        }
    }

    /** Sent back: the order waits for these goods again, and they are no longer owed. */
    private static function returnToSupplier(StockTaskLine $line, float $qty, Warehouse $zone, User $user): void
    {
        $poLine = $line->purchaseOrderLine;
        $po = $poLine ? PurchaseOrder::lockForUpdate()->find($poLine->purchase_order_id) : null;
        if (! $po) {
            throw new InvalidTransition('The purchase order of these goods was not found.');
        }
        $bill = VendorBill::where('purchase_order_id', $po->id)->where('status', '!=', VendorBill::STATUS_CANCELLED)->first();
        if ($bill) {
            throw new InvalidTransition("Order {$po->number} is already billed ({$bill->number}): the supplier's credit note is not handled here. Ask your accountant to record it, or scrap or accept the goods.");
        }
        $poLine->refresh();
        $rate = (float) $poLine->tax_rate;
        $value = round($qty * (float) $poLine->unit_price, Money::SCALE);
        $vat = $rate > 0 ? round($value * $rate / (100 + $rate), Money::SCALE) : 0.0;
        $label = "Retour fournisseur {$po->number} — {$line->product->name}";

        InventoryValuationService::registerReturn($line->product->fresh(), $qty, (float) $poLine->unit_price * 100 / (100 + $rate));
        self::takeOut($line, $qty, $zone, $user, $label);
        if ($value > 0) {
            $entry = [
                ['account' => AccountMap::code('payable'), 'debit' => $value, 'label' => $label],
                ['account' => AccountMap::code('inventory'), 'credit' => round($value - $vat, Money::SCALE), 'label' => $label],
            ];
            if ($vat > 0) {
                $entry[] = ['account' => AccountMap::code('vat_deductible'), 'credit' => $vat, 'label' => $label];
            }
            AccountingService::post(lines: $entry, user: $user, memo: $label, referenceType: 'purchase_return', referenceId: $po->id, journalCode: Journal::PURCHASE);
        }

        $poLine->update(['received_qty' => max(0, round((float) $poLine->received_qty - $qty, 3))]);
        $nothing = $po->lines()->get()->every(fn ($l) => (float) $l->received_qty <= 0);
        $po->update(['status' => $nothing ? PurchaseOrder::STATUS_CONFIRMED : PurchaseOrder::STATUS_PARTIAL, 'received_date' => $nothing ? null : $po->received_date]);
    }

    private static function takeOut(StockTaskLine $line, float $qty, Warehouse $zone, User $user, string $reason): void
    {
        StockService::recordMovement(
            productId: $line->product_id, movementType: StockMovement::TYPE_ADJUSTMENT, quantity: -$qty, user: $user,
            reason: mb_substr($reason, 0, 255), referenceType: 'stock_task', referenceId: $line->stock_task_id, warehouseId: $zone->id,
        );
    }

    /** @return array<int,float> [product_id => qty] sitting in the reject zones */
    public static function rejected(): array
    {
        return DB::table('warehouse_stocks as s')->join('warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->where('w.zone', 'reject')->where('s.quantity', '>', 0)->groupBy('s.product_id')
            ->pluck(DB::raw('SUM(s.quantity) as q'), 's.product_id')->map(fn ($q) => (float) $q)->all();
    }

    // ---------------- internals ----------------

    private static function doneLines(Shipment $shipment, string $kind)
    {
        return StockTaskLine::whereHas('task', fn ($q) => $q->where('shipment_id', $shipment->id)
            ->where('kind', $kind)->where('status', StockTask::DONE))->get();
    }

    private static function open(string $kind, int $warehouseId, array $lines, ?int $purchaseOrderId = null, ?int $shipmentId = null): StockTask
    {
        $task = StockTask::create([
            'number' => DocumentService::nextNumber('OP', StockTask::class), 'kind' => $kind, 'warehouse_id' => $warehouseId,
            'purchase_order_id' => $purchaseOrderId, 'shipment_id' => $shipmentId,
        ]);
        foreach ($lines as $l) {
            StockTaskLine::create(['stock_task_id' => $task->id] + $l);
        }

        return $task;
    }
}
