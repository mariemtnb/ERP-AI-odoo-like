<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\PosOrder;
use App\Models\VendorBill;
use App\Support\Money;

/**
 * Cash payments from 5 000 TND (settings).
 *
 * Since the finance law for 2026 removed the ban, such payments are allowed,
 * but (finance law 2023 / CDPF as reported):
 *  - an expense paid in cash from the limit is only deductible against a fine
 *    of 20 % of the amount, at least 2 000 TND;
 *  - a seller paid in cash from the limit who does not identify the client
 *    owes a penalty of 8 % of the amount.
 *
 * Large cash receipts therefore need an identified client: a customer with a
 * tax identifier, or the payer's ID typed in. A manager may record one
 * without, knowingly — it is then flagged with the penalty at risk.
 */
class CashPaymentService
{
    public static function limit(): float
    {
        return (float) (CompanyProfile::current()->cash_limit ?: 5000);
    }

    public static function fine(float $amount): float
    {
        $p = CompanyProfile::current();

        return round(max((float) $p->cash_fine_minimum, $amount * (float) $p->cash_fine_rate / 100), Money::SCALE);
    }

    public static function identityPenalty(float $amount): float
    {
        return round($amount * (float) CompanyProfile::current()->cash_identity_penalty_rate / 100, Money::SCALE);
    }

    private static function identified(?Customer $c, ?string $identity): bool
    {
        return trim((string) $identity) !== '' || trim((string) $c?->tax_id) !== '';
    }

    /**
     * Check a cash receipt before it is recorded.
     *
     * @throws InvalidTransition when it reaches the limit and nobody is identified (unless overridden)
     */
    public static function assertIdentified(float $cash, ?int $customerId, ?string $identity, bool $override): void
    {
        if ($cash + Money::EPSILON < self::limit() || $override) {
            return;
        }
        if (! self::identified($customerId ? Customer::find($customerId) : null, $identity)) {
            throw new InvalidTransition(sprintf(
                'Cash received from %s TND needs the client identified: choose a customer with a tax identifier or type the payer\'s ID (CIN, passport). Recording it anyway risks a penalty of %s TND.',
                number_format(self::limit(), 0, ',', ' '), number_format(self::identityPenalty($cash), Money::SCALE, ',', ' ')));
        }
    }

    /** Is an outgoing cash payment caught by the limit (itself, or the bill it settles)? */
    private static function supplierCaught(Payment $p): bool
    {
        $gross = (float) $p->amount + (float) $p->withholding_amount;
        if ($gross + Money::EPSILON >= self::limit()) {
            return true;
        }
        if ($p->reference_type === 'vendor_bill' && ($b = VendorBill::find($p->reference_id))) {
            return (float) $b->total_amount + Money::EPSILON >= self::limit();
        }

        return false;
    }

    /** Every cash payment of a year caught by the limit, both ways. */
    public static function listing(int $year): array
    {
        $from = "{$year}-01-01";
        $to = "{$year}-12-31";

        $suppliers = Payment::with('supplier')->where('direction', Payment::DIRECTION_OUT)->where('method', Payment::METHOD_CASH)
            ->whereBetween('payment_date', [$from, $to])->orderBy('payment_date')->get()
            ->filter(fn ($p) => self::supplierCaught($p))
            ->map(fn (Payment $p) => [
                'payment_id' => $p->id, 'number' => $p->number, 'date' => $p->payment_date?->format('Y-m-d'),
                'party' => $p->supplier?->name, 'amount' => round((float) $p->amount, Money::SCALE),
                'fine' => self::fine((float) $p->amount),
            ])->values();

        $receipts = Payment::with('customer')->where('direction', Payment::DIRECTION_IN)->where('method', Payment::METHOD_CASH)
            ->whereBetween('payment_date', [$from, $to])->orderBy('payment_date')->get()
            ->filter(fn ($p) => (float) $p->amount + Money::EPSILON >= self::limit())
            ->map(fn (Payment $p) => self::receiptRow('payment', $p->id, $p->number, $p->payment_date?->format('Y-m-d'), $p->customer,
                (float) $p->amount, $p->payer_name, $p->payer_identity))->values();

        $pos = PosOrder::with(['customer', 'payments'])->whereBetween('created_at', ["{$from} 00:00:00", "{$to} 23:59:59"])->get()
            ->map(fn ($o) => [$o, round((float) $o->payments->where('method', 'cash')->sum('amount') - (float) $o->change_due, Money::SCALE)])
            ->filter(fn ($x) => $x[1] + Money::EPSILON >= self::limit())
            ->map(fn ($x) => self::receiptRow('pos', $x[0]->id, $x[0]->number, $x[0]->created_at?->format('Y-m-d'), $x[0]->customer,
                $x[1], $x[0]->payer_name, $x[0]->payer_identity))->values();

        $customers = $receipts->concat($pos)->sortBy('date')->values();

        return [
            'year' => $year,
            'limit' => self::limit(),
            'suppliers' => $suppliers->all(),
            'suppliers_total' => round($suppliers->sum('amount'), Money::SCALE),
            'fines_total' => round($suppliers->sum('fine'), Money::SCALE),
            'customers' => $customers->all(),
            'customers_total' => round($customers->sum('amount'), Money::SCALE),
            'penalties_total' => round($customers->sum('penalty'), Money::SCALE),
        ];
    }

    private static function receiptRow(string $kind, int $id, string $number, ?string $date, ?Customer $c, float $amount, string $name, string $identity): array
    {
        $ok = self::identified($c, $identity);

        return [
            'kind' => $kind, 'id' => $id, 'number' => $number, 'date' => $date,
            'party' => $c?->name ?: ($name !== '' ? $name : null),
            'identity' => trim($identity) !== '' ? $identity : (string) $c?->tax_id,
            'amount' => round($amount, Money::SCALE),
            'identified' => $ok,
            'penalty' => $ok ? 0.0 : self::identityPenalty($amount),
        ];
    }
}
