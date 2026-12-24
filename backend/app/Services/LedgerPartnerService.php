<?php

namespace App\Services;

use App\Models\Account;
use Illuminate\Support\Facades\DB;

/**
 * Which customer or supplier a ledger line on a third-party account belongs
 * to — what lettrage and per-partner ledgers need, since the chart has one
 * 411 / 401 and no sub-account per partner.
 */
class LedgerPartnerService
{
    /** Mapping keys of accounts that carry a partner. */
    public const PARTY_KEYS = [
        'receivable', 'doubtful_receivable', 'customer_advances', 'notes_receivable', 'cheques_receivable',
        'payable', 'supplier_advances', 'notes_payable', 'cheques_payable',
    ];

    /** @return array<int,int> account ids */
    public static function partyAccountIds(): array
    {
        $codes = DB::table('account_mappings')->whereIn('key', self::PARTY_KEYS)->pluck('account_code')->all();
        $codes = array_merge($codes, [Account::RECEIVABLE, Account::PAYABLE]);

        return DB::table('accounts')->whereIn('code', array_unique($codes))->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * Partner of an entry from its source document.
     *
     * @return array{0: string, 1: int}|null
     */
    public static function resolve(?string $type, ?int $id, ?int $entryId = null): ?array
    {
        $pick = function (?object $row, string $customerCol = 'customer_id', string $supplierCol = 'supplier_id'): ?array {
            if (! $row) {
                return null;
            }
            if (! empty($row->{$customerCol})) {
                return ['customer', (int) $row->{$customerCol}];
            }
            if (! empty($row->{$supplierCol})) {
                return ['supplier', (int) $row->{$supplierCol}];
            }

            return null;
        };

        // Payments are posted under their document's reference: find them by entry.
        if ($entryId) {
            $p = DB::table('payments')->where('journal_entry_id', $entryId)->orWhere('withholding_entry_id', $entryId)->orWhere('exchange_entry_id', $entryId)->first(['customer_id', 'supplier_id']);
            if ($r = $pick($p)) {
                return $r;
            }
        }
        if (! $id) {
            return null;
        }

        return match ($type) {
            'sale' => $pick(DB::table('sales')->where('id', $id)->first(['customer_id'])),
            'credit_note' => $pick(DB::table('credit_notes')->where('id', $id)->first(['customer_id'])),
            'pos' => $pick(DB::table('pos_orders')->where('id', $id)->first(['customer_id'])),
            'purchase', 'purchase_return' => $pick(DB::table('purchase_orders')->where('id', $id)->first(['supplier_id'])),
            'vendor_bill' => $pick(DB::table('vendor_bills')->where('id', $id)->first(['supplier_id'])),
            'instrument' => $pick(DB::table('payment_instruments')->where('id', $id)->first(['customer_id', 'supplier_id'])),
            'customer' => ['customer', $id],
            'late_interest' => $pick(DB::table('installment_plans')->where('id', $id)->first(['customer_id', 'supplier_id'])),
            default => null,
        };
    }

    /** Stamp the partner on an entry's third-party lines. */
    public static function stamp(int $entryId, ?array $partner, ?array $partyIds = null): void
    {
        if (! $partner) {
            return;
        }
        DB::table('journal_entry_lines')->where('journal_entry_id', $entryId)
            ->whereIn('account_id', $partyIds ?? self::partyAccountIds())
            ->whereNull('partner_id')
            ->update(['partner_type' => $partner[0], 'partner_id' => $partner[1]]);
    }

    /** Fill in the partner on every existing line that lacks one. */
    public static function backfill(): void
    {
        $ids = self::partyAccountIds();
        if (! $ids) {
            return;
        }
        $entries = DB::table('journal_entries as e')
            ->whereExists(fn ($q) => $q->from('journal_entry_lines as l')->whereColumn('l.journal_entry_id', 'e.id')
                ->whereIn('l.account_id', $ids)->whereNull('l.partner_id'))
            ->get(['e.id', 'e.reference_type', 'e.reference_id']);
        foreach ($entries as $e) {
            self::stamp((int) $e->id, self::resolve($e->reference_type, $e->reference_id ? (int) $e->reference_id : null, (int) $e->id), $ids);
        }
    }
}
