<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\Journal;
use App\Models\Payment;
use App\Models\User;
use App\Models\VendorBill;
use App\Support\AccountMap;
use App\Support\Money;

/**
 * Paying a supplier bill in foreign currency.
 *
 * The debt was booked at the customs rate; the bank converts at the rate of
 * the day. The payment entry debits the supplier for the dinars that really
 * left, then the difference is moved to exchange losses (655) or gains (756)
 * so the supplier account closes exactly.
 */
class ForeignPaymentService
{
    /**
     * @return array{0: array, 1: ?array{foreign: float, rate: float, difference: float}}
     *         the payment data with its amount in dinars, and the exchange part
     */
    public static function resolve(array $data): array
    {
        $bill = ($data['reference_type'] ?? '') === 'vendor_bill' ? VendorBill::find($data['reference_id'] ?? 0) : null;
        if (! $bill || ! $bill->isForeign()) {
            if (! empty($data['foreign_amount'])) {
                throw new InvalidTransition('A foreign amount can only pay a supplier bill in foreign currency.');
            }

            return [$data, null];
        }

        $foreign = round((float) ($data['foreign_amount'] ?? 0), Money::SCALE);
        $rate = (float) ($data['exchange_rate'] ?? 0);
        if ($foreign <= 0 || $rate <= 0) {
            throw new InvalidTransition("This bill is in {$bill->currency_code}: enter the amount paid in {$bill->currency_code} and the bank's exchange rate.");
        }
        if ($data['direction'] !== Payment::DIRECTION_OUT || ! in_array($data['method'], [Payment::METHOD_TRANSFER, Payment::METHOD_CASH], true)) {
            throw new InvalidTransition('A bill in foreign currency is paid by bank transfer or cash.');
        }
        if (! empty($data['withholding_code']) || (float) ($data['withholding_amount'] ?? 0) > 0) {
            throw new InvalidTransition('No retenue can be recorded on an import invoice in foreign currency.');
        }
        $remaining = $bill->foreignRemaining();
        if ($foreign > $remaining + Money::EPSILON) {
            throw new InvalidTransition("Only {$remaining} {$bill->currency_code} remain to be paid on this bill.");
        }

        // The last payment clears whatever dinars are left, so no rounding stays on the account.
        $settled = $foreign * $bill->exchange_rate;
        if (abs($foreign - $remaining) <= Money::EPSILON) {
            $already = Payment::where('reference_type', 'vendor_bill')->where('reference_id', $bill->id)
                ->get()->sum(fn (Payment $p) => (float) $p->amount - (float) $p->exchange_difference);
            $settled = (float) $bill->total_amount - $already;
        }
        $amount = round($foreign * $rate, Money::SCALE);
        unset($data['gross_amount'], $data['withholding_code'], $data['withholding_amount']);
        $data['amount'] = $amount;

        return [$data, ['foreign' => $foreign, 'rate' => $rate, 'difference' => round($amount - $settled, Money::SCALE)]];
    }

    /** Keep the exchange figures on the payment and post the difference. */
    public static function post(Payment $payment, VendorBill $bill, array $fx, User $user): void
    {
        $diff = $fx['difference'];
        $entry = null;
        if (abs($diff) >= Money::EPSILON) {
            $label = "Différence de change {$bill->number} — {$fx['foreign']} {$bill->currency_code}";
            $loss = $diff > 0;
            $entry = AccountingService::post(
                lines: [
                    ['account' => AccountMap::code($loss ? 'exchange_loss' : 'payable'), 'debit' => abs($diff), 'label' => $label],
                    ['account' => AccountMap::code($loss ? 'payable' : 'exchange_gain'), 'credit' => abs($diff), 'label' => $label],
                ],
                user: $user, memo: $label, referenceType: 'vendor_bill', referenceId: $bill->id,
                date: $payment->payment_date?->toDateString(), journalCode: Journal::MISC,
                partner: ['supplier', (int) $bill->supplier_id],
            );
        }
        $payment->update([
            'foreign_amount' => $fx['foreign'], 'exchange_rate' => $fx['rate'],
            'exchange_difference' => $diff, 'exchange_entry_id' => $entry?->id,
        ]);
    }
}
