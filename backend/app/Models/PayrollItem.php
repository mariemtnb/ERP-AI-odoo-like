<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * A pay item (rubrique): how its amount is found and what it counts in.
 *
 *   fixed    the amount typed
 *   percent  base salary × value %
 *   score    base salary × value % × performance score %
 */
class PayrollItem extends Model
{
    use Auditable;

    public const CALCS = ['fixed', 'percent', 'score'];

    protected $fillable = ['code', 'name', 'type', 'calc', 'default_value', 'social', 'permanent', 'taxable', 'note', 'is_active', 'one_off'];

    protected $attributes = ['type' => 'earning', 'calc' => 'fixed', 'default_value' => 0, 'social' => true, 'permanent' => false, 'taxable' => true, 'note' => '', 'is_active' => true, 'one_off' => false];

    protected function casts(): array
    {
        return ['default_value' => 'decimal:3', 'social' => 'boolean', 'permanent' => 'boolean', 'taxable' => 'boolean', 'is_active' => 'boolean', 'one_off' => 'boolean'];
    }

    public function amountFor(float $base, float $value, float $score = 100): float
    {
        return round(match ($this->calc) {
            'percent' => $base * $value / 100,
            'score' => $base * $value / 100 * $score / 100,
            default => $value,
        }, 3);
    }

    public function toApi(): array
    {
        return ['default_value' => (float) $this->default_value] + $this->only(['id', 'code', 'name', 'type', 'calc', 'social', 'permanent', 'taxable', 'note', 'is_active', 'one_off']);
    }
}
