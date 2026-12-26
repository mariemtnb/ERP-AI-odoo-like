<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Support\Money;

class VendorBill extends Model
{
    use Auditable;

    public const STATUS_MATCHED = 'matched';       // agrees with PO + receipt
    public const STATUS_EXCEPTION = 'exception';    // discrepancy, needs approval
    public const STATUS_APPROVED = 'approved';      // exception cleared by a manager
    public const STATUS_PAID = 'paid';
    public const STATUS_CANCELLED = 'cancelled';    // a scanned paper taken back out of the books

    protected $fillable = [
        'number', 'supplier_id', 'purchase_order_id', 'bill_date', 'supplier_ref',
        'total_amount', 'status', 'approved_by', 'approved_at', 'created_by',
        'import_file_id', 'currency_code', 'exchange_rate', 'foreign_total',
    ];

    protected $attributes = ['supplier_ref' => '', 'total_amount' => 0, 'status' => self::STATUS_MATCHED,
        'currency_code' => '', 'exchange_rate' => 0, 'foreign_total' => 0];

    protected function casts(): array
    {
        return ['bill_date' => 'date:Y-m-d', 'total_amount' => Money::CAST, 'approved_at' => 'datetime',
            'exchange_rate' => 'float', 'foreign_total' => 'float'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(VendorBillLine::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** An import invoice, owed in its own currency. */
    public function isForeign(): bool
    {
        return $this->currency_code !== '';
    }

    /** Foreign amount not paid yet. */
    public function foreignRemaining(): float
    {
        $paid = (float) Payment::where('reference_type', 'vendor_bill')->where('reference_id', $this->id)->sum('foreign_amount');

        return round($this->foreign_total - $paid, Money::SCALE);
    }

    /** Goods of this bill sent back: that much less to pay. */
    public function credited(): float
    {
        return round((float) SupplierReturn::where('vendor_bill_id', $this->id)->sum('total_amount'), Money::SCALE);
    }

    /** Paid once payments (net + retenue) and returned goods cover it. */
    public function settleIfPaid(): void
    {
        if ($this->isPayable() && $this->settled() + 0.0005 >= (float) $this->total_amount) {
            $this->update(['status' => self::STATUS_PAID]);
        }
    }

    public function settled(): float
    {
        return $this->credited() + Payment::where('reference_type', 'vendor_bill')->where('reference_id', $this->id)
            ->get()->sum(fn (Payment $p) => (float) $p->amount + (float) $p->withholding_amount - (float) $p->exchange_difference);
    }

    public function recomputeTotal(): void
    {
        $this->total_amount = $this->lines->sum(fn ($l) => $l->quantity * $l->unit_price);
        $this->save();
    }

    /** True once the bill is cleared for payment (matched or approved). */
    public function isPayable(): bool
    {
        return in_array($this->status, [self::STATUS_MATCHED, self::STATUS_APPROVED], true);
    }

    public function toApi(bool $withLines = false, bool $withMatch = false): array
    {
        $data = [
            'id' => $this->id,
            'number' => $this->number,
            'supplier' => $this->supplier_id,
            'supplier_name' => $this->supplier?->name,
            'purchase_order_id' => $this->purchase_order_id,
            'purchase_order_number' => $this->purchaseOrder?->number,
            'bill_date' => $this->bill_date?->format('Y-m-d'),
            'supplier_ref' => $this->supplier_ref,
            'total_amount' => $this->total_amount,
            'status' => $this->status,
            'import_file_id' => $this->import_file_id,
            'currency_code' => $this->currency_code,
            'exchange_rate' => $this->exchange_rate,
            'foreign_total' => $this->foreign_total,
            'approved_by_email' => $this->approvedBy?->email ?? null,
            'created_at' => $this->created_at?->toISOString(),
        ];
        if ($withLines) {
            $data['credited_amount'] = $this->credited();
            $data['to_pay'] = max(0, round((float) $this->total_amount - $this->settled(), Money::SCALE));
            $data['foreign_remaining'] = $this->isForeign() ? $this->foreignRemaining() : 0;
            $data['lines'] = $this->lines->map(fn (VendorBillLine $l) => $l->toApi())->values()->all();
        }
        if ($withMatch) {
            $data['match'] = \App\Services\VendorBillService::matchReport($this);
        }

        return $data;
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
