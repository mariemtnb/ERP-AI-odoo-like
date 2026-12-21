<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One acompte provisionnel (القسط الاحتياطي). */
class ProvisionalInstallment extends Model
{
    use Auditable;

    protected $fillable = [
        'fiscal_year', 'number', 'base_year', 'base_tax', 'rate', 'amount', 'withholdings_imputed', 'paid_amount',
        'due_date', 'status', 'paid_at', 'receipt_number', 'payment_method', 'bank_account_id', 'payment_entry_id',
    ];

    protected $attributes = ['status' => 'pending', 'withholdings_imputed' => 0, 'paid_amount' => 0];

    protected function casts(): array
    {
        return [
            'base_tax' => Money::CAST, 'amount' => Money::CAST, 'withholdings_imputed' => Money::CAST,
            'paid_amount' => Money::CAST, 'rate' => 'decimal:2',
            'due_date' => 'date:Y-m-d', 'paid_at' => 'date:Y-m-d',
        ];
    }

    public function paymentEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'payment_entry_id');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'fiscal_year' => (int) $this->fiscal_year,
            'number' => (int) $this->number,
            'base_year' => (int) $this->base_year,
            'base_tax' => (float) $this->base_tax,
            'rate' => (float) $this->rate,
            'amount' => (float) $this->amount,
            'withholdings_imputed' => (float) $this->withholdings_imputed,
            'paid_amount' => (float) $this->paid_amount,
            'due_date' => $this->due_date?->format('Y-m-d'),
            'status' => $this->status,
            'is_late' => $this->status !== 'paid' && now()->startOfDay()->gt($this->due_date),
            'paid_at' => $this->paid_at?->format('Y-m-d'),
            'receipt_number' => $this->receipt_number,
            'payment_entry_number' => $this->paymentEntry?->number,
        ];
    }
}
