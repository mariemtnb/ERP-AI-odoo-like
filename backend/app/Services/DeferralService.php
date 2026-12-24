<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Exceptions\UnbalancedEntry;
use App\Models\Account;
use App\Models\Deferral;
use App\Models\DeferralLine;
use App\Models\Journal;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\AccountMap;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Income and expenses spread over the months they cover.
 *
 * The amount (excluding TVA) is already in an income or expense account, from
 * the invoice or the payment. Recording the deferral moves it out:
 *   expense  Dr 471 Charges constatées d'avance / Cr expense
 *   income   Dr income / Cr 472 Produits constatés d'avance
 * then each month end brings back the share of that month. What is left on
 * 471 or 472 at the end of a year belongs to the following ones.
 */
class DeferralService
{
    private static function r(float $n): float
    {
        return round($n, Money::SCALE);
    }

    private static function today(): string
    {
        return now('Africa/Tunis')->toDateString();
    }

    /**
     * Share of each month. `months` gives every full month the same amount (a
     * partial month counts by its days); `days` follows the exact day count.
     *
     * @return array<int,array{due_on:string,amount:float}>
     */
    public static function schedule(float $amount, string $startsOn, string $endsOn, string $method, string $recordedOn): array
    {
        $start = Carbon::parse($startsOn)->startOfDay();
        $end = Carbon::parse($endsOn)->startOfDay();
        $weights = [];
        for ($m = $start->copy()->startOfMonth(); $m->lte($end); $m->addMonth()) {
            $last = $m->copy()->endOfMonth()->startOfDay();
            $from = $start->gt($m) ? $start : $m;
            $to = $end->lt($last) ? $end : $last;
            $days = $to->day - $from->day + 1;
            $weights[$to->toDateString()] = $method === 'days' ? $days : $days / $m->daysInMonth;
        }
        $total = array_sum($weights);
        $rows = [];
        $done = 0.0;
        $cumulated = 0.0;
        foreach ($weights as $date => $w) {
            // Cumulative rounding: the parts always add up to the amount.
            $cumulated += $w;
            $upTo = self::r($amount * $cumulated / $total);
            $part = self::r($upTo - $done);
            $done = $upTo;
            if ($part > 0) {
                // A share older than the invoice is recognised with it, not before.
                $rows[] = ['due_on' => max($date, $recordedOn), 'amount' => $part];
            }
        }

        return $rows;
    }

    public static function create(array $data, User $user): Deferral
    {
        $account = Account::findOrFail($data['account_id']);
        if ($account->type !== ($data['kind'] === 'expense' ? Account::TYPE_EXPENSE : Account::TYPE_INCOME)) {
            throw new InvalidTransition("Account {$account->code} is not an {$data['kind']} account.");
        }

        return DB::transaction(function () use ($data, $user, $account) {
            $d = Deferral::create($data + ['number' => DocumentService::nextNumber('DEF', Deferral::class), 'created_by' => $user->id]);
            $entry = self::move($d, $account, (float) $d->amount, $d->recorded_on->toDateString(), $user, toBalanceSheet: true);
            $d->update(['entry_id' => $entry->id]);
            foreach (self::schedule((float) $d->amount, $d->starts_on->toDateString(), $d->ends_on->toDateString(), $d->method, $d->recorded_on->toDateString()) as $row) {
                DeferralLine::create($row + ['deferral_id' => $d->id]);
            }
            // Shares of months already over are posted at once.
            foreach ($d->lines()->whereDate('due_on', '<=', self::today())->get() as $line) {
                self::postLine($line, $user);
            }

            return $d->refresh()->load('lines', 'account');
        });
    }

    private static function move(Deferral $d, Account $account, float $amount, string $date, User $user, bool $toBalanceSheet): JournalEntry
    {
        $expense = $d->kind === 'expense';
        $waiting = AccountMap::code($expense ? 'prepaid_expenses' : 'deferred_income');
        // An expense goes Dr 471 / Cr expense when set aside; income is the mirror of it.
        [$debit, $credit] = $expense === $toBalanceSheet ? [$waiting, $account->id] : [$account->id, $waiting];
        $label = mb_substr("{$d->number} {$d->label}", 0, 160);

        return AccountingService::post(
            lines: [['account' => $debit, 'debit' => $amount, 'label' => $label], ['account' => $credit, 'credit' => $amount, 'label' => $label]],
            user: $user, memo: $label, referenceType: 'deferral', referenceId: $d->id, date: $date, journalCode: Journal::MISC);
    }

    private static function postLine(DeferralLine $line, User $user): bool
    {
        return DB::transaction(function () use ($line, $user) {
            // Same lock as stop(), so a share is never posted twice or after a stop.
            $d = Deferral::lockForUpdate()->findOrFail($line->deferral_id);
            $line = DeferralLine::findOrFail($line->id);
            if ($line->status !== 'pending' || $d->status !== Deferral::RUNNING) {
                return false;
            }
            $entry = self::move($d, $d->account, (float) $line->amount, $line->due_on->toDateString(), $user, toBalanceSheet: false);
            $line->update(['status' => 'posted', 'entry_id' => $entry->id]);
            if (! $d->lines()->where('status', 'pending')->exists()) {
                $d->update(['status' => Deferral::DONE]);
            }

            return true;
        });
    }

    /**
     * Post every share due at a date (today by default).
     *
     * @return array{posted:int,errors:array<int,string>}
     */
    public static function postDue(?string $upTo = null, ?User $user = null): array
    {
        $posted = 0;
        $errors = [];
        $lines = DeferralLine::with('deferral.creator')->where('status', 'pending')->whereDate('due_on', '<=', $upTo ?? self::today())
            ->orderBy('due_on')->orderBy('id')->get();
        foreach ($lines as $line) {
            try {
                $posted += self::postLine($line, $user ?? $line->deferral->creator) ? 1 : 0;
            } catch (InvalidTransition|UnbalancedEntry $e) {
                $errors[] = "{$line->deferral->number}: {$e->getMessage()}";
            }
        }

        return ['posted' => $posted, 'errors' => array_values(array_unique($errors))];
    }

    /** The contract ended early: everything still waiting goes to the result now. */
    public static function stop(Deferral $deferral, User $user, ?string $date = null): Deferral
    {
        return DB::transaction(function () use ($deferral, $user, $date) {
            $d = Deferral::lockForUpdate()->findOrFail($deferral->id)->load('lines', 'account');
            if ($d->status !== Deferral::RUNNING) {
                throw new InvalidTransition('This spreading is already finished.');
            }
            $date ??= self::today();
            if ($date < $d->recorded_on->toDateString()) {
                throw new InvalidTransition('The end date is before the date it was recorded.');
            }
            $entry = self::move($d, $d->account, $d->remaining(), $date, $user, toBalanceSheet: false);
            $d->lines()->where('status', 'pending')->update(['status' => 'cancelled']);
            $d->update(['status' => Deferral::STOPPED, 'stop_entry_id' => $entry->id]);

            return $d->refresh()->load('lines', 'account');
        });
    }
}
