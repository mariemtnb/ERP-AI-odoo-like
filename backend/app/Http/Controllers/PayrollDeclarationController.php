<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Exceptions\UnbalancedEntry;
use App\Models\CnssDeclaration;
use App\Models\CompanyProfile;
use App\Models\Employee;
use App\Models\Payment;
use App\Services\EmployerDeclarationService;
use App\Services\PayrollDeclarationService;
use App\Support\PrintPdf as Pdf;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** CNSS quarterly declaration, déclaration de l'employeur, IRPP certificates. */
class PayrollDeclarationController extends Controller
{
    /** The four quarters of a year: declaration if any, else a live preview. */
    public function cnssIndex(Request $request)
    {
        $year = (int) $request->query('year', now()->year);
        $declared = CnssDeclaration::with('paymentEntry')->where('year', $year)->get()->keyBy('quarter');
        $quarters = [];
        for ($q = 1; $q <= 4; $q++) {
            [, $to] = PayrollDeclarationService::quarterRange($year, $q);
            $d = $declared[$q] ?? null;
            $quarters[] = [
                'quarter' => $q,
                'over' => now()->startOfDay()->gt($to),
                'due_date' => PayrollDeclarationService::cnssDueDate($year, $q)->toDateString(),
                'declaration' => $d?->toApi(),
                'preview' => $d ? null : PayrollDeclarationService::computeCnss($year, $q),
            ];
        }

        return response()->json(['year' => $year, 'quarters' => $quarters]);
    }

    public function cnssStore(Request $request)
    {
        $data = $request->validate(['year' => ['required', 'integer', 'min:2000', 'max:2100'], 'quarter' => ['required', 'integer', 'between:1,4']]);

        return $this->run(fn () => PayrollDeclarationService::createCnss((int) $data['year'], (int) $data['quarter'], $request->user()), 201);
    }

    public function cnssRefresh(CnssDeclaration $declaration)
    {
        return $this->run(fn () => PayrollDeclarationService::refreshCnss($declaration));
    }

    public function cnssFileAction(Request $request, CnssDeclaration $declaration)
    {
        $data = $request->validate(['filed_at' => ['required', 'date']]);

        return $this->run(fn () => PayrollDeclarationService::fileCnss($declaration, $data['filed_at']));
    }

    public function cnssPay(Request $request, CnssDeclaration $declaration)
    {
        $data = $request->validate([
            'paid_at' => ['required', 'date'],
            'payment_method' => ['required', Rule::in([Payment::METHOD_CASH, Payment::METHOD_TRANSFER])],
            'bank_account_id' => ['required_if:payment_method,bank_transfer', 'nullable', 'integer', 'exists:bank_accounts,id'],
            'receipt_number' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);

        return $this->run(fn () => PayrollDeclarationService::payCnss($declaration, $data, $request->user()));
    }

    /** The CNSS télédéclaration text file. */
    public function cnssDownload(CnssDeclaration $declaration)
    {
        try {
            $content = PayrollDeclarationService::cnssFile($declaration);
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }
        $employer = PayrollDeclarationService::digits(CompanyProfile::current()->cnss_employer_number);
        $name = "DS{$employer}_{$declaration->quarter}".substr((string) $declaration->year, -2).'.txt';

        return response($content, 200, [
            'Content-Type' => 'text/plain; charset=us-ascii',
            'Content-Disposition' => "attachment; filename=\"{$name}\"",
        ]);
    }

    // ------------------------------------------------ déclaration de l'employeur

    public function employer(int $year)
    {
        return response()->json(EmployerDeclarationService::compute($year));
    }

    /** All the files to deposit, zipped (DECEMP_YY, ANXEMP_1_YY_1, ANXEMP_2_YY_1). */
    public function employerFiles(int $year)
    {
        try {
            $files = EmployerDeclarationService::files($year);
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }
        $path = tempnam(sys_get_temp_dir(), 'decemp');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return response()->download($path, "declaration-employeur-{$year}.zip", ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /** Certificat de retenue sur traitements et salaires, one employee, one year. */
    public function certificate(int $year, Employee $employee)
    {
        $row = collect(EmployerDeclarationService::compute($year)['annex1'])->firstWhere('employee_id', $employee->id);
        if (! $row) {
            return response()->json(['detail' => "No approved payroll for this employee in {$year}."], 404);
        }

        return Pdf::loadView('reports.salary-certificate', [
            'year' => $year, 'row' => $row, 'employee' => $employee, 'company' => CompanyProfile::current(),
        ])->download("certificat-salaires-{$year}-{$employee->code}.pdf");
    }

    private function run(callable $fn, int $status = 200)
    {
        try {
            $d = $fn();
        } catch (InvalidTransition|UnbalancedEntry $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }

        return response()->json($d->load('paymentEntry')->toApi(), $status);
    }
}
