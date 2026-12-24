<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The customer's answer to a quote, with the evidence kept of it. */
class QuoteResponse extends Model
{
    public const ACCEPTED = 'accepted';
    public const REFUSED = 'refused';

    protected $fillable = ['sale_id', 'decision', 'signer_name', 'signer_role', 'reason', 'total_amount',
        'content_hash', 'pdf_path', 'pdf_sha256', 'ip', 'user_agent', 'superseded_at'];

    protected function casts(): array
    {
        return ['total_amount' => Money::CAST, 'superseded_at' => 'datetime'];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function toApi(): array
    {
        return [
            'decision' => $this->decision,
            'name' => $this->signer_name,
            'role' => $this->signer_role,
            'reason' => $this->reason,
            'at' => $this->created_at?->toISOString(),
        ];
    }
}
