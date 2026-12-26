<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseRequest;
use App\Models\User;
use App\Services\DocumentService;
use App\Services\NotificationService;
use App\Services\RfqService;
use App\Support\PrintPdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Anyone asks; managers approve, refuse, and order. An employee sees their own requests. */
class PurchaseRequestController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $rows = PurchaseRequest::with(PurchaseRequest::WITH)->when(! $user->isManagerial(), fn ($q) => $q->where('requested_by', $user->id))
            ->orderByDesc('id')->limit(1000)->get();

        return response()->json(['results' => $rows->map(fn ($r) => $r->toApi($user))->values()]);
    }

    public function store(Request $request)
    {
        $d = $request->validate([
            'reason' => ['required', 'string', 'max:255'], 'needed_by' => ['nullable', 'date'],
            'lines' => ['required', 'array', 'min:1', 'max:100'], 'lines.*.product' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'], 'lines.*.note' => ['nullable', 'string', 'max:160'],
        ]);
        $user = $request->user();
        $r = DB::transaction(function () use ($d, $user) {
            $r = PurchaseRequest::create(['number' => DocumentService::nextNumber('DA', PurchaseRequest::class), 'reason' => $d['reason'],
                'needed_by' => $d['needed_by'] ?? null, 'requested_by' => $user->id]);
            foreach ($d['lines'] as $l) {
                $r->lines()->create(['product_id' => $l['product'], 'quantity' => $l['quantity'], 'note' => $l['note'] ?? '']);
            }

            return $r;
        });
        if (! $user->isManagerial()) {
            NotificationService::notifyRoles(['admin', 'manager'], $this->note($r, "Demande d'achat {$r->number} à approuver", $r->reason));
        }

        return response()->json($r->load(PurchaseRequest::WITH)->toApi($user), 201);
    }

    public function decide(Request $request, PurchaseRequest $purchaseRequest)
    {
        $d = $request->validate(['approve' => ['required', 'boolean'], 'note' => ['required_if:approve,false', 'nullable', 'string', 'max:255']]);

        return $this->change($request, $purchaseRequest, [PurchaseRequest::PENDING], function (PurchaseRequest $r) use ($d, $request) {
            $r->update(['status' => $d['approve'] ? PurchaseRequest::APPROVED : PurchaseRequest::REJECTED, 'decided_by' => $request->user()->id,
                'decided_at' => now(), 'decision_note' => $d['note'] ?? '']);
            if ($r->requested_by !== $request->user()->id) {
                NotificationService::notify($r->requester, $this->note($r, "Demande d'achat {$r->number} ".($d['approve'] ? 'approuvée' : 'refusée'), $r->decision_note ?: $r->reason));
            }
        });
    }

    /** A draft order for one supplier, at the last known purchase prices. */
    public function order(Request $request, PurchaseRequest $purchaseRequest)
    {
        $d = $request->validate(['supplier' => ['required', 'integer', 'exists:suppliers,id']]);

        return $this->change($request, $purchaseRequest, [PurchaseRequest::APPROVED], function (PurchaseRequest $r) use ($d, $request) {
            $po = PurchaseOrder::create(['number' => DocumentService::nextNumber('PO', PurchaseOrder::class), 'supplier_id' => $d['supplier'],
                'order_date' => now('Africa/Tunis')->toDateString(), 'expected_date' => $r->needed_by, 'created_by' => $request->user()->id]);
            foreach ($r->lines as $l) {
                $last = PurchaseOrderLine::where('product_id', $l->product_id)->whereIn('purchase_order_id', PurchaseOrder::where('supplier_id', $d['supplier'])
                    ->whereIn('status', [PurchaseOrder::STATUS_CONFIRMED, PurchaseOrder::STATUS_PARTIAL, PurchaseOrder::STATUS_RECEIVED])->select('id'))->orderByDesc('id')->value('unit_price');
                PurchaseOrderLine::create(['purchase_order_id' => $po->id, 'product_id' => $l->product_id, 'quantity' => $l->quantity,
                    'unit_price' => $last ?? (float) $l->product->cost_price, 'tax_rate' => Product::vatRateFor((int) $l->product_id)]);
            }
            $po->load('lines')->recomputeTotal();
            $r->update(['status' => PurchaseRequest::ORDERED, 'purchase_order_id' => $po->id]);
        });
    }

    /** Ask several suppliers for their prices. */
    public function rfq(Request $request, PurchaseRequest $purchaseRequest)
    {
        return $this->change($request, $purchaseRequest, [PurchaseRequest::APPROVED], function (PurchaseRequest $r) use ($request) {
            $rfq = RfqService::createRfq($r->reason ?: $r->number, $r->needed_by?->toDateString(),
                $r->lines->map(fn ($l) => ['product' => $l->product_id, 'quantity' => (float) $l->quantity])->all(), $request->user());
            $r->update(['status' => PurchaseRequest::ORDERED, 'rfq_id' => $rfq->id]);
        });
    }

    public function cancel(Request $request, PurchaseRequest $purchaseRequest)
    {
        abort_unless($request->user()->isManagerial() || $purchaseRequest->requested_by === $request->user()->id, 403);

        return $this->change($request, $purchaseRequest, [PurchaseRequest::PENDING, PurchaseRequest::APPROVED], fn ($r) => $r->update(['status' => PurchaseRequest::CANCELLED]));
    }

    public function pdf(Request $request, PurchaseRequest $purchaseRequest)
    {
        abort_unless($request->user()->isManagerial() || $purchaseRequest->requested_by === $request->user()->id, 403);

        return PrintPdf::loadView('reports.purchase-request', ['r' => $purchaseRequest->load(PurchaseRequest::WITH), 'company' => \App\Models\CompanyProfile::current()])
            ->download("{$purchaseRequest->number}.pdf");
    }

    private function change(Request $request, PurchaseRequest $request_, array $from, callable $do)
    {
        return DB::transaction(function () use ($request, $request_, $from, $do) {
            $r = PurchaseRequest::lockForUpdate()->findOrFail($request_->id)->load(PurchaseRequest::WITH);
            if (! in_array($r->status, $from, true)) {
                return response()->json(['detail' => 'This request was already dealt with.'], 409);
            }
            $do($r);

            return response()->json($r->refresh()->load(PurchaseRequest::WITH)->toApi($request->user()));
        });
    }

    private function note(PurchaseRequest $r, string $title, string $body): array
    {
        return ['type' => 'purchase.request', 'category' => 'purchasing', 'title' => $title, 'body' => $body, 'link' => '/purchase-requests',
            'subject_type' => 'purchase_request', 'subject_id' => $r->id];
    }
}
