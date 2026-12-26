<?php

namespace App\Http\Controllers;

use App\Models\CorporateTaxReturn;
use App\Models\Employee;
use App\Models\Payment;
use App\Models\ProvisionalInstallment;
use App\Models\TaxDeclaration;
use App\Services\EmployerDeclarationService;
use App\Services\OfficialForms\OfficialForm;
use App\Services\OfficialForms\OfficialFormData as Data;

/** The ministry's forms, in Arabic: filled in by the ERP, or blank. */
class OfficialFormController extends Controller
{
    public function index()
    {
        return response()->json(['results' => collect(OfficialForm::FORMS)
            ->map(fn ($n, $key) => ['key' => $key, 'name_fr' => $n[0], 'name_ar' => $n[1]])->values()->all()]);
    }

    public function blank(string $form)
    {
        abort_unless(isset(OfficialForm::FORMS[$form]), 404);

        return response()->download(OfficialForm::path($form), "{$form}.pdf", ['Content-Type' => 'application/pdf']);
    }

    public function monthly(TaxDeclaration $declaration)
    {
        return $this->send('declaration-mensuelle-2026', Data::monthly($declaration), "declaration-mensuelle-{$declaration->period}-officielle.pdf");
    }

    public function installment(ProvisionalInstallment $installment)
    {
        return $this->send('acompte-provisionnel', Data::installment($installment), "acompte-provisionnel-{$installment->fiscal_year}-{$installment->number}.pdf");
    }

    public function corporateTax(CorporateTaxReturn $return)
    {
        return $this->send('impot-societes-2026', Data::corporateTax($return), "declaration-is-{$return->fiscal_year}-officielle.pdf");
    }

    public function withholding(Payment $payment)
    {
        if ($payment->direction !== Payment::DIRECTION_OUT || (float) $payment->withholding_amount <= 0) {
            return response()->json(['detail' => 'No retenue was withheld on this payment.'], 404);
        }

        return $this->send('certificat-retenue', Data::withholdingCertificate($payment->load('supplier')), "{$payment->certificate_number}-officiel.pdf");
    }

    public function salary(int $year, Employee $employee)
    {
        $row = collect(EmployerDeclarationService::compute($year)['annex1'])->firstWhere('employee_id', $employee->id);
        if (! $row) {
            return response()->json(['detail' => "No approved payroll for this employee in {$year}."], 404);
        }

        return $this->send('certificat-salaires', Data::salaryCertificate($year, $row, $employee), "certificat-salaires-{$year}-{$employee->code}-officiel.pdf");
    }

    public function employer(int $year)
    {
        return $this->send('declaration-employeur-2025', Data::employer($year), "declaration-employeur-{$year}-officielle.pdf");
    }

    private function send(string $form, array $values, string $name)
    {
        return response(OfficialForm::fill($form, $values), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.str_replace(['"', '/', '\\'], '-', $name).'"',
        ]);
    }
}
