<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Warehouse extends Model
{
    protected $fillable = ['name', 'address', 'is_default', 'is_active', 'parent_id', 'zone', 'reception_steps', 'delivery_steps'];

    protected $attributes = ['address' => '', 'is_default' => false, 'is_active' => true, 'reception_steps' => 1, 'delivery_steps' => 1];

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'is_active' => 'boolean', 'reception_steps' => 'integer', 'delivery_steps' => 'integer'];
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(WarehouseStock::class);
    }

    public static function defaultWarehouse(): self
    {
        return self::where('is_default', true)->firstOrFail();
    }

    /** Validation: a real warehouse, not one of the internal zones its routes use. */
    public static function storage(): \Illuminate\Validation\Rules\Exists
    {
        return \Illuminate\Validation\Rule::exists('warehouses', 'id')->whereNull('parent_id');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'address' => $this->address,
            'is_default' => $this->is_default,
            'is_active' => $this->is_active,
            'zone' => $this->zone,
            'parent' => $this->parent_id,
            'reception_steps' => $this->reception_steps,
            'delivery_steps' => $this->delivery_steps,
        ];
    }
}
