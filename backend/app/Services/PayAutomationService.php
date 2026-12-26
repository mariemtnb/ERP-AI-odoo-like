<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\EmployeePayItem;
use App\Models\EmployeeSalaryChange;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\PayslipLine;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a payslip works out by itself: the salary of the month when it changed,
 * the time worked, the repeating bonuses and allowances, the back pay owed when
 * a raise reaches back over months already paid, and the advances to recover.
 */
class PayAutomationService
{
    public const BACK_PAY = 'RAPPEL_';

    /** Labour Code, art. 150: an advance is recovered by one tenth of the pay at most. */
    public const ADVANCE_SHARE = 0.10;

    // ---------------- the salary of a month ----------------

    /** Monthly salary of an employee for a month, shared by days when it changes during it. */
    public static function salaryFor(Employee $employee, Carbon $month): float
    {
        $changes = EmployeeSalaryChange::where('employee_id', $employee->id)->orderBy('effective_date')->orderBy('id')->get();
        $end = $month->copy()->endOfMonth()->toDateString();
        $later = $changes->first(fn ($c) => $c->effective_date->toDateString() > $end);
        $last = $later ? (float) $later->old_salary : (float) $employee->base_salary;
        $during = $changes->filter(fn ($c) => $c->reason !== 'hire' && $c->effective_date->toDateString() <= $end
            && $c->effective_date->toDateString() > $month->copy()->startOfMonth()->toDateString())->values();
        if ($during->isEmpty()) {
            return round($last, 3);
        }

        return self::shareByDays((float) $during[0]->old_salary, $during, $month, $last);
    }

    /** Average salary of the month: $start until the first change, then each new salary from its date. */
    private static function shareByDays(float $start, Collection $changes, Carbon $month, ?float $last = null): float
    {
        $days = $month->daysInMonth;
        $first = $month->copy()->startOfMonth();
        $sum = 0.0;
        $salary = $start;
        $from = 0;
        foreach ($changes as $i => $c) {
            $day = max(0, (int) $first->diffInDays($c->effective_date, false));
            $sum += $salary * ($day - $from);
            $from = $day;
            $salary = $last !== null && $i === $changes->count() - 1 ? $last : (float) $c->new_salary;
        }

        return round(($sum + $salary * ($days - $from)) / $days, 3);
    }

    /** Record a new base salary from a date; months already paid give rise to back pay. */
    public static function changeSalary(Employee $employee, float $salary, string $from, ?User $user): Employee
    {
        if (abs($salary - (float) $employee->base_salary) < 0.0005) {
            return $employee;
        }

        return DB::transaction(function () use ($employee, $salary, $from, $user) {
            EmployeeSalaryChange::create([
                'employee_id' => $employee->id, 'effective_date' => $from, 'old_salary' => (float) $employee->base_salary, 'new_salary' => round($salary, 3),
                'old_grid_id' => $employee->salary_grid_id, 'new_grid_id' => $employee->salary_grid_id, 'reason' => 'manual', 'created_by' => $user?->id,
            ]);
            $employee->update(['base_salary' => round($salary, 3)]);

            return $employee;
        });
    }

    // ---------------- lines of the payslip ----------------

    /** Every automatic line of an employee's payslip for a month. */
    public static function lines(Employee $employee, Carbon $month, float $base, ?Payslip $slip = null): array
    {
        return array_merge(
            WorkTimeService::lines($employee, $month, $base),
            self::recurring($employee, $month, $base),
            array_map(fn ($r) => $r['line'], self::backPay($employee, $month, $slip?->id)),
        );
    }

    /** Repeating bonuses, allowances and deductions due in the month. */
    private static function recurring(Employee $employee, Carbon $month, float $base): array
    {
        $rows = EmployeePayItem::with('item')->where('employee_id', $employee->id)
            ->where(fn ($q) => $q->whereNull('start_date')->orWhereDate('start_date', '<=', $month->copy()->endOfMonth()->toDateString()))
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $month->copy()->startOfMonth()->toDateString()))
            ->orderBy('id')->get()
            ->filter(fn ($r) => $r->item?->is_active && (! $r->months || in_array($month->month, $r->months, false)));
        $lines = [];
        foreach ($rows as $r) {
            $amount = $r->item->amountFor($base, (float) $r->value, (float) $r->score);
            if ($amount > 0) {
                $lines[] = [
                    'type' => $r->item->type, 'kind' => 'recurring', 'item_code' => $r->item->code, 'amount' => $amount,
                    'label' => PayrollService::itemLabel($r->item, (float) $r->value, (float) $r->score),
                    'is_bonus' => $r->item->type === PayslipLine::EARNING,
                    'social' => $r->item->social, 'permanent' => $r->item->permanent, 'taxable' => $r->item->taxable,
                    'one_off' => $r->item->one_off || $r->months,
                    'rate_percent' => $r->item->calc === 'fixed' ? null : (float) $r->value,
                    'score_percent' => $r->item->calc === 'score' ? (float) $r->score : null,
                ];
            }
        }

        return $lines;
    }

    /**
     * Back pay: a raise recorded after a month was approved, but effective
     * during or before it. The difference covers the salary and what follows
     * it (overtime, absences, bonuses in % of the salary), less any back pay
     * already given for the same month.
     *
     * @return list<array{month: string, paid_salary: float, due_salary: float, amount: float, line: array}>
     */
    public static function backPay(Employee $employee, Carbon $month, ?int $slipId = null, bool $countDrafts = true): array
    {
        $changes = EmployeeSalaryChange::where('employee_id', $employee->id)->orderBy('effective_date')->orderBy('id')->get();
        if ($changes->isEmpty()) {
            return [];
        }
        $given = PayslipLine::where('item_code', 'like', self::BACK_PAY.'%')
            ->whereHas('payslip', fn ($q) => $q->where('employee_id', $employee->id)->when($slipId, fn ($w) => $w->whereKeyNot($slipId))
                ->when(! $countDrafts, fn ($w) => $w->whereHas('run', fn ($r) => $r->where('status', '!=', PayrollRun::STATUS_DRAFT))))
            ->get()->groupBy('item_code')->map(fn ($g) => (float) $g->sum('amount'));
        $slips = Payslip::with('run', 'lines')->where('employee_id', $employee->id)
            ->whereHas('run', fn ($q) => $q->where('status', '!=', PayrollRun::STATUS_DRAFT)->whereDate('period_month', '<', $month->copy()->startOfMonth()->toDateString()))
            ->get()->sortBy(fn ($s) => $s->run->period_month);
        $out = [];
        foreach ($slips as $s) {
            $m = Carbon::parse($s->run->period_month);
            $closed = $s->run->approved_at ?? $s->updated_at;
            $late = $changes->filter(fn ($c) => $c->created_at && $c->created_at->gte($closed)
                && $c->effective_date->toDateString() <= $m->copy()->endOfMonth()->toDateString())->values();
            if ($late->isEmpty()) {
                continue;
            }
            $base = (float) $s->base_salary;
            $due = self::shareByDays($base, $late, $m);
            // Overtime, absences and percentages were worked out on the old salary.
            $follows = $s->lines->filter(fn ($l) => ! str_starts_with($l->item_code, self::BACK_PAY) && $l->type !== PayslipLine::DEDUCTION
                && ($l->rate_percent !== null || in_array($l->kind, ['overtime', 'late', 'absence'], true)))
                ->sum(fn ($l) => ($l->type === PayslipLine::REDUCTION ? -1 : 1) * (float) $l->amount);
            $code = self::BACK_PAY.$m->format('Y-m');
            $amount = round(($due - $base) * ($base > 0 ? 1 + $follows / $base : 1) - ($given[$code] ?? 0), 3);
            if ($amount > 0.001) {
                $out[] = [
                    'month' => $m->format('Y-m'), 'paid_salary' => $base, 'due_salary' => $due, 'amount' => $amount,
                    'line' => ['type' => PayslipLine::EARNING, 'kind' => 'backpay', 'item_code' => $code, 'label' => 'Rappel de salaire — '.$m->format('m/Y'),
                        'amount' => $amount, 'permanent' => true, 'one_off' => true],
                ];
            }
        }

        return $out;
    }

    // ---------------- advances ----------------

    /** What can still be taken from the pay for an "avance", one tenth in all. */
    public static function monthlyCap(float $salary): float
    {
        return floor($salary * self::ADVANCE_SHARE * 1000) / 1000;
    }

    /** What an advance takes from one month's pay, as planned. */
    public static function plannedAmount(EmployeeAdvance $a, float $salary): float
    {
        $cap = $a->kind === EmployeeAdvance::KIND_ADVANCE ? self::monthlyCap($salary) : $salary;

        return (float) min($a->monthly_amount !== null ? (float) $a->monthly_amount : $cap, $cap);
    }

    /** Put the advances not yet on a draft payslip on it. Returns how many were added. */
    public static function recoverAdvances(Payslip $slip): int
    {
        $salary = (float) $slip->base_salary;
        $present = $slip->lines()->whereNotNull('employee_advance_id')->get();
        $kinds = EmployeeAdvance::whereIn('id', $present->pluck('employee_advance_id'))->pluck('kind', 'id');
        $room = $salary - (float) $present->sum('amount');
        $tenth = self::monthlyCap($salary) - (float) $present->filter(fn ($l) => ($kinds[$l->employee_advance_id] ?? '') === EmployeeAdvance::KIND_ADVANCE)->sum('amount');
        $added = 0;
        $advances = EmployeeAdvance::where('employee_id', $slip->employee_id)->where('status', EmployeeAdvance::STATUS_PAID)
            ->whereNotIn('id', $present->pluck('employee_advance_id'))->orderBy('id')->get();
        foreach ($advances as $a) {
            $elsewhere = (float) PayslipLine::where('employee_advance_id', $a->id)
                ->whereHas('payslip.run', fn ($q) => $q->where('status', PayrollRun::STATUS_DRAFT))->sum('amount');
            $isAdvance = $a->kind === EmployeeAdvance::KIND_ADVANCE;
            $amount = round(min(self::plannedAmount($a, $salary), $a->remaining() - $elsewhere, $room, $isAdvance ? $tenth : INF), 3);
            if ($amount <= 0) {
                continue;
            }
            PayslipLine::create([
                'payslip_id' => $slip->id, 'type' => PayslipLine::DEDUCTION, 'amount' => $amount, 'employee_advance_id' => $a->id,
                'label' => ($isAdvance ? 'Remboursement avance' : 'Récupération acompte').' — '.$a->number,
            ]);
            $room -= $amount;
            $tenth -= $isAdvance ? $amount : 0;
            $added++;
        }

        return $added;
    }

    // ---------------- raises ----------------

    /**
     * A raise for several employees at once, in % or as an amount.
     *
     * @return int how many salaries changed
     */
    public static function raise(array $employeeIds, ?float $percent, ?float $amount, string $from, User $user): int
    {
        if (($percent ?? 0) <= 0 && ($amount ?? 0) <= 0) {
            throw new InvalidTransition('Enter the raise, in % or as an amount.');
        }
        $employees = Employee::where('is_active', true)->when($employeeIds, fn ($q) => $q->whereIn('id', $employeeIds))->get();

        return DB::transaction(fn () => $employees->each(fn ($e) => self::changeSalary($e,
            (float) $e->base_salary * (1 + ($percent ?? 0) / 100) + ($amount ?? 0), $from, $user))->count());
    }
}
