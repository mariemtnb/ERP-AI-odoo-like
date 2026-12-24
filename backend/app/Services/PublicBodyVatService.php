<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\Journal;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\User;
use App\Support\AccountMap;
use App\Support\Money;

/**
 * Retenue à la source de TVA by public bodies (State, local authorities,
 * public establishments and companies): they keep 25 % of the TVA of what
 * they pay when the amount reaches 1 000 TND TTC (both settings), and give a
 * certificate. That TVA counts as paid: it is deducted on our monthly
 * declaration.
 *
 *   Dr TVA déductible (TVA retenue à la source, à imputer) / Cr Customer
 */
class PublicBodyVatService
{
    /**
     * TVA withheld on an incoming payment: an explicit `vat_withholding_amount`
     * (from the customer's certificate), or with `apply_vat_withholding`, the
     * rate × the TVA of the invoice paid, in proportion to the amount paid.
     */
    public static function resolve(array $data, array $wh, string $direction, int $decimals): float
    {
        $explicit = (float) ($data['vat_withholding_amount'] ?? 0);
        $auto = (bool) ($data['apply_vat_withholding'] ?? false);
        if ($explicit <= 0 && ! $auto) {
            return 0.0;
        }
        if ($direction !== Payment::DIRECTION_IN) {
            throw new InvalidTransition('A TVA retenue is withheld by a public customer on what it pays us (incoming payments only).');
        }
        if ($explicit > 0) {
            return round($explicit, $decimals);
        }

        $sale = ($data['reference_type'] ?? '') === 'sale' ? Sale::with('lines', 'customer')->find($data['reference_id'] ?? 0) : null;
        if (! $sale) {
            throw new InvalidTransition('The TVA retenue is computed on the invoice paid: give the sale (reference_type = sale).');
        }
        $customer = Customer::find($data['customer_id'] ?? $sale->customer_id);
        if (! $customer?->is_public_body) {
            throw new InvalidTransition("{$customer?->name} is not marked as a public body: no TVA retenue.");
        }
        $p = CompanyProfile::current();
        $total = (float) $sale->total_amount;
        if ($total + Money::EPSILON < (float) $p->vat_withholding_threshold) {
            return 0.0;
        }
        $gross = (float) ($data['gross_amount'] ?? ((float) ($data['amount'] ?? 0) + $wh['withholding']));
        $vat = (float) $sale->lines->sum(fn ($l) => $l->vatAmount());
        $share = $total > 0 ? min(1.0, $gross / $total) : 0.0;

        return round($vat * $share * (float) $p->vat_withholding_rate / 100, $decimals);
    }

    public static function post(Payment $payment, User $user): JournalEntry
    {
        $amount = round((float) $payment->vat_withholding_amount, Money::SCALE);
        $label = "TVA retenue à la source {$payment->number}";

        return AccountingService::post(
            lines: [
                ['account' => AccountMap::code('vat_deductible'), 'debit' => $amount, 'label' => $label],
                ['account' => AccountMap::code($payment->is_advance ? 'customer_advances' : 'receivable'), 'credit' => $amount, 'label' => $label],
            ],
            user: $user,
            memo: $label,
            referenceType: 'payment',
            referenceId: $payment->id,
            date: $payment->payment_date?->toDateString(),
            journalCode: Journal::MISC,
            partner: $payment->customer_id ? ['customer', (int) $payment->customer_id] : null,
        );
    }
}
