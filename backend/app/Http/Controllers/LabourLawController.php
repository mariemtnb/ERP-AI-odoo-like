<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Models\CompanyProfile;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\PublicHoliday;
use App\Models\SalaryGrid;
use App\Services\HolidayService;
use App\Services\PayrollService;
use App\Services\SalaryGridService;
use App\Support\PrintPdf as Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Labour law: public holidays, convention collective salary grids and
 * seniority steps, overtime on payslips, and the work and salary attestations.
 */
class LabourLawController extends Controller
{
    // ---------------- public holidays ----------------

    public function holidays(Request $request)
    {
        $year = (int) ($request->query('year') ?: now()->year);
        $days = [];
        foreach (HolidayService::forYear($year) as $date => $h) {
            $days[] = ['date' => $date] + $h;
        }

        return response()->json([
            'year' => $year,
            'days' => $days,
            'rows' => PublicHoliday::orderByDesc('recurring')->orderBy('date')->get()
                ->filter(fn ($h) => $h->recurring || (int) $h->date->year === $year)
                ->map(fn ($h) => $h->toApi())->values()->all(),
            'islamic_missing' => HolidayService::islamicMissing($year),
        ]);
    }

    public function storeHoliday(Request $request)
    {
        return response()->json(PublicHoliday::create($this->holidayData($request))->toApi(), 201);
    }

    public function updateHoliday(Request $request, PublicHoliday $holiday)
    {
        $holiday->update($this->holidayData($request));

        return response()->json($holiday->refresh()->toApi());
    }

    public function destroyHoliday(PublicHoliday $holiday)
    {
        $holiday->delete();

        return response()->noContent();
    }

    private function holidayData(Request $request): array
    {
        $data = $request->validate([
            'date' => ['required', 'date'],
            'name' => ['required', 'string', 'max:120'],
            'kind' => ['required', Rule::in(PublicHoliday::KINDS)],
            'recurring' => ['sometimes', 'boolean'],
            'paid' => ['sometimes', 'boolean'],
        ]);
        // Islamic holidays move every year: never recurring.
        if ($data['kind'] === 'islamic') {
            $data['recurring'] = false;
        }

        return $data;
    }

    // ---------------- salary grids ----------------

    public function grids()
    {
        return response()->json(SalaryGrid::orderBy('convention')->orderBy('category')->orderBy('echelon')
            ->get()->map(fn ($g) => $g->toApi())->values()->all());
    }

    public function storeGrid(Request $request)
    {
        return response()->json(SalaryGrid::create($this->gridData($request))->toApi(), 201);
    }

    public function updateGrid(Request $request, SalaryGrid $grid)
    {
        $from = $request->validate(['apply_from' => ['nullable', 'date']])['apply_from'] ?? null;
        \Illuminate\Support\Facades\DB::transaction(function () use ($request, $grid, $from) {
            $grid->update($this->gridData($request, $grid));
            if ($from) {
                SalaryGridService::applyRaise($grid->refresh(), $from, $request->user());
            }
        });

        return response()->json($grid->refresh()->toApi());
    }

    public function destroyGrid(SalaryGrid $grid)
    {
        if (Employee::where('salary_grid_id', $grid->id)->exists()) {
            return response()->json(['detail' => 'Employees are placed on this grid cell: deactivate it instead.'], 409);
        }
        $grid->delete();

        return response()->noContent();
    }

    private function gridData(Request $request, ?SalaryGrid $grid = null): array
    {
        return $request->validate([
            'convention' => ['required', 'string', 'max:120'],
            'category' => ['required', 'string', 'max:40'],
            'echelon' => ['required', 'integer', 'min:0', 'max:999',
                Rule::unique('salary_grids')->where(fn ($q) => $q
                    ->where('convention', $request->input('convention'))
                    ->where('category', $request->input('category')))->ignore($grid?->id)],
            'base_salary' => ['required', 'numeric', 'min:0'],
            'step_years' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    public function stepsDue(Request $request)
    {
        return response()->json(SalaryGridService::stepsDue($request->query('as_of')));
    }

    public function applyStep(Request $request, Employee $employee)
    {
        return $this->run(fn () => SalaryGridService::applyStep($employee, $request->user())->load('salaryGrid')->toApi());
    }

    public function assignGrid(Request $request, Employee $employee)
    {
        $data = $request->validate([
            'salary_grid_id' => ['required', 'integer', 'exists:salary_grids,id'],
            'date' => ['nullable', 'date'],
            'reason' => ['sometimes', Rule::in(['hire', 'manual'])],
        ]);

        return $this->run(fn () => SalaryGridService::assign(
            $employee, SalaryGrid::findOrFail($data['salary_grid_id']),
            $data['date'] ?? now()->toDateString(), $data['reason'] ?? 'manual', $request->user(),
        )->load('salaryGrid')->toApi());
    }

    public function salaryHistory(Employee $employee)
    {
        return response()->json($employee->salaryChanges()->with('newGrid')->get()->map(fn ($c) => $c->toApi())->values()->all());
    }

    // ---------------- overtime ----------------

    public function addOvertime(Request $request, Payslip $payslip)
    {
        $data = $request->validate([
            'hours' => ['required', 'numeric', 'gt:0', 'max:300'],
            'rate' => ['required', 'string', 'max:20'],
        ]);

        return $this->run(fn () => PayrollService::addOvertime($payslip->load('run'), (float) $data['hours'], $data['rate'])
            ->load('lines')->toApi(withLines: true));
    }

    // ---------------- attestations ----------------

    public function workAttestation(Request $request, Employee $employee)
    {
        $data = $request->validate(['signatory' => ['nullable', 'string', 'max:120']]);
        if (! $employee->hire_date) {
            return response()->json(['detail' => 'The employee has no hire date.', 'code' => 'no_hire_date'], 422);
        }

        return Pdf::loadView('reports.attestation-travail', [
            'employee' => $employee, 'grid' => $employee->salaryGrid, 'company' => CompanyProfile::current(),
            'date' => Carbon::parse(now()->toDateString()), 'signatory' => $data['signatory'] ?? '',
        ])->download("attestation-travail-{$employee->code}.pdf");
    }

    public function salaryAttestation(Request $request, Employee $employee)
    {
        $data = $request->validate([
            'months' => ['nullable', 'integer', 'min:1', 'max:24'],
            'signatory' => ['nullable', 'string', 'max:120'],
        ]);
        if (! $employee->hire_date) {
            return response()->json(['detail' => 'The employee has no hire date.', 'code' => 'no_hire_date'], 422);
        }
        $slips = Payslip::where('employee_id', $employee->id)
            ->whereHas('run', fn ($q) => $q->whereIn('status', [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID]))
            ->with('run')->get()
            ->sortByDesc(fn ($s) => $s->run->period_month)
            ->take($data['months'] ?? 3)
            ->sortBy(fn ($s) => $s->run->period_month);
        if ($slips->isEmpty()) {
            return response()->json(['detail' => 'No approved payslip for this employee.', 'code' => 'no_payslip'], 404);
        }
        $rows = $slips->map(fn ($s) => [
            'month' => Carbon::parse($s->run->period_month)->format('m/Y'),
            'gross' => (float) $s->gross_pay,
            'cnss' => (float) $s->cnss_employee,
            'tax' => round((float) $s->irpp + (float) $s->css, 3),
            'net' => (float) $s->net_pay,
        ])->values()->all();
        $totals = [];
        foreach (['gross', 'cnss', 'tax', 'net'] as $k) {
            $totals[$k] = round(array_sum(array_column($rows, $k)), 3);
        }

        return Pdf::loadView('reports.attestation-salaire', [
            'employee' => $employee, 'rows' => $rows, 'totals' => $totals, 'company' => CompanyProfile::current(),
            'date' => Carbon::parse(now()->toDateString()), 'signatory' => $data['signatory'] ?? '',
        ])->download("attestation-salaire-{$employee->code}.pdf");
    }

    private function run(callable $fn, int $status = 200)
    {
        try {
            return response()->json($fn(), $status);
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }
    }
}
