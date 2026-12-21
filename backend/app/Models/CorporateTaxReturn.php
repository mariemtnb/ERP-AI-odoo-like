<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Annual IS return and liquidation for one fiscal year. */
class CorporateTaxReturn extends Model
{
    use Auditable;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_LOCKED = 'locked';
    public const STATUS_FILED = 'filed';
    public const STATUS_PAID = 'paid';
    public const FINAL = [self::STATUS_LOCKED, self::STATUS_FILED, self::STATUS_PAID];

    protected $fillable = [
        'fiscal_year', 'status', 'data', 'adjustments', 'tax_due', 'css', 'to_pay', 'credit', 'due_date',
        'filed_at', 'paid_at', 'receipt_number', 'payment_method', 'bank_account_id',
        'provision_entry_id', 'payment_entry_id', 'created_by',
    ];

    protected $attributes = ['status' => self::STATUS_DRAFT];

    protected function casts(): array
    {
        return [
            'data' => 'array', 'adjustments' => 'array',
            'tax_due' => Money::CAST, 'css' => Money::CAST, 'to_pay' => Money::CAST, 'credit' => Money::CAST,
            'due_date' => 'date:Y-m-d', 'filed_at' => 'date:Y-m-d', 'paid_at' => 'date:Y-m-d',
        ];
    }

    public function paymentEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'payment_entry_id');
    }

    public function provisionEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'provision_entry_id');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'fiscal_year' => (int) $this->fiscal_year,
            'status' => $this->status,
            'data' => $this->data,
            'adjustments' => $this->adjustments ?? ['add_backs' => [], 'deductions' => []],
            'tax_due' => (float) $this->tax_due,
            'css' => (float) $this->css,
            'to_pay' => (float) $this->to_pay,
            'credit' => (float) $this->credit,
            'due_date' => $this->due_date?->format('Y-m-d'),
            'filed_at' => $this->filed_at?->format('Y-m-d'),
            'paid_at' => $this->paid_at?->format('Y-m-d'),
            'receipt_number' => $this->receipt_number,
            'provision_entry_number' => $this->provisionEntry?->number,
            'payment_entry_number' => $this->paymentEntry?->number,
        ];
    }
}
