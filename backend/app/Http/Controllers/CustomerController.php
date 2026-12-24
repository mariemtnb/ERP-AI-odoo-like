<?php

namespace App\Http\Controllers;

use App\Models\Customer;

class CustomerController extends PartnerController
{
    protected string $model = Customer::class;

    /** Customers also carry their TVA regime (suspension / exemption document) and the public-body flag. */
    protected function rules(): array
    {
        return parent::rules() + [
            'vat_regime' => ['sometimes', 'in:'.implode(',', Customer::VAT_REGIMES)],
            'vat_document_number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'vat_document_date' => ['sometimes', 'nullable', 'date'],
            'vat_document_valid_until' => ['sometimes', 'nullable', 'date'],
            'is_public_body' => ['sometimes', 'boolean'],
        ];
    }

    public function history(int $id)
    {
        $customer = Customer::findOrFail($id);
        $sales = $customer->sales()
            ->with(['customer', 'creator', 'lines.product'])
            ->orderByDesc('created_at')->limit(50)->get();

        return response()->json(['results' => $sales->map(fn ($s) => $s->toApi())->values()->all()]);
    }
}
