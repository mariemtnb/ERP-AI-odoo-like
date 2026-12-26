<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Exceptions\UnbalancedEntry;
use App\Models\BankAccount;
use App\Models\BankRemittance;
use App\Models\CompanyProfile;
use App\Models\PaymentInstrument;
use App\Models\PayrollRun;
use App\Services\InstrumentPrintService;
use App\Services\RemittanceService;
use App\Services\SalaryTransferService;
use App\Support\DrfPagination;
use App\Support\PrintPdf as Pdf;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Bordereaux de remise, printing on bank forms and salary transfer files. */
class BankingToolsController extends Controller
{
    // ---------- per-account settings ----------

    public function settings(BankAccount $bankAccount)
    {
        return response()->json([
            'print_layouts' => [
                'cheque' => InstrumentPrintService::layout($bankAccount, 'cheque'),
                'traite' => InstrumentPrintService::layout($bankAccount, 'traite'),
            ],
            'transfer_format' => SalaryTransferService::format($bankAccount),
            'tokens' => ['line' => SalaryTransferService::LINE_TOKENS, 'common' => SalaryTransferService::COMMON_TOKENS],
        ]);
    }

    public function updateLayout(Request $request, BankAccount $bankAccount, string $kind)
    {
        abort_unless(in_array($kind, PaymentInstrument::KINDS, true), 404);
        $data = $request->validate([
            'width' => ['required', 'numeric', 'between:50,420'],
            'height' => ['required', 'numeric', 'between:30,420'],
            'offset_x' => ['required', 'numeric', 'between:-100,100'],
            'offset_y' => ['required', 'numeric', 'between:-100,100'],
            'line_height' => ['required', 'numeric', 'between:3,20'],
            'fields' => ['required', 'array:'.implode(',', InstrumentPrintService::fieldKeys($kind))],
            'fields.*.show' => ['required', 'boolean'],
            'fields.*.x' => ['required', 'numeric', 'between:0,420'],
            'fields.*.y' => ['required', 'numeric', 'between:0,420'],
            'fields.*.width' => ['required', 'numeric', 'between:5,420'],
            'fields.*.size' => ['required', 'numeric', 'between:5,30'],
        ]);
        $bankAccount->update(['print_layouts' => [$kind => $data] + ($bankAccount->print_layouts ?? [])]);

        return $this->settings($bankAccount);
    }

    public function updateTransferFormat(Request $request, BankAccount $bankAccount)
    {
        $data = $request->validate([
            'extension' => ['required', Rule::in(['csv', 'txt'])],
            'encoding' => ['required', Rule::in(['utf-8', 'windows-1252', 'ascii'])],
            'uppercase' => ['required', 'boolean'],
            'header' => ['present', 'nullable', 'string', 'max:2000'],
            'line' => ['required', 'string', 'max:2000'],
            'footer' => ['present', 'nullable', 'string', 'max:2000'],
        ]);
        $data['header'] ??= '';
        $data['footer'] ??= '';
        if ($errors = SalaryTransferService::templateErrors($data)) {
            return response()->json(['detail' => $errors[0], 'errors' => ['line' => $errors]], 422);
        }
        $bankAccount->update(['transfer_format' => $data]);

        return $this->settings($bankAccount);
    }

    // ---------- printing ----------

    public function printTest(Request $request, BankAccount $bankAccount, string $kind)
    {
        abort_unless(in_array($kind, PaymentInstrument::KINDS, true), 404);

        return InstrumentPrintService::test($bankAccount, $kind, $request->query('lang') === 'ar' ? 'ar' : 'fr')
            ->download("test-{$kind}.pdf");
    }

    public function printInstrument(Request $request, PaymentInstrument $instrument)
    {
        try {
            return InstrumentPrintService::instrument($instrument, $request->query('lang') === 'ar' ? 'ar' : 'fr')
                ->download("{$instrument->number}.pdf");
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }
    }

    // ---------- bordereaux de remise ----------

    public function remittances(Request $request)
    {
        $query = BankRemittance::with('bankAccount')->orderByDesc('remittance_date')->orderByDesc('id');
        if ($kind = $request->query('kind')) {
            $query->where('kind', $kind);
        }

        return response()->json(DrfPagination::paginate($query, $request, fn (BankRemittance $r) => $r->toApi()));
    }

    public function candidates(Request $request)
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(PaymentInstrument::KINDS)],
            'bank_account' => ['required', 'integer', 'exists:bank_accounts,id'],
        ]);

        return response()->json([
            'results' => RemittanceService::candidates($data['kind'], (int) $data['bank_account'])
                ->with(['customer', 'supplier', 'bankAccount', 'draweeBank'])
                ->orderByRaw('due_date is null, due_date')->orderBy('id')->get()
                ->map(fn (PaymentInstrument $i) => $i->toApi())->values()->all(),
        ]);
    }

    public function storeRemittance(Request $request)
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(PaymentInstrument::KINDS)],
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'remittance_date' => ['required', 'date'],
            'instrument_ids' => ['required', 'array', 'min:1', 'max:200'],
            'instrument_ids.*' => ['integer'],
        ]);

        try {
            $remittance = RemittanceService::create(
                $data['kind'],
                BankAccount::findOrFail($data['bank_account_id']),
                array_map('intval', $data['instrument_ids']),
                $data['remittance_date'],
                $request->user(),
            );
        } catch (InvalidTransition|UnbalancedEntry $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }

        return response()->json($remittance->load('bankAccount')->toApi(), 201);
    }

    public function remittancePdf(BankRemittance $remittance)
    {
        return Pdf::loadView('reports.bank-remittance', [
            'r' => $remittance->load('bankAccount.bank'),
            'items' => $remittance->instruments()->with(['customer', 'supplier', 'draweeBank'])->orderBy('id')->get(),
            'company' => CompanyProfile::current(),
        ])->download("{$remittance->number}.pdf");
    }

    // ---------- salary transfer ----------

    /** ?export= nothing for the check, "file" for the bank's file, "pdf" for the signed order. */
    public function salaryTransfer(Request $request, PayrollRun $run)
    {
        $data = $request->validate([
            'bank_account' => ['required', 'integer', 'exists:bank_accounts,id'],
            'date' => ['sometimes', 'nullable', 'date'],
            'label' => ['sometimes', 'nullable', 'string', 'max:60'],
            'export' => ['sometimes', Rule::in(['file', 'pdf'])],
        ]);
        $account = BankAccount::with('bank')->findOrFail($data['bank_account']);
        $date = $data['date'] ?? now()->toDateString();
        $label = ($data['label'] ?? '') ?: 'SALAIRE '.$run->period_month->format('m/Y');

        try {
            if (($data['export'] ?? null) === 'file') {
                $file = SalaryTransferService::file($run, $account, $date, $label);

                return response($file['content'], 200, [
                    'Content-Type' => 'application/octet-stream',
                    'Content-Disposition' => 'attachment; filename="'.$file['name'].'"',
                ]);
            }

            $preview = SalaryTransferService::preview($run, $account);
            if (($data['export'] ?? null) === 'pdf') {
                SalaryTransferService::assertReady($preview);

                return Pdf::loadView('reports.salary-transfer', [
                    'd' => $preview, 'run' => $run, 'account' => $account, 'date' => $date, 'label' => $label,
                    'company' => CompanyProfile::current(),
                ])->download("ordre-virement-{$run->number}.pdf");
            }
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }

        return response()->json($preview);
    }
}
