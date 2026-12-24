<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One approach cost (transport, transit, insurance…) and how it is spread. */
class ImportFileCharge extends Model
{
    public const KINDS = ['transport', 'transit', 'insurance', 'other'];
    public const BASES = ['value', 'weight', 'quantity'];
    public const LABELS = ['transport' => 'Transport', 'transit' => 'Transit', 'insurance' => 'Assurance', 'other' => "Autres frais d'approche"];

    public $timestamps = false;

    protected $fillable = ['import_file_id', 'kind', 'supplier_id', 'invoice_ref', 'invoice_date', 'amount_ht', 'tax_rate', 'basis'];

    protected $attributes = ['invoice_ref' => '', 'tax_rate' => 0, 'basis' => 'value'];

    protected function casts(): array
    {
        return ['invoice_date' => 'date:Y-m-d', 'amount_ht' => 'float', 'tax_rate' => 'float'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function vat(): float
    {
        return round($this->amount_ht * $this->tax_rate / 100, 3);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id, 'kind' => $this->kind, 'supplier_id' => $this->supplier_id,
            'supplier_name' => $this->supplier?->name, 'invoice_ref' => $this->invoice_ref,
            'invoice_date' => $this->invoice_date?->format('Y-m-d'), 'amount_ht' => $this->amount_ht,
            'tax_rate' => $this->tax_rate, 'vat' => $this->vat(), 'basis' => $this->basis,
        ];
    }
}
