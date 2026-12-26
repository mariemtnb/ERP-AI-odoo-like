<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What a job cost, without TVA: a supplier bill, a part taken from stock, or a noted amount. */
class MaintenanceCost extends Model
{
    use Auditable;

    protected $fillable = ['maintenance_request_id', 'label', 'amount', 'vendor_bill_id', 'product_id', 'quantity', 'created_by'];

    protected function casts(): array
    {
        return ['amount' => Money::CAST, 'quantity' => 'decimal:3'];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(MaintenanceRequest::class, 'maintenance_request_id');
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(VendorBill::class, 'vendor_bill_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'amount' => $this->amount,
            'vendor_bill' => $this->vendor_bill_id,
            'vendor_bill_number' => $this->bill?->number,
            'product' => $this->product_id,
            'product_name' => $this->product?->name,
            'quantity' => $this->quantity,
        ];
    }
}
