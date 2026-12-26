<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\PayrollRun;
use App\Models\PayrollSetting;
use App\Models\Payslip;
use App\Models\PayslipLine;
use App\Models\User;
use App\Models\WorkTimeEntry;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

/**
 * Overtime, lateness and absences, and the payslip lines they produce.
 *
 *   hourly rate = base salary / monthly hours (48 h a week → 208 h)
 *   daily rate  = base salary / 26 working days (Labour Code, art. 114)
 *
 *   overtime  + hours × hourly rate × (1 + premium)          (art. 90)
 *   lateness  − hours × hourly rate, unless excused
 *   absence   − working days × daily rate × (100 − paid %)
 *
 * The law allows no fine on top: only the time not worked is withheld.
 */
class WorkTimeService
{
    /** Labour Code, art. 93: never more than 60 hours a week, overtime included. */
    public const WEEKLY_CAP = 60;

    public static function record(Employee $employee, array $data, User $user, ?WorkTimeEntry $entry = null): WorkTimeEntry
    {
        $settings = PayrollSetting::current();
        $kind = $data['kind'];
        $date = Carbon::parse($data['work_date'])->toDateString();
        $row = ['employee_id' => $employee->id, 'kind' => $kind, 'work_date' => $date, 'end_date' => null, 'hours' => 0, 'days' => 0,
            'rate_code' => '', 'absence_type' => '', 'justified' => (bool) ($data['justified'] ?? false),
            'certificate_ref' => '', 'certificate_date' => null, 'note' => $data['note'] ?? ''];

        if ($kind === WorkTimeEntry::ABSENCE) {
            $type = collect($settings->absenceTypes())->firstWhere('code', $data['absence_type'] ?? '');
            if (! $type) {
                throw new InvalidTransition('Choose the type of absence.');
            }
            $end = Carbon::parse($data['end_date'] ?? $date)->toDateString();
            if ($end < $date) {
                throw new InvalidTransition('End date is before start date.');
            }
            $working = HolidayService::leaveDays($date, $end, $settings->leave_count_saturday);
            if ($working <= 0) {
                throw new InvalidTransition('These dates contain no working day.');
            }
            // Half days are typed; otherwise the working days between the dates.
            $days = isset($data['days']) && (float) $data['days'] > 0 ? (float) $data['days'] : $working;
            if ($days > $working) {
                throw new InvalidTransition("These dates contain only {$working} working days.");
            }
            if ($type['code'] === 'unjustified') {
                $row['justified'] = false;
            }
            $row = ['end_date' => $end, 'days' => $days, 'absence_type' => $type['code'],
                'certificate_ref' => $data['certificate_ref'] ?? '', 'certificate_date' => $data['certificate_date'] ?? null] + $row;
        } else {
            $hours = (float) ($data['hours'] ?? 0);
            if ($hours <= 0 || $hours > 24) {
                throw new InvalidTransition('Enter a number of hours between 0 and 24.');
            }
            $row['hours'] = round($hours, 2);
            if ($kind === WorkTimeEntry::OVERTIME) {
                $code = $data['rate_code'] ?? '' ?: self::suggestRate($date);
                if (! collect($settings->overtimeRates())->firstWhere('code', $code)) {
                    throw new InvalidTransition("Unknown overtime rate: {$code}.");
                }
                $row['rate_code'] = $code;
            }
        }

        $last = $row['end_date'] ?? $date;
        foreach (array_filter([$date, $last, $entry?->work_date?->toDateString(), $entry?->lastDay()]) as $day) {
            self::guardOpenMonth($employee, $day);
        }
        if ($kind === WorkTimeEntry::ABSENCE) {
            $clash = WorkTimeEntry::where('employee_id', $employee->id)->where('kind', WorkTimeEntry::ABSENCE)
                ->whereKeyNot($entry?->id ?? 0)->whereDate('work_date', '<=', $last)->whereDate('end_date', '>=', $date)->exists();
            if ($clash) {
                throw new InvalidTransition('An absence is already recorded on these dates.');
            }
        }
        if ($entry) {
            $entry->update($row);

            return $entry->refresh();
        }

        return WorkTimeEntry::create($row + ['created_by' => $user->id]);
    }

    public static function remove(WorkTimeEntry $entry): void
    {
        self::guardOpenMonth($entry->employee, $entry->work_date->toDateString());
        self::guardOpenMonth($entry->employee, $entry->lastDay());
        $entry->delete();
    }

    /** A month whose payroll is approved is closed: its payslips are booked. */
    private static function guardOpenMonth(Employee $employee, string $date): void
    {
        $closed = Payslip::where('employee_id', $employee->id)->whereHas('run', fn ($q) => $q
            ->whereIn('status', [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID])
            ->whereDate('period_month', Carbon::parse($date)->startOfMonth()->toDateString()))->exists();
        if ($closed) {
            throw new InvalidTransition('The payroll of this month is already approved.');
        }
    }

    /** Usual premium of a day: rest day or holiday, else the one of the weekly regime (art. 90). */
    public static function suggestRate(string $date): string
    {
        $s = PayrollSetting::current();
        $codes = array_column($s->overtimeRates(), 'code');
        $want = Carbon::parse($date)->isSunday() || HolidayService::isHoliday($date) ? 'holiday' : ((float) $s->weekly_hours >= 48 ? 'ot75' : 'ot25');

        return in_array($want, $codes, true) ? $want : $codes[0];
    }

    /** Working days of [from, to] that fall in the month. */
    private static function daysInMonth(string $from, string $to, Carbon $month): float
    {
        $a = max($from, $month->copy()->startOfMonth()->toDateString());
        $b = min($to, $month->copy()->endOfMonth()->toDateString());

        return $a > $b ? 0.0 : HolidayService::leaveDays($a, $b, PayrollSetting::current()->leave_count_saturday);
    }

    /** Percentage of pay kept during an absence. Unexcused: nothing. */
    public static function paidPercent(array $type, bool $justified, string $fund): float
    {
        return ! $justified ? 0.0 : (float) ($fund === 'cnrps' ? ($type['paid_percent_cnrps'] ?? $type['paid_percent']) : $type['paid_percent']);
    }

    /**
     * What the month's time adds to, or takes from, a base salary.
     *
     * @return list<array> payslip line attributes
     */
    public static function lines(Employee $employee, Carbon $month, float $base): array
    {
        $settings = PayrollSetting::current();
        $from = $month->copy()->startOfMonth()->toDateString();
        $to = $month->copy()->endOfMonth()->toDateString();
        $hourly = $base / $settings->monthlyHours();
        $daily = $base / ((float) $settings->monthly_days ?: 26);
        $num = fn (float $n) => rtrim(rtrim(number_format($n, 2, ',', ''), '0'), ',');
        $entries = WorkTimeEntry::where('employee_id', $employee->id)->whereDate('work_date', '<=', $to)
            ->where(fn ($q) => $q->whereDate('work_date', '>=', $from)->orWhereDate('end_date', '>=', $from))
            ->orderBy('work_date')->orderBy('id')->get();
        $lines = [];

        foreach ($entries->where('kind', WorkTimeEntry::OVERTIME)->groupBy('rate_code') as $code => $group) {
            $rate = collect($settings->overtimeRates())->firstWhere('code', $code);
            $hours = (float) $group->sum('hours');
            if ($rate) {
                $lines[] = ['type' => PayslipLine::EARNING, 'kind' => 'overtime', 'item_code' => 'OT_'.$code, 'label' => $rate['label'].' — '.$num($hours).' h',
                    'amount' => round($hours * $hourly * (1 + (float) $rate['rate'] / 100), 3), 'hours' => $hours, 'rate_percent' => (float) $rate['rate']];
            }
        }

        $late = (float) $entries->where('kind', WorkTimeEntry::LATE)->where('justified', false)->sum('hours');
        if ($late > 0) {
            $lines[] = ['type' => PayslipLine::REDUCTION, 'kind' => 'late', 'item_code' => 'LATE', 'label' => 'Retards — '.$num($late).' h',
                'amount' => round($late * $hourly, 3), 'hours' => $late];
        }

        // Absences recorded here, then the approved sick and unpaid leave not already covered by one.
        $absent = [];
        $covered = [];
        foreach ($entries->where('kind', WorkTimeEntry::ABSENCE) as $e) {
            $all = HolidayService::leaveDays($e->work_date->toDateString(), $e->lastDay(), $settings->leave_count_saturday);
            $inMonth = self::daysInMonth($e->work_date->toDateString(), $e->lastDay(), $month);
            $absent[] = [$e->absence_type, $e->justified, $all > 0 ? (float) $e->days * $inMonth / $all : 0.0];
            foreach (CarbonPeriod::create($e->work_date, $e->lastDay()) as $d) {
                $covered[$d->toDateString()] = true;
            }
        }
        $leave = LeaveRequest::where('employee_id', $employee->id)->where('status', LeaveRequest::STATUS_APPROVED)->whereIn('type', ['sick', 'unpaid'])
            ->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from)->get();
        foreach ($leave as $l) {
            $days = 0.0;
            foreach (CarbonPeriod::create(max($from, $l->start_date->toDateString()), min($to, $l->end_date->toDateString())) as $d) {
                $days += isset($covered[$d->toDateString()]) ? 0 : self::daysInMonth($d->toDateString(), $d->toDateString(), $month);
            }
            $absent[] = [$l->type === 'sick' ? 'sick' : 'unpaid', true, $days];
        }

        $sums = [];
        foreach ($absent as [$code, $justified, $days]) {
            $key = $code.($justified ? '' : '!');
            $sums[$key] = [$code, $justified, ($sums[$key][2] ?? 0) + $days];
        }
        foreach ($sums as [$code, $justified, $days]) {
            $type = collect($settings->absenceTypes())->firstWhere('code', $code) ?? ['code' => $code, 'label' => $code, 'paid_percent' => 0];
            $lost = 100 - self::paidPercent($type, $justified, $employee->social_fund ?: 'cnss');
            if ($days > 0 && $lost > 0) {
                $lines[] = ['type' => PayslipLine::REDUCTION, 'kind' => 'absence', 'item_code' => 'ABS_'.$code.($justified ? '' : '_NJ'),
                    'label' => $type['label'].($justified || $code === 'unjustified' ? '' : ' (non justifiée)').' — '.$num($days).' j',
                    'amount' => round($days * $daily * $lost / 100, 3), 'days' => round($days, 2), 'rate_percent' => $lost];
            }
        }

        // A month has 25 to 27 working days: the deduction never exceeds the salary.
        $room = $base;
        foreach ($lines as &$l) {
            if ($l['type'] === PayslipLine::REDUCTION) {
                $l['amount'] = round(min($l['amount'], $room), 3);
                $room = round($room - $l['amount'], 3);
            }
        }

        return array_values(array_filter($lines, fn ($l) => $l['amount'] > 0));
    }

    /** Bring the automatic lines of a draft payslip up to date. True when something changed. */
    public static function sync(Payslip $slip): bool
    {
        $wanted = $slip->employee ? PayAutomationService::lines($slip->employee, Carbon::parse($slip->run->period_month), (float) $slip->base_salary, $slip) : [];
        $sign = fn ($l) => implode('|', [$l['item_code'], $l['label'], number_format((float) $l['amount'], 3, '.', ''),
            // a change in what the line counts in is a change too
            ...array_map(fn ($k) => (int) ($l[$k] ?? ($k === 'social' || $k === 'taxable')), ['social', 'permanent', 'taxable', 'one_off'])]);
        $current = $slip->lines()->where('auto', true)->orderBy('id')->get();
        if ($current->map($sign)->all() === array_map($sign, $wanted)) {
            return false;
        }
        DB::transaction(function () use ($slip, $wanted) {
            $slip->lines()->where('auto', true)->delete();
            foreach ($wanted as $l) {
                PayslipLine::create($l + ['payslip_id' => $slip->id, 'auto' => true]);
            }
        });

        return true;
    }

    /** Totals of a month per employee, with the legal warnings. */
    public static function summary(string $month, ?int $employeeId = null): array
    {
        $m = Carbon::parse($month)->startOfMonth();
        $settings = PayrollSetting::current();
        $out = [];
        foreach (Employee::where('is_active', true)->when($employeeId, fn ($q) => $q->whereKey($employeeId))->orderBy('first_name')->get() as $e) {
            $lines = collect(self::lines($e, $m, (float) $e->base_salary));
            $weeks = WorkTimeEntry::where('employee_id', $e->id)->where('kind', WorkTimeEntry::OVERTIME)
                ->whereDate('work_date', '>=', $m->copy()->startOfWeek()->toDateString())->whereDate('work_date', '<=', $m->copy()->endOfMonth()->endOfWeek()->toDateString())
                ->get()->groupBy(fn ($x) => $x->work_date->format('o-W'))->map(fn ($g) => (float) $g->sum('hours'));
            $out[] = [
                'employee' => $e->id, 'employee_name' => $e->fullName(),
                'overtime_hours' => round((float) $lines->where('kind', 'overtime')->sum('hours'), 2),
                'late_hours' => round((float) $lines->where('kind', 'late')->sum('hours'), 2),
                'absence_days' => round((float) $lines->where('kind', 'absence')->sum('days'), 2),
                'added' => round((float) $lines->where('type', PayslipLine::EARNING)->sum('amount'), 3),
                'removed' => round((float) $lines->where('type', PayslipLine::REDUCTION)->sum('amount'), 3),
                'over_weekly_cap' => (bool) $weeks->first(fn ($h) => $h + (float) $settings->weekly_hours > self::WEEKLY_CAP),
            ];
        }

        return $out;
    }
}
