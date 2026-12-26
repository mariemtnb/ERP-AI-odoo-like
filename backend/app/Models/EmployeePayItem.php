<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A bonus, allowance or deduction put on an employee's payslip by itself. */
class EmployeePayItem extends Model
{
    use Auditable;

    protected $fillable = ['employee_id', 'payroll_item_id', 'value', 'score', 'months', 'start_date', 'end_date', 'created_by'];

    protected $attributes = ['value' => 0, 'score' => 100];

    protected function casts(): array
    {
        return ['value' => 'decimal:3', 'score' => 'decimal:2', 'months' => 'array', 'start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(PayrollItem::class, 'payroll_item_id');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'employee' => $this->employee_id, 'employee_name' => $this->employee?->fullName(),
            'item' => $this->payroll_item_id, 'item_name' => $this->item?->name, 'type' => $this->item?->type, 'calc' => $this->item?->calc,
            'value' => (float) $this->value, 'score' => (float) $this->score,
            'amount' => $this->item ? $this->item->amountFor((float) $this->employee?->base_salary, (float) $this->value, (float) $this->score) : 0.0,
            'months' => $this->months ?: null,
            'start_date' => $this->start_date?->format('Y-m-d'), 'end_date' => $this->end_date?->format('Y-m-d'),
        ];
    }
}
