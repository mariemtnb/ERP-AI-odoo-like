<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A recurring tax deadline (monthly declaration, acomptes, CNSS…). */
class FiscalObligation extends Model
{
    use Auditable;

    public const MONTHLY_DECLARATION = 'monthly_declaration';
    public const TEJ_CERTIFICATES = 'tej_certificates';

    protected $fillable = ['code', 'label', 'months', 'day', 'alert_days', 'is_active'];

    protected function casts(): array
    {
        return ['months' => 'array', 'is_active' => 'boolean'];
    }

    public function filings(): HasMany
    {
        return $this->hasMany(FiscalObligationFiling::class);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'label' => $this->label,
            'months' => array_map('intval', $this->months ?? []),
            'day' => $this->day,
            'alert_days' => (int) $this->alert_days,
            'is_active' => $this->is_active,
        ];
    }
}
