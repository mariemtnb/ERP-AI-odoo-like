<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Support\Money;

class PurchaseOrderLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['purchase_order_id', 'product_id', 'quantity', 'received_qty', 'closed_qty', 'returned_qty', 'unit_price', 'tax_rate'];

    protected $attributes = ['received_qty' => 0, 'closed_qty' => 0, 'returned_qty' => 0, 'tax_rate' => 0];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'received_qty' => 'decimal:3', 'closed_qty' => 'decimal:3', 'returned_qty' => 'decimal:3', 'unit_price' => Money::CAST, 'tax_rate' => Money::CAST];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** What was ordered, less what was closed because it will never arrive. */
    public function subtotal(): float
    {
        return round(((float) $this->quantity - (float) $this->closed_qty) * (float) $this->unit_price, Money::SCALE);
    }

    /** Quantity still to arrive. */
    public function remaining(): float
    {
        return max(0.0, round((float) $this->quantity - (float) $this->received_qty - (float) $this->closed_qty, 3));
    }

    /** VAT within this line, at its own rate (prices are inclusive). */
    public function vatAmount(): float
    {
        $rate = (float) $this->tax_rate;

        return $rate > 0 ? round($this->subtotal() * $rate / (100 + $rate), Money::SCALE) : 0.0;
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'product' => $this->product_id,
            'product_sku' => $this->product?->sku,
            'product_name' => $this->product?->name,
            'quantity' => $this->quantity,
            'received_qty' => $this->received_qty,
            'closed_qty' => $this->closed_qty,
            'returnable' => round((float) $this->received_qty - (float) $this->returned_qty, 3),
            'remaining' => number_format($this->remaining(), 3, '.', ''),
            'unit_price' => $this->unit_price,
            'tax_rate' => $this->tax_rate,
            'subtotal' => number_format($this->subtotal(), 2, '.', ''),
            'vat' => number_format($this->vatAmount(), 2, '.', ''),
        ];
    }
}
