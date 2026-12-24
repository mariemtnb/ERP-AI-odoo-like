<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Planned income and expenses, by account and month. */
class Budget extends Model
{
    use Auditable;

    public const DRAFT = 'draft';
    public const APPROVED = 'approved';

    protected $fillable = ['name', 'starts_on', 'ends_on', 'status', 'created_by', 'approved_by', 'approved_at'];

    protected $attributes = ['status' => self::DRAFT];

    protected function casts(): array
    {
        return ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'approved_at' => 'datetime'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BudgetLine::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return array<int,string> months covered, as YYYY-MM */
    public function months(): array
    {
        $out = [];
        for ($m = $this->starts_on->copy()->startOfMonth(); $m->lte($this->ends_on); $m->addMonth()) {
            $out[] = $m->format('Y-m');
        }

        return $out;
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id, 'name' => $this->name,
            'starts_on' => $this->starts_on->format('Y-m-d'), 'ends_on' => $this->ends_on->format('Y-m-d'),
            'status' => $this->status, 'approved_by_email' => $this->approver?->email,
            'approved_at' => $this->approved_at?->toISOString(),
        ];
    }
}
