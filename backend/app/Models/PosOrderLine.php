<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Support\Money;

class PosOrderLine extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'pos_order_id', 'product_id', 'quantity', 'unit_price', 'discount_pct', 'line_total',
    ];

    protected $attributes = ['discount_pct' => 0];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_price' => Money::CAST,
            'discount_pct' => 'decimal:2',
            'line_total' => Money::CAST,
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function toApi(): array
    {
        return [
            'product' => $this->product_id,
            'product_name' => $this->product?->name,
            'sku' => $this->product?->sku,
            'quantity' => $this->quantity,
            'unit_price' => $this->unit_price,
            'discount_pct' => $this->discount_pct,
            'line_total' => $this->line_total,
        ];
    }
}
