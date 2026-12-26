<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A remark, complaint, suggestion, compliment or work report about one record. */
class Remark extends Model
{
    use Auditable;

    public const KINDS = ['remark', 'complaint', 'suggestion', 'praise', 'report'];

    public const PRIORITIES = ['low', 'normal', 'high'];

    public const OPEN = 'open';
    public const IN_PROGRESS = 'in_progress';
    public const RESOLVED = 'resolved';
    public const STATUSES = [self::OPEN, self::IN_PROGRESS, self::RESOLVED];

    /** What a remark can be about: its model and the module a restricted role needs to see it. */
    public const SUBJECTS = [
        'customer' => [Customer::class, 'sales'],
        'supplier' => [Supplier::class, 'purchasing'],
        'purchase' => [PurchaseOrder::class, 'purchasing'],
        'product' => [Product::class, 'inventory'],
        'employee' => [Employee::class, 'hr'],
        'work_order' => [WorkOrder::class, 'manufacturing'],
    ];

    protected $fillable = ['number', 'subject_type', 'subject_id', 'kind', 'priority', 'status', 'title', 'body', 'remark_date',
        'due_date', 'assigned_to', 'resolution', 'resolved_at', 'created_by'];

    protected $attributes = ['kind' => 'remark', 'priority' => 'normal', 'status' => self::OPEN];

    protected function casts(): array
    {
        return ['remark_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d', 'resolved_at' => 'datetime'];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function isLate(): bool
    {
        return $this->status !== self::RESOLVED && $this->due_date && $this->due_date->toDateString() < now('Africa/Tunis')->toDateString();
    }

    /** How the subject is called on screen and on paper. */
    public static function nameOf(string $type, ?Model $m): string
    {
        return match (true) {
            $m === null => '—',
            $type === 'employee' => trim("{$m->first_name} {$m->last_name}"),
            $type === 'purchase' => trim("{$m->number} — {$m->supplier?->name}", ' —'),
            $type === 'work_order' => trim("{$m->number} — {$m->product?->name}", ' —'),
            $type === 'product' => "{$m->name} ({$m->sku})",
            default => $m->name,
        };
    }

    /** The records a list of remarks is about, loaded together: "type:id" => name. */
    public static function names(iterable $remarks): array
    {
        $out = [];
        foreach (collect($remarks)->groupBy('subject_type') as $type => $rows) {
            $with = ['purchase' => ['supplier'], 'work_order' => ['product']][$type] ?? [];
            $found = self::SUBJECTS[$type][0]::with($with)->findMany($rows->pluck('subject_id')->unique())->keyBy('id');
            foreach ($rows as $r) {
                $out["{$type}:{$r->subject_id}"] = self::nameOf($type, $found[$r->subject_id] ?? null);
            }
        }

        return $out;
    }

    public static function person(?User $u): ?string
    {
        return $u ? (trim("{$u->first_name} {$u->last_name}") ?: $u->email) : null;
    }

    public function toApi(array $names, User $user): array
    {
        $manager = $user->isManagerial();

        return [
            'id' => $this->id,
            'number' => $this->number,
            'subject_type' => $this->subject_type,
            'subject_id' => $this->subject_id,
            'subject_name' => $names["{$this->subject_type}:{$this->subject_id}"] ?? '—',
            'kind' => $this->kind,
            'priority' => $this->priority,
            'status' => $this->status,
            'title' => $this->title,
            'body' => $this->body ?? '',
            'remark_date' => $this->remark_date?->format('Y-m-d'),
            'due_date' => $this->due_date?->format('Y-m-d'),
            'late' => (bool) $this->isLate(),
            'assigned_to' => $this->assigned_to,
            'assignee' => self::person($this->assignee),
            'author' => self::person($this->author),
            'resolution' => $this->resolution ?? '',
            'resolved_at' => $this->resolved_at?->format('Y-m-d'),
            'created_at' => $this->created_at?->toISOString(),
            'can_edit' => $manager || $this->created_by === $user->id,
            'can_handle' => $manager || $this->assigned_to === $user->id,
        ];
    }
}
