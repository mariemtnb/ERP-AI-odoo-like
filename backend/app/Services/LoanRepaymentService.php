<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\Journal;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\User;
use App\Support\AccountMap;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Early repayment of a loan (in full or in part) or buy-out of a leasing
 * contract before its term.
 *
 * The interest run since the last due date, the penalty and the TVA are
 * proposed, then replaced by the figures of the bank's statement: the
 * contract sets the penalty, so nothing is assumed.
 *
 * The repayment becomes a paid "early" row of the schedule and the unpaid
 * instalments are rebuilt on what is left, on their original dates:
 *   term        same instalment, fewer of them
 *   instalment  same number of instalments, smaller ones
 *
 * Posting: Dr 164|1675 principal, Dr 6511 interest, Dr 627 penalty,
 *          Dr 4366 TVA / Cr bank
 */
class LoanRepaymentService
{
    public const MODES = ['term', 'instalment'];

    private static function r(float $n): float
    {
        return round($n, Money::SCALE);
    }

    /**
     * Figures of a repayment, nothing saved.
     *
     * @param  array{date: string, amount?: float|null, interest?: float|null, penalty?: float|null, vat?: float|null, mode?: string|null}  $in
     *         amount null = everything still owed; other nulls = proposed figure
     */
    public static function quote(Loan $loan, array $in): array
    {
        if ($loan->status !== 'active') {
            throw new InvalidTransition('Only a running contract can be repaid early.');
        }
        $date = Carbon::parse($in['date'])->startOfDay();
        if ($date->toDateString() > now('Africa/Tunis')->toDateString()) {
            throw new InvalidTransition('The repayment date cannot be in the future.');
        }

        $all = $loan->installments()->get();
        $pending = $all->where('status', 'pending')->values();
        /** @var LoanInstallment|null $next */
        $next = $pending->first();
        if (! $next) {
            throw new InvalidTransition('Nothing is left to repay.');
        }
        if ($next->due_date->toDateString() <= $date->toDateString()) {
            throw new InvalidTransition("Pay instalment n° {$next->sequence} first: it is due on {$next->due_date->format('Y-m-d')}.");
        }
        $previous = $all->where('sequence', '<', $next->sequence)->last();
        $from = ($previous?->due_date ?? $loan->start_date)->copy()->startOfDay();
        // An instalment paid ahead carries its due date, possibly later than today.
        $lastPaid = min(now('Africa/Tunis')->toDateString(), $all->max(fn ($i) => $i->paid_at?->toDateString()) ?? $loan->start_date->toDateString());
        if ($date->toDateString() < $loan->start_date->toDateString() || $date->toDateString() < $lastPaid) {
            throw new InvalidTransition("The repayment date cannot be before the last payment ({$lastPaid}).");
        }

        $owed = self::r((float) $pending->sum('principal'));
        $amount = isset($in['amount']) ? self::r((float) $in['amount']) : $owed;
        if ($amount <= 0 || $amount > $owed) {
            throw new InvalidTransition("Enter an amount between 0 and {$owed}.");
        }
        $full = $owed - $amount < Money::EPSILON;
        if (! $full && ($loan->kind === 'leasing' || (float) $loan->residual_value > 0)) {
            throw new InvalidTransition('A leasing contract can only be bought out in full.');
        }

        // Share of the current period already run (0 when the last instalment was paid ahead of its date).
        $days = max(1, (int) $from->diffInDays($next->due_date));
        $run = $date->gt($from) ? min(1.0, (int) $from->diffInDays($date) / $days) : 0.0;
        $interest = self::r((float) ($in['interest'] ?? (float) $next->interest * $run));
        $penalty = self::r((float) ($in['penalty'] ?? 0));
        $vat = self::r((float) ($in['vat'] ?? ($amount + $interest + $penalty) * (float) $loan->vat_rate / 100));

        $rows = $full ? [] : self::rebuild($loan, $pending, $all, $owed - $amount, (float) $next->interest * (1 - $run) * ($owed - $amount) / $owed, $in['mode'] ?? 'term');

        return [
            'date' => $date->toDateString(),
            'owed' => $owed,
            'amount' => $amount,
            'full' => $full,
            'interest' => $interest,
            'penalty' => $penalty,
            'vat' => $vat,
            'total' => self::r($amount + $interest + $penalty + $vat),
            'balance' => self::r($owed - $amount),
            // Interest no longer paid, less the penalty: what the operation saves.
            'saved' => self::r((float) $pending->sum('interest') - $interest - array_sum(array_column($rows, 'interest')) - $penalty),
            'remaining_count' => count($rows),
            'schedule' => $rows,
        ];
    }

    /** Record the repayment, post it and replace the unpaid instalments. */
    public static function repay(Loan $loan, array $in, User $user): Loan
    {
        return DB::transaction(function () use ($loan, $in, $user) {
            $loan = Loan::whereKey($loan->id)->lockForUpdate()->firstOrFail();
            $q = self::quote($loan, $in);
            $sequence = (int) $loan->installments()->where('status', 'pending')->min('sequence');
            $label = "{$loan->number} remboursement anticipé";

            $lines = [['account' => AccountMap::code(LoanService::payableKey($loan)), 'debit' => $q['amount'], 'label' => $label]];
            foreach (['interest' => 'loan_interest', 'penalty' => 'bank_fees', 'vat' => 'vat_deductible'] as $k => $account) {
                if ($q[$k] > 0) {
                    $lines[] = ['account' => AccountMap::code($account), 'debit' => $q[$k], 'label' => $label];
                }
            }
            $lines[] = ['account' => LoanService::treasury($loan->bank_account_id), 'credit' => $q['total'], 'label' => $label];
            $entry = AccountingService::post(lines: $lines, user: $user, memo: $label.' — '.$loan->label,
                referenceType: 'loan', referenceId: $loan->id, date: $q['date'], journalCode: Journal::BANK);

            $loan->installments()->where('status', 'pending')->delete();
            LoanInstallment::create([
                'loan_id' => $loan->id, 'sequence' => $sequence, 'kind' => 'early', 'due_date' => $q['date'],
                'opening_balance' => $q['owed'], 'principal' => $q['amount'], 'interest' => $q['interest'], 'penalty' => $q['penalty'],
                'vat' => $q['vat'], 'total' => $q['total'], 'closing_balance' => $q['balance'],
                'status' => 'paid', 'paid_at' => $q['date'], 'payment_entry_id' => $entry->id,
            ]);
            foreach ($q['schedule'] as $k => $row) {
                LoanInstallment::create(['loan_id' => $loan->id, 'sequence' => $sequence + 1 + $k] + $row);
            }
            if ($q['full']) {
                $loan->update(['status' => 'closed']);
            }

            return $loan->refresh()->load('installments');
        });
    }

    /**
     * Instalments left after a partial repayment, on the dates already agreed.
     *
     * @param  float  $firstInterest  interest of the rest of the current period, on the new balance
     */
    private static function rebuild(Loan $loan, Collection $pending, Collection $all, float $balance, float $firstInterest, string $mode): array
    {
        $i = (float) $loan->annual_rate / 100 / (12 / (Loan::FREQUENCIES[$loan->frequency] ?? 1));
        $done = $all->where('status', 'paid')->where('kind', 'scheduled')->count();
        $deferral = max(0, min((int) $loan->deferral_periods - $done, $pending->count() - 1));
        $regular = $pending[$deferral];
        $n = $pending->count();
        $m = $n - $deferral;
        $constant = $loan->method === 'constant_principal';
        $firstInterest = self::r($firstInterest);

        if ($mode === 'instalment') {
            if ($constant) {
                $payment = $balance / $m;
            } else {
                // The first instalment bears a shortened period: solve for one equal payment all along.
                $factor = fn (int $k) => $i > 0 ? $i / (1 - (1 + $i) ** -$k) : 1 / $k;
                if ($deferral > 0) {
                    $payment = $balance * $factor($m);
                } elseif ($m === 1) {
                    $payment = $balance + $firstInterest;
                } else {
                    $payment = ($balance + $firstInterest) * $factor($m - 1) / (1 + $factor($m - 1));
                }
            }
        } else {
            $payment = (float) $regular->principal + ($constant ? 0.0 : (float) $regular->interest);
        }

        $rows = [];
        foreach ($pending as $k => $old) {
            $interest = $k === 0 ? $firstInterest : self::r($balance * $i);
            $principal = $k < $deferral ? 0.0 : self::r($constant ? $payment : $payment - $interest);
            if ($k >= $deferral && ($k === $n - 1 || $principal > $balance)) {
                $principal = self::r($balance);          // the last one settles the rest
            }
            $closing = self::r($balance - $principal);
            $vat = self::r(($principal + $interest) * (float) $loan->vat_rate / 100);
            $rows[] = [
                'sequence' => $pending[0]->sequence + 1 + $k, 'due_date' => $old->due_date->toDateString(), 'opening_balance' => self::r($balance),
                'principal' => $principal, 'interest' => $interest, 'vat' => $vat,
                'total' => self::r($principal + $interest + $vat), 'closing_balance' => $closing,
            ];
            $balance = $closing;
            if ($balance <= 0) {
                break;
            }
        }

        return $rows;
    }
}
