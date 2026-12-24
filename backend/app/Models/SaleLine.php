<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Support\Money;

class SaleLine extends Model
{
    public $timestamps = false;

    use \App\Models\Concerns\HasTurnoverTaxes;

    protected $fillable = ['sale_id', 'product_id', 'quantity', 'unit_price', 'discount_pct', 'tax_rate', 'suspended_rate', 'fodec_rate', 'duty_rate', 'delivered_qty', 'closed_qty'];

    protected $attributes = ['delivered_qty' => 0, 'closed_qty' => 0, 'discount_pct' => 0, 'tax_rate' => 0, 'suspended_rate' => 0, 'fodec_rate' => 0, 'duty_rate' => 0];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'delivered_qty' => 'decimal:3', 'closed_qty' => 'decimal:3', 'unit_price' => Money::CAST, 'discount_pct' => 'decimal:2', 'tax_rate' => Money::CAST,
            'suspended_rate' => 'decimal:2', 'fodec_rate' => 'decimal:2', 'duty_rate' => 'decimal:2'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** Staged sales: quantity still to leave the stock. */
    public function remainingToDeliver(): float
    {
        return max(0.0, round((float) $this->quantity - (float) $this->delivered_qty - (float) $this->closed_qty, 3));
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
            'delivered_qty' => $this->delivered_qty,
            'closed_qty' => $this->closed_qty,
            'unit_price' => $this->unit_price,
            'discount_pct' => $this->discount_pct,
            'tax_rate' => $this->tax_rate,
            'subtotal' => number_format($this->subtotal(), 2, '.', ''),
            'vat' => number_format($this->vatAmount(), 2, '.', ''),
            'suspended_rate' => $this->suspended_rate,
            'fodec_rate' => $this->fodec_rate,
            'duty_rate' => $this->duty_rate,
            'ht' => number_format($this->htAmount(), Money::SCALE, '.', ''),
            'fodec' => number_format($this->fodecAmount(), Money::SCALE, '.', ''),
            'duty' => number_format($this->dutyAmount(), Money::SCALE, '.', ''),
        ];
    }
}
