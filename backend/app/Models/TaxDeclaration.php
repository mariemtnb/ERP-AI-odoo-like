<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A déclaration mensuelle des impôts (one month, one filing). */
class TaxDeclaration extends Model
{
    use Auditable;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_LOCKED = 'locked';
    public const STATUS_FILED = 'filed';
    public const STATUS_PAID = 'paid';

    /** Statuses whose figures are final: the month is closed to changes. */
    public const DECLARED = [self::STATUS_LOCKED, self::STATUS_FILED, self::STATUS_PAID];

    public const KIND_SPONTANEOUS = '0';
    public const KIND_CORRECTIVE = '2';

    protected $fillable = [
        'period', 'kind', 'status', 'data', 'adjustments', 'total_due', 'vat_credit_out', 'due_date',
        'locked_at', 'locked_by', 'filed_at', 'filing_reference', 'paid_at', 'paid_amount',
        'receipt_number', 'recette_name', 'recette_code', 'payment_method', 'bank_account_id',
        'payment_entry_id', 'receipt_path', 'created_by', 'liquidation_entry_id',
    ];

    protected $attributes = ['kind' => self::KIND_SPONTANEOUS, 'status' => self::STATUS_DRAFT];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'adjustments' => 'array',
            'total_due' => Money::CAST,
            'vat_credit_out' => Money::CAST,
            'paid_amount' => Money::CAST,
            'due_date' => 'date:Y-m-d',
            'filed_at' => 'date:Y-m-d',
            'paid_at' => 'date:Y-m-d',
            'locked_at' => 'datetime',
        ];
    }

    public function lockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }

    public function paymentEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'payment_entry_id');
    }

    /** Not filed and the deadline has passed. */
    public function isLate(): bool
    {
        $filed = $this->filed_at ?? $this->paid_at;
        if ($filed) {
            return $filed->gt($this->due_date);
        }

        return now()->startOfDay()->gt($this->due_date);
    }

    public function toApi(bool $full = false): array
    {
        $out = [
            'id' => $this->id,
            'period' => $this->period,
            'kind' => $this->kind,
            'status' => $this->status,
            'total_due' => (float) $this->total_due,
            'vat_credit_out' => (float) $this->vat_credit_out,
            'due_date' => $this->due_date?->format('Y-m-d'),
            'is_late' => $this->isLate(),
            'locked_at' => $this->locked_at?->toISOString(),
            'locked_by_email' => $this->lockedBy?->email,
            'filed_at' => $this->filed_at?->format('Y-m-d'),
            'filing_reference' => $this->filing_reference,
            'paid_at' => $this->paid_at?->format('Y-m-d'),
            'paid_amount' => (float) $this->paid_amount,
            'receipt_number' => $this->receipt_number,
            'recette_name' => $this->recette_name,
            'recette_code' => $this->recette_code,
            'payment_method' => $this->payment_method,
            'bank_account_id' => $this->bank_account_id,
            'payment_entry_number' => $this->paymentEntry?->number,
            'has_receipt_scan' => $this->receipt_path !== '' && $this->receipt_path !== null,
        ];
        // What paying today would add in late penalties (art. 81 CDPF).
        $out['penalty_estimate'] = ! in_array($this->status, [self::STATUS_PAID], true) && $this->due_date
            ? \App\Services\FiscalCalendarService::penalty((float) ($this->data['principal'] ?? 0), $this->due_date)
            : null;
        if ($full) {
            $out['data'] = $this->data;
            $out['adjustments'] = $this->adjustments ?? [];
        }

        return $out;
    }
}
