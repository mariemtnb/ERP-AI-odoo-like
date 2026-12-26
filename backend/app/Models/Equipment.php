<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Something the company owns and uses: a machine, a vehicle, a computer, a fridge. */
class Equipment extends Model
{
    use Auditable;

    public const ACTIVE = 'active';
    public const RETIRED = 'retired';

    protected $table = 'equipment';

    protected $fillable = ['number', 'name', 'category', 'serial_number', 'location', 'fixed_asset_id', 'employee_id',
        'supplier_id', 'purchase_date', 'purchase_cost', 'warranty_until', 'status', 'notes', 'created_by'];

    protected $attributes = ['category' => '', 'serial_number' => '', 'location' => '', 'status' => self::ACTIVE];

    protected function casts(): array
    {
        return ['purchase_date' => 'date:Y-m-d', 'warranty_until' => 'date:Y-m-d', 'purchase_cost' => Money::CAST];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(FixedAsset::class, 'fixed_asset_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function plans(): HasMany
    {
        return $this->hasMany(MaintenancePlan::class)->orderBy('next_date');
    }

    public function requests(): HasMany
    {
        return $this->hasMany(MaintenanceRequest::class)->orderByDesc('id');
    }

    /** An open request says it cannot be used. */
    public function isDown(): bool
    {
        return $this->requests->contains(fn (MaintenanceRequest $r) => $r->stopped && $r->isOpen());
    }

    public function underWarranty(): bool
    {
        return $this->warranty_until !== null && $this->warranty_until->toDateString() >= now('Africa/Tunis')->toDateString();
    }

    /** What anyone may see; purchase and repair amounts are for managers. */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'name' => $this->name,
            'category' => $this->category,
            'serial_number' => $this->serial_number,
            'location' => $this->location,
            'fixed_asset' => $this->fixed_asset_id,
            'employee' => $this->employee_id,
            'employee_name' => $this->employee ? trim("{$this->employee->first_name} {$this->employee->last_name}") : null,
            'supplier' => $this->supplier_id,
            'supplier_name' => $this->supplier?->name,
            'purchase_date' => $this->purchase_date?->format('Y-m-d'),
            'warranty_until' => $this->warranty_until?->format('Y-m-d'),
            'under_warranty' => $this->underWarranty(),
            'status' => $this->status,
            'is_down' => $this->isDown(),
            'notes' => $this->notes ?? '',
            'next_service' => $this->plans->where('is_active', true)->min(fn ($p) => $p->next_date->format('Y-m-d')),
        ];
    }
}
