<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStock;
use App\Exceptions\InvalidTransition;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Services\DocumentService;
use App\Services\QuoteService;
use App\Support\DrfPagination;
use App\Support\PrintPdf as Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SaleController extends Controller
{
    private const WITH = ['customer', 'creator', 'agent', 'lines.product', 'quoteResponse'];

    public function index(Request $request)
    {
        $query = Sale::with(self::WITH)->orderByDesc('created_at')->orderByDesc('id');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($customer = $request->query('customer')) {
            $query->where('customer_id', $customer);
        }
        if ($agent = $request->query('agent')) {
            $query->whereRaw('COALESCE(agent_id, created_by) = ?', [(int) $agent]);
        }
        if ($from = $request->date('from')) {
            $query->whereDate('sale_date', '>=', $from->toDateString());
        }
        if ($to = $request->date('to')) {
            $query->whereDate('sale_date', '<=', $to->toDateString());
        }
        if ($search = $request->query('search')) {
            $query->where(fn ($q) => $q
                ->where('number', 'ilike', "%{$search}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'ilike', "%{$search}%")));
        }

        return response()->json(
            DrfPagination::paginate($query, $request, fn (Sale $s) => $s->toApi())
        );
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'customer' => ['required', 'integer', 'exists:customers,id'],
            'sale_date' => ['required', 'date'],
            'sold_at' => ['sometimes', 'nullable', 'date'],
            'agent' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.product' => ['required', 'integer', 'exists:products,id'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            // Optional: when omitted, the applicable pricelist decides the price.
            'lines.*.unit_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'lines.*.discount_pct' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'lines.*.tax_rate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);

        $user = $request->user();
        $agent = $data['agent'] ?? $user->id;
        if ($agent !== $user->id && $user->role === 'employee') {
            return response()->json(['detail' => 'Only a manager can record a sale for someone else.'], 403);
        }

        $sale = DB::transaction(function () use ($data, $request, $agent) {
            $sale = Sale::create([
                'number' => DocumentService::nextNumber('SO', Sale::class),
                'customer_id' => $data['customer'],
                'sale_date' => $data['sale_date'],
                'sold_at' => isset($data['sold_at']) ? \Illuminate\Support\Carbon::parse($data['sold_at'])->utc() : now(),
                'agent_id' => $agent,
                'created_by' => $request->user()->id,
            ]);
            $customer = \App\Models\Customer::find($data['customer']);
            foreach ($data['lines'] as $line) {
                $product = \App\Models\Product::find($line['product']);
                // Use the given price, or let the pricelist resolve it.
                $price = $line['unit_price'] ?? \App\Services\PricingService::priceFor(
                    $product, (float) $line['quantity'], $customer
                );
                [$fodecRate, $dutyRate] = \App\Models\Product::turnoverTaxRatesFor((int) $line['product']);
                SaleLine::create([
                    'sale_id' => $sale->id,
                    'product_id' => $line['product'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $price,
                    'discount_pct' => $line['discount_pct'] ?? 0,
                    'tax_rate' => $line['tax_rate'] ?? \App\Models\Product::vatRateFor((int) $line['product']),
                    'fodec_rate' => $fodecRate,
                    'duty_rate' => $dutyRate,
                ]);
            }
            $sale->load('lines')->recomputeTotal();

            return $sale->refresh();
        });

        return response()->json($sale->load(self::WITH)->toApi(), 201);
    }

    /** People a sale can be recorded for, and the criteria of the sales list. */
    public function agents()
    {
        return response()->json(\App\Models\User::where('is_active', true)->orderBy('first_name')->orderBy('id')->get()
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->displayName()])->all());
    }

    public function show(Sale $sale)
    {
        return response()->json($sale->load(self::WITH)->toApi());
    }

    public function destroy()
    {
        return response()->json(
            ['detail' => 'Sales cannot be deleted — cancel them instead.'],
            405
        );
    }

    private function transition(Sale $sale, callable $fn)
    {
        try {
            $fn($sale);
        } catch (InvalidTransition|InsufficientStock $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }

        return response()->json($sale->load(self::WITH)->toApi());
    }

    public function confirm(Request $request, Sale $sale)
    {
        $data = $request->validate([
            'override_credit' => ['sometimes', 'boolean'],
            'override_reason' => ['sometimes', 'nullable', 'string', 'max:255'],
            'staged_delivery' => ['sometimes', 'boolean'],
        ]);
        try {
            DocumentService::confirmSale($sale, $request->user(), (bool) ($data['override_credit'] ?? false), (string) ($data['override_reason'] ?? ''), (bool) ($data['staged_delivery'] ?? false));
        } catch (\App\Exceptions\CreditBlocked $e) {
            // 409 with the reasons, so the UI can offer a manager override.
            return response()->json(['detail' => $e->getMessage(), 'credit_issues' => $e->issues], 409);
        } catch (InvalidTransition|InsufficientStock $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }

        return response()->json($sale->refresh()->load(self::WITH)->toApi());
    }

    public function cancel(Request $request, Sale $sale)
    {
        return $this->transition($sale, fn ($s) => DocumentService::cancelSale($s, $request->user()));
    }

    /** Shipments of a sale, and what no shipment carries yet. */
    public function deliveries(Sale $sale)
    {
        $sale->load(self::WITH);

        return response()->json([
            'delivery_status' => $sale->deliveryStatus(),
            'unplanned' => (object) ($sale->staged_delivery ? \App\Services\ShippingService::unplanned($sale) : []),
            'shipments' => \App\Models\Shipment::with(ShipmentController::WITH)->where('sale_id', $sale->id)->orderBy('id')->get()
                ->map(fn ($s) => $s->toApi())->all(),
        ]);
    }

    /** Credit the customer for what will never be delivered. */
    public function closeRemainder(Request $request, Sale $sale)
    {
        $data = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:255']]);

        return $this->transition($sale, function ($s) use ($request, $data) {
            \App\Services\ShippingService::closeRemainder($s, $request->user(), (string) ($data['reason'] ?? ''));
            $s->refresh();
        });
    }

    /** POST: generate (idempotent). GET: download the PDF. */
    public function invoice(Request $request, Sale $sale)
    {
        try {
            $invoice = DocumentService::generateInvoice($sale);
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }

        if ($request->isMethod('post')) {
            return response()->json([
                'number' => $invoice->number,
                'issued_at' => $invoice->issued_at?->toISOString(),
            ]);
        }

        $pdf = Pdf::loadView('reports.invoice', [
            'invoice' => $invoice,
            'sale' => $sale->load(self::WITH),
        ]);

        return $pdf->download("{$invoice->number}.pdf");
    }

    /** The customer's link to view the sale and, for a quote, to answer it. */
    public function share(Request $request, Sale $sale)
    {
        $data = $request->validate([
            'valid_until' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.now('Africa/Tunis')->toDateString()],
            'reopen' => ['sometimes', 'boolean'],
        ]);
        try {
            $url = QuoteService::share($sale, $data['valid_until'] ?? null, (bool) ($data['reopen'] ?? false));
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }

        return response()->json(['portal_url' => $url, 'sale' => $sale->refresh()->load(self::WITH)->toApi()]);
    }

    /** The quote as a PDF: the signed copy once the customer has signed. */
    public function quotePdf(Sale $sale)
    {
        try {
            $pdf = QuoteService::pdf($sale);
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }

        return response($pdf, 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$sale->number}.pdf\""]);
    }

    /** Email the sale (quote or invoice) to the customer, with a portal link. */
    public function email(Request $request, Sale $sale)
    {
        $customer = $sale->load(self::WITH)->customer;
        if (! $customer || ! $customer->email) {
            return response()->json(['detail' => 'This customer has no email address on file.'], 422);
        }

        try {
            $portalUrl = QuoteService::share($sale);
            $kind = $sale->status !== Sale::STATUS_DRAFT ? 'invoice' : ($sale->quoteResponse?->decision === 'accepted' ? 'signed' : 'quote');
            // After confirmation the document to send is the invoice, not the signed quote.
            $pdf = $kind === 'invoice'
                ? Pdf::loadView('reports.invoice', ['invoice' => DocumentService::generateInvoice($sale), 'sale' => $sale->load(self::WITH)])->output()
                : QuoteService::pdf($sale);
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }

        // The portal link is created regardless; email delivery is best-effort
        // so a mail server that is down or unconfigured never blocks sharing.
        // The "log" mailer only writes to a file: nothing reaches the customer.
        $sent = config('mail.default') !== 'log';
        try {
            \Illuminate\Support\Facades\Mail::to($customer->email)
                ->send(new \App\Mail\SaleDocumentMail($sale, $portalUrl, $pdf, $kind));
            if ($sent) {
                $sale->update(['emailed_at' => now()]);
            }
        } catch (\Throwable $e) {
            $sent = false;
            report($e);
        }

        return response()->json([
            'sent' => $sent,
            'emailed_to' => $customer->email,
            'portal_url' => $portalUrl,
            'emailed_at' => $sale->emailed_at?->toISOString(),
        ]);
    }
}
