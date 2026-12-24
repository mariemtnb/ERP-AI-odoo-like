<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;

/** Sales invoiced but not delivered at a closing date, taken out of that period's income. */
class DeliveryCutoff extends Model
{
    use Auditable;

    protected $fillable = ['cutoff_date', 'amount', 'detail', 'status', 'entry_id', 'reversal_entry_id', 'created_by'];

    protected $attributes = ['status' => 'posted'];

    protected function casts(): array
    {
        return ['cutoff_date' => 'date:Y-m-d', 'amount' => Money::CAST, 'detail' => 'array'];
    }

    public function toApi(): array
    {
        return ['id' => $this->id, 'cutoff_date' => $this->cutoff_date->format('Y-m-d'), 'amount' => (float) $this->amount,
            'detail' => $this->detail, 'status' => $this->status];
    }
}
