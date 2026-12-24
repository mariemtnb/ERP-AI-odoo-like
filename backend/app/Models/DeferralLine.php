<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Share of one month of a deferral. */
class DeferralLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['deferral_id', 'due_on', 'amount', 'status', 'entry_id'];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return ['due_on' => 'date:Y-m-d', 'amount' => Money::CAST];
    }

    public function deferral(): BelongsTo
    {
        return $this->belongsTo(Deferral::class);
    }
}
