<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A settlement fact: money actually moved. Cash receipts, transfers, cheque
 * clearings, installment payments and advances are all rows here, each
 * carrying the journal entry it produced.
 */
class Payment extends Model
{
    use Auditable;

    public const DIRECTION_IN = 'inbound';
    public const DIRECTION_OUT = 'outbound';
    public const DIRECTIONS = [self::DIRECTION_IN, self::DIRECTION_OUT];

    public const METHOD_CASH = 'cash';
    public const METHOD_TRANSFER = 'bank_transfer';
    public const METHOD_CHEQUE = 'cheque';
    public const METHOD_TRAITE = 'traite';
    public const METHOD_CARD = 'card';
    public const METHOD_DEPOSIT = 'bank_deposit';
    public const METHOD_WITHDRAWAL = 'bank_withdrawal';

    public const METHODS = [
        self::METHOD_CASH, self::METHOD_TRANSFER, self::METHOD_CHEQUE,
        self::METHOD_TRAITE, self::METHOD_CARD, self::METHOD_DEPOSIT,
        self::METHOD_WITHDRAWAL,
    ];

    protected $fillable = [
        'number', 'direction', 'method', 'amount', 'payment_date',
        'customer_id', 'supplier_id', 'bank_account_id', 'instrument_id',
        'installment_id', 'reference_type', 'reference_id', 'is_advance',
        'journal_entry_id', 'reference', 'notes', 'created_by',
        'withholding_code', 'withholding_rate', 'withholding_amount', 'withholding_entry_id', 'certificate_number',
        'tej_declaration_id', 'tej_number', 'tej_cancelled', 'vat_withholding_amount', 'vat_withholding_entry_id',
        'payer_name', 'payer_identity', 'identity_override',
        'foreign_amount', 'exchange_rate', 'exchange_difference', 'exchange_entry_id',
    ];

    protected $attributes = [
        'reference_type' => '', 'is_advance' => false, 'reference' => '', 'notes' => '',
        'withholding_rate' => 0, 'withholding_amount' => 0, 'certificate_number' => '',
        'tej_number' => '', 'tej_cancelled' => false, 'vat_withholding_amount' => 0,
        'payer_name' => '', 'payer_identity' => '', 'identity_override' => false,
        'foreign_amount' => 0, 'exchange_rate' => 0, 'exchange_difference' => 0,
    ];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date:Y-m-d',
            'is_advance' => 'boolean',
            'tej_cancelled' => 'boolean',
            'identity_override' => 'boolean',
            'withholding_rate' => 'decimal:2',
            'withholding_amount' => \App\Support\Money::CAST,
            'vat_withholding_amount' => \App\Support\Money::CAST,
            'foreign_amount' => 'float', 'exchange_rate' => 'float', 'exchange_difference' => 'float',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** The TEJ file that last carried this payment's certificate. */
    public function tejDeclaration(): BelongsTo
    {
        return $this->belongsTo(TejDeclaration::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(PaymentInstrument::class, 'instrument_id');
    }

    public function installment(): BelongsTo
    {
        return $this->belongsTo(Installment::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'direction' => $this->direction,
            'method' => $this->method,
            'amount' => (string) $this->amount,
            'payment_date' => $this->payment_date?->format('Y-m-d'),
            'customer_id' => $this->customer_id,
            'customer_name' => $this->customer?->name,
            'supplier_id' => $this->supplier_id,
            'supplier_name' => $this->supplier?->name,
            'bank_account_id' => $this->bank_account_id,
            'bank_account_label' => $this->bankAccount?->label,
            'instrument_id' => $this->instrument_id,
            'instrument_number' => $this->instrument?->number,
            'installment_id' => $this->installment_id,
            'reference_type' => $this->reference_type,
            'reference_id' => $this->reference_id,
            'is_advance' => $this->is_advance,
            'journal_entry_id' => $this->journal_entry_id,
            'journal_entry_number' => $this->journalEntry?->number,
            'reference' => $this->reference,
            'notes' => $this->notes,
            // Retenue à la source: amount is what moved; gross = amount + retenue.
            'withholding_code' => $this->withholding_code,
            'withholding_rate' => (string) $this->withholding_rate,
            'withholding_amount' => (string) $this->withholding_amount,
            'vat_withholding_amount' => $this->vat_withholding_amount,
            'payer_name' => $this->payer_name,
            'payer_identity' => $this->payer_identity,
            'identity_override' => (bool) $this->identity_override,
            'gross_amount' => number_format((float) $this->amount + (float) $this->withholding_amount + (float) $this->vat_withholding_amount, \App\Support\Money::SCALE, '.', ''),
            'certificate_number' => $this->certificate_number,
            'foreign_amount' => $this->foreign_amount,
            'exchange_rate' => $this->exchange_rate,
            'exchange_difference' => $this->exchange_difference,
            'tej_declaration_id' => $this->tej_declaration_id,
            'tej_number' => $this->tej_number,
            'tej_cancelled' => $this->tej_cancelled,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
