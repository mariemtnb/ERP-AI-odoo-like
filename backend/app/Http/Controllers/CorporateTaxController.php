<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Exceptions\UnbalancedEntry;
use App\Models\CompanyProfile;
use App\Models\CorporateTaxReturn;
use App\Models\Payment;
use App\Models\ProvisionalInstallment;
use App\Services\CorporateTaxService;
use App\Support\PrintPdf as Pdf;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Impôt sur les sociétés: annual return and acomptes provisionnels. */
class CorporateTaxController extends Controller
{
    /** Everything for one year: its return (if any), a live preview, its acomptes. */
    public function show(int $year)
    {
        $return = CorporateTaxReturn::with('provisionEntry', 'paymentEntry')->where('fiscal_year', $year)->first();

        return response()->json([
            'fiscal_year' => $year,
            'return' => $return?->toApi(),
            'preview' => $return ? null : CorporateTaxService::compute($year),
            'installments' => ProvisionalInstallment::with('paymentEntry')->where('fiscal_year', $year)->orderBy('number')->get()
                ->map->toApi()->values()->all(),
            'previous_return' => CorporateTaxReturn::where('fiscal_year', $year - 1)->first()?->only(['fiscal_year', 'status', 'tax_due']),
            'withholdings_available' => CorporateTaxService::withholdingsAvailable($year, min(now()->toDateString(), "{$year}-12-31")),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['fiscal_year' => ['required', 'integer', 'min:2000', 'max:2100']]);

        return $this->run(fn () => CorporateTaxService::create((int) $data['fiscal_year'], $request->user()), 201);
    }

    public function refresh(Request $request, CorporateTaxReturn $return)
    {
        $data = $request->validate([
            'adjustments' => ['sometimes', 'array'],
            'adjustments.add_backs' => ['sometimes', 'array'],
            'adjustments.add_backs.*.label' => ['required', 'string', 'max:150'],
            'adjustments.add_backs.*.amount' => ['required', 'numeric', 'min:0'],
            'adjustments.deductions' => ['sometimes', 'array'],
            'adjustments.deductions.*.label' => ['required', 'string', 'max:150'],
            'adjustments.deductions.*.amount' => ['required', 'numeric', 'min:0'],
        ]);

        return $this->run(fn () => CorporateTaxService::refresh($return, $data['adjustments'] ?? null));
    }

    public function lock(Request $request, CorporateTaxReturn $return)
    {
        return $this->run(fn () => CorporateTaxService::lock($return, $request->user()));
    }

    public function file(Request $request, CorporateTaxReturn $return)
    {
        $data = $request->validate(['filed_at' => ['required', 'date']]);

        return $this->run(fn () => CorporateTaxService::file($return, $data['filed_at']));
    }

    public function pay(Request $request, CorporateTaxReturn $return)
    {
        return $this->run(fn () => CorporateTaxService::pay($return, $this->paymentData($request), $request->user()));
    }

    public function pdf(CorporateTaxReturn $return)
    {
        return Pdf::loadView('reports.corporate-tax', ['r' => $return, 'd' => $return->data, 'company' => CompanyProfile::current()])
            ->download("liquidation-is-{$return->fiscal_year}.pdf");
    }

    public function generateInstallments(Request $request)
    {
        $data = $request->validate([
            'fiscal_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'base_tax' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ]);
        try {
            $rows = CorporateTaxService::generateInstallments((int) $data['fiscal_year'], isset($data['base_tax']) ? (float) $data['base_tax'] : null);
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }

        return response()->json(['results' => array_map(fn ($i) => $i->toApi(), $rows)], 201);
    }

    public function payInstallment(Request $request, ProvisionalInstallment $installment)
    {
        $data = $this->paymentData($request) + ['impute_withholdings' => $request->boolean('impute_withholdings', true)];
        try {
            $i = CorporateTaxService::payInstallment($installment, $data, $request->user());
        } catch (InvalidTransition|UnbalancedEntry $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }

        return response()->json($i->load('paymentEntry')->toApi());
    }

    private function paymentData(Request $request): array
    {
        $data = $request->validate([
            'paid_at' => ['required', 'date'],
            'payment_method' => ['required', Rule::in([Payment::METHOD_CASH, Payment::METHOD_TRANSFER, Payment::METHOD_CHEQUE])],
            'bank_account_id' => ['sometimes', 'nullable', 'integer', 'exists:bank_accounts,id'],
            'receipt_number' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);
        if ($data['payment_method'] === Payment::METHOD_CHEQUE) {
            $data['payment_method'] = Payment::METHOD_TRANSFER;
        }
        if ($data['payment_method'] === Payment::METHOD_TRANSFER && empty($data['bank_account_id'])) {
            abort(response()->json(['detail' => 'A bank transfer needs a bank account.'], 422));
        }

        return $data;
    }

    private function run(callable $fn, int $status = 200)
    {
        try {
            $r = $fn();
        } catch (InvalidTransition|UnbalancedEntry $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }

        return response()->json($r->load('provisionEntry', 'paymentEntry')->toApi(), $status);
    }
}
