<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\Journal;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\User;
use App\Models\VendorBill;
use App\Models\WithholdingRate;
use App\Support\AccountMap;
use App\Support\Money;

/**
 * Retenue à la source.
 *
 * Outbound (we pay a supplier): we keep part of the gross amount and owe it to
 * the State — the supplier gets the net and a certificat de retenue.
 *   Dr Supplier (retenue) / Cr État — retenues à reverser
 * Inbound (a customer pays us): the customer kept part and gave us a
 * certificate — that part is tax already paid on our behalf, to be deducted
 * from our own tax.
 *   Dr État — retenues subies / Cr Customer (retenue)
 * The money itself is posted by PaymentService on the net amount; this entry
 * clears the rest of the invoice.
 */
class WithholdingService
{
    /**
     * Resolve the retenue for a payment request.
     *
     * Either an explicit `withholding_amount` (e.g. read from a customer's
     * certificate), or a `withholding_code` from the rates table applied to
     * `gross_amount`. The rate only applies when the invoice total reaches the
     * code's threshold (1 000 TND TTC for purchases).
     *
     * @return array{code: ?string, rate: float, withholding: float, net: float}
     */
    public static function resolve(array $data, int $decimals): array
    {
        $code = $data['withholding_code'] ?? null;
        $explicit = isset($data['withholding_amount']) ? (float) $data['withholding_amount'] : null;
        $gross = isset($data['gross_amount']) ? round((float) $data['gross_amount'], $decimals) : null;
        $rate = null;

        if ($code !== null && $code !== '') {
            $rate = WithholdingRate::where('code', $code)->where('is_active', true)->first();
            if (! $rate) {
                throw new InvalidTransition("Unknown or inactive retenue type: {$code}.");
            }
        }

        if ($explicit !== null && $explicit > 0) {
            $withholding = round($explicit, $decimals);
            $net = $gross !== null ? round($gross - $withholding, $decimals) : round((float) ($data['amount'] ?? 0), $decimals);
            $base = $net + $withholding;
            $pct = $rate ? (float) $rate->rate : ($base > 0 ? round($withholding / $base * 100, 2) : 0.0);
        } elseif ($rate) {
            if ($gross === null) {
                throw new InvalidTransition('A retenue needs the gross amount (gross_amount) it is computed on.');
            }
            $invoiceTotal = self::invoiceTotal($data) ?? $gross;
            $applies = $invoiceTotal + Money::EPSILON >= (float) $rate->threshold;
            $pct = $applies ? (float) $rate->rate : 0.0;
            $withholding = round($gross * $pct / 100, $decimals);
            $net = round($gross - $withholding, $decimals);
        } else {
            return ['code' => null, 'rate' => 0.0, 'withholding' => 0.0, 'net' => round((float) ($data['amount'] ?? $gross ?? 0), $decimals)];
        }

        if ($withholding < 0 || $net <= 0) {
            throw new InvalidTransition('The retenue must be positive and smaller than the gross amount.');
        }

        return ['code' => $code ?: null, 'rate' => $pct, 'withholding' => $withholding, 'net' => $net];
    }

    /** Total (TTC) of the invoice the payment settles, when known. */
    private static function invoiceTotal(array $data): ?float
    {
        $id = $data['reference_id'] ?? null;
        if (! $id) {
            return null;
        }

        return match ($data['reference_type'] ?? '') {
            'vendor_bill' => ($b = VendorBill::find($id)) ? (float) $b->total_amount : null,
            'sale' => ($s = Sale::find($id)) ? (float) $s->total_amount : null,
            default => null,
        };
    }

    /** Post the retenue part of a payment (see class comment). */
    public static function post(Payment $payment, User $user): ?JournalEntry
    {
        $amount = round((float) $payment->withholding_amount, Money::SCALE);
        if ($amount <= 0) {
            return null;
        }

        $inbound = $payment->direction === Payment::DIRECTION_IN;
        $party = $inbound
            ? AccountMap::code($payment->is_advance ? 'customer_advances' : 'receivable')
            : AccountMap::code($payment->is_advance ? 'supplier_advances' : 'payable');
        $label = "Retenue à la source {$payment->number}";

        $lines = $inbound
            ? [
                ['account' => AccountMap::code('withholding_receivable'), 'debit' => $amount, 'label' => $label],
                ['account' => $party, 'credit' => $amount, 'label' => $label],
            ]
            : [
                ['account' => $party, 'debit' => $amount, 'label' => $label],
                ['account' => AccountMap::code('withholding_payable'), 'credit' => $amount, 'label' => $label],
            ];

        return AccountingService::post(
            lines: $lines,
            user: $user,
            memo: $label,
            referenceType: 'payment',
            referenceId: $payment->id,
            date: $payment->payment_date?->toDateString(),
            journalCode: Journal::MISC,
            partner: $payment->customer_id ? ['customer', (int) $payment->customer_id]
                : ($payment->supplier_id ? ['supplier', (int) $payment->supplier_id] : null),
        );
    }

    /**
     * Every retenue of a year, one direction: rows, totals per month (for the
     * monthly declaration) and per party (for the annual déclaration de
     * l'employeur).
     */
    public static function listing(int $year, string $direction): array
    {
        $payments = Payment::with(['customer', 'supplier'])
            ->where('direction', $direction)
            ->where('withholding_amount', '>', 0)
            ->whereBetween('payment_date', ["{$year}-01-01", "{$year}-12-31"])
            ->orderBy('payment_date')->orderBy('id')
            ->get();

        $rows = $payments->map(function (Payment $p) {
            $party = $p->direction === Payment::DIRECTION_IN ? $p->customer : $p->supplier;
            $gross = (float) $p->amount + (float) $p->withholding_amount;

            return [
                'payment_id' => $p->id,
                'payment_number' => $p->number,
                'certificate_number' => $p->certificate_number,
                'date' => $p->payment_date?->format('Y-m-d'),
                'party_id' => $party?->id,
                'party_name' => $party?->name,
                'party_tax_id' => $party?->tax_id ?? '',
                'code' => $p->withholding_code,
                'rate' => (float) $p->withholding_rate,
                'gross' => round($gross, Money::SCALE),
                'withholding' => round((float) $p->withholding_amount, Money::SCALE),
                'net' => round((float) $p->amount, Money::SCALE),
            ];
        })->values();

        $byMonth = [];
        for ($m = 1; $m <= 12; $m++) {
            $key = sprintf('%d-%02d', $year, $m);
            $month = $rows->filter(fn ($r) => str_starts_with((string) $r['date'], $key));
            $byMonth[] = ['month' => $key, 'count' => $month->count(),
                'gross' => round($month->sum('gross'), Money::SCALE), 'withholding' => round($month->sum('withholding'), Money::SCALE)];
        }

        $byParty = $rows->groupBy('party_id')->map(fn ($g) => [
            'party_id' => $g->first()['party_id'],
            'party_name' => $g->first()['party_name'],
            'party_tax_id' => $g->first()['party_tax_id'],
            'count' => $g->count(),
            'gross' => round($g->sum('gross'), Money::SCALE),
            'withholding' => round($g->sum('withholding'), Money::SCALE),
        ])->sortBy('party_name')->values()->all();

        return [
            'year' => $year,
            'direction' => $direction,
            'rows' => $rows->all(),
            'by_month' => $byMonth,
            'by_party' => $byParty,
            'total_gross' => round($rows->sum('gross'), Money::SCALE),
            'total_withholding' => round($rows->sum('withholding'), Money::SCALE),
        ];
    }
}
