<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;

/** An obligation marked done for one deadline. */
class FiscalObligationFiling extends Model
{
    use Auditable;

    protected $fillable = ['fiscal_obligation_id', 'due_month', 'done_at', 'amount', 'penalties', 'reference', 'notes', 'created_by'];

    protected $attributes = ['amount' => 0, 'penalties' => 0, 'reference' => '', 'notes' => ''];

    protected function casts(): array
    {
        return ['done_at' => 'date:Y-m-d', 'amount' => Money::CAST, 'penalties' => Money::CAST];
    }
}
