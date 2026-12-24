<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One cell of a convention collective salary grid: the base salary of a
 * category at an échelon, and how many years are spent there before the
 * next échelon (null for the last one).
 */
class SalaryGrid extends Model
{
    protected $fillable = ['convention', 'category', 'echelon', 'base_salary', 'step_years', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return [
            'echelon' => 'integer', 'base_salary' => 'decimal:3',
            'step_years' => 'float', 'is_active' => 'boolean',
        ];
    }

    /** The next échelon of the same convention and category, if any. */
    public function next(): ?self
    {
        return static::where('convention', $this->convention)
            ->where('category', $this->category)
            ->where('echelon', '>', $this->echelon)
            ->where('is_active', true)
            ->orderBy('echelon')->first();
    }

    public function label(): string
    {
        return "{$this->convention} — {$this->category} / éch. {$this->echelon}";
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'convention' => $this->convention,
            'category' => $this->category,
            'echelon' => $this->echelon,
            'base_salary' => (string) $this->base_salary,
            'step_years' => $this->step_years,
            'is_active' => $this->is_active,
            'label' => $this->label(),
        ];
    }
}
