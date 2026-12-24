<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A paper the company received (bill, receipt, ticket…), read and booked by the ERP. */
class DocumentScan extends Model
{
    public const READING = 'reading';
    public const REVIEW = 'review';
    public const POSTED = 'posted';
    public const STATUSES = [self::READING, self::REVIEW, self::POSTED];

    protected $fillable = [
        'status', 'path', 'filename', 'mime', 'size', 'sha256', 'attempts', 'started_at', 'text', 'reading', 'data',
        'issues', 'note', 'auto_posted', 'supplier_id', 'vendor_bill_id', 'created_bill', 'journal_entry_id', 'payment_id',
        'created_by', 'posted_by', 'posted_at',
    ];

    protected $attributes = ['status' => self::READING, 'mime' => '', 'size' => 0, 'attempts' => 0, 'text' => '', 'note' => '',
        'auto_posted' => false, 'created_bill' => false];

    protected function casts(): array
    {
        return ['reading' => 'array', 'data' => 'array', 'issues' => 'array', 'auto_posted' => 'boolean', 'created_bill' => 'boolean',
            'started_at' => 'datetime', 'posted_at' => 'datetime'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function vendorBill(): BelongsTo
    {
        return $this->belongsTo(VendorBill::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function toApi(bool $full = false): array
    {
        $data = [
            'id' => $this->id,
            'status' => $this->status,
            'filename' => $this->filename,
            'mime' => $this->mime,
            'data' => $this->data,
            'issues' => $this->issues ?? [],
            'note' => $this->note,
            'auto_posted' => $this->auto_posted,
            'supplier_name' => $this->supplier?->name ?? ($this->data['issuer_name'] ?? null),
            'vendor_bill_number' => $this->vendorBill?->number,
            'vendor_bill_status' => $this->vendorBill?->status,
            'payment_number' => $this->payment?->number,
            'created_by_email' => $this->creator?->email,
            'created_at' => $this->created_at?->toISOString(),
            'posted_at' => $this->posted_at?->toISOString(),
        ];
        if ($full) {
            $data['text'] = $this->text;
            // What it wrote in the books: the bill, then its payment.
            $data['entries'] = JournalEntry::with('lines.account')
                ->whereIn('id', array_filter([$this->journal_entry_id, $this->payment?->journal_entry_id]))->orderBy('id')->get()
                ->map(fn (JournalEntry $e) => ['number' => $e->number, 'lines' => $e->lines->map(fn ($l) => [
                    'account' => $l->account?->code, 'name' => $l->account?->name, 'debit' => $l->debit, 'credit' => $l->credit,
                ])->all()])->all();
        }

        return $data;
    }
}
