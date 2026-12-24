<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A public holiday. Fixed national holidays are stored once with
 * recurring = true (their year is ignored); Islamic holidays follow the
 * lunar calendar and are typed for each year.
 */
class PublicHoliday extends Model
{
    public const KINDS = ['fixed', 'islamic', 'other'];

    protected $fillable = ['date', 'name', 'kind', 'recurring', 'paid'];

    protected $attributes = ['kind' => 'other', 'recurring' => false, 'paid' => false];

    protected function casts(): array
    {
        return ['date' => 'date:Y-m-d', 'recurring' => 'boolean', 'paid' => 'boolean'];
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'date' => $this->date?->format('Y-m-d'),
            'month_day' => $this->date?->format('m-d'),
            'name' => $this->name,
            'kind' => $this->kind,
            'recurring' => $this->recurring,
            'paid' => $this->paid,
        ];
    }
}
