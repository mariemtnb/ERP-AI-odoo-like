<?php

namespace App\Services;

use App\Exceptions\UnbalancedEntry;
use App\Models\Account;
use App\Models\Journal;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Support\AccountMap;
use App\Support\Money;

/**
 * Double-entry bookkeeping.
 *
 * Every entry must balance: sum(debit) === sum(credit). Business documents
 * post automatically when they reach the state that has accounting meaning
 * (sale confirmed, goods received), mirroring the stock ledger's model —
 * entries are append-only and cancellations post a reversal rather than
 * deleting history.
 */
class AccountingService
{
    /** Tolerance for float comparison on 2-decimal money. */
    private const EPSILON = Money::EPSILON;

    /**
     * Create a balanced journal entry.
     *
     * @param  array<int, array{account:string|int, debit?:float|string, credit?:float|string, label?:string}>  $lines
     *         `account` is an account code (string) or id (int).
     * @param  string|null  $journalCode  accounting journal to file the entry
     *         under (VT, BQ, CH, EF…). Optional — entries without one are
     *         reported as miscellaneous, which is how every entry predating
     *         the localization layer behaves.
     */
    public static function post(
        array $lines,
        User $user,
        string $memo = '',
        string $referenceType = 'manual',
        ?int $referenceId = null,
        ?string $date = null,
        ?string $journalCode = null,
        ?array $partner = null,
    ): JournalEntry {
        if (count($lines) < 2) {
            throw new UnbalancedEntry('A journal entry needs at least two lines.');
        }

        $debit = 0.0;
        $credit = 0.0;
        foreach ($lines as $line) {
            $debit += (float) ($line['debit'] ?? 0);
            $credit += (float) ($line['credit'] ?? 0);
        }
        if (abs($debit - $credit) > self::EPSILON) {
            throw new UnbalancedEntry(sprintf(
                'Entry does not balance: debit %s vs credit %s.',
                number_format($debit, Money::SCALE, '.', ''),
                number_format($credit, Money::SCALE, '.', '')
            ));
        }
        if ($debit <= 0) {
            throw new UnbalancedEntry('Entry total must be greater than zero.');
        }

        // A closed (or locked) fiscal year accepts no new entries.
        $year = \App\Models\FiscalYear::forDate($date ?? now()->toDateString());
        if ($year && ! $year->acceptsPostings()) {
            throw new \App\Exceptions\InvalidTransition("Fiscal year {$year->name} is closed: nothing can be posted on ".($date ?? now()->toDateString()).'.');
        }

        return DB::transaction(function () use ($lines, $user, $memo, $referenceType, $referenceId, $date, $journalCode, $partner) {
            $entry = JournalEntry::create([
                'number' => DocumentService::nextNumber('JE', JournalEntry::class),
                'entry_date' => $date ?? now()->toDateString(),
                'journal_id' => Journal::idFor($journalCode),
                'memo' => $memo,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'created_by' => $user->id,
            ]);

            foreach ($lines as $line) {
                $accountId = is_int($line['account'])
                    ? $line['account']
                    : Account::where('code', $line['account'])->value('id');
                if (! $accountId) {
                    throw new UnbalancedEntry("Unknown account: {$line['account']}.");
                }
                JournalEntryLine::create([
                    'journal_entry_id' => $entry->id,
                    'account_id' => $accountId,
                    'label' => $line['label'] ?? '',
                    'debit' => round((float) ($line['debit'] ?? 0), Money::SCALE),
                    'credit' => round((float) ($line['credit'] ?? 0), Money::SCALE),
                ]);
            }

            // Customer / supplier on the third-party lines (for lettrage and partner ledgers).
            LedgerPartnerService::stamp($entry->id, $partner ?? LedgerPartnerService::resolve($referenceType, $referenceId, $entry->id));

            return $entry->load('lines.account');
        });
    }

    /**
     * Sale confirmed — recognise the revenue and relieve inventory:
     *   Dr Accounts receivable (TTC + timbre)
     *      / Cr Sales revenue (HT) / Cr TVA collectée / Cr Timbre fiscal
     *   Dr Cost of goods sold  / Cr Inventory       (cost price, HT)
     */
    /** [FODEC, droit de consommation] contained in document lines. */
    public static function turnoverTaxes($lines): array
    {
        return [
            round((float) collect($lines)->sum(fn ($l) => method_exists($l, 'fodecAmount') ? $l->fodecAmount() : 0), Money::SCALE),
            round((float) collect($lines)->sum(fn ($l) => method_exists($l, 'dutyAmount') ? $l->dutyAmount() : 0), Money::SCALE),
        ];
    }

    /** Ledger lines for FODEC and droit de consommation, on the given side. */
    public static function turnoverTaxLines(float $fodec, float $duty, string $side, string $number): array
    {
        $out = [];
        if ($fodec > 0) {
            $out[] = ['account' => AccountMap::code('fodec_payable'), $side => $fodec, 'label' => "FODEC {$number}"];
        }
        if ($duty > 0) {
            $out[] = ['account' => AccountMap::code('consumption_duty_payable'), $side => $duty, 'label' => "Droit de consommation {$number}"];
        }

        return $out;
    }

    public static function postSaleConfirmed(Sale $sale, User $user): ?JournalEntry
    {
        $total = round((float) $sale->total_amount, Money::SCALE);
        if ($total <= 0) {
            return null;
        }
        // The timbre fiscal and the TVA are collected for the State, not revenue.
        $stamp = round((float) $sale->stamp_duty, Money::SCALE);
        $vat = round((float) $sale->lines->sum(fn ($l) => $l->vatAmount()), Money::SCALE);
        // FODEC and droit de consommation are collected for the State too.
        [$fodec, $duty] = self::turnoverTaxes($sale->lines);
        $revenue = round($total - $stamp - $vat - $fodec - $duty, Money::SCALE);

        $cogs = 0.0;
        // A staged sale posts its cost shipment by shipment: see postShipmentCost().
        foreach ($sale->staged_delivery ? [] : $sale->lines as $line) {
            // Value the goods sold at the moving-average cost, not a frozen
            // standard price, so Inventory relieves what the stock really cost.
            $cogs += (float) $line->quantity * ($line->product
                ? InventoryValuationService::unitCost($line->product) : 0.0);
        }
        $cogs = round($cogs, Money::SCALE);

        $lines = [
            ['account' => AccountMap::code('receivable'), 'debit' => $total, 'label' => "Sale {$sale->number}"],
            ['account' => AccountMap::code('revenue'), 'credit' => $revenue, 'label' => "Sale {$sale->number}"],
        ];
        if ($vat > 0) {
            $lines[] = ['account' => AccountMap::code('vat_collected'), 'credit' => $vat, 'label' => "TVA {$sale->number}"];
        }
        if ($stamp > 0) {
            $lines[] = ['account' => AccountMap::code('stamp_duty'), 'credit' => $stamp, 'label' => "Timbre fiscal {$sale->number}"];
        }
        array_push($lines, ...self::turnoverTaxLines($fodec, $duty, 'credit', $sale->number));
        if ($cogs > 0) {
            $lines[] = ['account' => AccountMap::code('cogs'), 'debit' => $cogs, 'label' => "COGS {$sale->number}"];
            $lines[] = ['account' => AccountMap::code('inventory'), 'credit' => $cogs, 'label' => "COGS {$sale->number}"];
        }

        return self::post(
            lines: $lines,
            user: $user,
            memo: "Sale {$sale->number}",
            referenceType: 'sale',
            referenceId: $sale->id,
            date: $sale->sale_date?->toDateString(),
            journalCode: Journal::SALES,
        );
    }

    /** Goods of a staged sale leaving: Dr COGS / Cr Inventory. A negative cost is their return. */
    public static function postShipmentCost(\App\Models\Shipment $shipment, Sale $sale, float $cost, User $user): ?JournalEntry
    {
        if (abs($cost) < 0.0005) {
            return null;
        }
        [$debit, $credit] = $cost > 0 ? ['cogs', 'inventory'] : ['inventory', 'cogs'];
        $label = "COGS {$shipment->number} ({$sale->number})";

        return self::post(
            lines: [
                ['account' => AccountMap::code($debit), 'debit' => abs($cost), 'label' => $label],
                ['account' => AccountMap::code($credit), 'credit' => abs($cost), 'label' => $label],
            ],
            user: $user,
            memo: ($cost > 0 ? 'Delivery ' : 'Cancellation of delivery ')."{$shipment->number} for {$sale->number}",
            referenceType: 'shipment',
            referenceId: $shipment->id,
            journalCode: Journal::SALES,
        );
    }

    /**
     * A point-of-sale ticket — cash in, revenue recognised, inventory relieved:
     *   Dr Cash (TTC) / Cr Sales revenue (HT) / Cr TVA collectée
     *   Dr Cost of goods sold / Cr Inventory   (moving-average cost)
     */
    public static function postPosSale(\App\Models\PosOrder $order, User $user): ?JournalEntry
    {
        $total = round((float) $order->total_amount, Money::SCALE);
        if ($total <= 0) {
            return null;
        }
        $vat = round((float) $order->lines->sum(fn ($l) => $l->vatAmount()), Money::SCALE);
        [$fodec, $duty] = self::turnoverTaxes($order->lines);
        $revenue = round($total - $vat - $fodec - $duty, Money::SCALE);

        $cogs = 0.0;
        foreach ($order->lines as $line) {
            $cogs += (float) $line->quantity * ($line->product
                ? InventoryValuationService::unitCost($line->product) : 0.0);
        }
        $cogs = round($cogs, Money::SCALE);

        $lines = [
            ['account' => AccountMap::code('cash'), 'debit' => $total, 'label' => "POS {$order->number}"],
            ['account' => AccountMap::code('revenue'), 'credit' => $revenue, 'label' => "POS {$order->number}"],
        ];
        if ($vat > 0) {
            $lines[] = ['account' => AccountMap::code('vat_collected'), 'credit' => $vat, 'label' => "TVA {$order->number}"];
        }
        array_push($lines, ...self::turnoverTaxLines($fodec, $duty, 'credit', $order->number));
        if ($cogs > 0) {
            $lines[] = ['account' => AccountMap::code('cogs'), 'debit' => $cogs, 'label' => "COGS {$order->number}"];
            $lines[] = ['account' => AccountMap::code('inventory'), 'credit' => $cogs, 'label' => "COGS {$order->number}"];
        }

        return self::post(
            lines: $lines,
            user: $user,
            memo: "POS sale {$order->number}",
            referenceType: 'pos',
            referenceId: $order->id,
            journalCode: Journal::CASH,
        );
    }

    /**
     * POS refund: the opposite of the sale entry. Its order carries negative
     * amounts; the goods come back at today's average cost.
     */
    public static function postPosRefund(\App\Models\PosOrder $order, User $user): ?JournalEntry
    {
        $total = round(-(float) $order->total_amount, Money::SCALE);
        if ($total <= 0) {
            return null;
        }
        $vat = round(-(float) $order->lines->sum(fn ($l) => $l->vatAmount()), Money::SCALE);
        [$fodec, $duty] = array_map(fn ($x) => round(-$x, Money::SCALE), self::turnoverTaxes($order->lines));
        $cost = round((float) $order->lines->sum(fn ($l) => -(float) $l->quantity
            * ($l->product ? InventoryValuationService::unitCost($l->product) : 0.0)), Money::SCALE);

        $lines = [
            ['account' => AccountMap::code('revenue'), 'debit' => round($total - $vat - $fodec - $duty, Money::SCALE), 'label' => "POS refund {$order->number}"],
            ['account' => AccountMap::code('cash'), 'credit' => $total, 'label' => "POS refund {$order->number}"],
        ];
        if ($vat > 0) {
            $lines[] = ['account' => AccountMap::code('vat_collected'), 'debit' => $vat, 'label' => "TVA {$order->number}"];
        }
        array_push($lines, ...self::turnoverTaxLines($fodec, $duty, 'debit', $order->number));
        if ($cost > 0) {
            $lines[] = ['account' => AccountMap::code('inventory'), 'debit' => $cost, 'label' => "COGS {$order->number}"];
            $lines[] = ['account' => AccountMap::code('cogs'), 'credit' => $cost, 'label' => "COGS {$order->number}"];
        }

        return self::post(
            lines: $lines,
            user: $user,
            memo: "POS refund {$order->number}",
            referenceType: 'pos',
            referenceId: $order->id,
            journalCode: Journal::CASH,
        );
    }

    /**
     * Goods received — the stock is now an asset owed to the supplier:
     *   Dr Inventory (HT) / Dr TVA déductible / Cr Accounts payable (TTC)
     *
     * `$amount` is the TTC value received now (partial receipts) and `$vat`
     * the TVA inside it; without them, the whole order.
     */
    public static function postPurchaseReceived(PurchaseOrder $po, User $user, ?float $amount = null, ?float $vat = null): ?JournalEntry
    {
        $total = round($amount ?? (float) $po->total_amount, Money::SCALE);
        if ($total <= 0) {
            return null;
        }
        $vat = round($vat ?? (float) $po->lines->sum(fn ($l) => $l->vatAmount()), Money::SCALE);
        $lines = [
            ['account' => AccountMap::code('inventory'), 'debit' => round($total - $vat, Money::SCALE), 'label' => "Receipt {$po->number}"],
            ['account' => AccountMap::code('payable'), 'credit' => $total, 'label' => "Receipt {$po->number}"],
        ];
        if ($vat > 0) {
            $lines[] = ['account' => AccountMap::code('vat_deductible'), 'debit' => $vat, 'label' => "TVA {$po->number}"];
        }

        return self::post(
            lines: $lines,
            user: $user,
            memo: "Goods receipt {$po->number}",
            referenceType: 'purchase',
            referenceId: $po->id,
            date: $po->received_date?->toDateString(),
            journalCode: Journal::PURCHASE,
        );
    }

    /**
     * Cancelling a confirmed sale posts a mirror-image entry rather than
     * deleting the original — the ledger stays append-only and auditable.
     */
    public static function reverseSale(Sale $sale, User $user): ?JournalEntry
    {
        $original = JournalEntry::with('lines')
            ->where('reference_type', 'sale')
            ->where('reference_id', $sale->id)
            ->orderBy('id')
            ->first();
        if (! $original) {
            return null;
        }

        $lines = $original->lines->map(fn (JournalEntryLine $l) => [
            'account' => (int) $l->account_id,
            'debit' => (float) $l->credit,   // swapped
            'credit' => (float) $l->debit,
            'label' => "Reversal {$sale->number}",
        ])->all();

        return self::post(
            lines: $lines,
            user: $user,
            memo: "Cancellation of {$sale->number}",
            referenceType: 'sale',
            referenceId: $sale->id,
            journalCode: Journal::SALES,
        );
    }

    // ---------------- reports ----------------

    /** Trial balance: per-account debit/credit totals and net balance. */
    public static function trialBalance(?string $from = null, ?string $to = null, bool $excludeClosing = false): array
    {
        $rows = DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->when($excludeClosing, fn ($q) => $q->where(fn ($w) => $w->whereNull('e.reference_type')->orWhere('e.reference_type', '!=', 'year_closing')))
            ->when($from, fn ($q) => $q->where('e.entry_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('e.entry_date', '<=', $to))
            ->groupBy('a.id', 'a.code', 'a.name', 'a.type')
            ->orderBy('a.code')
            ->get([
                'a.code', 'a.name', 'a.type',
                DB::raw('SUM(l.debit) as debit'),
                DB::raw('SUM(l.credit) as credit'),
            ]);

        $out = $rows->map(function ($r) {
            $debit = (float) $r->debit;
            $credit = (float) $r->credit;
            $debitNormal = in_array($r->type, [Account::TYPE_ASSET, Account::TYPE_EXPENSE], true);

            return [
                'code' => $r->code,
                'name' => $r->name,
                'type' => $r->type,
                'debit' => round($debit, Money::SCALE),
                'credit' => round($credit, Money::SCALE),
                'balance' => round($debitNormal ? $debit - $credit : $credit - $debit, Money::SCALE),
            ];
        })->values()->all();

        return [
            'title' => 'Trial balance',
            'date_from' => $from,
            'date_to' => $to,
            'rows' => $out,
            'total_debit' => round(array_sum(array_column($out, 'debit')), Money::SCALE),
            'total_credit' => round(array_sum(array_column($out, 'credit')), Money::SCALE),
        ];
    }

    /** Income statement: revenue − expenses over the period. */
    public static function incomeStatement(?string $from = null, ?string $to = null): array
    {
        // The year-end closing entry empties income and expenses into 13: leave it out.
        $tb = self::trialBalance($from, $to, true);
        $income = array_values(array_filter($tb['rows'], fn ($r) => $r['type'] === Account::TYPE_INCOME));
        $expense = array_values(array_filter($tb['rows'], fn ($r) => $r['type'] === Account::TYPE_EXPENSE));
        $totalIncome = round(array_sum(array_column($income, 'balance')), Money::SCALE);
        $totalExpense = round(array_sum(array_column($expense, 'balance')), Money::SCALE);

        return [
            'title' => 'Income statement',
            'date_from' => $from,
            'date_to' => $to,
            'income' => $income,
            'expenses' => $expense,
            'total_income' => $totalIncome,
            'total_expenses' => $totalExpense,
            'net_profit' => round($totalIncome - $totalExpense, Money::SCALE),
        ];
    }
}
