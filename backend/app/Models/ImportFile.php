<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Dossier d'importation: the customs declaration and approach costs of a purchase. */
class ImportFile extends Model
{
    use Auditable;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_VALIDATED = 'validated';

    /** Amounts typed from the customs declaration. */
    public const AMOUNTS = ['customs_value', 'customs_duties', 'other_taxes', 'vat_base', 'vat_amount', 'income_tax_advance'];

    protected $fillable = [
        'number', 'purchase_order_id', 'status', 'invoice_ref', 'invoice_date', 'currency_code', 'exchange_rate',
        'declaration_number', 'declaration_date', 'customs_office', 'customs_value', 'customs_duties', 'other_taxes',
        'vat_base', 'vat_amount', 'income_tax_advance', 'notes', 'validated_at', 'validated_by',
        'customs_paid_at', 'customs_receipt', 'customs_payment_entry_id', 'created_by',
    ];

    protected $attributes = ['status' => self::STATUS_DRAFT];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date:Y-m-d', 'declaration_date' => 'date:Y-m-d', 'customs_paid_at' => 'date:Y-m-d',
            'validated_at' => 'datetime', 'exchange_rate' => 'float',
        ] + array_fill_keys(self::AMOUNTS, 'float');
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ImportFileLine::class)->orderBy('id');
    }

    public function charges(): HasMany
    {
        return $this->hasMany(ImportFileCharge::class)->orderBy('id');
    }

    public function bills(): HasMany
    {
        return $this->hasMany(VendorBill::class)->orderBy('id');
    }

    /** Everything owed to customs: duties, taxes, TVA and income-tax advance. */
    public function customsTotal(): float
    {
        return round($this->customs_duties + $this->other_taxes + $this->vat_amount + $this->income_tax_advance, 3);
    }

    public function toApi(): array
    {
        $out = [
            'id' => $this->id,
            'number' => $this->number,
            'purchase_order_id' => $this->purchase_order_id,
            'purchase_order_number' => $this->purchaseOrder?->number,
            'supplier_name' => $this->purchaseOrder?->supplier?->name,
            'status' => $this->status,
            'invoice_ref' => $this->invoice_ref,
            'invoice_date' => $this->invoice_date?->format('Y-m-d'),
            'currency_code' => $this->currency_code,
            'exchange_rate' => $this->exchange_rate,
            'declaration_number' => $this->declaration_number,
            'declaration_date' => $this->declaration_date?->format('Y-m-d'),
            'customs_office' => $this->customs_office,
            'customs_total' => $this->customsTotal(),
            'customs_paid_at' => $this->customs_paid_at?->format('Y-m-d'),
            'customs_receipt' => $this->customs_receipt,
            'notes' => $this->notes ?? '',
        ];
        foreach (self::AMOUNTS as $k) {
            $out[$k] = (float) $this->{$k};
        }

        return $out;
    }
}
