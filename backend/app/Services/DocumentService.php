<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\Invoice;
use App\Models\NumberingSequence;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Support\Money;

/**
 * Purchase order & sale lifecycles. Stock only moves through StockService,
 * with the same transitions and atomicity as the previous Django backend.
 */
class DocumentService
{
    /** Prefix → configured sequence key. */
    private const SEQUENCE_KEYS = [
        'SO' => 'sale',
        'PO' => 'purchase',
        'INV' => 'invoice',
        'JE' => 'journal_entry',
        'CHQ' => 'cheque',
        'EFF' => 'traite',
        'PAY' => 'payment',
        'PLAN' => 'installment_plan',
        'RS' => 'withholding_certificate',
        'ND' => 'debit_note',
        'LOAN' => 'loan',
        'LSG' => 'leasing',
        'INVT' => 'inventory_count',
        'IMP' => 'import_file',
        'REM' => 'bank_remittance',
    ];

    /**
     * Next document number.
     *
     * Delegates to the configured numbering sequence, which reserves the
     * number under a row lock. The old count()-based scheme it replaces had
     * two real defects: concurrent requests could read the same count and mint
     * duplicates, and deleting a record made the next one reuse a number that
     * had already been issued. NumberingSequence falls back to the legacy
     * behaviour when no sequence row exists, so nothing breaks if one is
     * missing.
     */
    public static function nextNumber(string $prefix, string $model): string
    {
        $key = self::SEQUENCE_KEYS[$prefix] ?? strtolower($prefix);

        return NumberingSequence::next($key, $prefix, $model);
    }

    // ---------- purchase orders ----------

    /** Orders at or above this amount need an admin's approval. */
    public static function approvalThreshold(): float
    {
        return (float) env('PURCHASE_APPROVAL_THRESHOLD', 1000);
    }

    public static function confirmPurchase(PurchaseOrder $po, User $user): PurchaseOrder
    {
        if ($po->status !== PurchaseOrder::STATUS_DRAFT) {
            throw new InvalidTransition("Only draft orders can be confirmed (status: {$po->status}).");
        }
        if (! $po->lines()->exists()) {
            throw new InvalidTransition('Cannot confirm an order without lines.');
        }

        // Hierarchical validation: large orders confirmed by non-admins wait
        // for an admin. Admins' own confirmations are auto-approved.
        if ((float) $po->total_amount >= self::approvalThreshold() && ! $user->isAdmin()) {
            $po->update(['status' => PurchaseOrder::STATUS_PENDING_APPROVAL]);
        } else {
            $po->update([
                'status' => PurchaseOrder::STATUS_CONFIRMED,
                'approved_by' => $user->isAdmin() ? $user->id : null,
                'approved_at' => $user->isAdmin() ? now() : null,
            ]);
        }

        return $po;
    }

    public static function approvePurchase(PurchaseOrder $po, User $admin): PurchaseOrder
    {
        if ($po->status !== PurchaseOrder::STATUS_PENDING_APPROVAL) {
            throw new InvalidTransition("Only orders pending approval can be approved (status: {$po->status}).");
        }
        $po->update([
            'status' => PurchaseOrder::STATUS_CONFIRMED,
            'approved_by' => $admin->id,
            'approved_at' => now(),
        ]);

        return $po;
    }

    public static function rejectPurchase(PurchaseOrder $po): PurchaseOrder
    {
        if ($po->status !== PurchaseOrder::STATUS_PENDING_APPROVAL) {
            throw new InvalidTransition("Only orders pending approval can be rejected (status: {$po->status}).");
        }
        $po->update(['status' => PurchaseOrder::STATUS_DRAFT]);

        return $po;
    }

    /**
     * Receive goods, in full or in part.
     *
     * `$receiveLines` maps a purchase-order-line id to the quantity arriving
     * now; anything omitted receives nothing. Pass null to receive all that is
     * still outstanding (the simple "receive the lot" case). The order becomes
     * "received" once every line is complete, otherwise "partial".
     *
     * @param  array<int,int|float>|null  $receiveLines  [line_id => qty]
     */
    public static function receivePurchase(PurchaseOrder $po, User $user, ?array $receiveLines = null, ?int $warehouseId = null): PurchaseOrder
    {
        if (! in_array($po->status, [PurchaseOrder::STATUS_CONFIRMED, PurchaseOrder::STATUS_PARTIAL], true)) {
            throw new InvalidTransition("Only confirmed or partially received orders can be received (status: {$po->status}).");
        }

        return DB::transaction(function () use ($po, $user, $receiveLines, $warehouseId) {
            $po->load('lines');
            $warehouse = $warehouseId ? \App\Models\Warehouse::findOrFail($warehouseId) : \App\Models\Warehouse::defaultWarehouse();
            $landing = StockRouteService::landing($warehouse);
            $arrived = [];
            $receivedValue = 0.0;
            $receivedVat = 0.0;

            foreach ($po->lines as $line) {
                $remaining = $line->remaining();
                if ($remaining <= 0) {
                    continue;
                }
                // Take the requested amount (capped at what's outstanding), or
                // the whole remainder when no per-line amounts were given.
                $requested = $receiveLines !== null ? (float) ($receiveLines[$line->id] ?? 0) : $remaining;
                $qty = min(max(0.0, $requested), $remaining);
                if ($qty <= 0) {
                    continue;
                }

                // Blend this receipt's cost into the average BEFORE stock rises.
                // Stock is valued HT: the TVA is recovered, it is not a cost.
                $rate = (float) $line->tax_rate;
                $unitHt = (float) $line->unit_price * 100 / (100 + $rate);
                if ($product = \App\Models\Product::find($line->product_id)) {
                    \App\Services\InventoryValuationService::registerReceipt($product, $qty, $unitHt);
                }
                StockService::recordMovement(
                    productId: $line->product_id,
                    movementType: StockMovement::TYPE_IN,
                    quantity: $qty,
                    user: $user,
                    reason: "Goods receipt {$po->number}",
                    referenceType: 'purchase',
                    referenceId: $po->id,
                    warehouseId: $landing->id,
                );
                $arrived[] = ['product_id' => $line->product_id, 'purchase_order_line_id' => $line->id, 'quantity' => $qty];
                $line->update(['received_qty' => round((float) $line->received_qty + $qty, 3)]);
                $value = round($qty * (float) $line->unit_price, Money::SCALE);
                $receivedValue += $value;
                $receivedVat += $rate > 0 ? round($value * $rate / (100 + $rate), Money::SCALE) : 0.0;
            }

            if ($receivedValue <= 0) {
                throw new InvalidTransition('Nothing was received — enter a quantity for at least one line.');
            }

            $po->load('lines');
            $fullyReceived = $po->lines->every(fn ($l) => $l->remaining() <= 0.0005);
            $po->update([
                'status' => $fullyReceived ? PurchaseOrder::STATUS_RECEIVED : PurchaseOrder::STATUS_PARTIAL,
                'received_date' => $fullyReceived ? now()->toDateString() : $po->received_date,
            ]);

            // Post only the value that arrived now — Dr Inventory / Cr AP —
            // in the same transaction as the stock movement.
            AccountingService::postPurchaseReceived($po->refresh(), $user, round($receivedValue, Money::SCALE), round($receivedVat, Money::SCALE));
            // Goods to check or to put away, when the warehouse receives in several steps.
            StockRouteService::received($po, $warehouse, $arrived);

            return $po;
        });
    }

    /** Stop waiting for the rest of a partly received order. */
    public static function closePurchase(PurchaseOrder $po): PurchaseOrder
    {
        return DB::transaction(function () use ($po) {
            $po = PurchaseOrder::lockForUpdate()->findOrFail($po->id)->load('lines');
            if ($po->status !== PurchaseOrder::STATUS_PARTIAL) {
                throw new InvalidTransition("Only partially received orders can be closed (status: {$po->status}).");
            }
            foreach ($po->lines as $line) {
                $line->update(['closed_qty' => round((float) $line->closed_qty + $line->remaining(), 3)]);
            }
            $po->status = PurchaseOrder::STATUS_RECEIVED;
            $po->received_date = now()->toDateString();
            $po->recomputeTotal();

            return $po;
        });
    }

    public static function cancelPurchase(PurchaseOrder $po): PurchaseOrder
    {
        $cancellable = [
            PurchaseOrder::STATUS_DRAFT,
            PurchaseOrder::STATUS_PENDING_APPROVAL,
            PurchaseOrder::STATUS_CONFIRMED,
        ];
        if (! in_array($po->status, $cancellable, true)) {
            throw new InvalidTransition("Cannot cancel a {$po->status} order.");
        }
        $po->update(['status' => PurchaseOrder::STATUS_CANCELLED]);

        return $po;
    }

    // ---------- sales ----------

    public static function confirmSale(Sale $sale, User $user, bool $overrideCredit = false, string $overrideReason = '', bool $staged = false): Sale
    {
        if ($sale->status !== Sale::STATUS_DRAFT) {
            throw new InvalidTransition("Only draft sales can be confirmed (status: {$sale->status}).");
        }
        if (! $sale->lines()->exists()) {
            throw new InvalidTransition('Cannot confirm a sale without lines.');
        }
        // A quote signed online becomes a sale on the day it is confirmed: its own
        // date may lie in a month already declared. The signed copy keeps that date.
        if ($sale->quoteResponse?->decision === \App\Models\QuoteResponse::ACCEPTED) {
            $sale->sale_date = now('Africa/Tunis')->toDateString();
        }
        TaxDeclarationService::assertOpen($sale->sale_date?->toDateString(), 'a sale');
        // Credit control: limit, hold, arrears, doubtful customer.
        CustomerCreditService::assertCanSell($sale->load('lines', 'customer'), $user, $overrideCredit, $overrideReason);

        // A warehouse that picks or packs prepares every sale before it leaves.
        $prepared = \App\Models\Warehouse::defaultWarehouse()->delivery_steps > 1;
        $auto = $prepared && ! $staged;
        $staged = $staged || $prepared;

        return DB::transaction(function () use ($sale, $user, $staged, $auto) {
            // Staged delivery: the goods stay in stock until their shipment leaves.
            $sale->staged_delivery = $staged;
            foreach ($staged ? [] : $sale->lines as $line) {
                StockService::recordMovement(
                    productId: $line->product_id,
                    movementType: StockMovement::TYPE_OUT,
                    quantity: $line->quantity,
                    user: $user,
                    reason: "Sale {$sale->number}",
                    referenceType: 'sale',
                    referenceId: $sale->id,
                );
            }
            // Suspension / exemption of TVA, from the customer's visa or attestation.
            $sale->load('lines', 'customer');
            SaleVatRegimeService::apply($sale);
            // Timbre fiscal: fixed when the sale becomes an invoice, added on top of the lines.
            $sale->load('lines', 'customer');
            $sale->stamp_duty = TaxStampService::forSale($sale);
            $sale->status = Sale::STATUS_CONFIRMED;
            $sale->recomputeTotal();

            // Dr Receivable / Cr Revenue (+ Cr Stamp duty), plus Dr COGS / Cr Inventory.
            AccountingService::postSaleConfirmed($sale->load('lines.product'), $user);
            if ($auto) {
                ShippingService::create($sale->id, null, '', (string) ($sale->customer?->address ?? ''), $user);
            }

            return $sale;
        });
    }

    public static function cancelSale(Sale $sale, User $user): Sale
    {
        if ($sale->status === Sale::STATUS_CANCELLED) {
            throw new InvalidTransition('Sale is already cancelled.');
        }
        if ($sale->status === Sale::STATUS_CONFIRMED) {
            TaxDeclarationService::assertOpen($sale->sale_date?->toDateString(), 'a sale');
        }

        return DB::transaction(function () use ($sale, $user) {
            if ($sale->staged_delivery) {
                // Locked, so no shipment leaves while the sale is being cancelled.
                Sale::lockForUpdate()->find($sale->id);
                if ($sale->lines()->where(fn ($q) => $q->where('delivered_qty', '>', 0)->orWhere('closed_qty', '>', 0))->exists()) {
                    throw new InvalidTransition('Goods already left for this sale: cancel its shipments first, or record a return if they were delivered.');
                }
                StockRouteService::dropPending($sale, $user);
            }
            if ($sale->status === Sale::STATUS_CONFIRMED && ! $sale->staged_delivery) {
                foreach ($sale->lines as $line) {
                    StockService::recordMovement(
                        productId: $line->product_id,
                        movementType: StockMovement::TYPE_IN,
                        quantity: $line->quantity,
                        user: $user,
                        reason: "Cancellation of {$sale->number}",
                        referenceType: 'sale',
                        referenceId: $sale->id,
                    );
                }
            }
            // A cancelled sale posts a mirror-image entry; the ledger is
            // append-only, exactly like the stock ledger.
            if ($sale->status === Sale::STATUS_CONFIRMED) {
                AccountingService::reverseSale($sale, $user);
            }
            $sale->update(['status' => Sale::STATUS_CANCELLED]);

            return $sale;
        });
    }

    public static function generateInvoice(Sale $sale): Invoice
    {
        if ($sale->status !== Sale::STATUS_CONFIRMED) {
            throw new InvalidTransition('Invoices can only be generated for confirmed sales.');
        }
        if ($sale->invoice) {
            return $sale->invoice;
        }

        return Invoice::create([
            'number' => self::nextNumber('INV', Invoice::class),
            'sale_id' => $sale->id,
        ])->refresh();
    }
}
