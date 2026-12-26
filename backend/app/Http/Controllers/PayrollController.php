<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Exceptions\UnbalancedEntry;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\PayslipLine;
use App\Services\PayrollService;
use App\Support\DrfPagination;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Employees, advances on salary, and monthly pay runs. */
class PayrollController extends Controller
{
    // ---------------- employees ----------------

    public function employees(Request $request)
    {
        $query = Employee::with('bankAccount')->orderBy('first_name');
        if ($request->boolean('active_only')) {
            $query->where('is_active', true);
        }
        if ($search = $request->query('search')) {
            $query->where(fn ($q) => $q
                ->where('first_name', 'ilike', "%{$search}%")
                ->orWhere('job_title', 'ilike', "%{$search}%")
                ->orWhere('last_name', 'ilike', "%{$search}%")
                ->orWhere('code', 'ilike', "%{$search}%"));
        }

        return response()->json(
            DrfPagination::paginate($query, $request, fn (Employee $e) => $e->toApi())
        );
    }

    public function showEmployee(Employee $employee)
    {
        return response()->json($employee->load('bankAccount')->toApi() + [
            'advances' => $employee->advances->map(fn (EmployeeAdvance $a) => $a->toApi())->values()->all(),
        ]);
    }

    public function storeEmployee(Request $request)
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:120'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'title' => ['sometimes', 'nullable', 'string', 'max:60'],
            'qualifications' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'social_fund' => ['sometimes', 'in:cnss,cnrps,none'],
            'social_scheme_id' => ['sometimes', 'nullable', 'integer', 'exists:social_schemes,id'],
            'job_title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'department' => ['sometimes', 'nullable', 'string', 'max:120'],
            'base_salary' => ['required', 'numeric', 'min:0'],
            'head_of_family' => ['sometimes', 'boolean'],
            'dependent_children' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'hire_date' => ['sometimes', 'nullable', 'date'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'email' => ['sometimes', 'nullable', 'email'],
            'rib' => ['sometimes', 'nullable', 'string', 'max:30'],
            'bank_account_id' => ['sometimes', 'nullable', 'integer', 'exists:bank_accounts,id'],
            'cin' => ['sometimes', 'nullable', 'string', 'max:13'],
            'id_type' => ['sometimes', 'in:2,3'],
            'cnss_number' => ['sometimes', 'nullable', 'string', 'max:12'],
            'marital_status' => ['sometimes', 'integer', 'between:1,4'],
            'address' => ['sometimes', 'nullable', 'string', 'max:120'],
            'user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'leave_opening_balance' => ['sometimes', 'numeric', 'min:-365', 'max:365'],
            'leave_opening_date' => ['sometimes', 'nullable', 'date'],
            'salary_grid_id' => ['sometimes', 'nullable', 'integer', 'exists:salary_grids,id'],
        ]);
        foreach (['last_name', 'job_title', 'department', 'phone', 'email', 'rib'] as $f) {
            $data[$f] = $data[$f] ?? '';
        }
        $data['code'] = \App\Services\DocumentService::nextNumber('EMP', Employee::class);
        $gridId = $data['salary_grid_id'] ?? null;
        unset($data['salary_grid_id']);

        return \Illuminate\Support\Facades\DB::transaction(function () use ($data, $gridId, $request) {
            $employee = Employee::create(self::blankNulls($data));
            // Hired on a grid cell: the base salary is the grid's.
            if ($gridId) {
                $employee = \App\Services\SalaryGridService::assign(
                    $employee, \App\Models\SalaryGrid::findOrFail($gridId),
                    $data['hire_date'] ?? now()->toDateString(), 'hire', $request->user());
            }

            return response()->json($employee->load('salaryGrid')->toApi(), 201);
        });
    }

    public function updateEmployee(Request $request, Employee $employee)
    {
        $data = $request->validate([
            'first_name' => ['sometimes', 'string', 'max:120'],
            'last_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'title' => ['sometimes', 'nullable', 'string', 'max:60'],
            'qualifications' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'social_fund' => ['sometimes', 'in:cnss,cnrps,none'],
            'social_scheme_id' => ['sometimes', 'nullable', 'integer', 'exists:social_schemes,id'],
            'job_title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'department' => ['sometimes', 'nullable', 'string', 'max:120'],
            'base_salary' => ['sometimes', 'numeric', 'min:0'],
            'head_of_family' => ['sometimes', 'boolean'],
            'dependent_children' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'hire_date' => ['sometimes', 'nullable', 'date'],
            'end_date' => ['sometimes', 'nullable', 'date'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'email' => ['sometimes', 'nullable', 'email'],
            'rib' => ['sometimes', 'nullable', 'string', 'max:30'],
            'bank_account_id' => ['sometimes', 'nullable', 'integer', 'exists:bank_accounts,id'],
            'cin' => ['sometimes', 'nullable', 'string', 'max:13'],
            'id_type' => ['sometimes', 'in:2,3'],
            'cnss_number' => ['sometimes', 'nullable', 'string', 'max:12'],
            'marital_status' => ['sometimes', 'integer', 'between:1,4'],
            'address' => ['sometimes', 'nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
            'leave_opening_balance' => ['sometimes', 'numeric', 'min:-365', 'max:365'],
            'leave_opening_date' => ['sometimes', 'nullable', 'date'],
            'salary_from' => ['sometimes', 'nullable', 'date'],
        ]);
        // A new salary keeps its date: it feeds the history and the back pay.
        if (isset($data['base_salary'])) {
            \App\Services\PayAutomationService::changeSalary($employee, (float) $data['base_salary'],
                $data['salary_from'] ?? now()->startOfMonth()->toDateString(), $request->user());
        }
        unset($data['base_salary'], $data['salary_from']);
        $employee->update(self::blankNulls($data));

        return response()->json($employee->refresh()->toApi());
    }

    // ---------------- statutory tax settings ----------------

    /** The current CNSS / IRPP / CSS configuration. */
    public function settings()
    {
        return response()->json(\App\Models\PayrollSetting::current()->toApi());
    }

    /** Update the rates, reliefs and IRPP scale (admin). */
    public function updateSettings(Request $request)
    {
        $data = $request->validate([
            'cnss_employee_rate' => ['sometimes', 'numeric', 'min:0', 'max:1'],
            'cnss_employer_rate' => ['sometimes', 'numeric', 'min:0', 'max:1'],
            'css_rate' => ['sometimes', 'numeric', 'min:0', 'max:1'],
            'expense_abatement_rate' => ['sometimes', 'numeric', 'min:0', 'max:1'],
            'expense_abatement_cap' => ['sometimes', 'numeric', 'min:0'],
            'head_of_family_deduction' => ['sometimes', 'numeric', 'min:0'],
            'child_deduction' => ['sometimes', 'numeric', 'min:0'],
            'max_children' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'irpp_brackets' => ['sometimes', 'array', 'min:1'],
            'irpp_brackets.*.upto' => ['present', 'nullable', 'numeric', 'min:0'],
            'irpp_brackets.*.rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'leave_days_per_month' => ['sometimes', 'numeric', 'min:0', 'max:5'],
            'leave_count_saturday' => ['sometimes', 'boolean'],
            'weekly_hours' => ['sometimes', 'numeric', 'min:1', 'max:60'],
            'overtime_rates' => ['sometimes', 'array', 'min:1', 'max:12'],
            'overtime_rates.*.code' => ['required', 'string', 'max:20', 'distinct'],
            'overtime_rates.*.label' => ['required', 'string', 'max:80'],
            'overtime_rates.*.rate' => ['required', 'numeric', 'min:0', 'max:300'],
            'job_loss_employee_rate' => ['sometimes', 'numeric', 'min:0', 'max:1'],
            'job_loss_employer_rate' => ['sometimes', 'numeric', 'min:0', 'max:1'],
            'monthly_days' => ['sometimes', 'numeric', 'min:1', 'max:31'],
            'absence_types' => ['sometimes', 'array', 'min:1', 'max:20'],
            'absence_types.*.code' => ['required', 'string', 'max:20', 'distinct'],
            'absence_types.*.label' => ['required', 'string', 'max:80'],
            'absence_types.*.paid_percent' => ['required', 'numeric', 'between:0,100'],
            'absence_types.*.paid_percent_cnrps' => ['required', 'numeric', 'between:0,100'],
            'absence_types.*.certificate' => ['required', 'boolean'],
        ]);

        $settings = \App\Models\PayrollSetting::current();
        $settings->update($data);

        return response()->json($settings->refresh()->toApi());
    }

    // ---------------- advances ----------------

    public function advances(Request $request)
    {
        $query = EmployeeAdvance::with('employee', 'journalEntry', 'recoveries.payslip.run')->orderByDesc('id');
        if ($employeeId = $request->query('employee')) {
            $query->where('employee_id', $employeeId);
        }
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        return response()->json(
            DrfPagination::paginate($query, $request, fn (EmployeeAdvance $a) => $a->toApi())
        );
    }

    public function requestAdvance(Request $request)
    {
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'request_date' => ['sometimes', 'nullable', 'date'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:255'],
            'method' => ['sometimes', Rule::in(['cash', 'bank_transfer'])],
            'bank_account_id' => ['sometimes', 'nullable', 'integer', 'exists:bank_accounts,id'],
            'kind' => ['sometimes', Rule::in(EmployeeAdvance::KINDS)],
            'monthly_amount' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
        ]);

        try {
            $advance = PayrollService::requestAdvance(
                employee: Employee::findOrFail($data['employee_id']),
                amount: (float) $data['amount'],
                user: $request->user(),
                requestDate: $data['request_date'] ?? null,
                reason: $data['reason'] ?? '',
                method: $data['method'] ?? 'cash',
                bankAccountId: $data['bank_account_id'] ?? null,
                kind: $data['kind'] ?? EmployeeAdvance::KIND_ACOMPTE,
                monthlyAmount: isset($data['monthly_amount']) ? (float) $data['monthly_amount'] : null,
            );
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }

        return response()->json($advance->load('employee')->toApi(), 201);
    }

    public function payAdvance(Request $request, EmployeeAdvance $advance)
    {
        $data = $request->validate(['date' => ['sometimes', 'nullable', 'date']]);

        try {
            $advance = PayrollService::payAdvance($advance, $request->user(), $data['date'] ?? null);
        } catch (InvalidTransition|UnbalancedEntry $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }

        return response()->json($advance->load('employee')->toApi());
    }

    public function cancelAdvance(EmployeeAdvance $advance)
    {
        try {
            $advance = PayrollService::cancelAdvance($advance);
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }

        return response()->json($advance->toApi());
    }

    // ---------------- pay runs ----------------

    public function runs(Request $request)
    {
        $query = PayrollRun::withCount('payslips')->orderByDesc('period_month')->orderByDesc('id');
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        return response()->json(
            DrfPagination::paginate($query, $request, fn (PayrollRun $r) => $r->toApi())
        );
    }

    public function showRun(PayrollRun $run)
    {
        PayrollService::syncTime($run);

        return response()->json(
            $run->load(['payslips.employee', 'payslips.lines'])->toApi(withPayslips: true)
        );
    }

    public function createRun(Request $request)
    {
        $data = $request->validate([
            'period_month' => ['required', 'date'],
            'label' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        try {
            $run = PayrollService::createRun($data['period_month'], $request->user(), $data['label'] ?? '');
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }

        return response()->json($run->load('payslips.employee')->toApi(withPayslips: true), 201);
    }

    public function addLine(Request $request, Payslip $payslip)
    {
        $data = $request->validate([
            'type' => ['required', Rule::in([PayslipLine::EARNING, PayslipLine::DEDUCTION])],
            'label' => ['required', 'string', 'max:150'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'is_bonus' => ['sometimes', 'boolean'],
            'employee_advance_id' => ['sometimes', 'nullable', 'integer', 'exists:employee_advances,id'],
        ]);

        try {
            $payslip = PayrollService::addLine(
                $payslip->load('run'),
                $data['type'],
                $data['label'],
                (float) $data['amount'],
                (bool) ($data['is_bonus'] ?? false),
                $data['employee_advance_id'] ?? null,
            );
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }

        return response()->json($payslip->load('lines')->toApi(withLines: true));
    }

    public function removeLine(PayslipLine $line)
    {
        try {
            $payslip = PayrollService::removeLine($line->load('payslip.run'));
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }

        return response()->json($payslip->load('lines')->toApi(withLines: true));
    }

    public function approveRun(Request $request, PayrollRun $run)
    {
        $data = $request->validate(['date' => ['sometimes', 'nullable', 'date']]);

        try {
            $run = PayrollService::approveRun($run, $request->user(), $data['date'] ?? null);
        } catch (InvalidTransition|UnbalancedEntry $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }

        return response()->json($run->load('payslips.employee')->toApi(withPayslips: true));
    }

    public function payRun(Request $request, PayrollRun $run)
    {
        $data = $request->validate([
            'method' => ['sometimes', Rule::in(['cash', 'bank_transfer'])],
            'bank_account_id' => ['sometimes', 'nullable', 'integer', 'exists:bank_accounts,id'],
            'date' => ['sometimes', 'nullable', 'date'],
        ]);

        try {
            $run = PayrollService::payRun(
                $run,
                $request->user(),
                $data['method'] ?? 'bank_transfer',
                $data['bank_account_id'] ?? null,
                $data['date'] ?? null,
            );
        } catch (InvalidTransition|UnbalancedEntry $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }

        return response()->json($run->toApi());
    }

    /** Text columns that are NOT NULL: an empty form field arrives as null. */
    private static function blankNulls(array $data): array
    {
        foreach (['last_name', 'cin', 'cnss_number', 'address', 'title', 'job_title', 'department', 'phone', 'email', 'rib'] as $k) {
            if (array_key_exists($k, $data) && $data[$k] === null) {
                $data[$k] = '';
            }
        }

        return $data;
    }
}
