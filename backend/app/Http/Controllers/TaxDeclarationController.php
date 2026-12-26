<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Exceptions\UnbalancedEntry;
use App\Models\CompanyProfile;
use App\Models\Payment;
use App\Models\TaxDeclaration;
use App\Services\TaxDeclarationService;
use App\Support\PrintPdf as Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Déclarations mensuelles des impôts. */
class TaxDeclarationController extends Controller
{
    public function index(Request $request)
    {
        $year = (int) $request->query('year', now()->year);
        $declarations = TaxDeclaration::with('lockedBy')->where('period', 'like', "{$year}-%")
            ->orderByDesc('period')->orderByDesc('kind')->get();

        // Every month of the year that has started, declared or not, so a
        // forgotten month shows up.
        $months = [];
        $last = $year < now()->year ? 12 : ($year > now()->year ? 0 : now()->month);
        for ($m = $last; $m >= 1; $m--) {
            $period = sprintf('%d-%02d', $year, $m);
            $months[] = [
                'period' => $period,
                'due_date' => TaxDeclarationService::dueDate($period)->toDateString(),
                'declarations' => $declarations->where('period', $period)->map(fn ($d) => $d->toApi())->values()->all(),
            ];
        }

        return response()->json(['year' => $year, 'months' => $months]);
    }

    public function show(TaxDeclaration $declaration)
    {
        return response()->json($declaration->load('lockedBy', 'paymentEntry')->toApi(true));
    }

    /** Live preview of a month without saving anything. */
    public function preview(Request $request)
    {
        $data = $request->validate(['period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);

        return response()->json(TaxDeclarationService::compute($data['period']));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'period' => ['required', 'string'],
            'kind' => ['sometimes', Rule::in([TaxDeclaration::KIND_SPONTANEOUS, TaxDeclaration::KIND_CORRECTIVE])],
        ]);

        return $this->run(fn () => TaxDeclarationService::create($data['period'], $request->user(), $data['kind'] ?? TaxDeclaration::KIND_SPONTANEOUS), 201);
    }

    /** Recompute a draft, optionally with new manual amounts. */
    public function refresh(Request $request, TaxDeclaration $declaration)
    {
        $data = $request->validate([
            'adjustments' => ['sometimes', 'array'],
            'adjustments.consumption_duty' => ['sometimes', 'numeric', 'min:0'],
            'adjustments.penalties' => ['sometimes', 'numeric', 'min:0'],
        ]);

        return $this->run(fn () => TaxDeclarationService::refresh($declaration, $data['adjustments'] ?? null));
    }

    public function lock(Request $request, TaxDeclaration $declaration)
    {
        return $this->run(fn () => TaxDeclarationService::lock($declaration, $request->user()));
    }

    public function unlock(Request $request, TaxDeclaration $declaration)
    {
        return $this->run(fn () => TaxDeclarationService::unlock($declaration, $request->user()));
    }

    public function file(Request $request, TaxDeclaration $declaration)
    {
        $data = $request->validate([
            'filed_at' => ['required', 'date'],
            'filing_reference' => ['sometimes', 'nullable', 'string', 'max:60'],
        ]);

        return $this->run(fn () => TaxDeclarationService::file($declaration, $data['filed_at'], (string) ($data['filing_reference'] ?? '')));
    }

    public function pay(Request $request, TaxDeclaration $declaration)
    {
        $data = $request->validate([
            'paid_at' => ['required', 'date'],
            'payment_method' => ['required', Rule::in([Payment::METHOD_CASH, Payment::METHOD_TRANSFER, Payment::METHOD_CHEQUE])],
            'bank_account_id' => ['sometimes', 'nullable', 'integer', 'exists:bank_accounts,id'],
            'receipt_number' => ['required', 'string', 'max:40'],
            'recette_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'recette_code' => ['sometimes', 'nullable', 'string', 'max:10'],
        ]);
        // A cheque handed to the recette leaves the bank account like a transfer.
        if ($data['payment_method'] === Payment::METHOD_CHEQUE) {
            $data['payment_method'] = Payment::METHOD_TRANSFER;
        }

        return $this->run(fn () => TaxDeclarationService::pay($declaration, $data, $request->user()));
    }

    /** Scan of the quittance from the recette des finances. */
    public function uploadReceipt(Request $request, TaxDeclaration $declaration)
    {
        $request->validate(['file' => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png']]);
        if ($declaration->receipt_path) {
            Storage::disk('local')->delete($declaration->receipt_path);
        }
        $declaration->update(['receipt_path' => $request->file('file')->store('tax-receipts', 'local')]);

        return response()->json($declaration->refresh()->toApi(true));
    }

    public function downloadReceipt(TaxDeclaration $declaration)
    {
        if (! $declaration->receipt_path || ! Storage::disk('local')->exists($declaration->receipt_path)) {
            return response()->json(['detail' => 'No receipt scan for this declaration.'], 404);
        }

        return Storage::disk('local')->download($declaration->receipt_path, "quittance-{$declaration->period}.".pathinfo($declaration->receipt_path, PATHINFO_EXTENSION));
    }

    /** The declaration filled in, laid out like the DGI form. */
    public function pdf(TaxDeclaration $declaration)
    {
        $pdf = Pdf::loadView('reports.tax-declaration', [
            'd' => $declaration,
            'data' => $declaration->data,
            'company' => CompanyProfile::current(),
        ]);

        return $pdf->download("declaration-mensuelle-{$declaration->period}.pdf");
    }

    private function run(callable $fn, int $status = 200)
    {
        try {
            $d = $fn();
        } catch (InvalidTransition|UnbalancedEntry $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }

        return response()->json($d->load('lockedBy', 'paymentEntry')->toApi(true), $status);
    }
}
