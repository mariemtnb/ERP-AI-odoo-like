<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\ProductImageService;
use App\Support\Barcode;
use App\Support\DrfPagination;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $query = Product::with('category')->orderBy('name');

        if ($search = $request->query('search')) {
            $query->where(fn ($q) => $q
                ->where('sku', 'ilike', "%{$search}%")
                ->orWhere('barcode', Barcode::normalize($search))
                ->orWhere('name', 'ilike', "%{$search}%")
                ->orWhereRaw('LOWER(CAST(specs AS TEXT)) LIKE ?', ['%'.mb_strtolower($search).'%']));
        }
        if ($category = $request->query('category')) {
            $query->where('category_id', $category);
        }
        if (! is_null($request->query('is_active'))) {
            $query->where('is_active', filter_var($request->query('is_active'), FILTER_VALIDATE_BOOL));
        }
        if ($request->query('low_stock') === 'true') {
            $query->whereColumn('quantity_in_stock', '<=', 'min_stock_level');
        }
        match ($request->query('stock')) {
            'out' => $query->where('quantity_in_stock', '<=', 0),
            'low' => $query->where('quantity_in_stock', '>', 0)->whereColumn('quantity_in_stock', '<=', 'min_stock_level'),
            'ok' => $query->whereColumn('quantity_in_stock', '>', 'min_stock_level'),
            default => null,
        };
        if ($warehouse = $request->query('warehouse')) {
            $query->whereHas('warehouseStocks', fn ($q) => $q->where('warehouse_id', $warehouse)->where('quantity', '>', 0));
        }
        // spec[Couleur]=Blanc: the same expression works on PostgreSQL and SQLite.
        foreach (array_slice((array) $request->query('spec', []), 0, 10, true) as $name => $value) {
            if (is_string($value) && $value !== '') {
                $query->whereRaw('specs ->> CAST(? AS TEXT) = ?', [(string) $name, $value]);
            }
        }
        $totals = null;
        if ($request->query('with_stock') === '1') {
            $query->with('warehouseStocks.warehouse');
            $totals = $query->clone()->reorder()->toBase()->selectRaw(
                'COALESCE(SUM(quantity_in_stock), 0) AS pieces, COALESCE(SUM(quantity_in_stock * (CASE WHEN avg_cost > 0 THEN avg_cost ELSE cost_price END)), 0) AS value,
                 COALESCE(SUM(CASE WHEN quantity_in_stock <= min_stock_level THEN 1 ELSE 0 END), 0) AS low')->first();
        }

        return response()->json(
            DrfPagination::paginate($query, $request, fn (Product $p) => $p->toApi())
            + ($totals ? ['totals' => ['pieces' => (float) $totals->pieces, 'value' => round((float) $totals->value, 3), 'low' => (int) $totals->low]] : [])
        );
    }

    /** Company tax rates the price helper needs. */
    public function pricing()
    {
        $company = \App\Models\CompanyProfile::current();

        return response()->json(['vat_rate' => \App\Models\CompanyProfile::defaultVatRate(), 'fodec_rate' => (float) $company->fodec_rate]);
    }

    public function image(Request $request, Product $product)
    {
        abort_unless($product->image_path, 404);
        $path = $request->query('size') === 'small' ? ProductImageService::thumb($product->image_path) : $product->image_path;
        abort_unless(Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Content-Type' => 'image/jpeg', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=86400']);
    }

    public function storeImage(Request $request, Product $product)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimetypes:image/jpeg', 'max:3072', 'dimensions:max_width=2000,max_height=2000'],
            'thumb' => ['required', 'file', 'mimetypes:image/jpeg', 'max:200', 'dimensions:max_width=400,max_height=400'],
        ]);

        return response()->json(ProductImageService::store($product, $request->file('file'), $request->file('thumb'))->load('category')->toApi());
    }

    public function destroyImage(Product $product)
    {
        return response()->json(ProductImageService::remove($product)->load('category')->toApi());
    }

    private function rules(?Product $product = null): array
    {
        return [
            'sku' => ['sometimes', 'required', 'string', 'max:50',
                Rule::unique('products', 'sku')->ignore($product?->id)],
            'barcode' => ['sometimes', 'nullable', 'string', 'max:64', function ($attribute, $value, $fail) use ($product) {
                $code = Barcode::normalize($value);
                if ($code === null) {
                    return;
                }
                if ($problem = Barcode::problem($code)) {
                    $fail($problem);
                } elseif ($other = Product::where('barcode', $code)->whereKeyNot($product?->id ?? 0)->first()) {
                    $fail("This barcode is already on {$other->name} ({$other->sku}).");
                }
            }],
            'name' => ['sometimes', 'required', 'string', 'max:200'],
            'category' => ['sometimes', 'nullable', 'integer', 'exists:categories,id'],
            'description' => ['sometimes', 'nullable', 'string'],
            'cost_price' => ['sometimes', 'numeric', 'min:0'],
            'sale_price' => ['sometimes', 'numeric', 'min:0'],
            'unit' => ['sometimes', 'nullable', 'string', 'max:20'],
            'min_stock_level' => ['sometimes', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            // Empty: the company's default rate.
            'tax_rate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'fodec' => ['sometimes', 'boolean'],
            'consumption_duty_rate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:300'],
            'extra_cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'specs' => ['sometimes', 'nullable', 'array', 'max:30'],
            'specs.*' => ['nullable', 'max:200'],
        ];
    }

    private static function payload(array $data): array
    {
        // An empty box arrives as null.
        foreach (['description' => '', 'unit' => 'unit'] as $key => $empty) {
            if (array_key_exists($key, $data)) {
                $data[$key] ??= $empty;
            }
        }
        if (array_key_exists('category', $data)) {
            $data['category_id'] = $data['category'];
            unset($data['category']);
        }
        if (array_key_exists('barcode', $data)) {
            $data['barcode'] = Barcode::normalize($data['barcode']);
        }
        if (array_key_exists('extra_cost', $data)) {
            $data['extra_cost'] = (float) ($data['extra_cost'] ?? 0);
        }
        if (array_key_exists('specs', $data)) {
            // Kept as text, without the empty ones: "8" typed as a number and "8" typed as text are the same.
            $specs = [];
            foreach ($data['specs'] ?? [] as $name => $value) {
                if (is_scalar($value) && trim((string) $value) !== '' && trim((string) $name) !== '') {
                    $specs[mb_substr(trim((string) $name), 0, 60)] = trim((string) $value);
                }
            }
            $data['specs'] = $specs ?: null;
        }
        if (array_key_exists('consumption_duty_rate', $data)) {
            $data['consumption_duty_rate'] = (float) ($data['consumption_duty_rate'] ?? 0);
        }

        return $data;
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules());
        foreach (['sku', 'name'] as $required) {
            if (! isset($data[$required])) {
                return response()->json([$required => ['This field is required.']], 400);
            }
        }
        $product = Product::create(self::payload($data))->refresh();

        return response()->json($product->load('category')->toApi(), 201);
    }

    public function show(Product $product)
    {
        return response()->json($product->load('category')->toApi());
    }

    public function update(Request $request, Product $product)
    {
        $data = $request->validate($this->rules($product));
        $product->update(self::payload($data));

        return response()->json($product->load('category')->toApi());
    }

    public function destroy(Product $product)
    {
        $product->update(['is_active' => false]); // soft delete

        return response()->json(null, 204);
    }
}
