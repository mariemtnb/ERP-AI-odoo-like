<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\Account;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\AccountMap;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Year-end closing and result allocation.
 *
 *  close     every income and expense account of the year is emptied into
 *            13 Résultat de l'exercice (journal CL, dated the last day); the
 *            year then refuses new entries.
 *  reopen    mirror entry, the year accepts entries again.
 *  allocate  after the annual general meeting: 13 → 11 réserves, 457
 *            dividendes, and the rest to 12 résultats reportés (report à
 *            nouveau). A loss goes to 12.
 * Balance-sheet balances carry over continuously: the bilan d'ouverture of
 * the next year is the bilan at this year's last day.
 */
class YearEndService
{
    private static function r(float $n): float
    {
        return round($n, Money::SCALE);
    }

    /** Income − expense of the year, per account (excluding closing entries). */
    public static function results(FiscalYear $fy): array
    {
        return DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->whereIn('a.type', [Account::TYPE_INCOME, Account::TYPE_EXPENSE])
            ->whereBetween('e.entry_date', [$fy->starts_on->toDateString(), $fy->ends_on->toDateString()])
            ->where(fn ($w) => $w->whereNull('e.reference_type')->orWhere('e.reference_type', '!=', 'year_closing'))
            ->groupBy('a.id', 'a.code')->get(['a.id', 'a.code', DB::raw('SUM(l.debit) - SUM(l.credit) as net')])
            ->map(fn ($r) => ['id' => (int) $r->id, 'code' => $r->code, 'net' => self::r((float) $r->net)])
            ->filter(fn ($r) => abs($r['net']) >= 0.0005)->values()->all();
    }

    public static function close(FiscalYear $fy, User $user): FiscalYear
    {
        if ($fy->status !== FiscalYear::OPEN) {
            throw new InvalidTransition('Only an open fiscal year can be closed.');
        }

        return DB::transaction(function () use ($fy, $user) {
            // The year must carry its own share of the expenses and income spread over several months.
            $due = DeferralService::postDue($fy->ends_on->toDateString(), $user);
            if ($due['errors']) {
                throw new InvalidTransition('Spread expenses or income could not be posted: '.implode(' ', $due['errors']));
            }
            $rows = self::results($fy);
            $entry = null;
            if ($rows) {
                $lines = [];
                foreach ($rows as $r) {
                    $lines[] = $r['net'] > 0
                        ? ['account' => $r['id'], 'credit' => $r['net'], 'label' => 'Clôture']
                        : ['account' => $r['id'], 'debit' => -$r['net'], 'label' => 'Clôture'];
                }
                $result = self::r(-array_sum(array_column($rows, 'net')));   // income − expense
                if (abs($result) >= 0.0005) {
                    $lines[] = $result > 0
                        ? ['account' => AccountMap::code('year_result'), 'credit' => $result, 'label' => "Résultat {$fy->name}"]
                        : ['account' => AccountMap::code('year_result'), 'debit' => -$result, 'label' => "Résultat {$fy->name}"];
                }
                $entry = AccountingService::post(lines: $lines, user: $user, memo: "Clôture de l'exercice {$fy->name}",
                    referenceType: 'year_closing', referenceId: $fy->id, date: $fy->ends_on->toDateString(), journalCode: 'CL');
            }
            $fy->update(['status' => FiscalYear::CLOSED, 'closed_at' => now(), 'closed_by' => $user->id, 'closing_entry_id' => $entry?->id]);

            return $fy->refresh();
        });
    }

    public static function reopen(FiscalYear $fy, User $user): FiscalYear
    {
        if ($fy->status === FiscalYear::OPEN) {
            throw new InvalidTransition('This fiscal year is already open.');
        }
        if ($fy->allocation_entry_id) {
            throw new InvalidTransition('The result of this year has been allocated: reverse the allocation first.');
        }

        return DB::transaction(function () use ($fy, $user) {
            $fy->update(['status' => FiscalYear::OPEN, 'closed_at' => null, 'closed_by' => null]);
            if ($fy->closing_entry_id && ($orig = JournalEntry::with('lines')->find($fy->closing_entry_id))) {
                AccountingService::post(
                    lines: $orig->lines->map(fn ($l) => ['account' => (int) $l->account_id, 'debit' => (float) $l->credit,
                        'credit' => (float) $l->debit, 'label' => 'Réouverture'])->all(),
                    user: $user, memo: "Réouverture de l'exercice {$fy->name}", referenceType: 'year_closing', referenceId: $fy->id,
                    date: $fy->ends_on->toDateString(), journalCode: 'CL');
            }
            $fy->update(['closing_entry_id' => null]);

            return $fy->refresh();
        });
    }

    /** Result of a closed year still on 13, from its closing entry. */
    public static function closedResult(FiscalYear $fy): float
    {
        if (! $fy->closing_entry_id) {
            return 0.0;
        }
        $code = AccountMap::code('year_result');

        return self::r((float) DB::table('journal_entry_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.journal_entry_id', $fy->closing_entry_id)->where('a.code', $code)->sum(DB::raw('l.credit - l.debit')));
    }

    public static function allocate(FiscalYear $fy, float $reserves, float $dividends, string $date, User $user): FiscalYear
    {
        if ($fy->status === FiscalYear::OPEN || ! $fy->closing_entry_id) {
            throw new InvalidTransition('Close the fiscal year before allocating its result.');
        }
        if ($fy->allocation_entry_id) {
            throw new InvalidTransition('The result of this year is already allocated.');
        }
        $result = self::closedResult($fy);
        $label = "Affectation du résultat {$fy->name}";
        if ($result > 0) {
            $retained = self::r($result - $reserves - $dividends);
            if ($reserves < 0 || $dividends < 0 || $retained < -0.0005) {
                throw new InvalidTransition("Reserves and dividends exceed the profit ({$result}).");
            }
            $lines = [['account' => AccountMap::code('year_result'), 'debit' => $result, 'label' => $label]];
            if ($reserves > 0) {
                $lines[] = ['account' => AccountMap::code('reserves'), 'credit' => self::r($reserves), 'label' => $label];
            }
            if ($dividends > 0) {
                $lines[] = ['account' => AccountMap::code('dividends_payable'), 'credit' => self::r($dividends), 'label' => $label];
            }
            if ($retained > 0.0005) {
                $lines[] = ['account' => AccountMap::code('retained_earnings'), 'credit' => $retained, 'label' => $label];
            }
        } elseif ($result < 0) {
            // A loss is carried forward.
            $lines = [
                ['account' => AccountMap::code('retained_earnings'), 'debit' => -$result, 'label' => $label],
                ['account' => AccountMap::code('year_result'), 'credit' => -$result, 'label' => $label],
            ];
        } else {
            throw new InvalidTransition('This year has no result to allocate.');
        }

        $entry = AccountingService::post(lines: $lines, user: $user, memo: $label, referenceType: 'result_allocation',
            referenceId: $fy->id, date: $date, journalCode: \App\Models\Journal::MISC);
        $fy->update(['allocation_entry_id' => $entry->id]);

        return $fy->refresh();
    }
}
