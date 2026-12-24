<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An expense paid, or income invoiced, that covers several months. */
class Deferral extends Model
{
    use Auditable;

    public const KINDS = ['expense', 'income'];
    public const METHODS = ['months', 'days'];
    public const RUNNING = 'running';
    public const DONE = 'done';
    public const STOPPED = 'stopped';

    protected $fillable = ['number', 'kind', 'label', 'reference', 'account_id', 'amount', 'recorded_on', 'starts_on', 'ends_on',
        'method', 'status', 'entry_id', 'stop_entry_id', 'created_by'];

    protected $attributes = ['reference' => '', 'method' => 'months', 'status' => self::RUNNING];

    protected function casts(): array
    {
        return ['amount' => Money::CAST, 'recorded_on' => 'date:Y-m-d', 'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(DeferralLine::class)->orderBy('due_on')->orderBy('id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Still waiting on the balance sheet. */
    public function remaining(): float
    {
        return round((float) $this->lines->where('status', 'pending')->sum('amount'), Money::SCALE);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id, 'number' => $this->number, 'kind' => $this->kind, 'label' => $this->label, 'reference' => $this->reference,
            'account_code' => $this->account?->code, 'account_name' => $this->account?->name, 'amount' => (float) $this->amount,
            'recorded_on' => $this->recorded_on->format('Y-m-d'), 'starts_on' => $this->starts_on->format('Y-m-d'),
            'ends_on' => $this->ends_on->format('Y-m-d'), 'method' => $this->method, 'status' => $this->status,
            'remaining' => $this->remaining(),
            'lines' => $this->lines->map(fn (DeferralLine $l) => ['id' => $l->id, 'due_on' => $l->due_on->format('Y-m-d'),
                'amount' => (float) $l->amount, 'status' => $l->status])->values()->all(),
        ];
    }
}
