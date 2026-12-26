<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A single line on a payslip: a bonus/earning, or a deduction. */
class PayslipLine extends Model
{
    public const EARNING = 'earning';
    /** Taken from the net (loan, fine-free deduction…). */
    public const DEDUCTION = 'deduction';
    /** Time not worked: lowers the gross itself. */
    public const REDUCTION = 'reduction';

    protected $fillable = [
        'payslip_id', 'type', 'label', 'amount', 'is_bonus', 'employee_advance_id', 'kind', 'hours', 'rate_percent',
        'item_code', 'social', 'permanent', 'taxable', 'auto', 'days', 'score_percent', 'one_off',
    ];

    protected $attributes = ['is_bonus' => false, 'kind' => '', 'item_code' => '', 'social' => true, 'permanent' => false, 'taxable' => true, 'auto' => false, 'one_off' => false];

    protected function casts(): array
    {
        return ['amount' => 'decimal:3', 'is_bonus' => 'boolean', 'social' => 'boolean', 'permanent' => 'boolean', 'taxable' => 'boolean', 'auto' => 'boolean', 'one_off' => 'boolean'];
    }

    public function payslip(): BelongsTo
    {
        return $this->belongsTo(Payslip::class);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'label' => $this->label,
            'amount' => (string) $this->amount,
            'is_bonus' => $this->is_bonus,
            'employee_advance_id' => $this->employee_advance_id,
            'kind' => $this->kind,
            'hours' => $this->hours === null ? null : (float) $this->hours,
            'rate_percent' => $this->rate_percent === null ? null : (float) $this->rate_percent,
            'item_code' => $this->item_code,
            'social' => $this->social,
            'taxable' => $this->taxable,
            'auto' => $this->auto,
            'one_off' => $this->one_off,
            'days' => $this->days === null ? null : (float) $this->days,
            'score_percent' => $this->score_percent === null ? null : (float) $this->score_percent,
        ];
    }
}
