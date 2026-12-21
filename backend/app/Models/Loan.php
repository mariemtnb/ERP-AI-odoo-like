<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A bank loan (emprunt) or a leasing contract, with its schedule. */
class Loan extends Model
{
    use Auditable;

    public const KINDS = ['loan', 'leasing'];
    public const FREQUENCIES = ['monthly' => 1, 'quarterly' => 3, 'semiannual' => 6, 'annual' => 12];   // months per period
    public const METHODS = ['annuity', 'constant_principal'];

    protected $fillable = [
        'number', 'kind', 'label', 'lender', 'bank_account_id', 'principal', 'annual_rate', 'periods', 'frequency', 'method',
        'deferral_periods', 'start_date', 'first_due_date', 'residual_value', 'vat_rate', 'fixed_asset_id', 'status',
        'start_entry_id', 'notes', 'created_by',
    ];

    protected $attributes = ['status' => 'draft', 'kind' => 'loan', 'frequency' => 'monthly', 'method' => 'annuity'];

    protected function casts(): array
    {
        return [
            'principal' => Money::CAST, 'residual_value' => Money::CAST, 'annual_rate' => 'decimal:3', 'vat_rate' => 'decimal:2',
            'start_date' => 'date:Y-m-d', 'first_due_date' => 'date:Y-m-d',
        ];
    }

    public function installments(): HasMany
    {
        return $this->hasMany(LoanInstallment::class)->orderBy('sequence');
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function toApi(bool $withSchedule = false): array
    {
        $inst = $this->relationLoaded('installments') ? $this->installments : $this->installments()->get();
        $paid = $inst->where('status', 'paid');
        $out = [
            'id' => $this->id, 'number' => $this->number, 'kind' => $this->kind, 'label' => $this->label, 'lender' => $this->lender,
            'bank_account_id' => $this->bank_account_id, 'principal' => (float) $this->principal, 'annual_rate' => (float) $this->annual_rate,
            'periods' => (int) $this->periods, 'frequency' => $this->frequency, 'method' => $this->method,
            'deferral_periods' => (int) $this->deferral_periods, 'start_date' => $this->start_date?->format('Y-m-d'),
            'first_due_date' => $this->first_due_date?->format('Y-m-d'), 'residual_value' => (float) $this->residual_value,
            'vat_rate' => (float) $this->vat_rate, 'fixed_asset_id' => $this->fixed_asset_id, 'status' => $this->status,
            'notes' => $this->notes,
            'total_interest' => round((float) $inst->sum('interest'), Money::SCALE),
            'remaining_principal' => round((float) $inst->where('status', '!=', 'paid')->sum('principal'), Money::SCALE),
            'paid_count' => $paid->count(),
            'next_due' => $inst->firstWhere('status', 'pending')?->due_date?->format('Y-m-d'),
        ];
        if ($withSchedule) {
            $out['schedule'] = $inst->map->toApi()->values()->all();
        }

        return $out;
    }
}
