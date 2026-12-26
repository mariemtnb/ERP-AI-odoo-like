<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Overtime, lateness or an absence, as recorded by the manager. Feeds the payslip of its month. */
class WorkTimeEntry extends Model
{
    use Auditable;

    public const OVERTIME = 'overtime';
    public const LATE = 'late';
    public const ABSENCE = 'absence';
    public const KINDS = [self::OVERTIME, self::LATE, self::ABSENCE];

    protected $fillable = ['employee_id', 'kind', 'work_date', 'end_date', 'hours', 'days', 'rate_code', 'absence_type',
        'justified', 'certificate_ref', 'certificate_date', 'note', 'created_by'];

    protected $attributes = ['hours' => 0, 'days' => 0, 'rate_code' => '', 'absence_type' => '', 'justified' => false, 'certificate_ref' => '', 'note' => ''];

    protected function casts(): array
    {
        return ['work_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d', 'certificate_date' => 'date:Y-m-d',
            'hours' => 'decimal:2', 'days' => 'decimal:2', 'justified' => 'boolean'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function lastDay(): string
    {
        return ($this->end_date ?? $this->work_date)->toDateString();
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id, 'employee' => $this->employee_id, 'employee_name' => $this->employee?->fullName(), 'kind' => $this->kind,
            'work_date' => $this->work_date->toDateString(), 'end_date' => $this->end_date?->toDateString(),
            'hours' => (float) $this->hours, 'days' => (float) $this->days, 'rate_code' => $this->rate_code,
            'absence_type' => $this->absence_type, 'justified' => $this->justified, 'certificate_ref' => $this->certificate_ref,
            'certificate_date' => $this->certificate_date?->toDateString(), 'note' => $this->note,
            // The certificate is due within 48 hours (framework collective agreement, art. 34).
            'certificate_late' => $this->kind === self::ABSENCE && $this->certificate_date !== null
                && $this->certificate_date->gt($this->work_date->copy()->addDays(2)),
        ];
    }
}
