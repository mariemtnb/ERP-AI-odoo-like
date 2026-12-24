<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Shipment extends Model
{
    use Auditable;

    public const STATUS_PENDING = 'pending';
    public const STATUS_SHIPPED = 'shipped';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'number', 'sale_id', 'customer_id', 'carrier', 'tracking_number',
        'address', 'status', 'shipped_at', 'delivered_at', 'created_by',
        'warehouse_id', 'backorder_of_id', 'route_steps',
    ];

    protected $attributes = ['status' => self::STATUS_PENDING, 'address' => ''];

    protected function casts(): array
    {
        return ['shipped_at' => 'datetime', 'delivered_at' => 'datetime'];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ShipmentLine::class)->orderBy('id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(StockTask::class)->orderBy('id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function backorderOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'backorder_of_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'sale' => $this->sale_id,
            'sale_number' => $this->sale?->number,
            'customer' => $this->customer_id,
            'customer_name' => $this->customer?->name,
            'carrier' => $this->carrier,
            'tracking_number' => $this->tracking_number,
            'address' => $this->address,
            'status' => $this->status,
            'shipped_at' => $this->shipped_at?->toISOString(),
            'delivered_at' => $this->delivered_at?->toISOString(),
            'warehouse' => $this->warehouse_id,
            'warehouse_name' => $this->warehouse?->name,
            'route_steps' => $this->route_steps,
            // Prepared so far, per line; null when nothing has to be prepared.
            'ready' => $this->status === self::STATUS_PENDING ? \App\Services\StockRouteService::ready($this) : null,
            'packages' => $this->tasks->sum('packages') ?: null,
            'weight' => round((float) $this->tasks->sum('weight'), 3) ?: null,
            'backorder_of' => $this->backorderOf?->number,
            'lines' => $this->lines->map(fn ($l) => $l->toApi())->values()->all(),
        ];
    }
}
