<?php

namespace App\Http\Controllers;

use App\Support\DrfPagination;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** Shared CRUD for customers and suppliers (mirrors the Django partners app). */
abstract class PartnerController extends Controller
{
    /** @var class-string<Model> */
    protected string $model;

    public function index(Request $request)
    {
        $query = $this->model::query()->orderBy('name');

        if ($search = $request->query('search')) {
            $query->where(fn ($q) => $q
                ->where('name', 'ilike', "%{$search}%")
                ->orWhere('email', 'ilike', "%{$search}%")
                ->orWhere('phone', 'ilike', "%{$search}%"));
        }
        if (! is_null($request->query('is_active'))) {
            $query->where('is_active', filter_var($request->query('is_active'), FILTER_VALIDATE_BOOL));
        }

        return response()->json(
            DrfPagination::paginate($query, $request, fn ($p) => $p->toApi())
        );
    }

    protected function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:200'],
            'email' => ['sometimes', 'nullable', 'email'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'address' => ['sometimes', 'nullable', 'string'],
            'notes' => ['sometimes', 'nullable', 'string'],
            'is_active' => ['sometimes', 'boolean'],
            // Customers only; harmless for suppliers.
            'pricelist_id' => ['sometimes', 'nullable', 'integer', 'exists:pricelists,id'],
            // Matricule fiscal — printed on invoices and certificats de retenue.
            'tax_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            // Customers only: no timbre fiscal on their invoices.
            'stamp_exempt' => ['sometimes', 'boolean'],
            // Customers only: El Fatoora.
            'country' => ['sometimes', 'string', 'regex:/^[A-Z]{2}$/'],
            'einvoice_mode' => ['sometimes', 'in:auto,always,never'],
            // Suppliers only: retenue type proposed when paying them.
            'withholding_code' => ['sometimes', 'nullable', 'string', 'exists:withholding_rates,code'],
            // Customers only: credit control.
            'credit_limit' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'credit_hold' => ['sometimes', 'boolean'],
            'payment_terms_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:365'],
        ];
    }

    private static function clean(array $data): array
    {
        foreach (['email', 'phone', 'address', 'notes', 'tax_id', 'tej_id_number', 'activity', 'vat_document_number'] as $field) {
            if (array_key_exists($field, $data) && is_null($data[$field])) {
                $data[$field] = '';
            }
        }

        return $data;
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules());
        if (! isset($data['name'])) {
            return response()->json(['name' => ['This field is required.']], 400);
        }

        return response()->json($this->model::create(self::clean($data))->toApi(), 201);
    }

    public function showById(int $id)
    {
        return response()->json($this->model::findOrFail($id)->toApi());
    }

    public function updateById(Request $request, int $id)
    {
        $partner = $this->model::findOrFail($id);
        $partner->update(self::clean($request->validate($this->rules())));

        return response()->json($partner->toApi());
    }

    public function destroyById(int $id)
    {
        $this->model::findOrFail($id)->update(['is_active' => false]);

        return response()->json(null, 204);
    }
}
