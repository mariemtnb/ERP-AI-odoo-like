<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\BankAccount;
use App\Models\ImportFile;
use App\Models\ImportFileCharge;
use App\Models\Journal;
use App\Models\Payment;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\VendorBill;
use App\Models\VendorBillLine;
use App\Support\AccountMap;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Imports: gives received goods their landed cost.
 *
 * The purchase order was received at an estimated price in dinars. Validating
 * its import file:
 *  1. replaces that estimate by the foreign invoice at the customs exchange rate;
 *  2. adds customs duties (by value) and the approach costs (by value, weight
 *     or quantity) to the average cost;
 *  3. books the TVA paid at customs as deductible and the income-tax advance
 *     as a credit on the IS;
 *  4. creates the supplier bills: the foreign one in its currency, and one per
 *     approach cost.
 * The share of units already sold goes to the cost of goods sold instead of
 * the stock, since those units are no longer there to carry it.
 */
class ImportFileService
{
    private static function r(float $n): float
    {
        return round($n, Money::SCALE);
    }

    // ---------------------------------------------------------------- draft

    /** Create or update a draft with its lines and charges. */
    public static function save(?ImportFile $file, array $data, User $user): ImportFile
    {
        if ($file && $file->status !== ImportFile::STATUS_DRAFT) {
            throw new InvalidTransition('A validated import file can no longer change.');
        }

        return DB::transaction(function () use ($file, $data, $user) {
            $lines = $data['lines'];
            $charges = $data['charges'] ?? [];
            unset($data['lines'], $data['charges']);

            if (! $file) {
                $po = PurchaseOrder::with('lines')->findOrFail($data['purchase_order_id']);
                self::assertUsable($po);
                $file = ImportFile::create($data + [
                    'number' => DocumentService::nextNumber('IMP', ImportFile::class),
                    'created_by' => $user->id,
                ]);
            } else {
                unset($data['purchase_order_id']);
                $file->update($data);
                $po = $file->purchaseOrder()->with('lines')->first();
            }

            $given = collect($lines)->keyBy('purchase_order_line_id');
            $expected = $po->lines->pluck('id');
            if ($given->count() !== $expected->count() || $expected->diff($given->keys())->isNotEmpty()) {
                throw new InvalidTransition('Give the foreign price of every line of the purchase order.');
            }
            $file->lines()->delete();
            foreach ($given as $l) {
                $file->lines()->create($l);
            }
            $file->charges()->delete();
            foreach ($charges as $c) {
                $file->charges()->create($c);
            }

            return $file->refresh();
        });
    }

    private static function assertUsable(PurchaseOrder $po): void
    {
        if ($po->status !== PurchaseOrder::STATUS_RECEIVED) {
            throw new InvalidTransition('Receive the whole purchase order before opening its import file.');
        }
        self::assertNoBill($po->id);
        if (ImportFile::where('purchase_order_id', $po->id)->exists()) {
            throw new InvalidTransition('This order already has an import file.');
        }
    }

    private static function assertNoBill(int $poId): void
    {
        if (VendorBill::where('purchase_order_id', $poId)->exists()) {
            throw new InvalidTransition('This order already has a supplier bill: the import file creates the bill itself.');
        }
    }

    // ---------------------------------------------------------------- compute

    /** Spread an amount in proportion to weights; the last weighted key takes the rounding. */
    public static function spread(float $amount, array $weights): array
    {
        if (abs($amount) < Money::EPSILON) {
            return array_map(fn () => 0.0, $weights);
        }
        $total = array_sum($weights);
        if ($total <= 0) {
            throw new InvalidTransition('A cost cannot be spread: enter the weights or quantities it is spread by.');
        }
        $last = array_key_last(array_filter($weights, fn ($w) => $w > 0));
        $left = $amount;
        $out = [];
        foreach ($weights as $k => $w) {
            $out[$k] = $k === $last ? 0.0 : self::r($amount * $w / $total);
            $left -= $out[$k];
        }
        $out[$last] = self::r($left);

        return $out;
    }

    /**
     * Landed cost of each line. A cost that cannot be spread is reported in
     * `error` rather than thrown, so a draft can still be displayed.
     */
    public static function compute(ImportFile $file): array
    {
        $file->loadMissing('lines.purchaseOrderLine.product', 'charges.supplier');
        $value = $weight = $quantity = [];
        foreach ($file->lines as $l) {
            $qty = (float) $l->purchaseOrderLine->received_qty;
            $quantity[$l->id] = $qty;
            $weight[$l->id] = $l->weight;
            $value[$l->id] = self::r($qty * $l->foreign_unit_price * $file->exchange_rate);
        }
        $bases = compact('value', 'weight', 'quantity');

        $error = null;
        $duties = $charges = array_map(fn () => 0.0, $value);
        $perCharge = [];
        try {
            $duties = self::spread(self::r($file->customs_duties + $file->other_taxes), $value);
            foreach ($file->charges as $c) {
                $perCharge[$c->id] = self::spread($c->amount_ht, $bases[$c->basis]);
                foreach ($perCharge[$c->id] as $k => $v) {
                    $charges[$k] = self::r($charges[$k] + $v);
                }
            }
        } catch (InvalidTransition $e) {
            $error = $e->getMessage();
        }

        $rows = [];
        $foreign = 0.0;
        foreach ($file->lines as $l) {
            $pl = $l->purchaseOrderLine;
            $qty = $quantity[$l->id];
            $cost = self::r($value[$l->id] + $duties[$l->id] + $charges[$l->id]);
            $foreign += $qty * $l->foreign_unit_price;
            $rows[] = [
                'id' => $l->id,
                'purchase_order_line_id' => $pl->id,
                'product_id' => $pl->product_id,
                'product_name' => $pl->product?->name,
                'quantity' => $qty,
                'foreign_unit_price' => $l->foreign_unit_price,
                'weight' => $l->weight,
                'goods' => $value[$l->id],
                'duties' => $duties[$l->id],
                'charges' => $charges[$l->id],
                'landed_total' => $cost,
                'landed_unit_cost' => $qty > 0 ? round($cost / $qty, 4) : 0.0,
                'order_unit_cost' => round((float) $pl->unit_price * 100 / (100 + (float) $pl->tax_rate), 4),
            ];
        }

        return [
            'lines' => $rows,
            'per_charge' => $perCharge,
            'foreign_total' => self::r($foreign),
            'goods_total' => self::r(array_sum($value)),
            'duties_total' => self::r(array_sum($duties)),
            'charges_total' => self::r(array_sum($charges)),
            'landed_total' => self::r(array_sum(array_column($rows, 'landed_total'))),
            'charges_vat' => self::r((float) $file->charges->sum(fn ($c) => $c->vat())),
            // The typed TVA over its base: a check against typing errors.
            'vat_effective_rate' => $file->vat_base > 0 ? round($file->vat_amount / $file->vat_base * 100, 2) : null,
            'error' => $error,
        ];
    }

    // ---------------------------------------------------------------- validate

    public static function validate(ImportFile $file, User $user): ImportFile
    {
        return DB::transaction(function () use ($file, $user) {
            $file = ImportFile::lockForUpdate()->findOrFail($file->id);
            self::assertReady($file);
            $file->load('charges', 'lines.purchaseOrderLine.product', 'purchaseOrder.lines');
            $date = $file->declaration_date->toDateString();
            TaxDeclarationService::assertOpen($date, 'a customs declaration');
            foreach ($file->charges as $c) {
                TaxDeclarationService::assertOpen($c->invoice_date->toDateString(), 'an approach cost');
            }

            $calc = self::compute($file);
            if ($calc['error']) {
                throw new InvalidTransition($calc['error']);
            }
            if ($calc['goods_total'] <= 0) {
                throw new InvalidTransition('The foreign invoice total must be greater than zero.');
            }

            $rows = collect($calc['lines'])->keyBy('id');
            $po = $file->purchaseOrder;

            // Share of each product still in stock: it carries the correction, the rest was already sold.
            $kept = [];
            foreach ($rows->groupBy('product_id') as $productId => $group) {
                $onHand = max(0.0, (float) Product::lockForUpdate()->findOrFail($productId)->quantity_in_stock);
                $kept[$productId] = min(1.0, $onHand / max((float) $group->sum('quantity'), 0.0001));
            }
            $toStock = [];   // product => value added to its stock
            // Cost lines of an amount per line: stock for what is on hand, cost of goods sold for the rest.
            $costs = function (array $perLine, string $label) use ($rows, $kept, &$toStock): array {
                $stock = 0.0;
                foreach ($perLine as $id => $amount) {
                    $p = $rows[$id]['product_id'];
                    $part = self::r($amount * $kept[$p]);
                    $toStock[$p] = ($toStock[$p] ?? 0.0) + $part;
                    $stock += $part;
                }

                return [
                    self::line('inventory', $stock, $label),
                    self::line('cogs', array_sum($perLine) - self::r($stock), $label),
                ];
            };

            // 1. The foreign invoice at the customs rate replaces the order's estimate.
            $booked = self::bookedByReceipt($po);
            $weights = $rows->map(fn ($r) => $r['quantity'] * $r['order_unit_cost'])->all();
            $estimate = self::spread($booked['inventory'], array_sum($weights) > 0 ? $weights : $rows->map(fn ($r) => $r['quantity'])->all());
            $delta = $rows->map(fn ($r, $id) => self::r($r['goods'] - $estimate[$id]))->all();
            $label = "Import {$file->number} — {$file->currency_code} au cours {$file->exchange_rate}";
            self::post($file, $user, $date, $label, array_merge($costs($delta, $label), [
                // An import carries no supplier TVA: undo any the order's receipt booked.
                self::line('vat_deductible', -$booked['vat'], $label),
                self::line('payable', $booked['payable'] - $calc['goods_total'], $label),
            ]), ['supplier', (int) $po->supplier_id]);

            // 2 and 3. Customs: duties into the cost, TVA and income-tax advance recoverable.
            $label = "Douane {$file->declaration_number} — {$file->number}";
            self::post($file, $user, $date, $label, array_merge($costs($rows->map(fn ($r) => $r['duties'])->all(), $label), [
                self::line('vat_deductible', $file->vat_amount, $label),
                self::line('withholding_receivable', $file->income_tax_advance, $label),
                self::line('customs_payable', -$file->customsTotal(), $label),
            ]));

            // 4. Supplier bills: the goods in their currency, then each approach cost.
            $bill = self::bill($file, (int) $po->supplier_id, $file->invoice_date->toDateString(), $file->invoice_ref, $calc['goods_total'], $user, [
                'purchase_order_id' => $po->id,
                'currency_code' => $file->currency_code,
                'exchange_rate' => $file->exchange_rate,
                'foreign_total' => $calc['foreign_total'],
            ]);
            foreach ($rows as $row) {
                VendorBillLine::create([
                    'vendor_bill_id' => $bill->id, 'product_id' => $row['product_id'], 'quantity' => $row['quantity'],
                    'unit_price' => self::r($row['foreign_unit_price'] * $file->exchange_rate), 'tax_rate' => 0,
                ]);
            }
            foreach ($file->charges as $c) {
                $ttc = self::r($c->amount_ht + $c->vat());
                $label = ImportFileCharge::LABELS[$c->kind]." — {$file->number}";
                $day = $c->invoice_date->toDateString();
                self::post($file, $user, $day, $label, array_merge($costs($calc['per_charge'][$c->id], $label), [
                    self::line('vat_deductible', $c->vat(), $label),
                    self::line('payable', -$ttc, $label),
                ]), ['supplier', $c->supplier_id]);
                $b = self::bill($file, $c->supplier_id, $day, $c->invoice_ref, $ttc, $user);
                VendorBillLine::create([
                    'vendor_bill_id' => $b->id, 'product_id' => null, 'description' => $label,
                    'quantity' => 1, 'unit_price' => $ttc, 'tax_rate' => $c->tax_rate,
                ]);
            }

            self::raiseAverageCosts($toStock);
            foreach ($file->lines as $l) {
                $l->update(['landed_unit_cost' => $rows[$l->id]['landed_unit_cost']]);
            }
            $file->update(['status' => ImportFile::STATUS_VALIDATED, 'validated_at' => now(), 'validated_by' => $user->id]);

            return $file->refresh();
        });
    }

    private static function assertReady(ImportFile $file): void
    {
        if ($file->status !== ImportFile::STATUS_DRAFT) {
            throw new InvalidTransition('This import file is already validated.');
        }
        if ($file->declaration_number === '' || ! $file->declaration_date || ! $file->invoice_date) {
            throw new InvalidTransition('Enter the customs declaration number and date, and the supplier invoice date.');
        }
        if ($file->declaration_date->isAfter(now()) || $file->invoice_date->isAfter(now())) {
            throw new InvalidTransition('The declaration and invoice dates cannot be in the future.');
        }
        self::assertNoBill($file->purchase_order_id);
    }

    /** The stock on hand absorbs its share into the average cost. */
    private static function raiseAverageCosts(array $toStock): void
    {
        foreach ($toStock as $productId => $amount) {
            $product = Product::findOrFail($productId);
            $onHand = (float) $product->quantity_in_stock;
            if ($onHand <= 0 || abs($amount) < Money::EPSILON) {
                continue;
            }
            $avg = InventoryValuationService::unitCost($product) + $amount / $onHand;
            if ($avg < 0) {
                throw new InvalidTransition("The cost of {$product->name} would become negative: check the foreign price and the rate.");
            }
            $product->update(['avg_cost' => round($avg, 4)]);
        }
    }

    /** A signed ledger line: positive on the debit, negative on the credit, null when nil. */
    private static function line(string $key, float $amount, string $label): ?array
    {
        $amount = self::r($amount);
        if (abs($amount) < Money::EPSILON) {
            return null;
        }

        return ['account' => AccountMap::code($key), $amount > 0 ? 'debit' : 'credit' => abs($amount), 'label' => $label];
    }

    private static function post(ImportFile $file, User $user, string $date, string $memo, array $lines, ?array $partner = null): void
    {
        $lines = array_values(array_filter($lines));
        if ($lines === []) {
            return;   // nothing to correct
        }
        AccountingService::post(
            lines: $lines, user: $user, memo: $memo, referenceType: 'import_file', referenceId: $file->id,
            date: $date, journalCode: Journal::PURCHASE, partner: $partner,
        );
    }

    /** Validating the file is the manager's approval of its bills. */
    private static function bill(ImportFile $file, int $supplierId, string $date, string $ref, float $total, User $user, array $extra = []): VendorBill
    {
        return VendorBill::create($extra + [
            'number' => DocumentService::nextNumber('VB', VendorBill::class),
            'supplier_id' => $supplierId, 'import_file_id' => $file->id, 'bill_date' => $date, 'supplier_ref' => $ref,
            'total_amount' => $total, 'status' => VendorBill::STATUS_APPROVED,
            'approved_by' => $user->id, 'approved_at' => now(), 'created_by' => $user->id,
        ]);
    }

    /** What the goods receipts of an order actually posted. */
    private static function bookedByReceipt(PurchaseOrder $po): array
    {
        $sum = fn (string $key) => self::r((float) DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('journal_entries.reference_type', 'purchase')->where('journal_entries.reference_id', $po->id)
            ->where('journal_entries.memo', "Goods receipt {$po->number}")   // not payments made against the order
            ->where('accounts.code', AccountMap::code($key))
            ->sum(DB::raw('journal_entry_lines.debit - journal_entry_lines.credit')));

        return ['inventory' => $sum('inventory'), 'vat' => $sum('vat_deductible'), 'payable' => -$sum('payable')];
    }

    // ---------------------------------------------------------------- customs payment

    /** Pay customs: Dr droits de douane à payer / Cr cash or bank. */
    public static function payCustoms(ImportFile $file, array $data, User $user): ImportFile
    {
        return DB::transaction(function () use ($file, $data, $user) {
            $file = ImportFile::lockForUpdate()->findOrFail($file->id);
            if ($file->status !== ImportFile::STATUS_VALIDATED) {
                throw new InvalidTransition('Validate the import file before paying customs.');
            }
            if ($file->customs_paid_at) {
                throw new InvalidTransition('Customs are already paid for this file.');
            }
            $total = $file->customsTotal();
            if ($total <= 0) {
                throw new InvalidTransition('Nothing is owed to customs on this file.');
            }
            $cash = $data['payment_method'] === Payment::METHOD_CASH;
            $account = $cash ? null : BankAccount::find($data['bank_account_id'] ?? 0);
            if (! $cash && ! $account) {
                throw new InvalidTransition('A bank transfer needs a bank account.');
            }
            $receipt = $data['receipt'] ?? '';
            $label = "Douane {$file->declaration_number} — {$file->number}".($receipt !== '' ? " — quittance {$receipt}" : '');
            $treasury = $cash ? AccountMap::code('cash') : ($account->glAccount?->code ?? AccountMap::code('bank'));
            $entry = AccountingService::post(
                lines: [
                    ['account' => AccountMap::code('customs_payable'), 'debit' => $total, 'label' => $label],
                    ['account' => $treasury, 'credit' => $total, 'label' => $label],
                ],
                user: $user, memo: $label, referenceType: 'import_file', referenceId: $file->id,
                date: $data['paid_at'], journalCode: $cash ? Journal::CASH : Journal::BANK,
            );
            $account?->update(['current_balance' => self::r((float) $account->current_balance - $total)]);
            $file->update(['customs_paid_at' => $data['paid_at'], 'customs_receipt' => $receipt, 'customs_payment_entry_id' => $entry->id]);

            return $file->refresh();
        });
    }

    // ---------------------------------------------------------------- tax figures

    /** TVA paid at customs in a period, by declaration date. */
    public static function vatForPeriod(string $from, string $to): array
    {
        $files = ImportFile::where('status', ImportFile::STATUS_VALIDATED)->whereBetween('declaration_date', [$from, $to])->get();

        return ['count' => $files->count(), 'base' => self::r((float) $files->sum('vat_base')), 'vat' => self::r((float) $files->sum('vat_amount'))];
    }

    /** Income-tax advances paid at customs in a period, imputed on the IS. */
    public static function incomeTaxAdvances(string $from, string $to): float
    {
        return self::r((float) ImportFile::where('status', ImportFile::STATUS_VALIDATED)
            ->whereBetween('declaration_date', [$from, $to])->sum('income_tax_advance'));
    }
}
