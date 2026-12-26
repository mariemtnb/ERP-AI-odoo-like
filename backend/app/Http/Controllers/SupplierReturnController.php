<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStock;
use App\Exceptions\InvalidTransition;
use App\Models\PurchaseOrder;
use App\Models\SupplierReturn;
use App\Models\Warehouse;
use App\Services\SupplierReturnService;
use App\Support\PrintPdf;
use Illuminate\Http\Request;

class SupplierReturnController extends Controller
{
    public function index()
    {
        return response()->json(['results' => SupplierReturn::with(SupplierReturn::WITH)->orderByDesc('id')->limit(1000)->get()->map(fn ($r) => $r->toApi())->values()]);
    }

    /** Orders with goods that can still be sent back. */
    public function orders()
    {
        $orders = PurchaseOrder::with(['supplier', 'lines.product'])->whereHas('lines', fn ($q) => $q->whereColumn('received_qty', '>', 'returned_qty'))
            ->orderByDesc('id')->limit(500)->get();
        $billed = \App\Models\VendorBill::whereIn('purchase_order_id', $orders->pluck('id'))->where('status', '!=', 'cancelled')->pluck('number', 'purchase_order_id');

        return response()->json(['results' => $orders->map(fn ($o) => ['id' => $o->id, 'number' => $o->number, 'supplier_name' => $o->supplier?->name, 'bill' => $billed[$o->id] ?? null,
            'lines' => $o->lines->filter(fn ($l) => (float) $l->received_qty > (float) $l->returned_qty)->map(fn ($l) => $l->toApi())->values()])->values()]);
    }

    public function store(Request $request)
    {
        $d = $request->validate([
            'purchase_order' => ['required', 'integer', 'exists:purchase_orders,id'], 'return_date' => ['required', 'date', 'before_or_equal:today'],
            'reason' => ['required', 'string', 'max:255'], 'credit_ref' => ['nullable', 'string', 'max:80'], 'replacement' => ['sometimes', 'boolean'],
            'warehouse' => ['sometimes', 'nullable', 'integer', Warehouse::storage()],
            'lines' => ['required', 'array', 'min:1'], 'lines.*.line' => ['required', 'integer', 'distinct'], 'lines.*.quantity' => ['required', 'numeric', 'min:0'],
        ]);
        $d['lines'] = collect($d['lines'])->mapWithKeys(fn ($l) => [(int) $l['line'] => (float) $l['quantity']])->all();
        try {
            return response()->json(SupplierReturnService::create(PurchaseOrder::findOrFail($d['purchase_order']), $d, $request->user())->toApi(), 201);
        } catch (InvalidTransition|InsufficientStock $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }
    }

    /** The supplier's credit note often arrives later. */
    public function update(Request $request, SupplierReturn $supplierReturn)
    {
        $supplierReturn->update(['credit_ref' => (string) ($request->validate(['credit_ref' => ['nullable', 'string', 'max:80']])['credit_ref'] ?? '')]);

        return response()->json($supplierReturn->load(SupplierReturn::WITH)->toApi());
    }

    public function pdf(SupplierReturn $supplierReturn)
    {
        return PrintPdf::loadView('reports.supplier-return', ['r' => $supplierReturn->load(SupplierReturn::WITH), 'company' => \App\Models\CompanyProfile::current()])
            ->download("{$supplierReturn->number}.pdf");
    }
}
