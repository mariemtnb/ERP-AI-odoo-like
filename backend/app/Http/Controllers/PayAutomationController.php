<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Models\CompanyProfile;
use App\Models\Employee;
use App\Models\EmployeePayItem;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Services\PayAutomationService;
use App\Services\PayReportService;
use App\Services\PayrollService;
use App\Support\PrintPdf as Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;

/** Repeating bonuses, raises and back pay, tax details, and the payroll documents. */
class PayAutomationController extends Controller
{
    private const LANDSCAPE = [0, 0, 841.89, 595.28];

    // ---------------- repeating bonuses and allowances ----------------

    public function items()
    {
        return response()->json(EmployeePayItem::with('employee', 'item')->orderBy('id')->get()->map(fn ($r) => $r->toApi())->all());
    }

    public function storeItem(Request $request)
    {
        $d = $this->itemData($request);
        $ids = $request->validate(['employees' => ['required', 'array', 'min:1'], 'employees.*' => ['integer', 'distinct', 'exists:employees,id']])['employees'];
        $rows = \Illuminate\Support\Facades\DB::transaction(fn () => array_map(fn ($id) => EmployeePayItem::create($d + ['employee_id' => $id, 'created_by' => $request->user()->id]), $ids));

        return response()->json(array_map(fn ($r) => $r->load('employee', 'item')->toApi(), $rows), 201);
    }

    public function updateItem(Request $request, EmployeePayItem $payItem)
    {
        $payItem->update($this->itemData($request));

        return response()->json($payItem->refresh()->load('employee', 'item')->toApi());
    }

    public function destroyItem(EmployeePayItem $payItem)
    {
        $payItem->delete();

        return response()->noContent();
    }

    private function itemData(Request $request): array
    {
        $d = $request->validate([
            'item' => ['required', 'integer', 'exists:payroll_items,id'],
            'value' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'score' => ['nullable', 'numeric', 'between:0,200'],
            'months' => ['nullable', 'array', 'max:12'],
            'months.*' => ['integer', 'between:1,12', 'distinct'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ]);

        return ['payroll_item_id' => $d['item'], 'value' => $d['value'], 'score' => $d['score'] ?? 100, 'start_date' => $d['start_date'] ?? null, 'end_date' => $d['end_date'] ?? null,
            'months' => count($d['months'] ?? []) % 12 ? collect($d['months'])->map(fn ($m) => (int) $m)->sort()->values()->all() : null];
    }

    // ---------------- raises and back pay ----------------

    public function raise(Request $request)
    {
        $d = $request->validate([
            'employees' => ['nullable', 'array'], 'employees.*' => ['integer', 'exists:employees,id'],
            'percent' => ['nullable', 'numeric', 'between:0,200'], 'amount' => ['nullable', 'numeric', 'between:0,100000'],
            'from' => ['required', 'date'],
        ]);
        try {
            $n = PayAutomationService::raise($d['employees'] ?? [], isset($d['percent']) ? (float) $d['percent'] : null,
                isset($d['amount']) ? (float) $d['amount'] : null, $d['from'], $request->user());
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }

        return response()->json(['changed' => $n]);
    }

    /** Back pay still owed, for the next payslips. */
    public function backPay()
    {
        $next = now()->startOfMonth()->addMonth();
        $out = [];
        foreach (Employee::where('is_active', true)->orderBy('first_name')->get() as $e) {
            foreach (PayAutomationService::backPay($e, Carbon::parse($next), null, false) as $r) {
                unset($r['line']);
                $out[] = ['employee' => $e->id, 'employee_name' => $e->fullName()] + $r;
            }
        }

        return response()->json($out);
    }

    /** Add to a draft payslip the advances it does not take back yet. */
    public function recoverAdvances(Payslip $payslip)
    {
        if ($payslip->run->status !== PayrollRun::STATUS_DRAFT) {
            return response()->json(['detail' => 'Lines can only be changed while the run is a draft.'], 422);
        }
        $added = PayAutomationService::recoverAdvances($payslip);
        PayrollService::recomputePayslip($payslip);
        PayrollService::recomputeRun($payslip->run);

        return response()->json(['added' => $added]);
    }

    // ---------------- tax and contributions ----------------

    public function taxes(Request $request)
    {
        $d = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from']]);
        $this->refreshDrafts($d['from'], $d['to']);

        return response()->json(PayReportService::taxes($d['from'], $d['to'], substr($d['from'], 0, 7) !== substr($d['to'], 0, 7)));
    }

    public function taxSteps(Request $request, Employee $employee)
    {
        $d = $request->validate(['month' => ['required', 'date_format:Y-m']]);

        return response()->json(PayReportService::taxSteps($employee, "{$d['month']}-01"));
    }

    // ---------------- documents ----------------

    /** Bulletin de paie of one employee. */
    public function payslip(Payslip $payslip)
    {
        PayrollService::syncTime($payslip->run);

        return $this->payslips($payslip->newCollection([$payslip->refresh()]), "bulletin-{$payslip->employee?->code}-{$payslip->run->period_month->format('Y-m')}.pdf");
    }

    /** The payslips of the whole run, one per page. */
    public function runPayslips(PayrollRun $run)
    {
        PayrollService::syncTime($run);

        return $this->payslips($run->payslips()->get(), "bulletins-{$run->period_month->format('Y-m')}.pdf");
    }

    private function payslips($slips, string $name)
    {
        if ($slips->isEmpty()) {
            return response()->json(['detail' => 'There is no payslip in this period.'], 404);
        }
        $slips->load('employee.salaryGrid', 'run', 'lines');
        $year = [];
        foreach ($slips as $s) {
            // Totals since January, this month included.
            $until = $s->run->period_month->copy()->subDay()->toDateString();
            $from = $s->run->period_month->copy()->startOfYear()->toDateString();
            $before = $until < $from ? [] : PayReportService::slips($from, $until, $s->employee_id, false)->map(fn ($x) => PayReportService::row($x))->all();
            $year[$s->id] = PayReportService::totals([...$before, PayReportService::row($s)]);
        }

        return Pdf::loadView('reports.payslip', ['slips' => $slips, 'year' => $year, 'company' => CompanyProfile::current(), 'settings' => \App\Models\PayrollSetting::current()])->download($name);
    }

    /** Journal de paie (livre de paie): on screen, as a PDF or for a spreadsheet. */
    public function journal(Request $request)
    {
        $d = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from'], 'export' => ['nullable', 'in:pdf,csv']]);
        $this->refreshDrafts($d['from'], $d['to']);
        $data = PayReportService::journal($d['from'], $d['to']);
        if (empty($d['export'])) {
            return response()->json($data);
        }
        if (! $data['months']) {
            return response()->json(['detail' => 'There is no payslip in this period.'], 404);
        }
        $name = 'journal-de-paie-'.substr($d['from'], 0, 7).(substr($d['from'], 0, 7) === substr($d['to'], 0, 7) ? '' : '_'.substr($d['to'], 0, 7));
        if ($d['export'] === 'csv') {
            return $this->csv($data, $name);
        }

        return Pdf::loadView('reports.payroll-journal', ['d' => $data, 'company' => CompanyProfile::current()])->setPaper(self::LANDSCAPE)->numbered()->download("{$name}.pdf");
    }

    private function csv(array $data, string $name)
    {
        $columns = ['month' => 'Mois', 'code' => 'Matricule', 'name' => 'Nom et prénom', 'base' => 'Salaire de base', 'overtime' => 'Heures supplémentaires', 'bonuses' => 'Primes et indemnités',
            'back_pay' => 'Rappels', 'absences' => 'Absences et retards', 'gross' => 'Salaire brut', 'cnss_employee' => 'Cotisations salariales', 'taxable' => 'Net imposable', 'irpp' => 'IRPP', 'css' => 'CSS',
            'advances' => 'Avances et acomptes', 'deductions' => 'Autres retenues', 'net' => 'Net à payer', 'cnss_employer' => 'Cotisations patronales'];
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_values($columns), ';', '"', '');
        foreach ($data['months'] as $m) {
            foreach ($m['rows'] as $r) {
                fputcsv($out, array_map(function ($k) use ($r) {
                    $v = $r[$k];
                    if (is_float($v)) {
                        return number_format($v, 3, ',', '');
                    }

                    // A name must never run as a formula in the spreadsheet.
                    return preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'".$v : (string) $v;
                }, array_keys($columns)), ';', '"', '');
            }
        }
        rewind($out);

        return response(stream_get_contents($out), 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => "attachment; filename=\"{$name}.csv\""]);
    }

    /** Fiche individuelle de paie: an employee's year. */
    public function record(Employee $employee, int $year)
    {
        $this->refreshDrafts("{$year}-01-01", "{$year}-12-31");
        $data = PayReportService::record($employee, $year);
        if (! $data['count']) {
            return response()->json(['detail' => 'There is no payslip in this period.'], 404);
        }

        return Pdf::loadView('reports.pay-record', ['d' => $data, 'employee' => $employee->load('salaryGrid'), 'company' => CompanyProfile::current()])
            ->setPaper(self::LANDSCAPE)->download("fiche-individuelle-{$employee->code}-{$year}.pdf");
    }

    private function refreshDrafts(string $from, string $to): void
    {
        PayrollRun::where('status', PayrollRun::STATUS_DRAFT)->whereDate('period_month', '>=', $from)->whereDate('period_month', '<=', $to)
            ->get()->each(fn ($r) => PayrollService::syncTime($r));
    }
}
