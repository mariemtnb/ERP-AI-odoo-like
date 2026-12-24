<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Exceptions\UnbalancedEntry;
use App\Models\Payment;
use App\Services\PaymentService;
use App\Support\DrfPagination;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Payments: cash, transfers, deposits, withdrawals and advances. */
class PaymentController extends Controller
{
    public function index(Request $request)
    {
        $query = Payment::with(['customer', 'supplier', 'bankAccount', 'instrument', 'journalEntry'])
            ->orderByDesc('payment_date')
            ->orderByDesc('id');

        foreach (['direction', 'method'] as $field) {
            if ($value = $request->query($field)) {
                $query->where($field, $value);
            }
        }
        if ($customerId = $request->query('customer')) {
            $query->where('customer_id', $customerId);
        }
        if ($supplierId = $request->query('supplier')) {
            $query->where('supplier_id', $supplierId);
        }
        if ($from = $request->query('from')) {
            $query->whereDate('payment_date', '>=', $from);
        }
        if ($to = $request->query('to')) {
            $query->whereDate('payment_date', '<=', $to);
        }
        if ($search = $request->query('search')) {
            $query->where(fn ($q) => $q
                ->where('number', 'ilike', "%{$search}%")
                ->orWhere('reference', 'ilike', "%{$search}%"));
        }

        return response()->json(
            DrfPagination::paginate($query, $request, fn (Payment $p) => $p->toApi())
        );
    }

    public function show(Payment $payment)
    {
        return response()->json(
            $payment->load(['customer', 'supplier', 'bankAccount', 'instrument', 'journalEntry'])->toApi()
        );
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'direction' => ['required', Rule::in(Payment::DIRECTIONS)],
            'method' => ['required', Rule::in(Payment::METHODS)],
            'amount' => ['required_without_all:gross_amount,foreign_amount', 'nullable', 'numeric', 'gt:0'],
            'gross_amount' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'withholding_code' => ['sometimes', 'nullable', 'string', 'exists:withholding_rates,code'],
            'withholding_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            // TVA withheld by a public customer: an amount read from their certificate, or computed (25 %).
            'vat_withholding_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'apply_vat_withholding' => ['sometimes', 'boolean'],
            // Cash from 5 000 TND: who paid (when the customer record has no tax identifier), or a knowing override.
            'payer_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'payer_identity' => ['sometimes', 'nullable', 'string', 'max:40'],
            'identity_override' => ['sometimes', 'boolean'],
            'certificate_number' => ['sometimes', 'nullable', 'string', 'max:40'],
            // Paying a bill in foreign currency: what was sent and the bank's rate of the day.
            'foreign_amount' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'exchange_rate' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'payment_date' => ['sometimes', 'nullable', 'date'],
            'customer_id' => ['sometimes', 'nullable', 'integer', 'exists:customers,id'],
            'supplier_id' => ['sometimes', 'nullable', 'integer', 'exists:suppliers,id'],
            'bank_account_id' => ['sometimes', 'nullable', 'integer', 'exists:bank_accounts,id'],
            'instrument_id' => ['sometimes', 'nullable', 'integer', 'exists:payment_instruments,id'],
            'installment_id' => ['sometimes', 'nullable', 'integer', 'exists:installments,id'],
            'reference_type' => ['sometimes', 'nullable', Rule::in(['sale', 'purchase', 'vendor_bill', 'advance', 'manual', ''])],
            'reference_id' => ['sometimes', 'nullable', 'integer'],
            'is_advance' => ['sometimes', 'boolean'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:80'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        foreach (['reference_type', 'reference', 'notes'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] === null) {
                $data[$field] = '';
            }
        }

        try {
            $payment = PaymentService::record($data, $request->user());
        } catch (InvalidTransition|UnbalancedEntry $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }

        return response()->json(
            $payment->load(['customer', 'supplier', 'bankAccount', 'journalEntry'])->toApi(),
            201
        );
    }

    /** Cash vs bank collections over a period. */
    public function summary(Request $request)
    {
        return response()->json(PaymentService::collectionSummary(
            $request->query('from'),
            $request->query('to'),
        ));
    }
}
