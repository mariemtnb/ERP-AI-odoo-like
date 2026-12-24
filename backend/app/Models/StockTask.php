<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One step of a stock route: check or store received goods, pick or pack a delivery. */
class StockTask extends Model
{
    use Auditable;

    public const CHECK = 'check';
    public const STORE = 'store';
    public const PICK = 'pick';
    public const PACK = 'pack';
    public const KINDS = [self::CHECK, self::STORE, self::PICK, self::PACK];

    public const OPEN = 'open';
    public const DONE = 'done';
    public const CANCELLED = 'cancelled';

    public const WITH = ['warehouse', 'purchaseOrder.supplier', 'shipment.sale', 'shipment.customer', 'doer', 'lines.product'];

    protected $fillable = ['number', 'kind', 'status', 'warehouse_id', 'purchase_order_id', 'shipment_id',
        'packages', 'weight', 'done_by', 'done_at'];

    protected $attributes = ['status' => self::OPEN];

    protected function casts(): array
    {
        return ['weight' => 'decimal:3', 'done_at' => 'datetime'];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function doer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(StockTaskLine::class)->orderBy('id');
    }

    /** "PO-2026-0003 — Supplier" or "SHP-2026-0004 — Customer". */
    public function source(): string
    {
        return $this->purchaseOrder
            ? implode(' — ', array_filter([$this->purchaseOrder->number, $this->purchaseOrder->supplier?->name]))
            : implode(' — ', array_filter([$this->shipment?->number, $this->shipment?->sale?->number, $this->shipment?->customer?->name]));
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'kind' => $this->kind,
            'status' => $this->status,
            'warehouse' => $this->warehouse_id,
            'warehouse_name' => $this->warehouse?->name,
            'source' => $this->source(),
            'packages' => $this->packages,
            'weight' => $this->weight,
            'done_by_email' => $this->doer?->email,
            'done_at' => $this->done_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'lines' => $this->lines->map(fn ($l) => $l->toApi())->values()->all(),
        ];
    }
}
