<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A relance (payment reminder) sent to a customer. */
class CustomerReminder extends Model
{
    protected $fillable = ['customer_id', 'level', 'amount_overdue', 'oldest_days', 'items', 'channels', 'created_by'];

    protected function casts(): array
    {
        return ['amount_overdue' => Money::CAST, 'items' => 'array', 'channels' => 'array'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id, 'customer_id' => $this->customer_id, 'customer_name' => $this->customer?->name,
            'level' => (int) $this->level, 'amount_overdue' => (float) $this->amount_overdue, 'oldest_days' => (int) $this->oldest_days,
            'items' => $this->items, 'channels' => $this->channels ?? (object) [], 'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
