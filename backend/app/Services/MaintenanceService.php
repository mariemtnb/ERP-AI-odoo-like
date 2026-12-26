<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\Equipment;
use App\Models\Journal;
use App\Models\MaintenanceCost;
use App\Models\MaintenancePlan;
use App\Models\MaintenanceRequest;
use App\Models\Notification;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\VendorBill;
use App\Support\AccountMap;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** Breakdowns and services: reported or planned → in progress → done, with what they cost. */
class MaintenanceService
{
    private const MANAGERS = ['super_admin', 'admin', 'manager'];

    public static function report(Equipment $equipment, array $data, User $user): MaintenanceRequest
    {
        if ($equipment->status !== Equipment::ACTIVE) {
            throw new InvalidTransition("{$equipment->name} is no longer in use.");
        }
        $request = MaintenanceRequest::create($data + [
            'number' => DocumentService::nextNumber('MNT', MaintenanceRequest::class),
            'equipment_id' => $equipment->id, 'reported_by' => $user->id,
        ]);
        if ($request->kind === MaintenanceRequest::BREAKDOWN) {
            NotificationService::notifyRoles(self::MANAGERS, [
                'type' => 'maintenance.breakdown', 'category' => 'maintenance',
                'severity' => $request->urgent || $request->stopped ? Notification::CRITICAL : Notification::WARNING,
                'title' => "Panne signalée : {$equipment->name}",
                'body' => $request->title.($request->stopped ? " — à l'arrêt" : '').($equipment->underWarranty() ? ' — encore sous garantie' : ''),
            ] + self::link($request));
        }

        return $request;
    }

    public static function assign(MaintenanceRequest $request, ?int $userId, ?int $supplierId, ?string $dueDate): MaintenanceRequest
    {
        return self::locked($request, function (MaintenanceRequest $r) use ($userId, $supplierId, $dueDate) {
            self::mustBeOpen($r);
            $new = $userId !== null && $userId !== $r->assigned_to;
            $r->update(['assigned_to' => $userId, 'supplier_id' => $supplierId, 'due_date' => $dueDate]);
            if ($new) {
                NotificationService::notify(User::findOrFail($userId), [
                    'type' => 'maintenance.assigned', 'category' => 'maintenance',
                    'severity' => $r->urgent ? Notification::WARNING : Notification::INFO,
                    'title' => "Intervention à faire : {$r->equipment->name}", 'body' => $r->title,
                ] + self::link($r));
            }
        });
    }

    public static function start(MaintenanceRequest $request): MaintenanceRequest
    {
        return self::locked($request, function (MaintenanceRequest $r) {
            if ($r->status !== MaintenanceRequest::REPORTED) {
                throw new InvalidTransition("Request {$r->number} is already {$r->status}.");
            }
            $r->update(['status' => MaintenanceRequest::IN_PROGRESS, 'started_at' => now()]);
        });
    }

    public static function finish(MaintenanceRequest $request, string $resolution, User $user): MaintenanceRequest
    {
        return self::locked($request, function (MaintenanceRequest $r) use ($resolution, $user) {
            self::mustBeOpen($r);
            $r->update(['status' => MaintenanceRequest::DONE, 'started_at' => $r->started_at ?? now(), 'done_at' => now(), 'resolution' => $resolution]);
            // The next service counts from the day this one was really done.
            $r->plan?->update(['next_date' => $r->plan->after(now('Africa/Tunis')->startOfDay())->toDateString()]);
            if ($r->reporter && $r->reporter->id !== $user->id) {
                NotificationService::notify($r->reporter, [
                    'type' => 'maintenance.done', 'category' => 'maintenance',
                    'title' => "Intervention terminée : {$r->equipment->name}", 'body' => $resolution ?: $r->title,
                ] + self::link($r));
            }
        });
    }

    /** Not to be done after all. A cancelled service is skipped: its plan moves on to the next date. */
    public static function cancel(MaintenanceRequest $request): MaintenanceRequest
    {
        return self::locked($request, function (MaintenanceRequest $r) {
            self::mustBeOpen($r);
            if ($r->costs()->exists()) {
                throw new InvalidTransition('Costs are recorded on this request: finish it, or remove them first.');
            }
            $r->update(['status' => MaintenanceRequest::CANCELLED]);
            $r->plan?->update(['next_date' => $r->plan->after($r->due_date ?? $r->plan->next_date)->toDateString()]);
        });
    }

    /** Sold, broken for good or given away: nothing is left to service. */
    public static function retire(Equipment $equipment): Equipment
    {
        return DB::transaction(function () use ($equipment) {
            $equipment = Equipment::lockForUpdate()->findOrFail($equipment->id);
            $open = $equipment->requests()->whereIn('status', MaintenanceRequest::OPEN);
            if ((clone $open)->where('kind', MaintenanceRequest::BREAKDOWN)->exists() || (clone $open)->whereHas('costs')->exists()) {
                throw new InvalidTransition('Finish or cancel its open requests first.');
            }
            $open->update(['status' => MaintenanceRequest::CANCELLED]);
            $equipment->plans()->update(['is_active' => false]);
            $equipment->update(['status' => Equipment::RETIRED]);

            return $equipment->refresh();
        });
    }

    // ---------------- costs ----------------

    /**
     * Add a cost. A bill is already in the accounts and a noted amount is only
     * information; a part taken from stock leaves the stock and is booked.
     *
     * @param  array{label?:?string, amount?:mixed, vendor_bill?:?int, product?:?int, quantity?:mixed}  $data
     */
    public static function addCost(MaintenanceRequest $request, array $data, User $user): MaintenanceCost
    {
        return DB::transaction(function () use ($request, $data, $user) {
            $r = MaintenanceRequest::lockForUpdate()->findOrFail($request->id);
            if ($r->status === MaintenanceRequest::CANCELLED) {
                throw new InvalidTransition("Request {$r->number} was cancelled.");
            }
            $cost = ['maintenance_request_id' => $r->id, 'created_by' => $user->id, 'label' => trim((string) ($data['label'] ?? ''))];

            if ($data['vendor_bill'] ?? null) {
                $bill = VendorBill::with('lines', 'supplier')->lockForUpdate()->findOrFail($data['vendor_bill']);
                $left = self::billLeft($bill);
                $amount = round((float) ($data['amount'] ?? $left), Money::SCALE);
                if ($bill->status === VendorBill::STATUS_CANCELLED || $amount <= 0 || $amount > $left + 0.0005) {
                    throw new InvalidTransition("Bill {$bill->number}: ".number_format($left, Money::SCALE, '.', '').' without TVA is left to assign.');
                }

                return MaintenanceCost::create(['vendor_bill_id' => $bill->id, 'amount' => $amount,
                    'label' => $cost['label'] ?: "Facture {$bill->number} — {$bill->supplier?->name}"] + $cost);
            }

            if ($data['product'] ?? null) {
                $product = Product::lockForUpdate()->findOrFail($data['product']);
                $qty = round((float) ($data['quantity'] ?? 0), 3);
                if ($qty <= 0) {
                    throw new InvalidTransition('Enter how many parts were used.');
                }
                $row = MaintenanceCost::create(['product_id' => $product->id, 'quantity' => $qty,
                    'amount' => round($qty * InventoryValuationService::unitCost($product), Money::SCALE), 'label' => $cost['label'] ?: $product->name] + $cost);
                self::movePart($row, $r, StockMovement::TYPE_OUT, $user);

                return $row;
            }

            $amount = round((float) ($data['amount'] ?? 0), Money::SCALE);
            if ($cost['label'] === '' || $amount <= 0) {
                throw new InvalidTransition('Describe the cost and enter its amount.');
            }

            return MaintenanceCost::create(['amount' => $amount] + $cost);
        });
    }

    /** Entered by mistake. A part goes back into stock at the value it left with. */
    public static function removeCost(MaintenanceCost $cost, User $user): void
    {
        DB::transaction(function () use ($cost, $user) {
            $r = MaintenanceRequest::lockForUpdate()->findOrFail($cost->maintenance_request_id);
            $cost = MaintenanceCost::lockForUpdate()->findOrFail($cost->id);
            if ($cost->product_id) {
                $qty = (float) $cost->quantity;
                InventoryValuationService::registerReceipt(Product::lockForUpdate()->findOrFail($cost->product_id), $qty, (float) $cost->amount / $qty);
                self::movePart($cost, $r, StockMovement::TYPE_IN, $user);
            }
            $cost->delete();
        });
    }

    /** What a bill comes to without TVA, less what other repairs already count. */
    public static function billLeft(VendorBill $bill): float
    {
        return round((float) $bill->total_amount - $bill->lines->sum(fn ($l) => $l->vatAmount())
            - (float) MaintenanceCost::where('vendor_bill_id', $bill->id)->sum('amount'), Money::SCALE);
    }

    private static function movePart(MaintenanceCost $cost, MaintenanceRequest $r, string $type, User $user): void
    {
        $out = $type === StockMovement::TYPE_OUT;
        $label = ($out ? 'Pièce utilisée' : 'Pièce remise en stock')." {$r->number} — {$cost->product->name}";
        StockService::recordMovement(productId: $cost->product_id, movementType: $type, quantity: (float) $cost->quantity, user: $user,
            reason: mb_substr($label, 0, 255), referenceType: 'maintenance', referenceId: $r->id);
        if ((float) $cost->amount > 0) {
            [$debit, $credit] = $out ? ['inventory_variation', 'inventory'] : ['inventory', 'inventory_variation'];
            AccountingService::post(lines: [
                ['account' => AccountMap::code($debit), 'debit' => (float) $cost->amount, 'label' => $label],
                ['account' => AccountMap::code($credit), 'credit' => (float) $cost->amount, 'label' => $label],
            ], user: $user, memo: $label, referenceType: 'maintenance', referenceId: $r->id, journalCode: Journal::MISC);
        }
    }

    /** What this equipment has cost and how long it stood still. */
    public static function summary(Equipment $equipment): array
    {
        $requests = $equipment->requests()->with('costs')->where('status', '!=', MaintenanceRequest::CANCELLED)->get();
        $costs = $requests->flatMap->costs;
        $total = round($costs->sum(fn ($c) => (float) $c->amount), Money::SCALE);
        $price = (float) ($equipment->purchase_cost ?? $equipment->asset?->acquisition_cost ?? 0);

        return [
            'purchase_cost' => $equipment->purchase_cost,
            'total_cost' => $total,
            'year_cost' => round($costs->filter(fn ($c) => $c->created_at->gte(now()->subYear()))->sum(fn ($c) => (float) $c->amount), Money::SCALE),
            'cost_ratio' => $price > 0 ? round($total / $price * 100, 1) : null, // % of its price
            'breakdowns' => $requests->where('kind', MaintenanceRequest::BREAKDOWN)->count(),
            'days_stopped' => round($requests->where('stopped', true)->sum(fn ($r) => $r->created_at->diffInMinutes($r->done_at ?? now(), true)) / 1440, 1),
        ];
    }

    // ---------------- every hour, with the other alerts ----------------

    /** Open the services that are coming up and tell the managers, once each. */
    public static function openDueServices(): int
    {
        $today = now('Africa/Tunis')->startOfDay();
        $created = 0;
        $plans = MaintenancePlan::with('equipment')->where('is_active', true)
            ->whereHas('equipment', fn ($q) => $q->where('status', Equipment::ACTIVE))->get()
            ->filter(fn ($p) => $p->next_date->copy()->subDays($p->remind_days)->toDateString() <= $today->toDateString());
        foreach ($plans as $plan) {
            $request = DB::transaction(function () use ($plan) {
                MaintenancePlan::lockForUpdate()->findOrFail($plan->id);
                if (MaintenanceRequest::where('maintenance_plan_id', $plan->id)->whereIn('status', MaintenanceRequest::OPEN)->exists()) {
                    return null;
                }

                return MaintenanceRequest::create([
                    'number' => DocumentService::nextNumber('MNT', MaintenanceRequest::class), 'equipment_id' => $plan->equipment_id,
                    'maintenance_plan_id' => $plan->id, 'kind' => MaintenanceRequest::SERVICE, 'title' => $plan->name, 'due_date' => $plan->next_date->toDateString(),
                ]);
            });
            if ($request) {
                $created += NotificationService::notifyRoles(self::MANAGERS, [
                    'type' => 'maintenance.service', 'category' => 'maintenance', 'severity' => Notification::WARNING,
                    'title' => "Entretien à prévoir : {$plan->equipment->name}",
                    'body' => "{$plan->name}, prévu le {$plan->next_date->format('d/m/Y')}.",
                ] + self::link($request));
            }
        }

        return $created;
    }

    /** Services past their date and warranties about to end: one alert each, even once read. */
    public static function alerts(): int
    {
        $today = now('Africa/Tunis')->toDateString();
        $created = 0;
        $once = function (string $key, array $attrs) use (&$created) {
            if (! Notification::where('dedupe_key', $key)->exists()) {
                $created += NotificationService::notifyRoles(self::MANAGERS, $attrs + ['category' => 'maintenance', 'severity' => Notification::WARNING, 'dedupe_key' => $key]);
            }
        };
        foreach (MaintenanceRequest::with('equipment')->whereIn('status', MaintenanceRequest::OPEN)->whereDate('due_date', '<', $today)->get() as $r) {
            $once("maintenance_late:{$r->id}:{$r->due_date->format('Y-m-d')}", [
                'type' => 'maintenance.late', 'title' => "Intervention en retard : {$r->equipment->name}",
                'body' => "{$r->title}, prévue le {$r->due_date->format('d/m/Y')}.",
            ] + self::link($r));
        }
        $ending = Equipment::where('status', Equipment::ACTIVE)->whereDate('warranty_until', '>=', $today)
            ->whereDate('warranty_until', '<=', now('Africa/Tunis')->addDays(30)->toDateString())->get();
        foreach ($ending as $e) {
            $once("warranty:{$e->id}:{$e->warranty_until->format('Y-m-d')}", [
                'type' => 'maintenance.warranty', 'title' => "Fin de garantie le {$e->warranty_until->format('d/m/Y')} : {$e->name}",
                'body' => 'Faites contrôler cet équipement avant cette date.',
                'link' => '/maintenance', 'subject_type' => 'equipment', 'subject_id' => $e->id,
            ]);
        }

        return $created;
    }

    // ---------------- internals ----------------

    private static function link(MaintenanceRequest $r): array
    {
        return ['link' => '/maintenance', 'subject_type' => 'maintenance_request', 'subject_id' => $r->id];
    }

    private static function mustBeOpen(MaintenanceRequest $r): void
    {
        if (! $r->isOpen()) {
            throw new InvalidTransition("Request {$r->number} is already {$r->status}.");
        }
    }

    private static function locked(MaintenanceRequest $request, callable $change): MaintenanceRequest
    {
        return DB::transaction(function () use ($request, $change) {
            $r = MaintenanceRequest::with('equipment', 'plan', 'reporter')->lockForUpdate()->findOrFail($request->id);
            $change($r);

            return $r->refresh();
        });
    }
}
