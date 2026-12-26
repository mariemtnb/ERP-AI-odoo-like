<?php

namespace App\Services;

use App\Models\CompanyProfile;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\PayslipLine;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/** Tax and contributions, payroll journal (livre de paie) and the yearly record of an employee. */
class PayReportService
{
    private const SUMS = ['base', 'overtime', 'bonuses', 'back_pay', 'absences', 'gross', 'social_base', 'cnss_employee', 'cnss_employer',
        'taxable', 'irpp', 'css', 'advances', 'deductions', 'net'];

    /** Payslips whose month falls in [from, to], oldest first. */
    public static function slips(string $from, string $to, ?int $employeeId = null, bool $drafts = true): Collection
    {
        return Payslip::with(['employee', 'run', 'lines'])
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
            ->whereHas('run', fn ($q) => $q->whereDate('period_month', '>=', $from)->whereDate('period_month', '<=', $to)
                ->when(! $drafts, fn ($w) => $w->where('status', '!=', PayrollRun::STATUS_DRAFT)))
            ->get()->sortBy(fn ($s) => $s->run->period_month->format('Y-m').$s->employee?->fullName())->values();
    }

    /** The figures of one payslip, bonuses, overtime and back pay apart. */
    public static function row(Payslip $s): array
    {
        $earned = $s->lines->where('type', PayslipLine::EARNING);
        $sum = fn ($set) => round((float) $set->sum('amount'), 3);
        $overtime = $sum($earned->where('kind', 'overtime'));
        $back = $sum($earned->where('kind', 'backpay'));

        return [
            'month' => $s->run->period_month->format('Y-m'), 'status' => $s->run->status, 'payslip' => $s->id,
            'employee' => $s->employee_id, 'code' => $s->employee?->code, 'name' => $s->employee?->fullName(), 'fund' => $s->social_fund,
            'base' => (float) $s->base_salary, 'overtime' => $overtime, 'back_pay' => $back,
            'bonuses' => round((float) $s->earnings_total - $overtime - $back, 3), 'absences' => (float) $s->absence_total,
            'gross' => (float) $s->gross_pay, 'social_base' => (float) $s->social_base,
            'cnss_employee' => (float) $s->cnss_employee, 'cnss_employer' => (float) $s->cnss_employer,
            'taxable' => (float) $s->taxable_base, 'irpp' => (float) $s->irpp, 'css' => (float) $s->css,
            'advances' => (float) $s->advance_recovered, 'deductions' => (float) $s->deductions_total, 'net' => (float) $s->net_pay,
        ];
    }

    public static function totals(array $rows): array
    {
        $t = [];
        foreach (self::SUMS as $k) {
            $t[$k] = round(array_sum(array_column($rows, $k)), 3);
        }

        return $t;
    }

    /** Payroll journal of a period, month by month. */
    public static function journal(string $from, string $to): array
    {
        $months = [];
        foreach (self::slips($from, $to)->groupBy(fn ($s) => $s->run->period_month->format('Y-m')) as $month => $slips) {
            $rows = $slips->map(fn ($s) => self::row($s))->all();
            $months[] = ['month' => $month, 'draft' => $slips->contains(fn ($s) => $s->run->status === PayrollRun::STATUS_DRAFT), 'rows' => $rows, 'totals' => self::totals($rows)];
        }

        return ['from' => $from, 'to' => $to, 'months' => $months, 'totals' => self::totals(array_merge([], ...array_column($months, 'rows')))];
    }

    /** Fiche individuelle: the twelve months of an employee, with raises and advances. */
    public static function record(Employee $employee, int $year): array
    {
        $slips = self::slips("{$year}-01-01", "{$year}-12-31", $employee->id);
        $rows = $slips->map(fn ($s) => self::row($s) + ['leave_taken' => 0.0])->all();
        $months = array_fill(1, 12, null);
        foreach (collect($rows)->groupBy(fn ($r) => (int) substr($r['month'], 5)) as $m => $g) {
            $months[$m] = self::totals($g->all()) + ['draft' => $g->contains(fn ($r) => $r['status'] === PayrollRun::STATUS_DRAFT)];
        }

        return [
            'year' => $year, 'months' => $months, 'totals' => self::totals($rows), 'count' => count($rows),
            'raises' => $employee->salaryChanges()->with('newGrid')->whereYear('effective_date', $year)->get()->reverse()->values(),
            'advances' => $employee->advances()->whereIn('status', ['paid', 'recovered'])->whereYear('paid_at', $year)->get()->reverse()->values(),
            'leave' => HrService::leaveBalance($employee, $year),
        ];
    }

    /**
     * Contributions and tax of every employee for a period. A month without a
     * payroll yet is worked out from the present salaries.
     */
    public static function taxes(string $from, string $to, bool $year): array
    {
        $slips = self::slips($from, $to);
        $estimated = false;
        if ($slips->isEmpty() && ! $year) {
            $estimated = true;
            $slips = Employee::where('is_active', true)->orderBy('first_name')->get()->map(fn ($e) => self::estimate($e, Carbon::parse($from)));
        }
        $profile = CompanyProfile::current();
        $rows = [];
        foreach ($slips->groupBy('employee_id') as $group) {
            $list = $group->map(fn ($s) => self::row($s))->all();
            $row = self::totals($list) + ['employee' => $list[0]['employee'], 'code' => $list[0]['code'], 'name' => $list[0]['name'], 'fund' => $list[0]['fund'],
                'months' => count($list), 'payslip' => $year ? null : $list[0]['payslip']];
            if ($year) {
                $e = $group->first()->employee;
                // The tax really due on the year, against the twelfths withheld.
                $income = $group->sum(fn ($s) => (float) $s->gross_pay - (float) $s->lines->where('type', PayslipLine::EARNING)->where('taxable', false)->sum('amount') - (float) $s->cnss_employee);
                $due = TunisianPayrollTax::annual(max(0.0, (float) $income), (bool) $e?->head_of_family, (int) $e?->dependent_children);
                $row += ['tax_due' => round($due['irpp'] + $due['css'], 3), 'difference' => round($due['irpp'] + $due['css'] - $row['irpp'] - $row['css'], 3)];
            }
            $rows[] = $row;
        }
        $totals = self::totals($rows);
        $tfp = round($totals['gross'] * (float) $profile->tfp_rate / 100, 3);
        $foprolos = round($totals['gross'] * (float) $profile->foprolos_rate / 100, 3);
        $fund = fn (string $f) => round(collect($rows)->where('fund', $f)->sum(fn ($r) => $r['cnss_employee'] + $r['cnss_employer']), 3);

        return [
            'from' => $from, 'to' => $to, 'estimated' => $estimated,
            'draft' => ! $estimated && $slips->contains(fn ($s) => $s->run->status === PayrollRun::STATUS_DRAFT),
            'rows' => $rows, 'totals' => $totals,
            'to_pay' => ['cnss' => $fund('cnss'), 'cnrps' => $fund('cnrps'), 'tax' => round($totals['irpp'] + $totals['css'], 3), 'tfp' => $tfp, 'foprolos' => $foprolos],
        ];
    }

    /** An unsaved payslip for a month that has no payroll yet. */
    public static function estimate(Employee $e, Carbon $month): Payslip
    {
        $slip = new Payslip(['employee_id' => $e->id, 'base_salary' => PayAutomationService::salaryFor($e, $month->copy())]);
        $slip->setRelation('employee', $e);
        $slip->setRelation('run', new PayrollRun(['period_month' => $month->toDateString()]));
        $slip->setRelation('lines', collect(PayAutomationService::lines($e, $month->copy(), (float) $slip->base_salary))->map(fn ($l) => new PayslipLine($l)));

        return self::fill($slip);
    }

    private static function fill(Payslip $s): Payslip
    {
        $sum = fn (string $type) => round((float) $s->lines->where('type', $type)->sum('amount'), 3);
        $gross = round(max(0.0, (float) $s->base_salary + $sum(PayslipLine::EARNING) - $sum(PayslipLine::REDUCTION)), 3);
        [$scheme, $tax] = PayrollService::charges($s->employee, (float) $s->base_salary, $gross, $s->lines);

        return $s->fill([
            'earnings_total' => $sum(PayslipLine::EARNING), 'absence_total' => $sum(PayslipLine::REDUCTION), 'deductions_total' => $sum(PayslipLine::DEDUCTION),
            'gross_pay' => $gross, 'social_fund' => $scheme?->fund ?? 'none', 'social_base' => $tax['social_base'], 'social_detail' => $tax['detail'],
            'cnss_employee' => $tax['cnss_employee'], 'cnss_employer' => $tax['cnss_employer'], 'taxable_base' => $tax['taxable_base'],
            'irpp' => $tax['irpp'], 'css' => $tax['css'],
            'net_pay' => round($gross - $tax['cnss_employee'] - $tax['irpp'] - $tax['css'] - $sum(PayslipLine::DEDUCTION), 3),
        ]);
    }

    /** How the contributions and the tax of one employee's month are found, step by step. */
    public static function taxSteps(Employee $employee, string $month): array
    {
        $m = Carbon::parse($month)->startOfMonth();
        $saved = self::slips($m->toDateString(), $m->copy()->endOfMonth()->toDateString(), $employee->id)->last();
        $slip = $saved ?? self::estimate($employee, $m);
        $gross = (float) $slip->gross_pay;
        [$scheme, $tax] = PayrollService::charges($employee, (float) $slip->base_salary, $gross, $slip->lines);

        return [
            'employee' => $employee->id, 'name' => $employee->fullName(), 'month' => $m->format('Y-m'), 'estimated' => ! $saved,
            'gross' => $gross, 'not_taxable' => round((float) $slip->lines->where('type', PayslipLine::EARNING)->where('taxable', false)->sum('amount'), 3),
            'scheme' => $scheme?->name, 'detail' => $tax['detail'], 'cnss_employee' => $tax['cnss_employee'], 'cnss_employer' => $tax['cnss_employer'],
            'irpp' => $tax['irpp'], 'css' => $tax['css'], 'steps' => $tax['steps'],
            // Rates or the family situation changed after the payslip was approved.
            'changed' => $saved && abs($tax['irpp'] + $tax['css'] + $tax['cnss_employee'] - (float) $saved->irpp - (float) $saved->css - (float) $saved->cnss_employee) > 0.002,
        ];
    }
}
