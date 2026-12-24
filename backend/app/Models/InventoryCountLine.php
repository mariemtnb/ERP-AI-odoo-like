<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One product (or one lot of a product) in an inventory count. */
class InventoryCountLine extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'inventory_count_id', 'product_id', 'stock_lot_id', 'book_qty', 'counted_qty',
        'difference', 'unit_cost', 'value', 'note', 'counted_by', 'counted_at',
    ];

    protected $attributes = ['note' => '', 'difference' => 0, 'unit_cost' => 0, 'value' => 0];

    protected function casts(): array
    {
        return ['book_qty' => 'decimal:3', 'counted_qty' => 'decimal:3', 'difference' => 'decimal:3',
            'unit_cost' => 'decimal:4', 'value' => Money::CAST, 'counted_at' => 'datetime'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(StockLot::class, 'stock_lot_id');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'product_name' => $this->product?->name,
            'sku' => $this->product?->sku,
            'unit' => $this->product?->unit,
            'lot_id' => $this->stock_lot_id,
            'lot_number' => $this->lot?->lot_number,
            'expiry_date' => $this->lot?->expiry_date?->format('Y-m-d'),
            'book_qty' => $this->book_qty,
            'counted_qty' => $this->counted_qty,
            'difference' => $this->difference,
            'unit_cost' => $this->unit_cost,
            'value' => number_format((float) $this->value, Money::SCALE, '.', ''),
            'note' => $this->note,
        ];
    }
}
