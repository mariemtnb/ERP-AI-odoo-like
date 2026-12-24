<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Concerns\HasInclusiveVat;
use App\Support\Money;

class VendorBillLine extends Model
{
    use HasInclusiveVat;

    public $timestamps = false;

    protected $fillable = ['vendor_bill_id', 'product_id', 'quantity', 'unit_price', 'tax_rate', 'description'];

    protected $attributes = ['tax_rate' => 0, 'description' => ''];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'unit_price' => Money::CAST, 'tax_rate' => Money::CAST];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** Inclusive line total. */
    public function subtotal(): float
    {
        return round($this->quantity * $this->unit_price, Money::SCALE);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'product' => $this->product_id,
            'product_name' => $this->product?->name ?? $this->description,
            'quantity' => $this->quantity,
            'unit_price' => $this->unit_price,
            'tax_rate' => $this->tax_rate,
            'subtotal' => number_format($this->subtotal(), Money::SCALE, '.', ''),
            'vat' => number_format($this->vatAmount(), Money::SCALE, '.', ''),
        ];
    }
}
