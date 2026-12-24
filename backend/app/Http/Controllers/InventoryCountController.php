<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStock;
use App\Exceptions\InvalidTransition;
use App\Models\CompanyProfile;
use App\Models\InventoryCount;
use App\Services\InventoryBookService;
use App\Services\InventoryCountService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

/** Physical inventory counts and the livre d'inventaire. */
class InventoryCountController extends Controller
{
    public function index(Request $request)
    {
        $counts = InventoryCount::with(['warehouse', 'lines'])
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('id')->limit(200)->get();

        return response()->json(['results' => $counts->map->toApi()->all()]);
    }

    public function show(InventoryCount $count)
    {
        return response()->json($count->load(['warehouse', 'lines.product', 'lines.lot'])->toApi(true));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'count_date' => ['required', 'date'],
            'product_ids' => ['sometimes', 'array'],
            'product_ids.*' => ['integer'],
            'category_ids' => ['sometimes', 'array'],
            'category_ids.*' => ['integer'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        return $this->run(fn () => InventoryCountService::start((int) $data['warehouse_id'], $data['count_date'],
            $data['product_ids'] ?? [], $data['category_ids'] ?? [], (string) ($data['notes'] ?? ''), $request->user()), 201);
    }

    /** Type in counted quantities: lines = [{id, counted_qty, note?}]. */
    public function record(Request $request, InventoryCount $count)
    {
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.id' => ['required', 'integer'],
            'lines.*.counted_qty' => ['present', 'nullable', 'numeric', 'min:0'],
            'lines.*.note' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        return $this->run(fn () => InventoryCountService::record($count, $data['lines'], $request->user()));
    }

    public function validateCount(Request $request, InventoryCount $count)
    {
        $data = $request->validate(['zero_uncounted' => ['sometimes', 'boolean']]);

        return $this->run(fn () => InventoryCountService::validate($count, $request->user(), (bool) ($data['zero_uncounted'] ?? false)));
    }

    public function cancel(InventoryCount $count)
    {
        return $this->run(fn () => InventoryCountService::cancel($count));
    }

    /** Count sheet for the warehouse team; `blind=1` hides the book quantities. */
    public function sheet(Request $request, InventoryCount $count)
    {
        $count->load(['warehouse', 'lines.product', 'lines.lot']);
        $lines = $count->lines->sortBy(fn ($l) => [$l->product?->name, $l->stock_lot_id ?? 0])->values();
        $pdf = Pdf::loadView('reports.inventory-count-sheet', [
            'count' => $count, 'lines' => $lines, 'company' => CompanyProfile::current(),
            'blind' => $request->boolean('blind'),
        ]);

        return self::numbered($pdf)->download("{$count->number}-comptage.pdf");
    }

    /** Livre d'inventaire at a date (JSON, or PDF with format=pdf). */
    public function book(Request $request)
    {
        $data = $request->validate(['as_of' => ['sometimes', 'date'], 'format' => ['sometimes', 'in:json,pdf']]);
        $d = InventoryBookService::compute($data['as_of'] ?? now()->toDateString());
        if (($data['format'] ?? 'json') !== 'pdf') {
            return response()->json($d);
        }

        return self::numbered(Pdf::loadView('reports.inventory-book', ['d' => $d, 'company' => CompanyProfile::current()]))
            ->download("livre-inventaire-{$d['as_of']}.pdf");
    }

    /** "Page n / N" at the bottom right of every page (the livre d'inventaire is a numbered book). */
    private static function numbered(\Barryvdh\DomPDF\PDF $pdf): \Barryvdh\DomPDF\PDF
    {
        $pdf->render();
        $dompdf = $pdf->getDomPDF();
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $canvas->page_text($canvas->get_width() - 90, $canvas->get_height() - 22, 'Page {PAGE_NUM} / {PAGE_COUNT}', $font, 7, [0.42, 0.45, 0.5]);

        return $pdf;
    }

    private function run(callable $fn, int $status = 200)
    {
        try {
            $count = $fn();

            return response()->json($count->load(['warehouse', 'lines.product', 'lines.lot'])->toApi(true), $status);
        } catch (InvalidTransition|InsufficientStock $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }
    }
}
