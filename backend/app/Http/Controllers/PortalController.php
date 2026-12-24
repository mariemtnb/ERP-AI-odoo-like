<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Models\Company;
use App\Models\OnlinePayment;
use App\Models\Sale;
use App\Services\OnlinePaymentService;
use App\Services\QuoteService;
use Illuminate\Http\Request;

/**
 * Public, unauthenticated customer view of a shared document. Reached only via
 * the hard-to-guess portal token that was emailed to the customer; it exposes
 * just that one sale. A quote can also be accepted and signed, or refused.
 */
class PortalController extends Controller
{
    public function sale(string $token)
    {
        $sale = Sale::where('portal_token', $token)
            ->with(['customer', 'lines.product', 'invoice'])
            ->firstOrFail();

        $company = Company::current();

        return response()->json([
            'number' => $sale->number,
            'status' => $sale->status,
            'sale_date' => $sale->sale_date?->format('Y-m-d'),
            'total_amount' => (string) $sale->total_amount,
            'is_invoice' => (bool) $sale->invoice,
            'invoice_number' => $sale->invoice?->number,
            'invoice_date' => $sale->invoice?->issued_at?->format('Y-m-d'),
            'customer' => [
                'name' => $sale->customer?->name,
                'email' => $sale->customer?->email,
                'address' => $sale->customer?->address,
            ],
            'company' => ['name' => \App\Models\CompanyProfile::current()->legal_name ?: ($company?->name ?? 'Intelligent ERP')],
            'quote' => [
                'state' => QuoteService::state($sale),
                'valid_until' => $sale->quote_valid_until?->format('Y-m-d'),
                'hash' => QuoteService::contentHash($sale),
                'response' => $sale->quoteResponse?->toApi(),
            ],
            'paid_online' => $sale->isPaidOnline(),
            'can_pay' => OnlinePaymentService::canPay($sale),
            'lines' => $sale->lines->map(fn ($l) => $l->toApi())->values()->all(),
        ]);
    }

    /** The customer accepts and signs the quote. */
    public function accept(Request $request, string $token)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'role' => ['sometimes', 'nullable', 'string', 'max:100'],
            'consent' => ['accepted'],
            'signature' => ['sometimes', 'nullable', 'string', 'max:400000'],
            'hash' => ['required', 'string', 'size:64'],
        ]);

        return $this->answer($request, $token, fn ($sale, $trace) => QuoteService::accept($sale, $data + $trace));
    }

    /** The customer refuses the quote. */
    public function refuse(Request $request, string $token)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'hash' => ['required', 'string', 'size:64'],
        ]);

        return $this->answer($request, $token, fn ($sale, $trace) => QuoteService::refuse($sale, $data + $trace));
    }

    private function answer(Request $request, string $token, callable $fn)
    {
        $sale = Sale::where('portal_token', $token)->firstOrFail();
        try {
            $fn($sale, ['ip' => $request->ip(), 'agent' => $request->userAgent()]);
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }

        return $this->sale($token);
    }

    /** The quote as a PDF: the signed copy once signed. */
    public function pdf(string $token)
    {
        $sale = Sale::where('portal_token', $token)->firstOrFail();
        try {
            $pdf = QuoteService::pdf($sale);
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }

        return response($pdf, 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$sale->number}.pdf\""]);
    }

    /** Start an online payment for a shared sale; returns the checkout URL. */
    public function pay(string $token)
    {
        $sale = Sale::where('portal_token', $token)->firstOrFail();
        try {
            [, $checkoutUrl] = OnlinePaymentService::initiate($sale);
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }

        return response()->json(['checkout_url' => $checkoutUrl]);
    }

    /** Sandbox pay page data: what the customer is about to pay. */
    public function payIntent(string $payToken)
    {
        $payment = OnlinePayment::where('token', $payToken)->with('sale')->firstOrFail();

        return response()->json([
            'amount' => (string) $payment->amount,
            'status' => $payment->status,
            'sale_number' => $payment->sale?->number,
            'sale_token' => $payment->sale?->portal_token,  // to return to the document
        ]);
    }

    /** Confirm a payment (the gateway's success return / the sandbox's confirm). */
    public function confirmPay(string $payToken)
    {
        $payment = OnlinePayment::where('token', $payToken)->firstOrFail();
        try {
            $payment = OnlinePaymentService::confirm($payment, gatewayRef: $payment->gateway_ref ?? 'sandbox');
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }

        return response()->json(['status' => $payment->status, 'sale_token' => $payment->sale?->portal_token]);
    }
}
