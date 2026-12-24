<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockTaskLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['stock_task_id', 'product_id', 'purchase_order_line_id', 'shipment_line_id',
        'quantity', 'done_qty', 'rejected_qty', 'settled_qty', 'note'];

    protected $attributes = ['done_qty' => 0, 'rejected_qty' => 0, 'settled_qty' => 0, 'note' => ''];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'done_qty' => 'decimal:3', 'rejected_qty' => 'decimal:3', 'settled_qty' => 'decimal:3'];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(StockTask::class, 'stock_task_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function purchaseOrderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class);
    }

    /** Rejected goods still waiting for a decision. */
    public function pendingReject(): float
    {
        return max(0.0, round((float) $this->rejected_qty - (float) $this->settled_qty, 3));
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'product' => $this->product_id,
            'product_sku' => $this->product?->sku,
            'product_name' => $this->product?->name,
            'quantity' => $this->quantity,
            'done_qty' => $this->done_qty,
            'rejected_qty' => $this->rejected_qty,
            'pending_reject' => $this->pendingReject(),
            'note' => $this->note,
        ];
    }
}
