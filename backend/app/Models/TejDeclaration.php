<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One TEJ file of retenue certificates for a month: initial (act 0) or
 * rectificative (act 1). Drafts can be rebuilt or deleted; once marked filed
 * on TEJ they are kept as the record of what was declared.
 */
class TejDeclaration extends Model
{
    use Auditable;

    public const DRAFT = 'draft';
    public const FILED = 'filed';

    protected $fillable = [
        'year', 'month', 'act', 'status', 'filename', 'xml',
        'added_count', 'modified_count', 'cancelled_count', 'total_withholding',
        'filed_at', 'filed_reference', 'created_by', 'filed_by',
    ];

    protected $attributes = ['act' => 0, 'status' => self::DRAFT, 'filed_reference' => ''];

    protected $hidden = ['xml'];

    /** The XML file itself is not copied into the audit trail. */
    protected array $auditExclude = ['xml'];

    protected function casts(): array
    {
        return ['filed_at' => 'date:Y-m-d', 'total_withholding' => Money::CAST];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function period(): string
    {
        return sprintf('%04d-%02d', $this->year, $this->month);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'period' => $this->period(),
            'year' => $this->year,
            'month' => $this->month,
            'act' => $this->act,
            'status' => $this->status,
            'filename' => $this->filename,
            'added_count' => $this->added_count,
            'modified_count' => $this->modified_count,
            'cancelled_count' => $this->cancelled_count,
            'total_withholding' => number_format((float) $this->total_withholding, Money::SCALE, '.', ''),
            'filed_at' => $this->filed_at?->format('Y-m-d'),
            'filed_reference' => $this->filed_reference,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
