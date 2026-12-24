<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\Account;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\User;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Budgets compared with the ledger.
 *
 * Amounts are positive in the normal direction of the account: income as
 * credit − debit, expenses as debit − credit. Year-end closing entries are
 * left out, since they empty those accounts.
 */
class BudgetService
{
    private static function r(float $n): float
    {
        return round($n, Money::SCALE);
    }

    /** @param array<int,array{account_id:int,amounts:array<string,float|int|string|null>}> $lines */
    public static function saveLines(Budget $budget, array $lines): Budget
    {
        return DB::transaction(function () use ($budget, $lines) {
            $budget = Budget::lockForUpdate()->findOrFail($budget->id);
            self::assertDraft($budget);
            $months = array_flip($budget->months());
            $types = Account::whereIn('id', array_column($lines, 'account_id'))->pluck('type', 'id');
            $budget->lines()->delete();
            foreach ($lines as $line) {
                if (! in_array($types[$line['account_id']] ?? '', [Account::TYPE_INCOME, Account::TYPE_EXPENSE], true)) {
                    throw new InvalidTransition('A budget covers income and expense accounts only.');
                }
                foreach ($line['amounts'] as $month => $amount) {
                    if (! isset($months[$month])) {
                        throw new InvalidTransition("{$month} is outside the period of this budget.");
                    }
                    if (abs((float) $amount) >= 0.0005) {
                        BudgetLine::create(['budget_id' => $budget->id, 'account_id' => $line['account_id'],
                            'month' => $month.'-01', 'amount' => self::r((float) $amount)]);
                    }
                }
            }

            return $budget->refresh();
        });
    }

    public static function assertDraft(Budget $budget): void
    {
        if ($budget->status !== Budget::DRAFT) {
            throw new InvalidTransition('An approved budget cannot be changed: put it back to draft first.');
        }
    }

    public static function approve(Budget $budget, User $user): Budget
    {
        self::assertDraft($budget);
        if (! $budget->lines()->exists()) {
            throw new InvalidTransition('This budget is empty.');
        }
        $budget->update(['status' => Budget::APPROVED, 'approved_by' => $user->id, 'approved_at' => now()]);

        return $budget->refresh();
    }

    public static function reopen(Budget $budget): Budget
    {
        $budget->update(['status' => Budget::DRAFT, 'approved_by' => null, 'approved_at' => null]);

        return $budget->refresh();
    }

    /**
     * Ledger movements of the income and expense accounts.
     *
     * @return array<int,array<string,float>> account id => [YYYY-MM => amount]
     */
    private static function actuals(string $from, string $to): array
    {
        $rows = DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->whereIn('a.type', [Account::TYPE_INCOME, Account::TYPE_EXPENSE])
            ->whereDate('e.entry_date', '>=', $from)->whereDate('e.entry_date', '<=', $to)
            ->where(fn ($w) => $w->whereNull('e.reference_type')->orWhere('e.reference_type', '!=', 'year_closing'))
            ->groupBy('a.id', 'a.type', 'e.entry_date')
            ->get(['a.id', 'a.type', 'e.entry_date', DB::raw('SUM(l.debit) - SUM(l.credit) as net')]);
        $out = [];
        foreach ($rows as $r) {
            $month = substr((string) $r->entry_date, 0, 7);
            $net = $r->type === Account::TYPE_EXPENSE ? (float) $r->net : -(float) $r->net;
            $out[(int) $r->id][$month] = self::r(($out[(int) $r->id][$month] ?? 0) + $net);
        }

        return $out;
    }

    /** Amounts of the same months one year earlier, changed by a percentage: a starting point for a new budget. */
    public static function fromPreviousYear(Budget $budget, float $pct): array
    {
        $from = $budget->starts_on->copy()->subYearNoOverflow();
        $to = $budget->ends_on->copy()->subYearNoOverflow()->endOfMonth();
        $out = [];
        foreach (self::actuals($from->toDateString(), $to->toDateString()) as $accountId => $months) {
            $amounts = [];
            foreach ($months as $m => $v) {
                // A month whose balance went the other way (returns, corrections) is not a plan.
                $amounts[Carbon::parse($m.'-01')->addYear()->format('Y-m')] = max(0.0, self::r($v * (1 + $pct / 100)));
            }
            $out[] = ['account_id' => $accountId, 'amounts' => $amounts];
        }

        return $out;
    }

    /**
     * Planned against actual, per account. `planned` is the budget up to the
     * date: whole months, plus the share of the current one by days elapsed.
     */
    public static function report(Budget $budget, ?string $asOf = null): array
    {
        $start = $budget->starts_on;
        $end = $budget->ends_on;
        $asOf = Carbon::parse($asOf ?? now('Africa/Tunis')->toDateString());
        $asOf = $asOf->gt($end) ? $end->copy() : ($asOf->lt($start) ? $start->copy() : $asOf);

        $actuals = self::actuals($start->toDateString(), $asOf->toDateString());
        $plan = [];
        foreach ($budget->lines()->orderBy('month')->get() as $l) {
            $plan[$l->account_id][$l->month->format('Y-m')] = (float) $l->amount;
        }
        $ids = array_unique(array_merge(array_keys($plan), array_keys($actuals)));
        $zero = ['budget' => 0.0, 'planned' => 0.0, 'actual' => 0.0];
        $totals = [Account::TYPE_INCOME => $zero, Account::TYPE_EXPENSE => $zero];
        $rows = [];
        foreach (Account::whereIn('id', $ids)->orderBy('code')->get() as $account) {
            $monthly = $plan[$account->id] ?? [];
            $planned = 0.0;
            foreach ($monthly as $m => $amount) {
                $planned += $amount * self::elapsed($m, $asOf);
            }
            $figures = ['budget' => self::r(array_sum($monthly)), 'planned' => self::r($planned), 'actual' => self::r(array_sum($actuals[$account->id] ?? []))];
            foreach ($figures as $k => $v) {
                $totals[$account->type][$k] = self::r($totals[$account->type][$k] + $v);
            }
            $rows[] = ['account_id' => $account->id, 'code' => $account->code, 'name' => $account->name, 'type' => $account->type] + $figures + [
                // Positive = good for the result: more income, or less expense, than planned.
                'variance' => self::r($account->type === Account::TYPE_INCOME ? $figures['actual'] - $figures['planned'] : $figures['planned'] - $figures['actual']),
                'used_pct' => $figures['budget'] > 0 ? round($figures['actual'] / $figures['budget'] * 100, 1) : null,
                'monthly_budget' => (object) $monthly, 'monthly_actual' => (object) ($actuals[$account->id] ?? []),
            ];
        }
        $result = [];
        foreach (array_keys($zero) as $k) {
            $result[$k] = self::r($totals[Account::TYPE_INCOME][$k] - $totals[Account::TYPE_EXPENSE][$k]);
        }

        return $budget->toApi() + ['as_of' => $asOf->toDateString(), 'months' => $budget->months(), 'rows' => $rows,
            'totals' => ['income' => $totals[Account::TYPE_INCOME], 'expense' => $totals[Account::TYPE_EXPENSE], 'result' => $result]];
    }

    /** Share of a month elapsed at a date, from 0 to 1. */
    private static function elapsed(string $month, Carbon $asOf): float
    {
        $current = $asOf->format('Y-m');

        return $month < $current ? 1.0 : ($month > $current ? 0.0 : $asOf->day / $asOf->daysInMonth);
    }
}
