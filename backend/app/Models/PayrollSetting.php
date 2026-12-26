<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The single row of payroll configuration: CNSS / CSS rates, the professional
 * expense abatement, family relief and the progressive IRPP scale. Everything
 * the statutory calculation needs, so no rate is baked into code.
 */
class PayrollSetting extends Model
{
    public const DEFAULT_OVERTIME_RATES = [
        ['code' => 'ot25', 'label' => 'Heures supplémentaires +25 %', 'rate' => 25],
        ['code' => 'ot50', 'label' => 'Heures supplémentaires +50 %', 'rate' => 50],
        ['code' => 'ot75', 'label' => 'Heures supplémentaires +75 %', 'rate' => 75],
        ['code' => 'holiday', 'label' => 'Jour férié ou de repos +100 %', 'rate' => 100],
        ['code' => 'night', 'label' => 'Heures supplémentaires de nuit +75 %', 'rate' => 75],
    ];

    /**
     * Pay kept by the employer during an absence, in %. The CNSS sector keeps
     * none on sick leave: the CNAM pays an allowance from the 6th day.
     */
    public const DEFAULT_ABSENCE_TYPES = [
        ['code' => 'sick', 'label' => 'Maladie', 'paid_percent' => 0, 'paid_percent_cnrps' => 100, 'certificate' => true],
        ['code' => 'accident', 'label' => 'Accident du travail', 'paid_percent' => 0, 'paid_percent_cnrps' => 100, 'certificate' => true],
        ['code' => 'maternity', 'label' => 'Maternité', 'paid_percent' => 0, 'paid_percent_cnrps' => 100, 'certificate' => true],
        ['code' => 'family', 'label' => 'Événement familial', 'paid_percent' => 100, 'paid_percent_cnrps' => 100, 'certificate' => true],
        ['code' => 'unpaid', 'label' => 'Absence autorisée non payée', 'paid_percent' => 0, 'paid_percent_cnrps' => 0, 'certificate' => false],
        ['code' => 'unjustified', 'label' => 'Absence non justifiée', 'paid_percent' => 0, 'paid_percent_cnrps' => 0, 'certificate' => false],
    ];

    protected $fillable = [
        'cnss_employee_rate', 'cnss_employer_rate', 'css_rate',
        'expense_abatement_rate', 'expense_abatement_cap',
        'head_of_family_deduction', 'child_deduction', 'max_children', 'irpp_brackets',
        'leave_days_per_month', 'leave_count_saturday', 'weekly_hours', 'overtime_rates',
        'job_loss_employee_rate', 'job_loss_employer_rate', 'monthly_days', 'absence_types',
    ];

    protected function casts(): array
    {
        return [
            'cnss_employee_rate' => 'float', 'cnss_employer_rate' => 'float', 'css_rate' => 'float',
            'expense_abatement_rate' => 'float', 'expense_abatement_cap' => 'float',
            'head_of_family_deduction' => 'float', 'child_deduction' => 'float',
            'max_children' => 'integer', 'irpp_brackets' => 'array',
            'leave_days_per_month' => 'float', 'leave_count_saturday' => 'boolean',
            'weekly_hours' => 'float', 'overtime_rates' => 'array',
            'job_loss_employee_rate' => 'float', 'job_loss_employer_rate' => 'float', 'monthly_days' => 'float', 'absence_types' => 'array',
        ];
    }

    /** The one configuration row, created with sane defaults if absent. */
    public static function current(): self
    {
        return static::query()->firstOr(fn () => static::create([
            'overtime_rates' => self::DEFAULT_OVERTIME_RATES,
            'irpp_brackets' => [
                ['upto' => 5000, 'rate' => 0.00], ['upto' => 10000, 'rate' => 0.15],
                ['upto' => 20000, 'rate' => 0.25], ['upto' => 30000, 'rate' => 0.30],
                ['upto' => 40000, 'rate' => 0.33], ['upto' => 50000, 'rate' => 0.36],
                ['upto' => 70000, 'rate' => 0.38], ['upto' => null, 'rate' => 0.40],
            ],
        ]));
    }

    public function toApi(): array
    {
        return [
            'cnss_employee_rate' => (float) $this->cnss_employee_rate,
            'cnss_employer_rate' => (float) $this->cnss_employer_rate,
            'css_rate' => (float) $this->css_rate,
            'expense_abatement_rate' => (float) $this->expense_abatement_rate,
            'expense_abatement_cap' => (float) $this->expense_abatement_cap,
            'head_of_family_deduction' => (float) $this->head_of_family_deduction,
            'child_deduction' => (float) $this->child_deduction,
            'max_children' => (int) $this->max_children,
            'irpp_brackets' => $this->irpp_brackets,
            'leave_days_per_month' => (float) $this->leave_days_per_month,
            'leave_count_saturday' => (bool) $this->leave_count_saturday,
            'weekly_hours' => (float) $this->weekly_hours,
            'overtime_rates' => $this->overtimeRates(),
            'job_loss_employee_rate' => (float) $this->job_loss_employee_rate,
            'job_loss_employer_rate' => (float) $this->job_loss_employer_rate,
            'monthly_days' => (float) $this->monthly_days,
            'monthly_hours' => $this->monthlyHours(),
            'absence_types' => $this->absenceTypes(),
        ];
    }

    /** Absence types as [{code, label, paid_percent, paid_percent_cnrps, certificate}]. */
    public function absenceTypes(): array
    {
        return $this->absence_types ?: self::DEFAULT_ABSENCE_TYPES;
    }

    /** Overtime rates as [{code, label, rate}] (rate in %). */
    public function overtimeRates(): array
    {
        return $this->overtime_rates ?: self::DEFAULT_OVERTIME_RATES;
    }

    /** Monthly hours of the weekly regime: 48 h → 208 h, 40 h → 173,33 h. */
    public function monthlyHours(): float
    {
        return round(((float) $this->weekly_hours ?: 48) * 52 / 12, 2);
    }
}
