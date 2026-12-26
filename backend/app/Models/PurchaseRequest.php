<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Someone needs something bought. A manager decides, then turns it into an order or a request for prices. */
class PurchaseRequest extends Model
{
    use Auditable;

    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const ORDERED = 'ordered';
    public const CANCELLED = 'cancelled';

    public const WITH = ['lines.product', 'requester', 'decider', 'purchaseOrder', 'rfq'];

    protected $fillable = ['number', 'status', 'reason', 'needed_by', 'requested_by', 'decided_by', 'decided_at', 'decision_note', 'purchase_order_id', 'rfq_id'];

    protected $attributes = ['status' => self::PENDING, 'reason' => '', 'decision_note' => ''];

    protected function casts(): array
    {
        return ['needed_by' => 'date:Y-m-d', 'decided_at' => 'datetime'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseRequestLine::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function rfq(): BelongsTo
    {
        return $this->belongsTo(Rfq::class);
    }

    public function toApi(User $user): array
    {
        return [
            'id' => $this->id, 'number' => $this->number, 'status' => $this->status, 'reason' => $this->reason,
            'needed_by' => $this->needed_by?->format('Y-m-d'),
            'requester' => Remark::person($this->requester), 'decider' => Remark::person($this->decider),
            'decision_note' => $this->decision_note,
            'order_number' => $this->purchaseOrder?->number, 'rfq_number' => $this->rfq?->number,
            'mine' => $this->requested_by === $user->id,
            'lines' => $this->lines->map(fn ($l) => ['product' => $l->product_id, 'product_name' => $l->product?->name, 'sku' => $l->product?->sku,
                'quantity' => $l->quantity, 'in_stock' => $l->product?->quantity_in_stock, 'note' => $l->note])->values()->all(),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
