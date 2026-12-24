<?php

namespace App\Http\Controllers;

use App\Models\Supplier;

class SupplierController extends PartnerController
{
    protected string $model = Supplier::class;

    /** Suppliers also carry how TEJ identifies them on retenue certificates. */
    protected function rules(): array
    {
        return parent::rules() + [
            'tej_id_type' => ['sometimes', 'in:'.implode(',', Supplier::TEJ_ID_TYPES)],
            'tej_id_number' => ['sometimes', 'nullable', 'string', 'max:40'],
            'birth_date' => ['sometimes', 'nullable', 'date'],
            'is_resident' => ['sometimes', 'boolean'],
            'activity' => ['sometimes', 'nullable', 'string', 'max:120'],
            'tej_operation_code' => ['sometimes', 'nullable', 'string', 'regex:/^RS\d{1,2}_\d{6}$/'],
        ];
    }

    public function history(int $id)
    {
        $supplier = Supplier::findOrFail($id);
        $orders = $supplier->purchaseOrders()
            ->with(['supplier', 'creator', 'lines.product'])
            ->orderByDesc('created_at')->limit(50)->get();

        return response()->json(['results' => $orders->map(fn ($o) => $o->toApi())->values()->all()]);
    }
}
