<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A change of base salary: hiring on a grid, a seniority step, or by hand. */
class EmployeeSalaryChange extends Model
{
    public const REASONS = ['hire', 'step', 'manual'];

    protected $fillable = [
        'employee_id', 'effective_date', 'old_salary', 'new_salary',
        'old_grid_id', 'new_grid_id', 'reason', 'created_by',
    ];

    protected function casts(): array
    {
        return ['effective_date' => 'date:Y-m-d', 'old_salary' => 'decimal:3', 'new_salary' => 'decimal:3'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function newGrid(): BelongsTo
    {
        return $this->belongsTo(SalaryGrid::class, 'new_grid_id');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'employee_id' => $this->employee_id,
            'effective_date' => $this->effective_date?->format('Y-m-d'),
            'old_salary' => (string) $this->old_salary,
            'new_salary' => (string) $this->new_salary,
            'new_grid' => $this->newGrid?->label(),
            'reason' => $this->reason,
        ];
    }
}
