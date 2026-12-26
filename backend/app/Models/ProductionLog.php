<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What was made on one day for a work order: good units, scrap, hours and costs. */
class ProductionLog extends Model
{
    use Auditable;

    protected $fillable = ['work_order_id', 'log_date', 'employee_id', 'good_qty', 'scrap_qty', 'hours', 'material_cost', 'labour_cost', 'overhead_cost', 'note', 'created_by'];

    protected function casts(): array
    {
        return ['log_date' => 'date:Y-m-d', 'good_qty' => 'decimal:3', 'scrap_qty' => 'decimal:3', 'hours' => 'decimal:2',
            'material_cost' => Money::CAST, 'labour_cost' => Money::CAST, 'overhead_cost' => Money::CAST];
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function totalCost(): float
    {
        return round((float) $this->material_cost + (float) $this->labour_cost + (float) $this->overhead_cost, Money::SCALE);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'log_date' => $this->log_date?->format('Y-m-d'),
            'employee' => $this->employee_id,
            'employee_name' => $this->employee ? trim("{$this->employee->first_name} {$this->employee->last_name}") : null,
            'good_qty' => $this->good_qty, 'scrap_qty' => $this->scrap_qty, 'hours' => $this->hours,
            'material_cost' => $this->material_cost, 'labour_cost' => $this->labour_cost, 'overhead_cost' => $this->overhead_cost,
            'total_cost' => $this->totalCost(), 'note' => $this->note,
        ];
    }
}
