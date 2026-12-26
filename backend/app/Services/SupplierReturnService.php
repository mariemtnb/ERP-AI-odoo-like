<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\Journal;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnLine;
use App\Models\User;
use App\Models\VendorBill;
use App\Models\Warehouse;
use App\Support\AccountMap;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Goods sent back to a supplier. They leave the stock at their purchase cost
 * and are no longer owed.
 *
 * Before the bill: the order is corrected, and waits for a replacement or not.
 * After the bill: the return is a credit on it — less to pay, and less TVA to
 * deduct in the month of the return.
 */
class SupplierReturnService
{
    /** @param  array{lines:array<int,float>, return_date:string, reason:string, credit_ref?:?string, replacement?:bool, warehouse?:?int}  $data  lines: [order line id => quantity] */
    public static function create(PurchaseOrder $order, array $data, User $user): SupplierReturn
    {
        TaxDeclarationService::assertOpen($data['return_date'], 'a return to a supplier');

        return DB::transaction(function () use ($order, $data, $user) {
            $po = PurchaseOrder::lockForUpdate()->findOrFail($order->id)->load('lines.product');
            $bill = VendorBill::where('purchase_order_id', $po->id)->where('status', '!=', VendorBill::STATUS_CANCELLED)->lockForUpdate()->orderByDesc('id')->first();
            if ($bill?->isForeign()) {
                throw new InvalidTransition('An import is corrected in its import file, not with a return.');
            }
            $replacement = ! $bill && ($data['replacement'] ?? false);
            $warehouse = ! empty($data['warehouse']) ? Warehouse::findOrFail($data['warehouse']) : Warehouse::defaultWarehouse();
            $return = SupplierReturn::create([
                'number' => DocumentService::nextNumber('RF', SupplierReturn::class), 'purchase_order_id' => $po->id, 'supplier_id' => $po->supplier_id,
                'vendor_bill_id' => $bill?->id, 'warehouse_id' => $warehouse->id, 'return_date' => $data['return_date'], 'reason' => $data['reason'],
                'credit_ref' => (string) ($data['credit_ref'] ?? ''), 'replacement' => $replacement, 'total_amount' => 0, 'vat_amount' => 0, 'created_by' => $user->id,
            ]);
            $label = "Retour fournisseur {$return->number} — {$po->number}";

            [$total, $vat] = [0.0, 0.0];
            foreach ($data['lines'] as $lineId => $qty) {
                $qty = round((float) $qty, 3);
                if ($qty <= 0) {
                    continue;
                }
                $line = $po->lines->firstWhere('id', $lineId) ?? throw new InvalidTransition('This line is not on the order.');
                $max = round((float) $line->received_qty - (float) $line->returned_qty, 3);
                if ($qty > $max + 0.0005) {
                    throw new InvalidTransition("{$line->product?->name}: only {$max} can be sent back.");
                }
                $rate = (float) $line->tax_rate;
                $row = SupplierReturnLine::create(['supplier_return_id' => $return->id, 'purchase_order_line_id' => $line->id, 'product_id' => $line->product_id,
                    'quantity' => $qty, 'unit_price' => $line->unit_price, 'tax_rate' => $rate]);
                InventoryValuationService::registerReturn(Product::lockForUpdate()->findOrFail($line->product_id), $qty, (float) $line->unit_price * 100 / (100 + $rate));
                StockService::recordMovement(productId: $line->product_id, movementType: StockMovement::TYPE_OUT, quantity: $qty, user: $user,
                    reason: mb_substr($label, 0, 255), referenceType: 'purchase_return', referenceId: $po->id, warehouseId: $warehouse->id);
                $total += $row->subtotal();
                $vat += $row->vatAmount();
                if ($bill) {
                    $line->update(['returned_qty' => round((float) $line->returned_qty + $qty, 3)]);
                } else {
                    $line->update(['received_qty' => max(0, round((float) $line->received_qty - $qty, 3))]
                        + ($replacement ? [] : ['closed_qty' => round((float) $line->closed_qty + $qty, 3)]));
                }
            }
            [$total, $vat] = [round($total, Money::SCALE), round($vat, Money::SCALE)];
            if (! $return->lines()->exists()) {
                throw new InvalidTransition('Enter a quantity to send back for at least one line.');
            }
            $return->update(['total_amount' => $total, 'vat_amount' => $vat]);
            if ($total > 0) {
                $entry = [
                    ['account' => AccountMap::code('payable'), 'debit' => $total, 'label' => $label],
                    ['account' => AccountMap::code('inventory'), 'credit' => round($total - $vat, Money::SCALE), 'label' => $label],
                ];
                if ($vat > 0) {
                    $entry[] = ['account' => AccountMap::code('vat_deductible'), 'credit' => $vat, 'label' => $label];
                }
                AccountingService::post(lines: $entry, user: $user, memo: $label, referenceType: 'purchase_return', referenceId: $po->id,
                    date: $data['return_date'], journalCode: Journal::PURCHASE);
            }

            $bill ? $bill->settleIfPaid() : self::correctOrder($po->load('lines'));

            return $return->refresh()->load(SupplierReturn::WITH);
        });
    }

    /** What the order became, once goods that were never billed have gone back. */
    private static function correctOrder(PurchaseOrder $po): void
    {
        $waiting = $po->lines->contains(fn ($l) => $l->remaining() > 0.0005);
        $kept = $po->lines->contains(fn ($l) => (float) $l->received_qty > 0);
        $po->status = match (true) {
            $waiting && $kept => PurchaseOrder::STATUS_PARTIAL,
            $waiting => PurchaseOrder::STATUS_CONFIRMED,
            $kept => PurchaseOrder::STATUS_RECEIVED,
            default => PurchaseOrder::STATUS_CANCELLED, // everything went back and nothing is expected
        };
        if ($waiting) {
            $po->received_date = null;
        }
        $po->recomputeTotal();
    }
}
