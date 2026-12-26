<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\BillOfMaterials;
use App\Models\Journal;
use App\Models\Product;
use App\Models\ProductionLog;
use App\Models\PurchaseOrder;
use App\Models\Remark;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\AccountMap;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Manufacturing. A bill of materials defines the components, steps and standard
 * costs of a batch; a work order plans a quantity of the finished product and
 * is filled in one or several runs. Each run consumes the scaled components and
 * enters the finished goods at what they cost, both through StockService — so
 * component shortages roll the whole run back and the stock ledger balances.
 */
class ManufacturingService
{
    /**
     * Components required to build $quantity finished units, scaled from the
     * BOM's batch size.
     *
     * @return array<int,array{component:int,name:?string,sku:?string,required:float,in_stock:float}>
     */
    public static function requirements(BillOfMaterials $bom, float $quantity): array
    {
        $factor = $quantity / (float) $bom->output_quantity;

        return $bom->components->map(function ($c) use ($factor) {
            return [
                'component' => $c->component_product_id,
                'name' => $c->component?->name,
                'sku' => $c->component?->sku,
                'required' => round((float) $c->quantity * $factor, 3),
                'in_stock' => (float) ($c->component?->quantity_in_stock ?? 0),
            ];
        })->all();
    }

    /** Planned cost of one finished unit: components at their present cost, plus standard labour and overheads. */
    public static function standardCost(BillOfMaterials $bom): array
    {
        $per = max(0.001, (float) $bom->output_quantity);
        $material = $bom->components->sum(fn ($c) => $c->component ? (float) $c->quantity * InventoryValuationService::unitCost($c->component) : 0) / $per;
        [$labour, $overhead] = [(float) $bom->labour_cost / $per, (float) $bom->overhead_cost / $per];

        return array_map(fn ($n) => round($n, Money::SCALE), ['material' => $material, 'labour' => $labour, 'overhead' => $overhead, 'unit' => $material + $labour + $overhead]);
    }

    /** @param  array<string,mixed>  $plan  planned dates, priority, workshop, machine, person in charge, notes */
    public static function createWorkOrder(BillOfMaterials $bom, float $quantity, User $user, array $plan = []): WorkOrder
    {
        if ($quantity <= 0) {
            throw new InvalidTransition('Work-order quantity must be positive.');
        }
        if (! $bom->is_active) {
            throw new InvalidTransition('This bill of materials is inactive.');
        }
        if (! $bom->components()->exists()) {
            throw new InvalidTransition('The bill of materials has no components.');
        }

        return WorkOrder::create($plan + [
            'number' => DocumentService::nextNumber('WO', WorkOrder::class),
            'bom_id' => $bom->id,
            'product_id' => $bom->product_id,
            'quantity' => $quantity,
            'steps' => collect($bom->steps ?? [])->map(fn ($s) => ['name' => $s['name'], 'minutes' => $s['minutes'] ?? null, 'done_at' => null, 'done_by' => null])->all(),
            'created_by' => $user->id,
        ]);
    }

    public static function start(WorkOrder $wo): WorkOrder
    {
        if ($wo->status !== WorkOrder::STATUS_DRAFT) {
            throw new InvalidTransition("Only draft work orders can be started (status: {$wo->status}).");
        }
        $wo->update(['status' => WorkOrder::STATUS_IN_PROGRESS, 'started_at' => now()]);

        return $wo;
    }

    /** Make everything that is left in one go, at the standard labour and overhead cost, and finish. */
    public static function complete(WorkOrder $wo, User $user): WorkOrder
    {
        if (! in_array($wo->status, WorkOrder::OPEN, true)) {
            throw new InvalidTransition("Only draft or in-progress work orders can be completed (status: {$wo->status}).");
        }

        return self::produce($wo, ['good_qty' => $wo->remaining()], $user);
    }

    /**
     * Record what was made. Components leave the stock for the good units and
     * the scrapped ones; the good units enter it at what they cost. An
     * out-of-stock component throws InsufficientStock and nothing is moved.
     *
     * @param  array{good_qty:float, scrap_qty?:float, log_date?:string, employee_id?:?int, hours?:float, labour_cost?:?float, overhead_cost?:?float, note?:string}  $data
     */
    public static function produce(WorkOrder $order, array $data, User $user): WorkOrder
    {
        return DB::transaction(function () use ($order, $data, $user) {
            $wo = WorkOrder::lockForUpdate()->findOrFail($order->id);
            if (! in_array($wo->status, WorkOrder::OPEN, true)) {
                throw new InvalidTransition("Only draft or in-progress work orders can be completed (status: {$wo->status}).");
            }
            $good = round((float) $data['good_qty'], 3);
            $scrap = round((float) ($data['scrap_qty'] ?? 0), 3);
            if ($good + $scrap <= 0) {
                throw new InvalidTransition('Enter how many units were made or scrapped.');
            }
            $bom = $wo->bom()->with('components.component')->firstOrFail();
            $batches = ($good + $scrap) / (float) $bom->output_quantity;
            $labour = round((float) ($data['labour_cost'] ?? (float) $bom->labour_cost * $batches), Money::SCALE);
            $overhead = round((float) ($data['overhead_cost'] ?? (float) $bom->overhead_cost * $batches), Money::SCALE);

            $material = 0.0;
            foreach (self::requirements($bom, $good + $scrap) as $req) {
                if ($req['required'] <= 0) {
                    continue;
                }
                $material += $req['required'] * InventoryValuationService::unitCost(Product::findOrFail($req['component']));
                // throws InsufficientStock, rolling everything back
                StockService::recordMovement(
                    productId: $req['component'],
                    movementType: StockMovement::TYPE_OUT,
                    quantity: $req['required'],
                    user: $user,
                    reason: "Work order {$wo->number} consumption",
                    referenceType: 'work_order',
                    referenceId: $wo->id,
                );
            }
            $material = round($material, Money::SCALE);
            $value = round($material + $labour + $overhead, Money::SCALE);

            if ($good > 0) {
                InventoryValuationService::registerReceipt(Product::lockForUpdate()->findOrFail($wo->product_id), $good, $value / $good);
                StockService::recordMovement(
                    productId: $wo->product_id,
                    movementType: StockMovement::TYPE_IN,
                    quantity: $good,
                    user: $user,
                    reason: "Work order {$wo->number} output",
                    referenceType: 'work_order',
                    referenceId: $wo->id,
                );
            }

            $log = ProductionLog::create([
                'work_order_id' => $wo->id, 'log_date' => $data['log_date'] ?? now('Africa/Tunis')->toDateString(), 'employee_id' => $data['employee_id'] ?? null,
                'good_qty' => $good, 'scrap_qty' => $scrap, 'hours' => $data['hours'] ?? 0, 'material_cost' => $material, 'labour_cost' => $labour,
                'overhead_cost' => $overhead, 'note' => $data['note'] ?? '', 'created_by' => $user->id,
            ]);
            self::book($wo, $log, round(($good > 0 ? $value : 0) - $material, Money::SCALE), $user);

            $made = round((float) $wo->produced_qty + $good, 3);
            $done = $made + 0.0005 >= (float) $wo->quantity;
            $wo->update([
                'produced_qty' => $made, 'scrap_qty' => round((float) $wo->scrap_qty + $scrap, 3), 'started_at' => $wo->started_at ?? now(),
                'status' => $done ? WorkOrder::STATUS_DONE : WorkOrder::STATUS_IN_PROGRESS, 'completed_at' => $done ? now() : null,
            ]);
            $order->refresh();

            return $wo;
        });
    }

    /**
     * Components and finished goods share the stock account, so only what the
     * stock gains (labour, overheads) or loses (a run with nothing good) is posted.
     */
    private static function book(WorkOrder $wo, ProductionLog $log, float $gain, User $user): void
    {
        if (abs($gain) < Money::EPSILON) {
            return;
        }
        [$debit, $credit] = $gain > 0 ? ['inventory', 'inventory_variation'] : ['inventory_variation', 'inventory'];
        $label = ($gain > 0 ? 'Production' : 'Rebut de production')." {$wo->number}";
        AccountingService::post(lines: [
            ['account' => AccountMap::code($debit), 'debit' => abs($gain), 'label' => $label],
            ['account' => AccountMap::code($credit), 'credit' => abs($gain), 'label' => $label],
        ], user: $user, memo: $label, referenceType: 'work_order', referenceId: $wo->id, date: $log->log_date->toDateString(), journalCode: Journal::MISC);
    }

    /** Stop here with fewer units than planned. */
    public static function close(WorkOrder $wo): WorkOrder
    {
        if ($wo->status !== WorkOrder::STATUS_IN_PROGRESS || (float) $wo->produced_qty + (float) $wo->scrap_qty <= 0) {
            throw new InvalidTransition('Only a work order that has started producing can be closed early.');
        }
        $wo->update(['status' => WorkOrder::STATUS_DONE, 'completed_at' => now()]);

        return $wo;
    }

    /** Tick a step, or untick it. */
    public static function toggleStep(WorkOrder $wo, int $index, User $user): WorkOrder
    {
        $steps = $wo->steps ?? [];
        if (! isset($steps[$index]) || ! in_array($wo->status, WorkOrder::OPEN, true)) {
            throw new InvalidTransition('This step cannot be changed any more.');
        }
        $undo = ! empty($steps[$index]['done_at']);
        $steps[$index]['done_at'] = $undo ? null : now('Africa/Tunis')->format('Y-m-d H:i');
        $steps[$index]['done_by'] = $undo ? null : Remark::person($user);
        $wo->update(['steps' => $steps] + ($wo->status === WorkOrder::STATUS_DRAFT ? ['status' => WorkOrder::STATUS_IN_PROGRESS, 'started_at' => now()] : []));

        return $wo;
    }

    /**
     * Components the open orders still need, against what is in stock and what is on its way.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function materialNeeds(): array
    {
        $needs = [];
        $orders = WorkOrder::with('bom.components.component')->whereIn('status', WorkOrder::OPEN)->orderByRaw('planned_start IS NULL')->orderBy('planned_start')->get();
        foreach ($orders as $wo) {
            foreach ($wo->bom && $wo->remaining() > 0 ? self::requirements($wo->bom, $wo->remaining()) : [] as $r) {
                $n = &$needs[$r['component']];
                $n ??= ['product' => $r['component'], 'name' => $r['name'], 'sku' => $r['sku'], 'needed' => 0.0, 'in_stock' => $r['in_stock'], 'orders' => [], 'first_date' => $wo->planned_start?->format('Y-m-d')];
                $n['needed'] = round($n['needed'] + $r['required'], 3);
                $n['orders'][] = $wo->number;
                unset($n);
            }
        }
        $incoming = PurchaseOrder::incoming();
        $rejected = StockRouteService::rejected();

        return collect($needs)->map(function ($n) use ($incoming, $rejected) {
            $n['in_stock'] = round($n['in_stock'] - ($rejected[$n['product']] ?? 0), 3);
            $n['incoming'] = round($incoming[$n['product']] ?? 0, 3);
            $n['missing'] = max(0.0, round($n['needed'] - $n['in_stock'] - $n['incoming'], 3));

            return $n;
        })->sortByDesc('missing')->values()->all();
    }

    public static function cancel(WorkOrder $wo): WorkOrder
    {
        if ($wo->status === WorkOrder::STATUS_DONE) {
            throw new InvalidTransition('A completed work order cannot be cancelled.');
        }
        if ($wo->status === WorkOrder::STATUS_CANCELLED) {
            throw new InvalidTransition('Work order is already cancelled.');
        }
        if ((float) $wo->produced_qty + (float) $wo->scrap_qty > 0) {
            throw new InvalidTransition('Units were already made for this order: close it instead of cancelling it.');
        }
        $wo->update(['status' => WorkOrder::STATUS_CANCELLED]);

        return $wo;
    }
}
