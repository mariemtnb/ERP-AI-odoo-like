<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Models\CreditNote;
use App\Models\EInvoice;
use App\Models\Invoice;
use App\Services\EInvoice\EInvoiceService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** El Fatoora: e-invoices sent to Tunisie TradeNet. */
class EInvoiceController extends Controller
{
    public function index()
    {
        return response()->json([
            'setup' => EInvoiceService::setup(),
            'pending' => EInvoiceService::pending(),
            'results' => EInvoice::with(['invoice.sale.customer', 'creditNote.customer'])->orderByDesc('id')->limit(500)->get()->map->toApi()->all(),
        ]);
    }

    public function store(Request $request)
    {
        $d = $request->validate(['document_type' => ['required', Rule::in(['invoice', 'credit_note'])], 'document_id' => ['required', 'integer']]);
        $doc = $d['document_type'] === 'invoice' ? Invoice::findOrFail($d['document_id']) : CreditNote::findOrFail($d['document_id']);

        return $this->run(fn () => EInvoiceService::prepare($doc, $request->user()));
    }

    /** Rebuild from the current invoice data, after a correction or a rejection. */
    public function rebuild(Request $request, EInvoice $einvoice)
    {
        return $this->run(fn () => EInvoiceService::prepare($einvoice->invoice ?? $einvoice->creditNote, $request->user()));
    }

    public function sign(EInvoice $einvoice)
    {
        return $this->run(fn () => EInvoiceService::sign($einvoice));
    }

    public function send(EInvoice $einvoice)
    {
        return $this->run(fn () => EInvoiceService::send($einvoice));
    }

    public function refresh(EInvoice $einvoice)
    {
        return $this->run(fn () => EInvoiceService::refreshStatus($einvoice));
    }

    public function import(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'max:2048']]);

        return $this->run(fn () => EInvoiceService::import($request->file('file')->get()));
    }

    /** TTN requires the file to be named after the invoice number. */
    public function download(EInvoice $einvoice)
    {
        return response($einvoice->signed_xml ?: $einvoice->xml, 200, [
            'Content-Type' => 'application/xml; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"{$einvoice->number}.xml\"",
        ]);
    }

    private function run(callable $fn)
    {
        try {
            return response()->json($fn()->refresh()->toApi());
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }
    }
}
