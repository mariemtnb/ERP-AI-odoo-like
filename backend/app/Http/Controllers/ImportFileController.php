<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Exceptions\UnbalancedEntry;
use App\Models\Currency;
use App\Models\ImportFile;
use App\Models\ImportFileCharge;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\VendorBill;
use App\Services\ImportFileService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Import files: customs declaration, approach costs, landed cost. */
class ImportFileController extends Controller
{
    public function index()
    {
        return response()->json([
            'results' => ImportFile::with('purchaseOrder.supplier')->orderByDesc('id')->get()->map->toApi(),
        ]);
    }

    /** Received orders that can still get an import file. */
    public function candidates()
    {
        $orders = PurchaseOrder::with('supplier', 'lines.product')
            ->where('status', PurchaseOrder::STATUS_RECEIVED)
            ->whereNotIn('id', ImportFile::select('purchase_order_id'))
            ->whereNotIn('id', VendorBill::whereNotNull('purchase_order_id')->select('purchase_order_id'))
            ->orderByDesc('id')->get();

        return response()->json(['results' => $orders->map(fn (PurchaseOrder $po) => [
            'id' => $po->id,
            'number' => $po->number,
            'supplier_name' => $po->supplier?->name,
            'received_date' => $po->received_date?->format('Y-m-d'),
            'lines' => $po->lines->map(fn ($l) => [
                'purchase_order_line_id' => $l->id,
                'product_name' => $l->product?->name,
                'quantity' => (float) $l->received_qty,
            ]),
        ])]);
    }

    public function show(ImportFile $importFile)
    {
        return response()->json($this->detail($importFile));
    }

    public function store(Request $request)
    {
        return $this->guarded(fn () => ImportFileService::save(null, $this->input($request, true), $request->user()), 201);
    }

    public function update(Request $request, ImportFile $importFile)
    {
        return $this->guarded(fn () => ImportFileService::save($importFile, $this->input($request, false), $request->user()));
    }

    public function destroy(ImportFile $importFile)
    {
        if ($importFile->status !== ImportFile::STATUS_DRAFT) {
            return response()->json(['detail' => 'A validated import file cannot be deleted.'], 422);
        }
        $importFile->delete();

        return response()->noContent();
    }

    public function confirm(Request $request, ImportFile $importFile)
    {
        return $this->guarded(fn () => ImportFileService::validate($importFile, $request->user()));
    }

    public function payCustoms(Request $request, ImportFile $importFile)
    {
        $data = $request->validate([
            'paid_at' => ['required', 'date', 'before_or_equal:today'],
            'payment_method' => ['required', Rule::in([Payment::METHOD_TRANSFER, Payment::METHOD_CASH])],
            'bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'receipt' => ['nullable', 'string', 'max:60'],
        ]);

        return $this->guarded(fn () => ImportFileService::payCustoms($importFile, $data, $request->user()));
    }

    private function guarded(callable $action, int $status = 200)
    {
        try {
            return response()->json($this->detail($action()), $status);
        } catch (InvalidTransition|UnbalancedEntry $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }
    }

    private function input(Request $request, bool $creating): array
    {
        $base = Currency::where('is_base', true)->value('code') ?? 'TND';
        $request->merge(['currency_code' => strtoupper((string) $request->input('currency_code'))]);
        $data = $request->validate([
            'purchase_order_id' => [$creating ? 'required' : 'sometimes', 'integer', 'exists:purchase_orders,id'],
            'invoice_ref' => ['nullable', 'string', 'max:120'],
            'invoice_date' => ['nullable', 'date'],
            'currency_code' => ['required', 'regex:/^[A-Z]{3}$/', Rule::notIn([$base])],
            'exchange_rate' => ['required', 'numeric', 'gt:0'],
            'declaration_number' => ['nullable', 'string', 'max:40'],
            'declaration_date' => ['nullable', 'date'],
            'customs_office' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.purchase_order_line_id' => ['required', 'integer', 'distinct'],
            'lines.*.foreign_unit_price' => ['required', 'numeric', 'min:0'],
            'lines.*.weight' => ['nullable', 'numeric', 'min:0'],
            'charges' => ['sometimes', 'array'],
            'charges.*.kind' => ['required', Rule::in(ImportFileCharge::KINDS)],
            'charges.*.supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'charges.*.invoice_ref' => ['nullable', 'string', 'max:120'],
            'charges.*.invoice_date' => ['required', 'date', 'before_or_equal:today'],
            'charges.*.amount_ht' => ['required', 'numeric', 'gt:0'],
            'charges.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'charges.*.basis' => ['required', Rule::in(ImportFileCharge::BASES)],
        ] + array_fill_keys(ImportFile::AMOUNTS, ['nullable', 'numeric', 'min:0']));

        foreach (['invoice_ref', 'declaration_number', 'customs_office'] as $k) {
            $data[$k] = (string) ($data[$k] ?? '');
        }
        foreach (ImportFile::AMOUNTS as $k) {
            $data[$k] = (float) ($data[$k] ?? 0);
        }
        foreach ($data['lines'] as &$l) {
            $l['weight'] = (float) ($l['weight'] ?? 0);
        }
        unset($l);
        foreach ($data['charges'] ?? [] as $i => $c) {
            $data['charges'][$i]['invoice_ref'] = (string) ($c['invoice_ref'] ?? '');
            $data['charges'][$i]['tax_rate'] = (float) ($c['tax_rate'] ?? 0);
        }

        return $data;
    }

    private function detail(ImportFile $file): array
    {
        $file->load('purchaseOrder.supplier', 'charges.supplier', 'lines.purchaseOrderLine.product', 'bills.supplier');
        $calc = ImportFileService::compute($file);
        unset($calc['per_charge']);

        return $file->toApi() + [
            'charges' => $file->charges->map->toApi(),
            'landed' => $calc,
            'bills' => $file->bills->map(fn (VendorBill $b) => $b->toApi()),
        ];
    }
}
