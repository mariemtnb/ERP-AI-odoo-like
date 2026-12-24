<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One row of an amortization schedule. */
class LoanInstallment extends Model
{
    protected $fillable = ['loan_id', 'sequence', 'due_date', 'opening_balance', 'principal', 'interest', 'vat', 'total',
        'closing_balance', 'status', 'paid_at', 'payment_entry_id', 'kind', 'penalty'];

    protected $attributes = ['status' => 'pending', 'vat' => 0, 'kind' => 'scheduled', 'penalty' => 0];

    protected function casts(): array
    {
        return [
            'due_date' => 'date:Y-m-d', 'paid_at' => 'date:Y-m-d',
            'opening_balance' => Money::CAST, 'principal' => Money::CAST, 'interest' => Money::CAST,
            'vat' => Money::CAST, 'total' => Money::CAST, 'closing_balance' => Money::CAST, 'penalty' => Money::CAST,
        ];
    }

    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id, 'sequence' => (int) $this->sequence, 'due_date' => $this->due_date?->format('Y-m-d'),
            'opening_balance' => (float) $this->opening_balance, 'principal' => (float) $this->principal,
            'interest' => (float) $this->interest, 'vat' => (float) $this->vat, 'total' => (float) $this->total,
            'closing_balance' => (float) $this->closing_balance,
            'kind' => $this->kind, 'penalty' => (float) $this->penalty, 'status' => $this->status,
            'paid_at' => $this->paid_at?->format('Y-m-d'),
            'is_late' => $this->status !== 'paid' && now()->startOfDay()->gt($this->due_date),
        ];
    }
}
