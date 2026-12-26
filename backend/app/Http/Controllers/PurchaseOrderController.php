<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Services\DocumentService;
use App\Support\DrfPagination;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PurchaseOrderController extends Controller
{
    private const WITH = ['supplier', 'creator', 'lines.product'];

    public function index(Request $request)
    {
        $query = PurchaseOrder::with(self::WITH)->orderByDesc('created_at')->orderByDesc('id');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($supplier = $request->query('supplier')) {
            $query->where('supplier_id', $supplier);
        }
        if ($from = $request->date('from')) {
            $query->whereDate('order_date', '>=', $from->toDateString());
        }
        if ($to = $request->date('to')) {
            $query->whereDate('order_date', '<=', $to->toDateString());
        }
        if ($search = $request->query('search')) {
            $query->where(fn ($q) => $q
                ->where('number', 'ilike', "%{$search}%")
                ->orWhereHas('supplier', fn ($s) => $s->where('name', 'ilike', "%{$search}%")));
        }

        return response()->json(
            DrfPagination::paginate($query, $request, fn (PurchaseOrder $po) => $po->toApi())
        );
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'supplier' => ['required', 'integer', 'exists:suppliers,id'],
            'order_date' => ['required', 'date'],
            'expected_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:order_date'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.product' => ['required', 'integer', 'exists:products,id'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
            'lines.*.tax_rate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
        ]);
    }

    /** Default VAT rate to apply when a line doesn't specify one. */
    public function store(Request $request)
    {
        $data = $this->validated($request);

        $po = DB::transaction(function () use ($data, $request) {
            $po = PurchaseOrder::create([
                'number' => DocumentService::nextNumber('PO', PurchaseOrder::class),
                'supplier_id' => $data['supplier'],
                'order_date' => $data['order_date'],
                'expected_date' => $data['expected_date'] ?? null,
                'created_by' => $request->user()->id,
            ]);
            foreach ($data['lines'] as $line) {
                PurchaseOrderLine::create([
                    'purchase_order_id' => $po->id,
                    'product_id' => $line['product'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'tax_rate' => $line['tax_rate'] ?? \App\Models\Product::vatRateFor((int) $line['product']),
                ]);
            }
            $po->load('lines')->recomputeTotal();

            return $po->refresh();
        });

        return response()->json($po->load(self::WITH)->toApi(), 201);
    }

    public function show(PurchaseOrder $purchase)
    {
        return response()->json($purchase->load(self::WITH)->toApi());
    }

    public function update(Request $request, PurchaseOrder $purchase)
    {
        if ($purchase->status !== PurchaseOrder::STATUS_DRAFT) {
            return response()->json(['detail' => 'Only draft orders can be edited.'], 400);
        }
        $data = $this->validated($request);

        DB::transaction(function () use ($purchase, $data) {
            $purchase->update([
                'supplier_id' => $data['supplier'],
                'order_date' => $data['order_date'],
            ] + (array_key_exists('expected_date', $data) ? ['expected_date' => $data['expected_date']] : []));
            $purchase->lines()->delete();
            foreach ($data['lines'] as $line) {
                PurchaseOrderLine::create([
                    'purchase_order_id' => $purchase->id,
                    'product_id' => $line['product'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'tax_rate' => $line['tax_rate'] ?? \App\Models\Product::vatRateFor((int) $line['product']),
                ]);
            }
            $purchase->load('lines')->recomputeTotal();
        });

        return response()->json($purchase->load(self::WITH)->toApi());
    }

    /** The supplier announced a (new) delivery date. */
    public function expected(Request $request, PurchaseOrder $purchase)
    {
        $data = $request->validate(['expected_date' => ['present', 'nullable', 'date']]);
        if (! in_array($purchase->status, [PurchaseOrder::STATUS_DRAFT, PurchaseOrder::STATUS_PENDING_APPROVAL, PurchaseOrder::STATUS_CONFIRMED, PurchaseOrder::STATUS_PARTIAL], true)) {
            return response()->json(['detail' => 'Nothing is expected on this order any more.'], 409);
        }
        $purchase->update($data);

        return response()->json($purchase->load(self::WITH)->toApi());
    }

    public function destroy()
    {
        return response()->json(
            ['detail' => 'Purchase orders cannot be deleted — cancel them instead.'],
            405
        );
    }

    private function transition(PurchaseOrder $purchase, callable $fn)
    {
        try {
            $fn($purchase);
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }

        return response()->json($purchase->load(self::WITH)->toApi());
    }

    public function confirm(Request $request, PurchaseOrder $purchase)
    {
        return $this->transition(
            $purchase,
            fn ($po) => DocumentService::confirmPurchase($po, $request->user())
        );
    }

    public function approve(Request $request, PurchaseOrder $purchase)
    {
        return $this->transition(
            $purchase,
            fn ($po) => DocumentService::approvePurchase($po, $request->user())
        );
    }

    public function reject(PurchaseOrder $purchase)
    {
        return $this->transition($purchase, fn ($po) => DocumentService::rejectPurchase($po));
    }

    public function receive(Request $request, PurchaseOrder $purchase)
    {
        $data = $request->validate([
            'lines' => ['sometimes', 'array'],
            'lines.*.line' => ['required_with:lines', 'integer'],
            'lines.*.quantity' => ['required_with:lines', 'numeric', 'min:0'],
            'warehouse' => ['sometimes', 'nullable', 'integer', \App\Models\Warehouse::storage()],
        ]);

        // Map of line id => quantity to receive now; null means "receive the lot".
        $receiveLines = isset($data['lines'])
            ? collect($data['lines'])->mapWithKeys(fn ($l) => [(int) $l['line'] => (float) $l['quantity']])->all()
            : null;

        return $this->transition(
            $purchase,
            fn ($po) => DocumentService::receivePurchase($po, $request->user(), $receiveLines, $data['warehouse'] ?? null)
        );
    }

    /** Close what will never arrive. */
    public function close(PurchaseOrder $purchase)
    {
        return $this->transition($purchase, function ($po) {
            DocumentService::closePurchase($po);
            $po->refresh();
        });
    }

    public function cancel(PurchaseOrder $purchase)
    {
        return $this->transition($purchase, fn ($po) => DocumentService::cancelPurchase($po));
    }
}
