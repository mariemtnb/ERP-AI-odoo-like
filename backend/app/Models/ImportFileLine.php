<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Foreign price and weight of one received order line. */
class ImportFileLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['import_file_id', 'purchase_order_line_id', 'foreign_unit_price', 'weight', 'landed_unit_cost'];

    protected $attributes = ['weight' => 0];

    protected function casts(): array
    {
        return ['foreign_unit_price' => 'float', 'weight' => 'float', 'landed_unit_cost' => 'float'];
    }

    public function purchaseOrderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class);
    }
}
