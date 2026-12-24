<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Support\Money;

class PosOrder extends Model
{
    use Auditable;

    public const STATUS_PAID = 'paid';
    public const STATUS_REFUNDED = 'refunded';

    public $timestamps = false;

    protected $fillable = [
        'number', 'session_id', 'customer_id', 'status',
        'total_amount', 'paid_amount', 'change_due', 'created_by',
        'payer_name', 'payer_identity', 'identity_override', 'refund_of_id', 'refund_reason',
    ];

    protected $attributes = ['status' => self::STATUS_PAID, 'total_amount' => 0];

    protected function casts(): array
    {
        return [
            'total_amount' => Money::CAST,
            'paid_amount' => Money::CAST,
            'change_due' => Money::CAST,
            'identity_override' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(PosSession::class, 'session_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PosOrderLine::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PosPayment::class);
    }

    /** Its original ticket in the register journal. */
    public function ticket(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(PosTicket::class)->where('kind', PosTicket::NORMAL);
    }

    /** The sale this order gives back (its amounts are then negative). */
    public function refundOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'refund_of_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'session' => $this->session_id,
            'customer' => $this->customer_id,
            'customer_name' => $this->customer?->name,
            'status' => $this->status,
            'refund_of' => $this->refund_of_id,
            'refund_reason' => $this->refund_reason,
            'total_amount' => $this->total_amount,
            'paid_amount' => $this->paid_amount,
            'change_due' => $this->change_due,
            'payer_name' => $this->payer_name,
            'payer_identity' => $this->payer_identity,
            'created_by_email' => $this->creator?->email,
            'lines' => $this->lines->map(fn ($l) => $l->toApi())->values()->all(),
            'payments' => $this->payments->map(fn ($p) => [
                'method' => $p->method, 'amount' => $p->amount,
            ])->values()->all(),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
