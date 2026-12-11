<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Support\Money;

class SaleLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['sale_id', 'product_id', 'quantity', 'unit_price', 'discount_pct', 'tax_rate'];

    protected $attributes = ['discount_pct' => 0, 'tax_rate' => 0];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'unit_price' => Money::CAST, 'discount_pct' => 'decimal:2', 'tax_rate' => Money::CAST];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** Line total (VAT-inclusive) after any per-line discount. */
    public function subtotal(): float
    {
        return round($this->quantity * $this->unit_price * (1 - (float) $this->discount_pct / 100), Money::SCALE);
    }

    /** The VAT contained in this line, at its own rate (prices are inclusive). */
    public function vatAmount(): float
    {
        $rate = (float) $this->tax_rate;

        return $rate > 0 ? round($this->subtotal() * $rate / (100 + $rate), Money::SCALE) : 0.0;
    }

    /** Line total excluding VAT. */
    public function netAmount(): float
    {
        return round($this->subtotal() - $this->vatAmount(), Money::SCALE);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'product' => $this->product_id,
            'product_sku' => $this->product?->sku,
            'product_name' => $this->product?->name,
            'quantity' => $this->quantity,
            'unit_price' => $this->unit_price,
            'discount_pct' => $this->discount_pct,
            'tax_rate' => $this->tax_rate,
            'subtotal' => number_format($this->subtotal(), 2, '.', ''),
            'vat' => number_format($this->vatAmount(), 2, '.', ''),
        ];
    }
}
