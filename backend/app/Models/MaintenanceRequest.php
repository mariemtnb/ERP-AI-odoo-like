<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One job on one piece of equipment: a breakdown to repair or a service to do. */
class MaintenanceRequest extends Model
{
    use Auditable;

    public const BREAKDOWN = 'breakdown';
    public const SERVICE = 'service';

    public const REPORTED = 'reported';
    public const IN_PROGRESS = 'in_progress';
    public const DONE = 'done';
    public const CANCELLED = 'cancelled';
    public const OPEN = [self::REPORTED, self::IN_PROGRESS];

    public const WITH = ['equipment', 'reporter', 'assignee', 'supplier', 'costs.bill', 'costs.product'];

    protected $fillable = ['number', 'equipment_id', 'maintenance_plan_id', 'kind', 'title', 'description', 'urgent', 'stopped',
        'status', 'due_date', 'reported_by', 'assigned_to', 'supplier_id', 'started_at', 'done_at', 'resolution'];

    protected $attributes = ['status' => self::REPORTED, 'urgent' => false, 'stopped' => false];

    protected function casts(): array
    {
        return ['urgent' => 'boolean', 'stopped' => 'boolean', 'due_date' => 'date:Y-m-d', 'started_at' => 'datetime', 'done_at' => 'datetime'];
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MaintenancePlan::class, 'maintenance_plan_id');
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function costs(): HasMany
    {
        return $this->hasMany(MaintenanceCost::class)->orderBy('id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function isLate(): bool
    {
        return $this->isOpen() && $this->due_date !== null && $this->due_date->toDateString() < now('Africa/Tunis')->toDateString();
    }

    public function totalCost(): float
    {
        return round($this->costs->sum(fn ($c) => (float) $c->amount), Money::SCALE);
    }

    public function toApi(User $viewer): array
    {
        $manager = $viewer->isManagerial();

        return [
            'id' => $this->id,
            'number' => $this->number,
            'equipment' => $this->equipment_id,
            'equipment_name' => $this->equipment?->name,
            'equipment_number' => $this->equipment?->number,
            'under_warranty' => (bool) $this->equipment?->underWarranty(),
            'kind' => $this->kind,
            'title' => $this->title,
            'description' => $this->description ?? '',
            'urgent' => $this->urgent,
            'stopped' => $this->stopped,
            'status' => $this->status,
            'due_date' => $this->due_date?->format('Y-m-d'),
            'is_late' => $this->isLate(),
            'reported_by_email' => $this->reporter?->email,
            'assigned_to' => $this->assigned_to,
            'assigned_to_email' => $this->assignee?->email,
            'supplier' => $this->supplier_id,
            'supplier_name' => $this->supplier?->name,
            'created_at' => $this->created_at?->toISOString(),
            'started_at' => $this->started_at?->toISOString(),
            'done_at' => $this->done_at?->toISOString(),
            'resolution' => $this->resolution ?? '',
            'can_work' => $manager || $this->assigned_to === $viewer->id,
        ] + ($manager ? [
            'total_cost' => $this->totalCost(),
            'costs' => $this->costs->map(fn ($c) => $c->toApi())->values()->all(),
        ] : []);
    }
}
