<?php

namespace App\Http\Controllers;

use App\Models\CompanyProfile;
use App\Models\Product;
use App\Support\Barcode;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Product barcodes: lookup of a scanned code, internal codes, printed labels. */
class BarcodeController extends Controller
{
    private const MAX_LABELS = 1000;

    /** The active product carrying this barcode, or this exact SKU. */
    public function lookup(Request $request)
    {
        $code = (string) Barcode::normalize($request->validate(['code' => ['required', 'string', 'max:64']])['code']);
        $active = fn () => Product::with('category')->where('is_active', true);
        $product = $active()->where('barcode', $code)->first()
            ?? $active()->whereRaw('LOWER(sku) = ?', [mb_strtolower($code)])->first();

        return $product
            ? response()->json($product->toApi())
            : response()->json(['detail' => "No active product has the code {$code}."], 404);
    }

    /** Give an internal EAN-13 to active products that have no barcode. */
    public function generate(Request $request)
    {
        $data = $request->validate(['products' => ['sometimes', 'array'], 'products.*' => ['integer']]);
        $done = DB::transaction(function () use ($data) {
            $done = 0;
            $products = Product::where('is_active', true)->whereNull('barcode')
                ->when(isset($data['products']), fn ($q) => $q->whereIn('id', $data['products']))->lockForUpdate()->get();
            foreach ($products as $p) {
                $code = Barcode::internal($p->id);
                // Someone may have typed this very code on another product.
                if (! Product::where('barcode', $code)->exists()) {
                    $p->update(['barcode' => $code]);
                    $done++;
                }
            }

            return $done;
        });

        return response()->json(['generated' => $done]);
    }

    /** Labels as PDF: items=12:3,15:1 (product:copies), on A4 sheets or on a label roll. */
    public function labels(Request $request)
    {
        $data = $request->validate([
            'items' => ['required', 'string', 'regex:/^\d+:\d+(,\d+:\d+)*$/'],
            'format' => ['sometimes', 'in:a4,roll'],
            'price' => ['sometimes', 'boolean'],
        ]);
        $copies = [];
        foreach (explode(',', $data['items']) as $item) {
            [$id, $n] = array_map('intval', explode(':', $item));
            $copies[$id] = ($copies[$id] ?? 0) + $n;
        }
        if (array_sum($copies) < 1 || array_sum($copies) > self::MAX_LABELS) {
            return response()->json(['detail' => 'Print between 1 and '.self::MAX_LABELS.' labels at a time.'], 422);
        }
        $products = Product::whereIn('id', array_keys($copies))->whereNotNull('barcode')->orderBy('name')->get();
        if ($products->isEmpty()) {
            return response()->json(['detail' => 'These products have no barcode yet.'], 422);
        }

        $labels = [];
        foreach ($products as $p) {
            $label = ['name' => $p->name, 'price' => $p->sale_price, 'code' => $p->barcode, 'img' => Barcode::dataUri($p->barcode)];
            for ($k = 0; $k < $copies[$p->id]; $k++) {
                $labels[] = $label;
            }
        }
        $roll = ($data['format'] ?? 'a4') === 'roll';
        $company = CompanyProfile::current();
        $pdf = Pdf::loadView($roll ? 'reports.labels-roll' : 'reports.labels-a4', [
            'labels' => $labels, 'price' => $request->boolean('price', true),
            'company' => $company->trade_name ?: $company->legal_name,
        ]);
        $mm = 72 / 25.4;
        $pdf->setPaper($roll ? [0, 0, 50 * $mm, 30 * $mm] : 'a4');

        return $pdf->download('etiquettes.pdf');
    }
}
