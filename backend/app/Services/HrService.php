<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\ExpenseClaim;
use App\Models\LeaveRequest;
use App\Models\PayrollSetting;
use App\Models\User;
use Carbon\Carbon;
use App\Support\Money;

/**
 * HR workflows: attendance clock in/out, leave requests with an approval
 * workflow and an annual balance, and employee expense claims.
 */
class HrService
{
    // ---------- attendance ----------

    public static function clockIn(Employee $employee, ?string $date, ?string $time): AttendanceRecord
    {
        $date ??= now()->toDateString();
        $record = AttendanceRecord::firstOrNew(['employee_id' => $employee->id, 'work_date' => $date]);
        if ($record->check_in) {
            throw new InvalidTransition("Already clocked in for {$date}.");
        }
        $record->check_in = $time ?? now()->format('H:i:s');
        $record->created_at ??= now();
        $record->save();

        return $record;
    }

    public static function clockOut(Employee $employee, ?string $date, ?string $time): AttendanceRecord
    {
        $date ??= now()->toDateString();
        $record = AttendanceRecord::where('employee_id', $employee->id)->where('work_date', $date)->first();
        if (! $record || ! $record->check_in) {
            throw new InvalidTransition("No clock-in recorded for {$date}.");
        }
        if ($record->check_out) {
            throw new InvalidTransition("Already clocked out for {$date}.");
        }
        $out = $time ?? now()->format('H:i:s');
        $record->check_out = $out;
        $record->hours = round(
            Carbon::parse($record->check_in)->floatDiffInHours(Carbon::parse($out)), Money::SCALE);
        $record->save();

        return $record;
    }

    // ---------- leave ----------

    private static function inclusiveDays(string $start, string $end): float
    {
        $s = Carbon::parse($start);
        $e = Carbon::parse($end);
        if ($e->lt($s)) {
            throw new InvalidTransition('End date is before start date.');
        }

        return $s->diffInDays($e) + 1;
    }

    public static function requestLeave(Employee $employee, string $type, string $start, string $end, string $reason): LeaveRequest
    {
        if (! in_array($type, LeaveRequest::TYPES, true)) {
            throw new InvalidTransition("Unknown leave type: {$type}.");
        }
        $days = self::inclusiveDays($start, $end);
        // Paid annual leave counts jours ouvrables: no Sundays, no public
        // holidays (and no Saturdays when the company says so).
        if ($type === 'annual') {
            $days = HolidayService::leaveDays($start, $end, PayrollSetting::current()->leave_count_saturday);
            if ($days <= 0) {
                throw new InvalidTransition('These dates contain no working day.');
            }
        }

        return LeaveRequest::create([
            'employee_id' => $employee->id,
            'type' => $type,
            'start_date' => $start,
            'end_date' => $end,
            'days' => $days,
            'reason' => $reason,
        ]);
    }

    public static function decideLeave(LeaveRequest $request, bool $approve, User $decider): LeaveRequest
    {
        if ($request->status !== LeaveRequest::STATUS_PENDING) {
            throw new InvalidTransition("Only pending requests can be decided (status: {$request->status}).");
        }
        $request->update([
            'status' => $approve ? LeaveRequest::STATUS_APPROVED : LeaveRequest::STATUS_REJECTED,
            'decided_by' => $decider->id,
            'decided_at' => now(),
        ]);

        return $request;
    }

    /**
     * Paid-leave balance at a date: the opening balance, plus the days earned
     * for each full month worked since hiring (or since the opening balance),
     * minus the approved annual leave taken since then.
     *
     * $asOf is a date, or a year (meaning its last day, or today if sooner).
     */
    public static function leaveBalance(Employee $employee, int|string|null $asOf = null): array
    {
        $today = Carbon::parse(now()->toDateString());
        if (is_int($asOf)) {
            $end = Carbon::create($asOf, 12, 31);
            $at = $end->lt($today) ? $end : $today;
        } else {
            $at = $asOf ? Carbon::parse($asOf) : $today;
        }
        $rate = (float) PayrollSetting::current()->leave_days_per_month;
        $from = $employee->leave_opening_date
            ?? $employee->hire_date
            ?? Carbon::parse($employee->created_at ?? $at)->startOfDay();
        $from = Carbon::parse($from);
        $months = $at->lt($from) ? 0 : (int) floor($from->floatDiffInMonths($at->copy()->addDay()));
        $opening = (float) $employee->leave_opening_balance;
        $earned = round($months * $rate, 2);
        $used = (float) LeaveRequest::where('employee_id', $employee->id)
            ->where('type', 'annual')
            ->where('status', LeaveRequest::STATUS_APPROVED)
            ->whereDate('start_date', '>=', $from->toDateString())
            ->whereDate('start_date', '<=', $at->toDateString())
            ->sum('days');

        return [
            'as_of' => $at->toDateString(),
            'year' => (int) $at->year,
            'since' => $from->toDateString(),
            'months' => $months,
            'rate' => $rate,
            'opening' => $opening,
            'accrued' => $earned,
            'allowance' => round($opening + $earned, 2),
            'used' => $used,
            'remaining' => round($opening + $earned - $used, 2),
        ];
    }

    /** Every active employee's leave at a date, and what the unused days are worth. */
    public static function leaveOverview(string $asOf): array
    {
        $at = Carbon::parse($asOf);
        $daysAMonth = (float) PayrollSetting::current()->monthly_days ?: 26;
        $requests = LeaveRequest::whereYear('start_date', $at->year)->get()->groupBy('employee_id');
        $rows = [];
        foreach (Employee::where('is_active', true)->orderBy('first_name')->get() as $e) {
            $mine = $requests[$e->id] ?? collect();
            $approved = $mine->where('status', LeaveRequest::STATUS_APPROVED);
            $before = $approved->filter(fn ($l) => $l->start_date->lte($at));
            $next = $approved->filter(fn ($l) => $l->start_date->gt($at))->sortBy('start_date')->first();
            $now = $before->first(fn ($l) => $l->end_date->gte($at));
            $b = self::leaveBalance($e, $at->toDateString());
            $rows[] = [
                'employee' => $e->id, 'code' => $e->code, 'name' => $e->fullName(), 'department' => $e->department,
                'since' => $b['since'], 'opening' => $b['opening'], 'accrued' => $b['accrued'], 'used' => $b['used'], 'remaining' => $b['remaining'],
                'pending' => (float) $mine->where('status', LeaveRequest::STATUS_PENDING)->where('type', 'annual')->sum('days'),
                'sick' => (float) $before->where('type', 'sick')->sum('days'), 'unpaid' => (float) $before->where('type', 'unpaid')->sum('days'),
                'away_until' => $now?->end_date->format('Y-m-d'), 'next_start' => $next?->start_date->format('Y-m-d'),
                'value' => round(max(0, $b['remaining']) * (float) $e->base_salary / $daysAMonth, 3),
            ];
        }
        $totals = [];
        foreach (['opening', 'accrued', 'used', 'remaining', 'pending', 'sick', 'unpaid', 'value'] as $k) {
            $totals[$k] = round(array_sum(array_column($rows, $k)), 3);
        }

        return ['as_of' => $at->toDateString(), 'rate' => (float) PayrollSetting::current()->leave_days_per_month, 'rows' => $rows, 'totals' => $totals];
    }

    /** First working day after a leave. */
    public static function backToWork(\Carbon\CarbonInterface $end): string
    {
        $saturday = PayrollSetting::current()->leave_count_saturday;
        for ($d = Carbon::parse($end)->addDay(), $i = 0; $i < 30; $d->addDay(), $i++) {
            if (HolidayService::leaveDays($d->toDateString(), $d->toDateString(), $saturday) > 0) {
                break;
            }
        }

        return $d->toDateString();
    }

    // ---------- expense claims ----------

    public static function submitClaim(Employee $employee, string $date, string $category, float $amount, string $description): ExpenseClaim
    {
        if ($amount <= 0) {
            throw new InvalidTransition('Claim amount must be positive.');
        }

        return ExpenseClaim::create([
            'employee_id' => $employee->id,
            'claim_date' => $date,
            'category' => $category,
            'amount' => round($amount, Money::SCALE),
            'description' => $description,
        ]);
    }

    public static function decideClaim(ExpenseClaim $claim, bool $approve, User $decider): ExpenseClaim
    {
        if ($claim->status !== ExpenseClaim::STATUS_PENDING) {
            throw new InvalidTransition("Only pending claims can be decided (status: {$claim->status}).");
        }
        $claim->update([
            'status' => $approve ? ExpenseClaim::STATUS_APPROVED : ExpenseClaim::STATUS_REJECTED,
            'decided_by' => $decider->id,
            'decided_at' => now(),
        ]);

        return $claim;
    }

    public static function reimburseClaim(ExpenseClaim $claim): ExpenseClaim
    {
        if ($claim->status !== ExpenseClaim::STATUS_APPROVED) {
            throw new InvalidTransition("Only approved claims can be reimbursed (status: {$claim->status}).");
        }
        $claim->update(['status' => ExpenseClaim::STATUS_REIMBURSED]);

        return $claim;
    }
}
