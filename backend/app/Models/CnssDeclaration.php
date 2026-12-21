<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** CNSS quarterly salary declaration. */
class CnssDeclaration extends Model
{
    use Auditable;

    protected $fillable = [
        'year', 'quarter', 'status', 'data', 'total_salaries', 'total_due', 'due_date', 'filed_at', 'paid_at',
        'receipt_number', 'payment_method', 'bank_account_id', 'payment_entry_id', 'created_by',
    ];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return [
            'data' => 'array', 'total_salaries' => Money::CAST, 'total_due' => Money::CAST,
            'due_date' => 'date:Y-m-d', 'filed_at' => 'date:Y-m-d', 'paid_at' => 'date:Y-m-d',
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
            'year' => (int) $this->year,
            'quarter' => (int) $this->quarter,
            'status' => $this->status,
            'data' => $this->data,
            'total_salaries' => (float) $this->total_salaries,
            'total_due' => (float) $this->total_due,
            'due_date' => $this->due_date?->format('Y-m-d'),
            'is_late' => $this->status !== 'paid' && now()->startOfDay()->gt($this->due_date),
            'filed_at' => $this->filed_at?->format('Y-m-d'),
            'paid_at' => $this->paid_at?->format('Y-m-d'),
            'receipt_number' => $this->receipt_number,
            'payment_entry_number' => $this->paymentEntry?->number,
        ];
    }
}
