<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A service that comes back: "oil change, every 6 months". */
class MaintenancePlan extends Model
{
    use Auditable;

    protected $fillable = ['equipment_id', 'name', 'every', 'unit', 'next_date', 'remind_days', 'is_active'];

    protected $attributes = ['remind_days' => 7, 'is_active' => true];

    protected function casts(): array
    {
        return ['next_date' => 'date:Y-m-d', 'every' => 'integer', 'remind_days' => 'integer', 'is_active' => 'boolean'];
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    public function after(CarbonInterface $date): CarbonInterface
    {
        return $this->unit === 'month' ? $date->copy()->addMonthsNoOverflow($this->every) : $date->copy()->addDays($this->every);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'every' => $this->every,
            'unit' => $this->unit,
            'next_date' => $this->next_date->format('Y-m-d'),
            'remind_days' => $this->remind_days,
            'is_active' => $this->is_active,
        ];
    }
}
