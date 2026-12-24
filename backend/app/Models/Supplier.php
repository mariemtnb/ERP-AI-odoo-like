<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Supplier extends Model
{
    use Auditable;

    protected $fillable = ['name', 'email', 'phone', 'address', 'notes', 'is_active', 'tax_id', 'withholding_code',
        'tej_id_type', 'tej_id_number', 'birth_date', 'country', 'is_resident', 'activity', 'tej_operation_code'];

    /** How TEJ identifies a beneficiary. */
    public const TEJ_ID_TYPES = ['mf', 'cin', 'passport', 'residence', 'other'];

    protected $attributes = ['email' => '', 'phone' => '', 'address' => '', 'notes' => '', 'tax_id' => '',
        'tej_id_type' => 'mf', 'tej_id_number' => '', 'country' => 'TN', 'is_resident' => true, 'activity' => ''];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'is_resident' => 'boolean', 'birth_date' => 'date:Y-m-d'];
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
            'tej_id_type' => $this->tej_id_type,
            'tej_id_number' => $this->tej_id_number,
            'birth_date' => $this->birth_date?->format('Y-m-d'),
            'country' => $this->country,
            'is_resident' => $this->is_resident,
            'activity' => $this->activity,
            'tej_operation_code' => $this->tej_operation_code,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
