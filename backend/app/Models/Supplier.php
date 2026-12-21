<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Supplier extends Model
{
    use Auditable;

    protected $fillable = ['name', 'email', 'phone', 'address', 'notes', 'is_active', 'tax_id', 'withholding_code'];

    protected $attributes = ['email' => '', 'phone' => '', 'address' => '', 'notes' => '', 'tax_id' => ''];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class);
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
            'tax_id' => $this->tax_id,
            'withholding_code' => $this->withholding_code,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
