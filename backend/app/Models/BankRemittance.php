<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Bordereau de remise: the cheques or traites handed to the bank together. */
class BankRemittance extends Model
{
    protected $fillable = ['number', 'kind', 'bank_account_id', 'remittance_date', 'total', 'items_count', 'created_by'];

    protected function casts(): array
    {
        return ['remittance_date' => 'date', 'total' => 'decimal:3'];
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function instruments(): HasMany
    {
        return $this->hasMany(PaymentInstrument::class, 'remittance_id');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'kind' => $this->kind,
            'bank_account_id' => $this->bank_account_id,
            'bank_account_label' => $this->bankAccount?->label,
            'remittance_date' => $this->remittance_date->format('Y-m-d'),
            'total' => (string) $this->total,
            'items_count' => $this->items_count,
        ];
    }
}
