<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\CompanyProfile;
use App\Models\FiscalObligation;
use App\Models\FiscalObligationFiling;
use App\Models\TaxDeclaration;
use App\Models\User;
use App\Support\Money;
use Carbon\Carbon;

/**
 * Every tax deadline between two dates, with its status, and the late
 * penalties a missed one is running up.
 *
 * The monthly declaration is tracked by its TaxDeclaration (done once filed or
 * paid); every other obligation is marked done by hand.
 */
class FiscalCalendarService
{
    /** Deadlines falling on a weekend or a public holiday move to the next business day. */
    public static function workingDay(Carbon $date): Carbon
    {
        $d = $date->copy();
        while (! HolidayService::isBusinessDay($d)) {
            $d->addDay();
        }

        return $d;
    }

    /** Due date of an obligation in a given month (YYYY-MM). */
    public static function dueDate(FiscalObligation $o, string $month): Carbon
    {
        $first = Carbon::parse("{$month}-01");
        $day = $o->day ?: (int) (CompanyProfile::current()->declaration_due_day ?: 28);

        return self::workingDay($first->copy()->setDay(min($day, $first->daysInMonth)));
    }

    /**
     * Penalty for paying `$amount` late (art. 81 CDPF): a monthly rate per
     * month or fraction of a month, plus a fixed rate once the delay passes a
     * number of days, never more than the tax itself.
     *
     * @return array{days: int, months: int, variable: float, fixed: float, total: float}
     */
    public static function penalty(float $amount, Carbon $due, ?Carbon $paidOn = null): array
    {
        $paidOn = ($paidOn ?? now())->copy()->startOfDay();
        $due = $due->copy()->startOfDay();
        $days = (int) $due->diffInDays($paidOn, false);
        if ($days <= 0 || $amount <= 0) {
            return ['days' => max(0, $days), 'months' => 0, 'variable' => 0.0, 'fixed' => 0.0, 'total' => 0.0];
        }

        $months = (int) floor($due->diffInMonths($paidOn));
        if ($due->copy()->addMonthsNoOverflow($months)->lt($paidOn)) {
            $months++;  // a started month counts in full
        }

        $p = CompanyProfile::current();
        $variable = $amount * (float) $p->late_penalty_monthly_rate / 100 * $months;
        $fixed = $days > (int) $p->late_penalty_fixed_after_days ? $amount * (float) $p->late_penalty_fixed_rate / 100 : 0.0;
        $total = min($amount, $variable + $fixed);

        return [
            'days' => $days,
            'months' => $months,
            'variable' => round($variable, Money::SCALE),
            'fixed' => round($fixed, Money::SCALE),
            'total' => round($total, Money::SCALE),
        ];
    }

    /**
     * Deadlines whose due date falls between $from and $to.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function occurrences(Carbon $from, Carbon $to): array
    {
        $today = now()->startOfDay();
        $out = [];
        $obligations = FiscalObligation::where('is_active', true)->get();
        $filings = FiscalObligationFiling::whereIn('fiscal_obligation_id', $obligations->pluck('id'))->get()
            ->keyBy(fn ($f) => $f->fiscal_obligation_id.'|'.$f->due_month);

        // Look one month around the window so a deadline moved past a weekend is not missed.
        $cursor = $from->copy()->subMonth()->startOfMonth();
        $end = $to->copy()->endOfMonth();
        while ($cursor->lte($end)) {
            $month = $cursor->format('Y-m');
            foreach ($obligations as $o) {
                if (! in_array((int) $cursor->month, array_map('intval', $o->months ?? []), true)) {
                    continue;
                }
                $due = self::dueDate($o, $month);
                if ($due->lt($from->copy()->startOfDay()) || $due->gt($to->copy()->endOfDay())) {
                    continue;
                }

                $row = [
                    'obligation' => $o->code,
                    // Deadlines before the calendar was set up are shown but not alerted.
                    'tracked' => $due->gte($o->created_at->copy()->startOfDay()),
                    'label' => $o->label,
                    'due_month' => $month,
                    'due_date' => $due->toDateString(),
                    'alert_days' => (int) $o->alert_days,
                    'subject' => null,
                    'done' => false,
                    'done_at' => null,
                    'amount' => null,
                    'reference' => '',
                    'declaration_id' => null,
                    'declaration_status' => null,
                ];

                if ($o->code === FiscalObligation::MONTHLY_DECLARATION) {
                    // Due in month M for the activity of month M−1.
                    $period = $cursor->copy()->subMonthNoOverflow()->format('Y-m');
                    $d = TaxDeclaration::where('period', $period)->where('kind', TaxDeclaration::KIND_SPONTANEOUS)->first();
                    $row['subject'] = $period;
                    $row['declaration_id'] = $d?->id;
                    $row['declaration_status'] = $d?->status;
                    $row['amount'] = $d ? (float) $d->total_due : null;
                    if ($d && in_array($d->status, [TaxDeclaration::STATUS_FILED, TaxDeclaration::STATUS_PAID], true)) {
                        $row['done'] = true;
                        $row['done_at'] = ($d->paid_at ?? $d->filed_at)?->format('Y-m-d');
                        $row['reference'] = $d->receipt_number;
                    }
                } elseif ($o->code === FiscalObligation::TEJ_CERTIFICATES) {
                    // Due at the end of month M for the payments of month M−1.
                    $period = $cursor->copy()->subMonthNoOverflow()->format('Y-m');
                    $t = TejService::calendarStatus($period);
                    $row['subject'] = $period;
                    $row['amount'] = $t['pending'] ? $t['fine'] : null;
                    $row['tej_pending'] = $t['pending'];
                    if ($t['done']) {
                        $row['done'] = true;
                        $row['done_at'] = $t['filed_at'];
                        $row['reference'] = $t['reference'];
                    }
                } elseif ($f = $filings[$o->id.'|'.$month] ?? null) {
                    $row['done'] = true;
                    $row['done_at'] = $f->done_at?->format('Y-m-d');
                    $row['amount'] = (float) $f->amount;
                    $row['reference'] = $f->reference;
                }

                $daysLeft = (int) $today->diffInDays($due, false);
                $row['days_left'] = $daysLeft;
                $row['status'] = $row['done'] ? 'done'
                    : ($daysLeft < 0 ? 'overdue' : ($daysLeft <= $o->alert_days ? 'due_soon' : 'upcoming'));
                $row['penalty'] = $row['status'] === 'overdue' && $row['amount']
                    ? ($o->code === FiscalObligation::TEJ_CERTIFICATES
                        // Not a late-payment penalty: the fine for certificates not on TEJ (30 %, at least 50 TND each).
                        ? ['days' => -$daysLeft, 'months' => 0, 'variable' => 0.0, 'fixed' => (float) $row['amount'], 'total' => (float) $row['amount']]
                        : self::penalty((float) $row['amount'], $due))
                    : null;

                $out[] = $row;
            }
            $cursor->addMonthNoOverflow();
        }

        usort($out, fn ($a, $b) => [$a['due_date'], $a['obligation']] <=> [$b['due_date'], $b['obligation']]);

        return $out;
    }

    /** Mark a (non-monthly) obligation done for one deadline. */
    public static function markDone(FiscalObligation $o, string $dueMonth, array $data, User $user): FiscalObligationFiling
    {
        if ($o->code === FiscalObligation::MONTHLY_DECLARATION) {
            throw new InvalidTransition('The monthly declaration is done from its own page (file or pay it there).');
        }
        if ($o->code === FiscalObligation::TEJ_CERTIFICATES) {
            throw new InvalidTransition('TEJ certificates are done from the TEJ page (file the month there).');
        }
        if (! in_array((int) substr($dueMonth, 5, 2), array_map('intval', $o->months ?? []), true)) {
            throw new InvalidTransition("{$o->label} has no deadline in {$dueMonth}.");
        }

        return FiscalObligationFiling::updateOrCreate(
            ['fiscal_obligation_id' => $o->id, 'due_month' => $dueMonth],
            [
                'done_at' => $data['done_at'],
                'amount' => $data['amount'] ?? 0,
                'penalties' => $data['penalties'] ?? 0,
                'reference' => $data['reference'] ?? '',
                'notes' => $data['notes'] ?? '',
                'created_by' => $user->id,
            ],
        );
    }
}
