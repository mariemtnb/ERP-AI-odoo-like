<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;

/** Daily closing report. Written once, chained like the tickets. */
class PosClosure extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'seq', 'business_date', 'first_ticket', 'last_ticket', 'total', 'payload', 'prev_hash', 'hash', 'user_id', 'closed_at',
    ];

    protected function casts(): array
    {
        return ['business_date' => 'date:Y-m-d', 'closed_at' => 'datetime', 'total' => Money::CAST];
    }

    public function content(): array
    {
        return json_decode($this->payload, true) ?: [];
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'number' => $this->seq,
            'business_date' => $this->business_date->toDateString(),
            'first_ticket' => str_pad((string) $this->first_ticket, 8, '0', STR_PAD_LEFT),
            'last_ticket' => str_pad((string) $this->last_ticket, 8, '0', STR_PAD_LEFT),
            'total' => $this->total,
            'automatic' => $this->user_id === null,
            'closed_at' => $this->closed_at?->toISOString(),
            'report' => $this->content(),
        ];
    }
}
