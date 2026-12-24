<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\BankAccount;
use App\Models\CompanyProfile;
use App\Models\Installment;
use App\Models\Journal;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\PaymentInstrument;
use App\Models\User;
use App\Models\VendorBill;
use App\Support\AccountMap;
use Illuminate\Support\Facades\DB;

/**
 * Recording money actually moving: cash receipts, bank transfers, deposits,
 * withdrawals, advances and installment settlements.
 *
 * Cheques and traites are NOT settled here — they have their own lifecycle in
 * InstrumentService and only hit the treasury when they clear. Passing
 * method=cheque/traite therefore records the payment against an existing
 * instrument rather than posting a second time.
 */
class PaymentService
{
    /**
     * Cheques and traites are promises, not movements: their money is
     * recognised by InstrumentService when they clear, so a payment recorded
     * with one of these methods posts nothing and moves no balance here.
     */
    private static function isInstrumentMethod(string $method): bool
    {
        return in_array($method, [Payment::METHOD_CHEQUE, Payment::METHOD_TRAITE], true);
    }

    /** Treasury account for a payment: the bank account's own GL, or cash. */
    private static function treasuryCode(string $method, ?int $bankAccountId): string
    {
        if ($method === Payment::METHOD_CASH) {
            return AccountMap::code('cash');
        }

        $account = $bankAccountId ? BankAccount::find($bankAccountId) : null;

        return $account?->glAccount?->code ?? AccountMap::code('bank');
    }

    private static function journalFor(string $method): string
    {
        return match ($method) {
            Payment::METHOD_CASH => Journal::CASH,
            Payment::METHOD_CHEQUE => Journal::CHEQUE,
            Payment::METHOD_TRAITE => Journal::COMMERCIAL_PAPER,
            default => Journal::BANK,
        };
    }

    /**
     * Record a payment and post it.
     *
     * @param  array<string,mixed>  $data
     *         direction, method, amount, payment_date, customer_id|supplier_id,
     *         bank_account_id, installment_id, instrument_id, reference_type,
     *         reference_id, is_advance, reference, notes
     */
    public static function record(array $data, User $user): Payment
    {
        $decimals = (int) CompanyProfile::current()->currency_decimals;
        $direction = $data['direction'];
        $method = $data['method'];

        [$data, $fx] = ForeignPaymentService::resolve($data);

        // Retenue à la source: `amount` is what actually moves (net); the
        // retenue clears the rest of the invoice through its own entry.
        $wh = WithholdingService::resolve($data, $decimals);
        if ($wh['withholding'] > 0) {
            TaxDeclarationService::assertOpen($data['payment_date'] ?? null, 'a payment with a retenue');
        }
        $amount = $wh['net'];
        // TVA withheld by a public customer (25 % of the TVA): also part of the gross, not of the cash.
        $vatWh = PublicBodyVatService::resolve($data, $wh, $direction, $decimals);
        if ($vatWh > 0) {
            TaxDeclarationService::assertOpen($data['payment_date'] ?? null, 'a payment with a TVA retenue');
            if (isset($data['gross_amount'])) {
                $amount = round($amount - $vatWh, $decimals);
            }
        }
        $data['amount'] = $amount;

        $bill = null;
        if (($data['reference_type'] ?? '') === 'vendor_bill') {
            $bill = VendorBill::find($data['reference_id'] ?? 0);
            if (! $bill || ! $bill->isPayable()) {
                throw new InvalidTransition('Only matched or approved supplier bills can be paid.');
            }
            $data['supplier_id'] ??= $bill->supplier_id;
        }

        if ($amount <= 0) {
            throw new InvalidTransition('The payment amount must be greater than zero.');
        }
        // Cash received from the limit (5 000 TND) needs the client identified.
        if ($direction === Payment::DIRECTION_IN && $method === Payment::METHOD_CASH) {
            CashPaymentService::assertIdentified($amount, isset($data['customer_id']) ? (int) $data['customer_id'] : null,
                $data['payer_identity'] ?? null, (bool) ($data['identity_override'] ?? false));
        }
        if (in_array($method, [Payment::METHOD_TRANSFER, Payment::METHOD_CARD, Payment::METHOD_DEPOSIT, Payment::METHOD_WITHDRAWAL], true)
            && empty($data['bank_account_id'])) {
            throw new InvalidTransition('This payment method needs a bank account.');
        }

        return DB::transaction(function () use ($data, $user, $amount, $direction, $method, $decimals, $wh, $bill, $vatWh, $fx) {
            $installment = ! empty($data['installment_id'])
                ? Installment::with('plan')->find($data['installment_id'])
                : null;

            $entry = self::postFor($data, $user, $amount, $direction, $method);

            $payment = Payment::create([
                'number' => DocumentService::nextNumber('PAY', Payment::class),
                'direction' => $direction,
                'method' => $method,
                'amount' => $amount,
                'payment_date' => $data['payment_date'] ?? now()->toDateString(),
                'customer_id' => $data['customer_id'] ?? null,
                'supplier_id' => $data['supplier_id'] ?? null,
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'instrument_id' => $data['instrument_id'] ?? null,
                'installment_id' => $installment?->id,
                'reference_type' => $data['reference_type'] ?? '',
                'reference_id' => $data['reference_id'] ?? null,
                'is_advance' => (bool) ($data['is_advance'] ?? false),
                'journal_entry_id' => $entry?->id,
                'reference' => $data['reference'] ?? '',
                'notes' => $data['notes'] ?? '',
                'payer_name' => (string) ($data['payer_name'] ?? ''),
                'payer_identity' => (string) ($data['payer_identity'] ?? ''),
                'identity_override' => (bool) ($data['identity_override'] ?? false),
                'created_by' => $user->id,
                'withholding_code' => $wh['code'],
                'withholding_rate' => $wh['rate'],
                'withholding_amount' => $wh['withholding'],
                // We issue the certificate when we withhold; when a customer
                // withheld, we keep the number of the certificate they gave us.
                'certificate_number' => $wh['withholding'] > 0
                    ? ($direction === Payment::DIRECTION_OUT
                        ? DocumentService::nextNumber('RS', Payment::class)
                        : (string) ($data['certificate_number'] ?? ''))
                    : '',
            ]);

            if ($wh['withholding'] > 0) {
                $whEntry = WithholdingService::post($payment, $user);
                $payment->update(['withholding_entry_id' => $whEntry?->id]);
            }
            if ($vatWh > 0) {
                $payment->update(['vat_withholding_amount' => $vatWh]);
                $payment->update(['vat_withholding_entry_id' => PublicBodyVatService::post($payment, $user)->id]);
            }

            if ($fx) {
                ForeignPaymentService::post($payment, $bill, $fx, $user);
            }

            // Keep the schedule in step with the money — but only when the
            // money actually moved. A cheque or traite is a promise: the
            // instalment is credited when that instrument clears, by
            // InstallmentService::settleFromInstrument. Crediting here too
            // would count the same payment twice.
            // The retenue settles its share of the instalment at once, even
            // when the money itself comes by cheque or traite later.
            $credit = self::isInstrumentMethod($method) ? $wh['withholding'] + $vatWh : $amount + $wh['withholding'] + $vatWh;
            if ($installment && $credit > 0) {
                InstallmentService::applyPayment(
                    $installment,
                    round($credit, $decimals),
                    $method,
                    $payment->payment_date?->toDateString(),
                );
            }

            // A supplier bill is paid once payments (net + retenue) cover it.
            if ($bill) {
                $settled = Payment::where('reference_type', 'vendor_bill')->where('reference_id', $bill->id)
                    ->get()->sum(fn (Payment $p) => (float) $p->amount + (float) $p->withholding_amount - (float) $p->exchange_difference);
                if ($settled + 0.0005 >= (float) $bill->total_amount) {
                    $bill->update(['status' => VendorBill::STATUS_PAID]);
                }
            }

            self::touchBankBalance($payment, $decimals);

            return $payment->refresh();
        });
    }

    /**
     * The posting behind a payment.
     *
     * inbound  cash/transfer/card : Dr Treasury / Cr Receivable (or Customer advances)
     * outbound cash/transfer/card : Dr Payable (or Supplier advances) / Cr Treasury
     * bank_deposit                : Dr Bank / Cr Cash        (cash walked to the bank)
     * bank_withdrawal             : Dr Cash / Cr Bank
     * cheque/traite               : nothing — InstrumentService owns those postings
     */
    private static function postFor(
        array $data,
        User $user,
        float $amount,
        string $direction,
        string $method,
    ): ?JournalEntry {
        // The instrument's own lifecycle owns this money's postings.
        if (self::isInstrumentMethod($method)) {
            return null;
        }

        $date = $data['payment_date'] ?? null;
        $memo = $data['notes'] ?? '';
        $refType = $data['reference_type'] ?? 'manual';
        $refId = $data['reference_id'] ?? null;
        $isAdvance = (bool) ($data['is_advance'] ?? false);

        // Cash ↔ bank movements never touch a third party.
        if ($method === Payment::METHOD_DEPOSIT || $method === Payment::METHOD_WITHDRAWAL) {
            $bank = self::treasuryCode(Payment::METHOD_TRANSFER, $data['bank_account_id'] ?? null);
            $cash = AccountMap::code('cash');
            $toBank = $method === Payment::METHOD_DEPOSIT;

            return AccountingService::post(
                lines: [
                    ['account' => $toBank ? $bank : $cash, 'debit' => $amount, 'label' => $toBank ? 'Cash deposit' : 'Cash withdrawal'],
                    ['account' => $toBank ? $cash : $bank, 'credit' => $amount, 'label' => $toBank ? 'Cash deposit' : 'Cash withdrawal'],
                ],
                user: $user,
                memo: $memo !== '' ? $memo : ($toBank ? 'Cash deposited to bank' : 'Cash withdrawn from bank'),
                referenceType: 'payment',
                referenceId: null,
                date: $date,
                journalCode: Journal::BANK,
            );
        }

        $treasury = self::treasuryCode($method, $data['bank_account_id'] ?? null);
        $inbound = $direction === Payment::DIRECTION_IN;

        // An advance is money received before any invoice exists: it is a debt
        // to the customer, not a settled receivable.
        $doubtful = $inbound && ! empty($data['customer_id'])
            && (bool) \App\Models\Customer::whereKey($data['customer_id'])->value('is_doubtful');
        $counterKey = $inbound
            ? ($isAdvance ? 'customer_advances' : ($doubtful ? 'doubtful_receivable' : 'receivable'))
            : ($isAdvance ? 'supplier_advances' : 'payable');

        $lines = $inbound
            ? [
                ['account' => $treasury, 'debit' => $amount, 'label' => 'Payment received'],
                ['account' => AccountMap::code($counterKey), 'credit' => $amount, 'label' => 'Payment received'],
            ]
            : [
                ['account' => AccountMap::code($counterKey), 'debit' => $amount, 'label' => 'Payment made'],
                ['account' => $treasury, 'credit' => $amount, 'label' => 'Payment made'],
            ];

        return AccountingService::post(
            lines: $lines,
            user: $user,
            memo: $memo !== '' ? $memo : ($inbound ? 'Payment received' : 'Payment made'),
            referenceType: $refType,
            referenceId: $refId,
            date: $date,
            journalCode: $isAdvance ? Journal::ADVANCE : self::journalFor($method),
            partner: ! empty($data['customer_id']) ? ['customer', (int) $data['customer_id']]
                : (! empty($data['supplier_id']) ? ['supplier', (int) $data['supplier_id']] : null),
        );
    }

    /**
     * Keep the bank account's cached balance in step. Like the product stock
     * cache, this is a convenience figure — the ledger stays the source of
     * truth and reconciliation is what proves the real balance.
     */
    private static function touchBankBalance(Payment $payment, int $decimals): void
    {
        // Nothing reached the bank yet for a cheque or traite.
        if (! $payment->bank_account_id || self::isInstrumentMethod($payment->method)) {
            return;
        }
        $account = BankAccount::find($payment->bank_account_id);
        if (! $account) {
            return;
        }

        $signed = match ($payment->method) {
            Payment::METHOD_DEPOSIT => (float) $payment->amount,
            Payment::METHOD_WITHDRAWAL => -(float) $payment->amount,
            default => $payment->direction === Payment::DIRECTION_IN
                ? (float) $payment->amount
                : -(float) $payment->amount,
        };

        $account->update([
            'current_balance' => round((float) $account->current_balance + $signed, $decimals),
        ]);
    }

    /**
     * Settle one installment, optionally through a cheque/traite.
     *
     * When an instrument is supplied the money is not in the bank yet — the
     * installment is only credited once that instrument clears, which is why
     * this returns the instrument rather than a payment in that case.
     */
    public static function settleInstallment(
        Installment $installment,
        float $amount,
        string $method,
        User $user,
        ?int $bankAccountId = null,
        ?int $instrumentId = null,
        ?string $date = null,
        string $reference = '',
    ): Payment {
        if ($installment->status === Installment::STATUS_CANCELLED) {
            throw new InvalidTransition('This installment was cancelled.');
        }

        $plan = $installment->plan;
        $inbound = $plan->reference_type === 'sale';

        // Link the instrument to this installment so clearing settles it.
        if ($instrumentId) {
            $instrument = PaymentInstrument::findOrFail($instrumentId);
            $instrument->update([
                'reference_type' => 'installment',
                'reference_id' => $installment->id,
            ]);
        }

        return self::record([
            'direction' => $inbound ? Payment::DIRECTION_IN : Payment::DIRECTION_OUT,
            'method' => $method,
            'amount' => $amount,
            'payment_date' => $date,
            'customer_id' => $plan->customer_id,
            'supplier_id' => $plan->supplier_id,
            'bank_account_id' => $bankAccountId,
            'instrument_id' => $instrumentId,
            'installment_id' => $installment->id,
            'reference_type' => $plan->reference_type,
            'reference_id' => $plan->reference_id,
            'reference' => $reference,
            'notes' => "Installment {$plan->number} #{$installment->sequence}",
        ], $user);
    }

    /** Cash collected and bank collections over a period — dashboard figures. */
    public static function collectionSummary(?string $from = null, ?string $to = null): array
    {
        $base = Payment::where('direction', Payment::DIRECTION_IN)
            ->when($from, fn ($q) => $q->whereDate('payment_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('payment_date', '<=', $to));

        $cash = (clone $base)->where('method', Payment::METHOD_CASH)->sum('amount');
        $bank = (clone $base)->whereIn('method', [
            Payment::METHOD_TRANSFER, Payment::METHOD_CARD, Payment::METHOD_DEPOSIT,
        ])->sum('amount');

        return [
            'cash_collected' => round((float) $cash, 3),
            'bank_collected' => round((float) $bank, 3),
            'total_collected' => round((float) $cash + (float) $bank, 3),
        ];
    }
}
