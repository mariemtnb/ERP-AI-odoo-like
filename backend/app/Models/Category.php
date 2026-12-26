<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    protected $fillable = ['name', 'description', 'spec_fields', 'default_margin'];

    protected $attributes = ['description' => ''];

    protected $casts = ['spec_fields' => 'array', 'default_margin' => 'float'];

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'spec_fields' => $this->spec_fields ?? [],
            'default_margin' => $this->default_margin,
            'product_count' => (int) ($this->products_count ?? $this->products()->count()),
        ];
    }
}
