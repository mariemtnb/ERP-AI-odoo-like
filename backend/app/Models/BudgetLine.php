<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;

class BudgetLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['budget_id', 'account_id', 'month', 'amount'];

    protected function casts(): array
    {
        return ['month' => 'date:Y-m-d', 'amount' => Money::CAST];
    }
}
