<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/** A breakdown that stops the register from working or sending (décret 2019-1126, art. 13). */
class PosIncident extends Model
{
    use Auditable;

    public const MAX_DAYS = 3;
    public const MAX_DAYS_PER_YEAR = 10;

    protected $fillable = ['started_at', 'ended_at', 'declared_at', 'description', 'created_by'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ended_at' => 'datetime', 'declared_at' => 'datetime'];
    }

    /** Started days between two dates, the breakdown being cut to that window. */
    public function days(?\DateTimeInterface $from = null, ?\DateTimeInterface $to = null): int
    {
        $start = max($this->started_at->getTimestamp(), $from?->getTimestamp() ?? 0);
        $end = min(($this->ended_at ?? now())->getTimestamp(), $to?->getTimestamp() ?? PHP_INT_MAX);

        return $end < $start ? 0 : max(1, (int) ceil(($end - $start) / 86400));
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'started_at' => $this->started_at->toISOString(),
            'ended_at' => $this->ended_at?->toISOString(),
            'declared_at' => $this->declared_at?->toISOString(),
            'description' => $this->description,
            'days' => $this->days(),
            'too_long' => $this->days() > self::MAX_DAYS,
        ];
    }
}
