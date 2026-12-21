<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Concerns\HasInclusiveVat;
use App\Support\Money;

class CreditNoteLine extends Model
{
    use HasInclusiveVat;

    public $timestamps = false;

    protected $fillable = [
        'credit_note_id', 'product_id', 'quantity', 'unit_price', 'tax_rate', 'line_total',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_price' => Money::CAST,
            'tax_rate' => Money::CAST,
            'line_total' => Money::CAST,
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** Inclusive amount credited on this line. */
    public function subtotal(): float
    {
        return round((float) $this->line_total, Money::SCALE);
    }

    public function toApi(): array
    {
        return [
            'product' => $this->product_id,
            'product_name' => $this->product?->name,
            'sku' => $this->product?->sku,
            'quantity' => $this->quantity,
            'unit_price' => $this->unit_price,
            'tax_rate' => $this->tax_rate,
            'line_total' => $this->line_total,
        ];
    }
}
