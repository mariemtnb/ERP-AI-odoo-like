<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    use Auditable;

    protected $fillable = ['name', 'email', 'phone', 'address', 'notes', 'is_active', 'pricelist_id', 'tax_id', 'stamp_exempt', 'country', 'einvoice_mode',
        'credit_limit', 'credit_hold', 'payment_terms_days', 'is_doubtful', 'doubtful_at', 'doubtful_amount', 'provision_amount', 'written_off_amount'];

    protected $attributes = ['email' => '', 'phone' => '', 'address' => '', 'notes' => '', 'tax_id' => '', 'stamp_exempt' => false, 'country' => 'TN', 'einvoice_mode' => 'auto'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'stamp_exempt' => 'boolean', 'credit_hold' => 'boolean', 'is_doubtful' => 'boolean',
            'credit_limit' => \App\Support\Money::CAST, 'doubtful_at' => 'date:Y-m-d'];
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'address' => $this->address,
            'notes' => $this->notes,
            'is_active' => $this->is_active,
            'pricelist_id' => $this->pricelist_id,
            'tax_id' => $this->tax_id,
            'stamp_exempt' => (bool) $this->stamp_exempt,
            'country' => $this->country,
            'einvoice_mode' => $this->einvoice_mode,
            'credit_limit' => $this->credit_limit,
            'credit_hold' => (bool) $this->credit_hold,
            'payment_terms_days' => $this->payment_terms_days,
            'is_doubtful' => (bool) $this->is_doubtful,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
