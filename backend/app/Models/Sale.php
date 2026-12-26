<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Support\Money;

class Sale extends Model
{
    use Auditable;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'number', 'portal_token', 'customer_id', 'status', 'sale_date',
        'total_amount', 'stamp_duty', 'vat_regime', 'vat_document_number', 'suspended_vat', 'emailed_at', 'created_by', 'credit_override_by', 'credit_override_reason', 'staged_delivery', 'quote_valid_until',
        'sold_at', 'agent_id',
    ];

    protected $attributes = ['status' => self::STATUS_DRAFT, 'total_amount' => 0, 'stamp_duty' => 0,
        'vat_regime' => 'normal', 'vat_document_number' => '', 'suspended_vat' => 0, 'staged_delivery' => false];

    protected function casts(): array
    {
        return ['sale_date' => 'date:Y-m-d', 'total_amount' => Money::CAST, 'stamp_duty' => Money::CAST, 'suspended_vat' => Money::CAST, 'staged_delivery' => 'boolean', 'emailed_at' => 'datetime', 'sold_at' => 'datetime', 'quote_valid_until' => 'date:Y-m-d'];
    }

    /** A stable, hard-to-guess token for the customer's public view. */
    public function ensureToken(): string
    {
        if (! $this->portal_token) {
            $this->update(['portal_token' => bin2hex(random_bytes(24))]);
        }

        return $this->portal_token;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SaleLine::class);
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    /** The customer's current answer to the quote, if any. */
    public function quoteResponse(): HasOne
    {
        return $this->hasOne(QuoteResponse::class)->whereNull('superseded_at')->latest('id');
    }

    public function onlinePayments(): HasMany
    {
        return $this->hasMany(OnlinePayment::class);
    }

    public function isPaidOnline(): bool
    {
        return $this->onlinePayments->where('status', OnlinePayment::PAID)->isNotEmpty();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The person who made the sale, when it is not the one who typed it in. */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    public function recomputeTotal(): void
    {
        // Lines are VAT-inclusive; the timbre fiscal (set when invoiced) is on top.
        $this->total_amount = round($this->lines->sum(fn ($l) => $l->subtotal()) + (float) $this->stamp_duty, Money::SCALE);
        $this->save();
    }

    /** Staged sales only: pending, partial or complete. Null when everything left at confirmation. */
    public function deliveryStatus(): ?string
    {
        if (! $this->staged_delivery || $this->status !== self::STATUS_CONFIRMED) {
            return null;
        }
        if ($this->lines->every(fn ($l) => $l->remainingToDeliver() <= 0.0005)) {
            return 'complete';
        }

        return $this->lines->contains(fn ($l) => (float) $l->delivered_qty > 0) ? 'partial' : 'pending';
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'customer' => $this->customer_id,
            'customer_name' => $this->customer?->name,
            'status' => $this->status,
            'sale_date' => $this->sale_date?->format('Y-m-d'),
            'total_amount' => $this->total_amount,
            'stamp_duty' => $this->stamp_duty,
            'vat_total' => number_format($this->lines->sum(fn ($l) => $l->vatAmount()), 2, '.', ''),
            'net_total' => number_format($this->lines->sum(fn ($l) => $l->netAmount()), 2, '.', ''),
            'ht_total' => number_format($this->lines->sum(fn ($l) => $l->htAmount()), Money::SCALE, '.', ''),
            'fodec_total' => number_format($this->lines->sum(fn ($l) => $l->fodecAmount()), Money::SCALE, '.', ''),
            'duty_total' => number_format($this->lines->sum(fn ($l) => $l->dutyAmount()), Money::SCALE, '.', ''),
            'vat_regime' => $this->vat_regime,
            'vat_document_number' => $this->vat_document_number,
            'suspended_vat' => $this->suspended_vat,
            'staged_delivery' => $this->staged_delivery,
            'delivery_status' => $this->deliveryStatus(),
            'portal_token' => $this->portal_token,
            'quote_state' => \App\Services\QuoteService::state($this),
            'quote_valid_until' => $this->quote_valid_until?->format('Y-m-d'),
            'quote_response' => $this->quoteResponse?->toApi(),
            'emailed_at' => $this->emailed_at?->toISOString(),
            'created_by_email' => $this->creator?->email,
            'sold_at' => ($this->sold_at ?? $this->created_at)?->toISOString(),
            'agent' => $this->agent_id ?? $this->created_by,
            'agent_name' => ($this->agent ?? $this->creator)?->displayName(),
            // What is left now: for the staff only, so not in the line the customer's page shows.
            'lines' => $this->lines->map(fn ($l) => $l->toApi() + ['in_stock' => $l->product?->quantity_in_stock, 'unit' => $l->product?->unit])->values()->all(),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
