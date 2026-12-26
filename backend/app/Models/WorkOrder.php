<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkOrder extends Model
{
    use Auditable;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_DONE = 'done';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'number', 'bom_id', 'product_id', 'quantity', 'status',
        'created_by', 'started_at', 'completed_at', 'planned_start', 'planned_end', 'priority', 'workshop',
        'equipment_id', 'employee_id', 'notes', 'steps', 'produced_qty', 'scrap_qty',
    ];

    protected $attributes = ['status' => self::STATUS_DRAFT, 'priority' => 'normal', 'workshop' => '', 'notes' => '', 'produced_qty' => 0, 'scrap_qty' => 0];

    /** Not finished yet. */
    public const OPEN = [self::STATUS_DRAFT, self::STATUS_IN_PROGRESS];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'planned_start' => 'date:Y-m-d',
            'planned_end' => 'date:Y-m-d',
            'steps' => 'array',
            'produced_qty' => 'decimal:3',
            'scrap_qty' => 'decimal:3',
        ];
    }

    public function logs(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProductionLog::class)->orderBy('log_date')->orderBy('id');
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** Good units still to make. */
    public function remaining(): float
    {
        return in_array($this->status, self::OPEN, true) ? max(0.0, round((float) $this->quantity - (float) $this->produced_qty, 3)) : 0.0;
    }

    public function isLate(): bool
    {
        return in_array($this->status, self::OPEN, true) && $this->planned_end && $this->planned_end->toDateString() < now('Africa/Tunis')->toDateString();
    }

    /** What it has cost so far. A unit costs all of it divided by the good units: scrap is paid by them. */
    public function costs(): array
    {
        $sum = fn (string $k) => round((float) $this->logs->sum(fn ($l) => (float) $l->{$k}), \App\Support\Money::SCALE);
        [$m, $l, $o] = [$sum('material_cost'), $sum('labour_cost'), $sum('overhead_cost')];
        $made = (float) $this->logs->sum(fn ($x) => (float) $x->good_qty);

        return ['material' => $m, 'labour' => $l, 'overhead' => $o, 'total' => round($m + $l + $o, \App\Support\Money::SCALE),
            'unit' => $made > 0 ? round(($m + $l + $o) / $made, \App\Support\Money::SCALE) : null];
    }

    public function bom(): BelongsTo
    {
        return $this->belongsTo(BillOfMaterials::class, 'bom_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'bom' => $this->bom_id,
            'product' => $this->product_id,
            'product_name' => $this->product?->name,
            'quantity' => $this->quantity,
            'status' => $this->status,
            'created_by_email' => $this->creator?->email,
            'planned_start' => $this->planned_start?->format('Y-m-d'),
            'planned_end' => $this->planned_end?->format('Y-m-d'),
            'late' => (bool) $this->isLate(),
            'priority' => $this->priority,
            'workshop' => $this->workshop,
            'equipment' => $this->equipment_id,
            'equipment_name' => $this->equipment?->name,
            'employee' => $this->employee_id,
            'employee_name' => $this->employee ? trim("{$this->employee->first_name} {$this->employee->last_name}") : null,
            'notes' => $this->notes,
            'steps' => $this->steps ?? [],
            'produced_qty' => $this->produced_qty,
            'scrap_qty' => $this->scrap_qty,
            'remaining' => $this->remaining(),
            'progress' => (float) $this->quantity > 0 ? min(100, round((float) $this->produced_qty / (float) $this->quantity * 100)) : 0,
            'costs' => $this->costs(),
            'started_at' => $this->started_at?->toISOString(),
            'completed_at' => $this->completed_at?->toISOString(),
        ];
    }
}
