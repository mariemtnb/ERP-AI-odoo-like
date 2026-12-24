<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Concerns\HasInclusiveVat;
use App\Support\Money;

class PosOrderLine extends Model
{
    use HasInclusiveVat;
    use \App\Models\Concerns\HasTurnoverTaxes;

    public $timestamps = false;

    protected $fillable = [
        'pos_order_id', 'product_id', 'quantity', 'unit_price', 'discount_pct', 'tax_rate', 'line_total', 'fodec_rate', 'duty_rate', 'refund_of_line_id',
    ];

    protected $attributes = ['discount_pct' => 0, 'tax_rate' => 0];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_price' => Money::CAST,
            'discount_pct' => 'decimal:2',
            'tax_rate' => Money::CAST,
            'fodec_rate' => 'decimal:2',
            'duty_rate' => 'decimal:2',
            'line_total' => Money::CAST,
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** Inclusive line total, after the per-line discount. */
    public function subtotal(): float
    {
        return round((float) $this->line_total, Money::SCALE);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'product' => $this->product_id,
            'product_name' => $this->product?->name,
            'sku' => $this->product?->sku,
            'quantity' => $this->quantity,
            'unit_price' => $this->unit_price,
            'discount_pct' => $this->discount_pct,
            'tax_rate' => $this->tax_rate,
            'fodec' => number_format($this->fodecAmount(), Money::SCALE, '.', ''),
            'duty' => number_format($this->dutyAmount(), Money::SCALE, '.', ''),
            'line_total' => $this->line_total,
        ];
    }
}
