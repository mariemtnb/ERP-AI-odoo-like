<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of the register journal. Written once: the database refuses updates and deletes. */
class PosTicket extends Model
{
    public const SALE = 'sale';
    public const REFUND = 'refund';
    public const TRAINING = 'training';

    public const NORMAL = 'normal';
    public const COPY = 'copy';
    public const PROFORMA = 'proforma';

    public $timestamps = false;

    protected $fillable = [
        'seq', 'operation', 'kind', 'pos_order_id', 'original_id', 'session_id', 'user_id',
        'issued_at', 'total', 'payload', 'prev_hash', 'hash',
    ];

    protected function casts(): array
    {
        return ['issued_at' => 'datetime', 'total' => Money::CAST];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class, 'pos_order_id');
    }

    public function original(): BelongsTo
    {
        return $this->belongsTo(self::class, 'original_id');
    }

    public function number(): string
    {
        return str_pad((string) $this->seq, 8, '0', STR_PAD_LEFT);
    }

    public function content(): array
    {
        return json_decode($this->payload, true) ?: [];
    }

    public function toApi(): array
    {
        $c = $this->content();

        return [
            'id' => $this->id,
            'number' => $this->number(),
            'operation' => $this->operation,
            'kind' => $this->kind,
            'order' => $this->pos_order_id,
            'order_number' => $c['order'] ?? null,
            'original_number' => $c['original'] ?? null,
            'cashier' => $c['agent'] ?? null,
            'issued_at' => $this->issued_at?->toISOString(),
            'total' => $this->total,
            'total_ht' => $c['total_ht'] ?? null,
            'signed' => ! empty($c['fiscal']),
            'printed' => (bool) ($this->printed ?? false),
        ];
    }
}
