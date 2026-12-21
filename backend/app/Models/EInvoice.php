<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An invoice or avoir as sent to El Fatoora (TTN). */
class EInvoice extends Model
{
    use Auditable;

    public const DRAFT = 'draft';
    public const SIGNED = 'signed';
    public const SENT = 'sent';
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';

    protected $table = 'einvoices';

    protected array $auditExclude = ['updated_at', 'xml', 'signed_xml', 'ttn_qr'];

    protected $fillable = ['number', 'document_type', 'invoice_id', 'credit_note_id', 'status', 'xml', 'signed_xml', 'signer',
        'ttn_id', 'ttn_reference', 'ttn_qr', 'ttn_message', 'errors', 'signed_at', 'sent_at', 'accepted_at', 'created_by'];

    protected function casts(): array
    {
        return ['errors' => 'array', 'signed_at' => 'datetime', 'sent_at' => 'datetime', 'accepted_at' => 'datetime'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(CreditNote::class);
    }

    /** Sent or accepted documents are final: TTN holds them. */
    public function isLocked(): bool
    {
        return in_array($this->status, [self::SENT, self::ACCEPTED], true);
    }

    public function toApi(): array
    {
        $doc = $this->document_type === 'invoice' ? $this->invoice?->sale : $this->creditNote;

        return [
            'id' => $this->id, 'number' => $this->number, 'document_type' => $this->document_type,
            'invoice_id' => $this->invoice_id, 'credit_note_id' => $this->credit_note_id,
            'customer_name' => $doc?->customer?->name, 'total' => (float) ($doc?->total_amount ?? 0),
            'status' => $this->status, 'signer' => $this->signer, 'ttn_id' => $this->ttn_id,
            'ttn_reference' => $this->ttn_reference, 'ttn_message' => $this->ttn_message, 'errors' => $this->errors ?? [],
            'signed_at' => $this->signed_at?->toISOString(), 'sent_at' => $this->sent_at?->toISOString(),
            'accepted_at' => $this->accepted_at?->toISOString(),
        ];
    }
}
