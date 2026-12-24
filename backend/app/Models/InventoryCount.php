<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A physical inventory count of one warehouse (see InventoryCountService). */
class InventoryCount extends Model
{
    use Auditable;

    public const COUNTING = 'counting';
    public const VALIDATED = 'validated';
    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'number', 'warehouse_id', 'count_date', 'status', 'scope', 'notes',
        'total_gain', 'total_loss', 'journal_entry_id', 'started_by', 'validated_by', 'validated_at',
    ];

    protected $attributes = ['status' => self::COUNTING, 'scope' => 'all'];

    protected function casts(): array
    {
        return ['count_date' => 'date:Y-m-d', 'validated_at' => 'datetime',
            'total_gain' => Money::CAST, 'total_loss' => Money::CAST];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(InventoryCountLine::class);
    }

    public function toApi(bool $withLines = false): array
    {
        $lines = $this->relationLoaded('lines') ? $this->lines : $this->lines()->get();
        $products = $lines->whereNull('stock_lot_id');

        $out = [
            'id' => $this->id,
            'number' => $this->number,
            'warehouse_id' => $this->warehouse_id,
            'warehouse_name' => $this->warehouse?->name,
            'count_date' => $this->count_date?->format('Y-m-d'),
            'status' => $this->status,
            'scope' => $this->scope,
            'notes' => (string) $this->notes,
            'line_count' => $products->count(),
            'counted_count' => $products->whereNotNull('counted_qty')->count(),
            'total_gain' => number_format((float) $this->total_gain, Money::SCALE, '.', ''),
            'total_loss' => number_format((float) $this->total_loss, Money::SCALE, '.', ''),
            'journal_entry_id' => $this->journal_entry_id,
            'validated_at' => $this->validated_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
        ];
        if ($withLines) {
            $out['lines'] = $lines->sortBy(fn ($l) => [$l->product?->name, $l->stock_lot_id ?? 0])->values()->map->toApi()->all();
        }

        return $out;
    }
}
