<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Exceptions\UnbalancedEntry;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\PaymentInstrument;
use App\Services\InstrumentService;
use App\Services\LoanRepaymentService;
use App\Services\LoanService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Loans, leasing contracts and escompte of traites. */
class LoanController extends Controller
{
    public function index()
    {
        return response()->json([
            'results' => Loan::with('installments')->orderByDesc('id')->get()->map->toApi()->values()->all(),
            'discounted' => PaymentInstrument::with('customer')->where('status', PaymentInstrument::STATUS_DISCOUNTED)->orderBy('due_date')->get()
                ->map(fn ($i) => $i->toApi() + ['customer_name' => $i->customer?->name])->values()->all(),
        ]);
    }

    public function show(Loan $loan)
    {
        return response()->json($loan->load('installments')->toApi(true));
    }

    /** Schedule preview for terms not yet saved. */
    public function preview(Request $request)
    {
        return response()->json(['schedule' => LoanService::schedule($this->terms($request))]);
    }

    public function store(Request $request)
    {
        $data = $this->terms($request) + $request->validate([
            'kind' => ['required', Rule::in(Loan::KINDS)],
            'label' => ['required', 'string', 'max:150'],
            'lender' => ['sometimes', 'nullable', 'string', 'max:120'],
            'bank_account_id' => ['sometimes', 'nullable', 'integer', 'exists:bank_accounts,id'],
            'start_date' => ['required', 'date'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);
        $data['lender'] = $data['lender'] ?? '';

        return response()->json(LoanService::create($data, $request->user())->toApi(true), 201);
    }

    public function update(Request $request, Loan $loan)
    {
        return $this->run(fn () => LoanService::update($loan, $this->terms($request))->toApi(true));
    }

    public function activate(Request $request, Loan $loan)
    {
        return $this->run(fn () => LoanService::activate($loan, $request->user())->toApi(true));
    }

    public function pay(Request $request, LoanInstallment $installment)
    {
        $data = $request->validate(['paid_at' => ['sometimes', 'nullable', 'date']]);

        return $this->run(fn () => LoanService::pay($installment, $request->user(), $data['paid_at'] ?? null)->toApi());
    }

    /** Figures of an early repayment, nothing saved. */
    public function repaymentQuote(Request $request, Loan $loan)
    {
        return $this->run(fn () => LoanRepaymentService::quote($loan, $this->repayment($request)));
    }

    public function repay(Request $request, Loan $loan)
    {
        return $this->run(fn () => LoanRepaymentService::repay($loan, $this->repayment($request), $request->user())->toApi(true));
    }

    private function repayment(Request $request): array
    {
        return $request->validate([
            'date' => ['required', 'date'],
            'amount' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'interest' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'penalty' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'vat' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'mode' => ['sometimes', 'nullable', Rule::in(LoanRepaymentService::MODES)],
        ]);
    }

    public function discount(Request $request, PaymentInstrument $instrument)
    {
        $data = $request->validate([
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'interest' => ['required', 'numeric', 'min:0'],
            'commission' => ['sometimes', 'numeric', 'min:0'],
            'commission_vat' => ['sometimes', 'numeric', 'min:0'],
            'date' => ['sometimes', 'nullable', 'date'],
        ]);

        return $this->run(fn () => InstrumentService::discount($instrument, $request->user(), (int) $data['bank_account_id'],
            (float) $data['interest'], (float) ($data['commission'] ?? 0), (float) ($data['commission_vat'] ?? 0), $data['date'] ?? null)->toApi());
    }

    private function terms(Request $request): array
    {
        return $request->validate([
            'principal' => ['required', 'numeric', 'gt:0'],
            'annual_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'periods' => ['required', 'integer', 'min:1', 'max:600'],
            'frequency' => ['required', Rule::in(array_keys(Loan::FREQUENCIES))],
            'method' => ['sometimes', Rule::in(Loan::METHODS)],
            'deferral_periods' => ['sometimes', 'integer', 'min:0', 'max:120'],
            'first_due_date' => ['required', 'date'],
            'residual_value' => ['sometimes', 'numeric', 'min:0'],
            'vat_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
        ]);
    }

    private function run(callable $fn)
    {
        try {
            return response()->json($fn());
        } catch (InvalidTransition|UnbalancedEntry $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }
    }
}
