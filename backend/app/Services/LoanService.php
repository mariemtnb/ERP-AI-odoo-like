<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\BankAccount;
use App\Models\FixedAsset;
use App\Models\Journal;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\User;
use App\Support\AccountMap;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Bank loans and leasing contracts.
 *
 * Schedule: periodic rate = annual rate / periods per year (proportional
 * rate). Deferral periods pay interest only. Then either a constant
 * instalment (annuity) or a constant share of principal. A residual value
 * (leasing purchase option) stays owed after the last rent and is its own
 * final line. Leasing rents and the option bear TVA at the contract rate.
 *
 * Postings:
 *   loan start     Dr bank / Cr 164
 *   leasing start  Dr 2283 leased asset / Cr 1675   (+ a fixed asset to depreciate)
 *   instalment     Dr 164|1675 principal, Dr 6511 interest, Dr 4366 TVA / Cr bank
 */
class LoanService
{
    private static function r(float $n): float
    {
        return round($n, Money::SCALE);
    }

    /** @return array<int,array<string,mixed>> */
    public static function schedule(array $t): array
    {
        $principal = (float) $t['principal'];
        $n = (int) $t['periods'];
        $deferral = min((int) ($t['deferral_periods'] ?? 0), $n - 1);
        $months = Loan::FREQUENCIES[$t['frequency'] ?? 'monthly'] ?? 1;
        $i = (float) $t['annual_rate'] / 100 / (12 / $months);
        $residual = (float) ($t['residual_value'] ?? 0);
        $vatRate = (float) ($t['vat_rate'] ?? 0);
        $first = Carbon::parse($t['first_due_date']);
        $m = $n - $deferral;

        $rows = [];
        $balance = $principal;
        $payment = null;
        for ($k = 1; $k <= $n; $k++) {
            $interest = self::r($balance * $i);
            if ($k <= $deferral) {
                $princ = 0.0;
            } else {
                if (($t['method'] ?? 'annuity') === 'constant_principal') {
                    $princ = self::r(($principal - $residual) / $m);
                } else {
                    if ($payment === null) {
                        $payment = $i > 0
                            ? ($balance - $residual / ((1 + $i) ** $m)) * $i / (1 - (1 + $i) ** -$m)
                            : ($balance - $residual) / $m;
                    }
                    $princ = self::r($payment - $interest);
                }
                if ($k === $n) {
                    $princ = self::r($balance - $residual);   // last line absorbs the rounding
                }
            }
            $closing = self::r($balance - $princ);
            $vat = self::r(($princ + $interest) * $vatRate / 100);
            $rows[] = [
                'sequence' => $k, 'due_date' => $first->copy()->addMonthsNoOverflow(($k - 1) * $months)->toDateString(),
                'opening_balance' => self::r($balance), 'principal' => $princ, 'interest' => $interest, 'vat' => $vat,
                'total' => self::r($princ + $interest + $vat), 'closing_balance' => $closing,
            ];
            $balance = $closing;
        }
        if ($residual > 0) {
            $vat = self::r($residual * $vatRate / 100);
            $rows[] = [
                'sequence' => $n + 1, 'due_date' => $rows[$n - 1]['due_date'],
                'opening_balance' => self::r($balance), 'principal' => self::r($balance), 'interest' => 0.0, 'vat' => $vat,
                'total' => self::r($balance + $vat), 'closing_balance' => 0.0,
            ];
        }

        return $rows;
    }

    public static function create(array $data, User $user): Loan
    {
        return DB::transaction(function () use ($data, $user) {
            $loan = Loan::create($data + [
                'number' => DocumentService::nextNumber(($data['kind'] ?? 'loan') === 'leasing' ? 'LSG' : 'LOAN', Loan::class),
                'created_by' => $user->id,
            ]);
            foreach (self::schedule($loan->only(['principal', 'periods', 'deferral_periods', 'frequency', 'annual_rate',
                'residual_value', 'vat_rate', 'first_due_date', 'method'])) as $row) {
                LoanInstallment::create($row + ['loan_id' => $loan->id]);
            }

            return $loan->load('installments');
        });
    }

    /** Draft only: delete and rebuild the schedule from new terms. */
    public static function update(Loan $loan, array $data): Loan
    {
        if ($loan->status !== 'draft') {
            throw new InvalidTransition('Only a draft can be changed; an active loan has postings.');
        }

        return DB::transaction(function () use ($loan, $data) {
            $loan->update($data);
            $loan->installments()->delete();
            foreach (self::schedule($loan->only(['principal', 'periods', 'deferral_periods', 'frequency', 'annual_rate',
                'residual_value', 'vat_rate', 'first_due_date', 'method'])) as $row) {
                LoanInstallment::create($row + ['loan_id' => $loan->id]);
            }

            return $loan->refresh()->load('installments');
        });
    }

    private static function treasury(?int $bankAccountId): string
    {
        return BankAccount::find($bankAccountId ?? 0)?->glAccount?->code ?? AccountMap::code('bank');
    }

    private static function payableKey(Loan $loan): string
    {
        return $loan->kind === 'leasing' ? 'leasing_payable' : 'loans_payable';
    }

    /** Record the disbursement (loan) or the asset taken (leasing). */
    public static function activate(Loan $loan, User $user): Loan
    {
        if ($loan->status !== 'draft') {
            throw new InvalidTransition('This contract is already active.');
        }

        return DB::transaction(function () use ($loan, $user) {
            $amount = self::r((float) $loan->principal);
            $leasing = $loan->kind === 'leasing';
            $assetId = null;
            if ($leasing) {
                $assetId = FixedAsset::create([
                    'name' => $loan->label, 'category' => 'leasing', 'acquisition_date' => $loan->start_date->toDateString(),
                    'acquisition_cost' => $amount, 'salvage_value' => 0,
                    'useful_life_months' => max(1, $loan->periods * (Loan::FREQUENCIES[$loan->frequency] ?? 1)),
                    'created_by' => $user->id,
                ])->id;
            }
            $entry = AccountingService::post(
                lines: [
                    ['account' => $leasing ? AccountMap::code('leased_assets') : self::treasury($loan->bank_account_id), 'debit' => $amount, 'label' => $loan->number],
                    ['account' => AccountMap::code(self::payableKey($loan)), 'credit' => $amount, 'label' => $loan->number],
                ],
                user: $user,
                memo: ($leasing ? 'Contrat de leasing ' : 'Déblocage emprunt ').$loan->number.' — '.$loan->label,
                referenceType: 'loan', referenceId: $loan->id, date: $loan->start_date->toDateString(),
                journalCode: $leasing ? Journal::MISC : Journal::BANK,
            );
            $loan->update(['status' => 'active', 'start_entry_id' => $entry->id, 'fixed_asset_id' => $assetId]);
            if ($assetId) {
                // The leased asset is in the books (2283): its depreciation can be posted.
                FixedAsset::whereKey($assetId)->update(['acquisition_entry_id' => $entry->id]);
            }

            return $loan->refresh()->load('installments');
        });
    }

    /** Pay the next instalment (in order). */
    public static function pay(LoanInstallment $inst, User $user, ?string $date = null): LoanInstallment
    {
        $loan = $inst->loan;
        if ($loan->status !== 'active') {
            throw new InvalidTransition('Activate the contract before paying it.');
        }
        if ($inst->status === 'paid') {
            throw new InvalidTransition('This instalment is already paid.');
        }
        $next = $loan->installments()->where('status', 'pending')->orderBy('sequence')->first();
        if ($next && $next->id !== $inst->id) {
            throw new InvalidTransition("Pay instalment n° {$next->sequence} first.");
        }

        return DB::transaction(function () use ($inst, $loan, $user, $date) {
            $label = "{$loan->number} échéance {$inst->sequence}";
            $lines = [];
            if ((float) $inst->principal > 0) {
                $lines[] = ['account' => AccountMap::code(self::payableKey($loan)), 'debit' => (float) $inst->principal, 'label' => $label];
            }
            if ((float) $inst->interest > 0) {
                $lines[] = ['account' => AccountMap::code('loan_interest'), 'debit' => (float) $inst->interest, 'label' => $label];
            }
            if ((float) $inst->vat > 0) {
                $lines[] = ['account' => AccountMap::code('vat_deductible'), 'debit' => (float) $inst->vat, 'label' => $label];
            }
            $lines[] = ['account' => self::treasury($loan->bank_account_id), 'credit' => (float) $inst->total, 'label' => $label];
            $entry = AccountingService::post(lines: $lines, user: $user, memo: $label, referenceType: 'loan', referenceId: $loan->id,
                date: $date ?? $inst->due_date->toDateString(), journalCode: Journal::BANK);

            $inst->update(['status' => 'paid', 'paid_at' => $date ?? $inst->due_date->toDateString(), 'payment_entry_id' => $entry->id]);
            if (! $loan->installments()->where('status', 'pending')->exists()) {
                $loan->update(['status' => 'closed']);
            }

            return $inst->refresh();
        });
    }
}
