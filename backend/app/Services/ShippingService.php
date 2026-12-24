<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\Sale;
use App\Models\Shipment;
use App\Models\ShipmentLine;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Delivery orders. A shipment goes pending → shipped → delivered; it can be
 * cancelled any time before delivery.
 *
 * For a sale confirmed with staged delivery, a shipment lists the goods it
 * carries: shipping it takes them out of stock and posts their cost, cancelling
 * it once shipped puts them back. Other shipments only track a parcel, because
 * their goods left the stock when the sale was confirmed.
 */
class ShippingService
{
    /** @param  array<int,float>|null  $quantities  [sale_line_id => qty]; null plans everything left */
    public static function create(
        ?int $saleId,
        ?int $customerId,
        string $carrier,
        string $address,
        User $user,
        ?array $quantities = null,
        ?int $warehouseId = null,
        ?int $backorderOfId = null,
    ): Shipment {
        return DB::transaction(function () use ($saleId, $customerId, $carrier, $address, $user, $quantities, $warehouseId, $backorderOfId) {
            $sale = $saleId !== null ? Sale::lockForUpdate()->findOrFail($saleId)->load('lines.product') : null;
            $planned = [];
            if ($sale?->staged_delivery) {
                if ($sale->status !== Sale::STATUS_CONFIRMED) {
                    throw new InvalidTransition("Only confirmed sales can be delivered (status: {$sale->status}).");
                }
                $planned = self::plan($sale, $quantities);
            } elseif ($quantities) {
                throw new InvalidTransition('This shipment only tracks a parcel: it carries no quantities.');
            }

            $shipment = Shipment::create([
                'number' => DocumentService::nextNumber('SHP', Shipment::class),
                'sale_id' => $saleId,
                // The goods of a staged sale go to its customer; otherwise the sale only fills a blank.
                'customer_id' => $planned ? $sale->customer_id : ($customerId ?? $sale?->customer_id),
                'carrier' => $carrier,
                'address' => $address,
                'warehouse_id' => $warehouseId,
                'backorder_of_id' => $backorderOfId,
                'created_by' => $user->id,
            ]);
            foreach ($planned as $lineId => $qty) {
                ShipmentLine::create([
                    'shipment_id' => $shipment->id,
                    'sale_line_id' => $lineId,
                    'product_id' => $sale->lines->firstWhere('id', $lineId)->product_id,
                    'quantity' => $qty,
                ]);
            }
            if ($planned) {
                StockRouteService::planned($shipment, $warehouseId ? Warehouse::findOrFail($warehouseId) : Warehouse::defaultWarehouse());
            }

            return $shipment;
        });
    }

    /**
     * Quantity per sale line that no shipment carries yet.
     *
     * @return array<int,float> [sale_line_id => qty]
     */
    public static function unplanned(Sale $sale): array
    {
        $pending = ShipmentLine::whereIn('sale_line_id', $sale->lines->pluck('id'))
            ->whereHas('shipment', fn ($q) => $q->where('status', Shipment::STATUS_PENDING))
            ->groupBy('sale_line_id')->selectRaw('sale_line_id, SUM(quantity) as q')->pluck('q', 'sale_line_id');

        return $sale->lines->mapWithKeys(fn ($l) => [
            $l->id => max(0.0, round($l->remainingToDeliver() - (float) ($pending[$l->id] ?? 0), 3)),
        ])->all();
    }

    private static function plan(Sale $sale, ?array $quantities): array
    {
        $free = self::unplanned($sale);
        $planned = [];
        foreach ($quantities ?? $free as $lineId => $qty) {
            if (! array_key_exists($lineId, $free)) {
                throw new InvalidTransition("Line {$lineId} is not on sale {$sale->number}.");
            }
            $qty = round((float) $qty, 3);
            if ($qty <= 0) {
                continue;
            }
            if ($qty > $free[$lineId] + 0.0005) {
                $name = $sale->lines->firstWhere('id', $lineId)->product?->name;
                throw new InvalidTransition("Cannot plan {$qty} of {$name}: only {$free[$lineId]} left to deliver.");
            }
            $planned[$lineId] = $qty;
        }
        if ($planned === []) {
            throw new InvalidTransition('Nothing to deliver: enter a quantity for at least one line.');
        }

        return $planned;
    }

    /**
     * @param  array<int,float>|null  $quantities  [shipment_line_id => qty really leaving]; null ships all of it
     * @param  bool  $backorder  plan a new shipment for what doesn't leave now
     */
    public static function ship(
        Shipment $shipment,
        ?string $tracking,
        ?User $user = null,
        ?array $quantities = null,
        bool $backorder = false,
        ?int $warehouseId = null,
        ?string $carrier = null,
    ): Shipment {
        return DB::transaction(function () use ($shipment, $tracking, $user, $quantities, $backorder, $warehouseId, $carrier) {
            [$shipment, $sale] = self::lock($shipment);
            if ($shipment->status !== Shipment::STATUS_PENDING) {
                throw new InvalidTransition("Only pending shipments can be shipped (status: {$shipment->status}).");
            }

            // Several steps: only what was prepared can leave, and it leaves from the shipping zone.
            $ready = StockRouteService::ready($shipment);
            if ($ready !== null) {
                if ($warehouseId !== null && $warehouseId !== $shipment->warehouse_id) {
                    throw new InvalidTransition("This shipment is prepared in {$shipment->warehouse?->name}: it cannot leave from another warehouse.");
                }
                if (array_sum($ready) <= 0) {
                    throw new InvalidTransition('This shipment is not prepared yet: finish its picking'.($shipment->route_steps > 2 ? ' and packing' : '').' first.');
                }
                $quantities ??= $ready;
                foreach ($quantities as $lineId => $qty) {
                    if ((float) $qty > ($ready[$lineId] ?? 0) + 0.0005) {
                        throw new InvalidTransition('Only '.($ready[$lineId] ?? 0).' prepared of '.$shipment->lines->firstWhere('id', $lineId)?->product?->name.'.');
                    }
                }
            }
            $warehouseId ??= $shipment->warehouse_id;
            $left = [];
            if ($shipment->lines->isNotEmpty()) {
                $user ??= $shipment->creator;
                // Remember the warehouse really used, so a cancellation puts the goods back there.
                $warehouseId ??= Warehouse::defaultWarehouse()->id;
                $from = $ready === null ? $warehouseId : StockRouteService::zone(Warehouse::findOrFail($warehouseId), 'shipping')->id;
                $left = self::takeOut($shipment, $sale, $user, $quantities, $from);
                StockRouteService::finish($shipment, $user, $shipment->lines()->get()->groupBy('product_id')
                    ->map(fn ($g) => $g->sum(fn ($l) => (float) $l->quantity))->all());
            }
            $shipment->update([
                'status' => Shipment::STATUS_SHIPPED,
                'tracking_number' => $tracking,
                'carrier' => $carrier ?: $shipment->carrier,
                'shipped_at' => now(),
                'warehouse_id' => $warehouseId,
            ]);
            if ($backorder && $left !== []) {
                self::create($sale->id, null, $shipment->carrier, $shipment->address, $user, $left, $warehouseId, $shipment->id);
            }

            return $shipment;
        });
    }

    /** @return array<int,float> what was planned but stays: [sale_line_id => qty] */
    private static function takeOut(Shipment $shipment, Sale $sale, User $user, ?array $quantities, int $warehouseId): array
    {
        foreach (array_keys($quantities ?? []) as $id) {
            if (! $shipment->lines->contains('id', $id)) {
                throw new InvalidTransition("Line {$id} is not on shipment {$shipment->number}.");
            }
        }
        $left = [];
        $cost = 0.0;
        $shipped = 0;
        foreach ($shipment->lines as $line) {
            $plan = (float) $line->quantity;
            $qty = $quantities === null ? $plan : round((float) ($quantities[$line->id] ?? 0), 3);
            if ($qty < 0 || $qty > $plan + 0.0005) {
                throw new InvalidTransition("Cannot ship {$qty} of {$line->product?->name}: {$plan} planned on this shipment.");
            }
            if ($plan - $qty > 0.0005) {
                $left[$line->sale_line_id] = round($plan - $qty, 3);
            }
            if ($qty <= 0) {
                $line->delete();

                continue;
            }
            $unitCost = InventoryValuationService::unitCost($line->product->fresh());
            StockService::recordMovement(
                productId: $line->product_id,
                movementType: StockMovement::TYPE_OUT,
                quantity: $qty,
                user: $user,
                reason: "Delivery {$shipment->number} of {$sale->number}",
                referenceType: 'shipment',
                referenceId: $shipment->id,
                warehouseId: $warehouseId,
            );
            $line->update(['quantity' => $qty, 'unit_cost' => $unitCost]);
            $line->saleLine->update(['delivered_qty' => round((float) $line->saleLine->delivered_qty + $qty, 3)]);
            $cost += $qty * $unitCost;
            $shipped++;
        }
        if ($shipped === 0) {
            throw new InvalidTransition('Nothing to deliver: enter a quantity for at least one line.');
        }
        AccountingService::postShipmentCost($shipment, $sale, round($cost, Money::SCALE), $user);
        $shipment->unsetRelation('lines');

        return $left;
    }

    public static function deliver(Shipment $shipment): Shipment
    {
        return DB::transaction(function () use ($shipment) {
            [$shipment] = self::lock($shipment);
            if ($shipment->status !== Shipment::STATUS_SHIPPED) {
                throw new InvalidTransition("Only shipped orders can be delivered (status: {$shipment->status}).");
            }
            $shipment->update(['status' => Shipment::STATUS_DELIVERED, 'delivered_at' => now()]);

            return $shipment;
        });
    }

    public static function cancel(Shipment $shipment, ?User $user = null): Shipment
    {
        return DB::transaction(function () use ($shipment, $user) {
            [$shipment, $sale] = self::lock($shipment);
            if (in_array($shipment->status, [Shipment::STATUS_DELIVERED, Shipment::STATUS_CANCELLED], true)) {
                throw new InvalidTransition("A {$shipment->status} shipment cannot be cancelled.");
            }
            if ($shipment->status === Shipment::STATUS_SHIPPED && $shipment->lines->isNotEmpty()) {
                self::putBack($shipment, $sale, $user ?? $shipment->creator);
            } elseif ($shipment->status === Shipment::STATUS_PENDING) {
                StockRouteService::finish($shipment, $user ?? $shipment->creator);
            }
            $shipment->update(['status' => Shipment::STATUS_CANCELLED]);

            return $shipment;
        });
    }

    /** The goods come back at the cost they left with. */
    private static function putBack(Shipment $shipment, Sale $sale, User $user): void
    {
        // Goods the customer already returned must not come back twice.
        $returnable = CreditNoteService::returnable($sale);
        foreach ($shipment->lines->groupBy('product_id') as $productId => $lines) {
            if ($lines->sum(fn ($l) => (float) $l->quantity) > ($returnable[$productId] ?? 0) + 0.0005) {
                throw new InvalidTransition('Part of this shipment was already returned with a credit note: it cannot be cancelled.');
            }
        }

        $cost = 0.0;
        foreach ($shipment->lines as $line) {
            $qty = (float) $line->quantity;
            InventoryValuationService::registerReceipt($line->product->fresh(), $qty, (float) $line->unit_cost);
            StockService::recordMovement(
                productId: $line->product_id,
                movementType: StockMovement::TYPE_IN,
                quantity: $qty,
                user: $user,
                reason: "Cancellation of delivery {$shipment->number}",
                referenceType: 'shipment',
                referenceId: $shipment->id,
                warehouseId: $shipment->warehouse_id,
            );
            $line->saleLine->update(['delivered_qty' => round((float) $line->saleLine->delivered_qty - $qty, 3)]);
            $cost += $qty * (float) $line->unit_cost;
        }
        AccountingService::postShipmentCost($shipment, $sale, -round($cost, Money::SCALE), $user);
    }

    /**
     * Stop waiting for the rest of a staged sale: what was invoiced but never
     * left is credited to the customer. Nothing is restocked, it never moved.
     */
    public static function closeRemainder(Sale $sale, User $user, string $reason = ''): Sale
    {
        return DB::transaction(function () use ($sale, $user, $reason) {
            $sale = Sale::lockForUpdate()->findOrFail($sale->id)->load('lines.product', 'customer');
            if (! $sale->staged_delivery || $sale->status !== Sale::STATUS_CONFIRMED) {
                throw new InvalidTransition('Only a confirmed sale delivered in several parts has a remainder to close.');
            }
            if ($sale->lines->sum(fn ($l) => $l->remainingToDeliver()) <= 0.0005) {
                throw new InvalidTransition('Everything on this sale is already delivered.');
            }
            if ($sale->lines->sum(fn ($l) => (float) $l->delivered_qty) <= 0.0005) {
                throw new InvalidTransition('Nothing was delivered yet: cancel the sale instead.');
            }

            StockRouteService::dropPending($sale, $user);

            $credit = [];
            foreach ($sale->lines as $line) {
                $rest = $line->remainingToDeliver();
                if ($rest <= 0) {
                    continue;
                }
                $line->update(['closed_qty' => round((float) $line->closed_qty + $rest, 3)]);
                $credit[] = [
                    'product' => $line->product_id,
                    'quantity' => $rest,
                    'unit_price' => (float) $line->unit_price * (1 - (float) $line->discount_pct / 100),
                ];
            }
            CreditNoteService::createFromSale($sale, $credit, false, $reason !== '' ? $reason : "Undelivered goods of {$sale->number}", $user)
                ->update(['undelivered' => true]);

            return $sale;
        });
    }

    /** @return array{0:Shipment,1:?Sale} fresh copies; the sale is locked first */
    private static function lock(Shipment $shipment): array
    {
        $sale = $shipment->sale_id ? Sale::lockForUpdate()->find($shipment->sale_id)?->load('lines') : null;
        $fresh = Shipment::lockForUpdate()->findOrFail($shipment->id);

        return [$fresh->load('lines.product', 'lines.saleLine', 'creator'), $sale];
    }
}
