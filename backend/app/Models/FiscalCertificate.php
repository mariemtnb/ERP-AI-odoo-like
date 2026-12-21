<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/** Attestation de situation fiscale (or CNSS…) with its expiry date. */
class FiscalCertificate extends Model
{
    use Auditable;

    public const TYPES = ['tax_clearance', 'cnss_clearance', 'other'];

    protected $fillable = ['type', 'label', 'number', 'issued_at', 'expires_at', 'alert_days', 'file_path', 'notes', 'created_by'];

    protected $attributes = ['label' => '', 'number' => '', 'alert_days' => 15, 'file_path' => '', 'notes' => ''];

    protected function casts(): array
    {
        return ['issued_at' => 'date:Y-m-d', 'expires_at' => 'date:Y-m-d'];
    }

    /** valid | expiring | expired */
    public function state(): string
    {
        $today = now()->startOfDay();
        if ($this->expires_at->lt($today)) {
            return 'expired';
        }

        return $this->expires_at->lte($today->copy()->addDays((int) $this->alert_days)) ? 'expiring' : 'valid';
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'label' => $this->label,
            'number' => $this->number,
            'issued_at' => $this->issued_at?->format('Y-m-d'),
            'expires_at' => $this->expires_at?->format('Y-m-d'),
            'alert_days' => (int) $this->alert_days,
            'days_left' => (int) now()->startOfDay()->diffInDays($this->expires_at, false),
            'state' => $this->state(),
            'has_file' => $this->file_path !== '',
            'notes' => $this->notes,
        ];
    }
}
