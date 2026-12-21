<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A note de débit for late interest on an installment plan. */
class LateInterestCharge extends Model
{
    protected $fillable = ['number', 'plan_id', 'installment_id', 'customer_id', 'amount', 'rate', 'details', 'journal_entry_id', 'created_by'];

    protected function casts(): array
    {
        return ['amount' => Money::CAST, 'rate' => 'decimal:2', 'details' => 'array'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(InstallmentPlan::class, 'plan_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id, 'number' => $this->number, 'plan_id' => $this->plan_id, 'customer_id' => $this->customer_id,
            'amount' => (float) $this->amount, 'rate' => (float) $this->rate, 'details' => $this->details,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
