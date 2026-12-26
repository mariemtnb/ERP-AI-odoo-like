<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Goods sent back to a supplier. */
class SupplierReturn extends Model
{
    use Auditable;

    public const WITH = ['lines.product', 'supplier', 'purchaseOrder', 'bill'];

    protected $fillable = ['number', 'purchase_order_id', 'supplier_id', 'vendor_bill_id', 'warehouse_id', 'return_date', 'reason',
        'credit_ref', 'replacement', 'total_amount', 'vat_amount', 'created_by'];

    protected $attributes = ['credit_ref' => '', 'replacement' => false];

    protected function casts(): array
    {
        return ['return_date' => 'date:Y-m-d', 'replacement' => 'boolean', 'total_amount' => Money::CAST, 'vat_amount' => Money::CAST];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SupplierReturnLine::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(VendorBill::class, 'vendor_bill_id');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id, 'number' => $this->number, 'return_date' => $this->return_date?->format('Y-m-d'),
            'supplier' => $this->supplier_id, 'supplier_name' => $this->supplier?->name,
            'order_number' => $this->purchaseOrder?->number, 'bill_number' => $this->bill?->number,
            'reason' => $this->reason, 'credit_ref' => $this->credit_ref, 'replacement' => $this->replacement,
            'total_amount' => $this->total_amount, 'vat_amount' => $this->vat_amount,
            'lines' => $this->lines->map(fn ($l) => ['product_name' => $l->product?->name, 'sku' => $l->product?->sku, 'quantity' => $l->quantity,
                'unit_price' => $l->unit_price, 'subtotal' => $l->subtotal()])->values()->all(),
        ];
    }
}
