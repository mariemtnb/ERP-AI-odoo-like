<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Prices include TVA, like the order they come from. */
class SupplierReturnLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['supplier_return_id', 'purchase_order_line_id', 'product_id', 'quantity', 'unit_price', 'tax_rate'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'unit_price' => Money::CAST];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function subtotal(): float
    {
        return round((float) $this->quantity * (float) $this->unit_price, Money::SCALE);
    }

    public function vatAmount(): float
    {
        $rate = (float) $this->tax_rate;

        return $rate > 0 ? round($this->subtotal() * $rate / (100 + $rate), Money::SCALE) : 0.0;
    }
}
