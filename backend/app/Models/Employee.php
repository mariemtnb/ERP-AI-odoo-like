<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * A person on the payroll. May be linked to a login (users) but need not be —
 * plenty of employees never sign in to the ERP.
 */
class Employee extends Model
{
    use Auditable;

    protected $fillable = [
        'code', 'user_id', 'first_name', 'last_name', 'job_title', 'department',
        'base_salary', 'head_of_family', 'dependent_children', 'currency', 'hire_date',
        'end_date', 'phone', 'email', 'rib', 'bank_account_id', 'is_active', 'notes',
        'cin', 'id_type', 'cnss_number', 'marital_status', 'address',
        'salary_grid_id', 'grid_step_since', 'leave_opening_balance', 'leave_opening_date',
        'title', 'qualifications', 'social_fund', 'social_scheme_id',
    ];

    protected $attributes = [
        'last_name' => '', 'job_title' => '', 'department' => '', 'base_salary' => 0,
        'head_of_family' => false, 'dependent_children' => 0,
        'currency' => 'TND', 'phone' => '', 'email' => '', 'rib' => '',
        'is_active' => true, 'notes' => '', 'title' => '', 'social_fund' => 'cnss',
    ];

    protected function casts(): array
    {
        return [
            'base_salary' => 'decimal:3',
            'head_of_family' => 'boolean',
            'dependent_children' => 'integer',
            'hire_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'is_active' => 'boolean',
            'grid_step_since' => 'date:Y-m-d',
            'leave_opening_balance' => 'decimal:2',
            'leave_opening_date' => 'date:Y-m-d',
        ];
    }

    public function salaryGrid(): BelongsTo
    {
        return $this->belongsTo(SalaryGrid::class);
    }

    public function socialScheme(): BelongsTo
    {
        return $this->belongsTo(SocialScheme::class);
    }

    public function salaryChanges(): HasMany
    {
        return $this->hasMany(EmployeeSalaryChange::class)->orderByDesc('effective_date')->orderByDesc('id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function advances(): HasMany
    {
        return $this->hasMany(EmployeeAdvance::class)->orderByDesc('id');
    }

    /** Bonuses and allowances put on every payslip. */
    public function payItems(): HasMany
    {
        return $this->hasMany(EmployeePayItem::class);
    }

    public function payslips(): HasMany
    {
        return $this->hasMany(Payslip::class)->orderByDesc('id');
    }

    public function fullName(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    /** Advances paid but not yet fully taken back out of a payslip. */
    public function outstandingAdvance(): float
    {
        // Plain arithmetic works the same on sqlite (tests) and postgres (prod).
        return round((float) $this->advances()
            ->where('status', EmployeeAdvance::STATUS_PAID)
            ->sum(DB::raw('amount - recovered_amount')), 3);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'user_id' => $this->user_id,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'full_name' => $this->fullName(),
            'title' => $this->title,
            'job_title' => $this->job_title,
            'qualifications' => $this->qualifications ?? '',
            'social_fund' => $this->social_fund,
            'social_scheme_id' => $this->social_scheme_id,
            'social_scheme' => SocialScheme::resolve($this->social_fund, $this->social_scheme_id)?->toApi(),
            'department' => $this->department,
            'base_salary' => (string) $this->base_salary,
            'head_of_family' => $this->head_of_family,
            'dependent_children' => $this->dependent_children,
            'currency' => $this->currency,
            'hire_date' => $this->hire_date?->format('Y-m-d'),
            'end_date' => $this->end_date?->format('Y-m-d'),
            'phone' => $this->phone,
            'email' => $this->email,
            'rib' => $this->rib,
            'cin' => $this->cin,
            'id_type' => $this->id_type,
            'cnss_number' => $this->cnss_number,
            'marital_status' => (int) $this->marital_status,
            'address' => $this->address,
            'bank_account_id' => $this->bank_account_id,
            'is_active' => $this->is_active,
            'outstanding_advance' => number_format($this->outstandingAdvance(), 3, '.', ''),
            'notes' => $this->notes,
            'salary_grid_id' => $this->salary_grid_id,
            'salary_grid' => $this->salaryGrid?->toApi(),
            'grid_step_since' => $this->grid_step_since?->format('Y-m-d'),
            'leave_opening_balance' => (float) $this->leave_opening_balance,
            'leave_opening_date' => $this->leave_opening_date?->format('Y-m-d'),
        ];
    }
}
