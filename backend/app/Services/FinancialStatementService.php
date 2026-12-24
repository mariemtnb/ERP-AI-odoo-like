<?php

namespace App\Services;

use App\Models\Account;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Financial statements per the Tunisian accounting system (NCT 01 models):
 * bilan, état des flux de trésorerie (indirect method), grand livre, journals.
 *
 * Accounts are classified by their Tunisian code (class and sub-class); the
 * original default chart (1000 cash, 1100 receivable…) is mapped explicitly.
 * Third-party classes (40–48) go to the asset or liability side by the sign
 * of their balance, as the model requires.
 */
class FinancialStatementService
{
    /** Bilan lines, in the order of the NCT model. */
    public const ASSET_LINES = [
        'intangible' => 'Immobilisations incorporelles',
        'tangible' => 'Immobilisations corporelles',
        'financial_assets' => 'Immobilisations financières',
        'other_non_current_assets' => 'Autres actifs non courants',
        'inventories' => 'Stocks',
        'receivables' => 'Clients et comptes rattachés',
        'other_current_assets' => 'Autres actifs courants',
        'investments' => 'Placements et autres actifs financiers',
        'cash' => 'Liquidités et équivalents de liquidités',
    ];

    public const LIABILITY_LINES = [
        'capital' => 'Capital social',
        'reserves' => 'Réserves',
        'other_equity' => 'Autres capitaux propres',
        'retained' => 'Résultats reportés',
        'result_pending' => "Résultat en instance d'affectation",
        'result' => "Résultat de l'exercice",
        'loans' => 'Emprunts',
        'provisions' => 'Provisions',
        'suppliers' => 'Fournisseurs et comptes rattachés',
        'other_current_liabilities' => 'Autres passifs courants',
        'bank_overdrafts' => 'Concours bancaires et autres passifs financiers',
    ];

    public const GROUPS = [
        'non_current_assets' => ['intangible', 'tangible', 'financial_assets', 'other_non_current_assets'],
        'current_assets' => ['inventories', 'receivables', 'other_current_assets', 'investments', 'cash'],
        'equity' => ['capital', 'reserves', 'other_equity', 'retained', 'result_pending', 'result'],
        'non_current_liabilities' => ['loans', 'provisions'],
        'current_liabilities' => ['suppliers', 'other_current_liabilities', 'bank_overdrafts'],
    ];

    /** Original default chart → bilan line. */
    private const LEGACY = ['1000' => 'cash', '1100' => 'receivables', '1200' => 'inventories', '2000' => 'suppliers', '3000' => 'capital'];

    private static function r(float $n): float
    {
        return round($n, Money::SCALE);
    }

    /**
     * Bilan line of an account, or null for income/expense accounts.
     * $net = debit − credit.
     */
    public static function classify(string $code, string $type, float $net): ?string
    {
        if (in_array($type, [Account::TYPE_INCOME, Account::TYPE_EXPENSE], true)) {
            return null;
        }
        $debit = $net >= 0;
        if (isset(self::LEGACY[$code])) {
            // Customer and supplier accounts follow the sign of their balance, like 40/41.
            return match ($code) {
                '1100' => $debit ? 'receivables' : 'other_current_liabilities',
                '2000' => $debit ? 'other_current_assets' : 'suppliers',
                default => self::LEGACY[$code],
            };
        }
        $c2 = substr($code, 0, 2);
        $c1 = $code[0] ?? '';

        return match (true) {
            str_starts_with($code, '10') => 'capital',
            $c2 === '11' => 'reserves',
            $c2 === '12' => 'retained',
            $c2 === '13' => 'result_pending',
            $c2 === '14' => 'other_equity',
            $c2 === '15' => 'provisions',
            $c2 === '16' || $c2 === '17' => 'loans',
            $c2 === '21' || str_starts_with($code, '281') || str_starts_with($code, '291') => 'intangible',
            in_array($c2, ['22', '23', '24'], true) || ($c2 === '28') || ($c2 === '29' && ! str_starts_with($code, '291')) => 'tangible',
            in_array($c2, ['25', '26', '27'], true) => 'financial_assets',
            $c1 === '3' => 'inventories',
            $c2 === '40' => $debit ? 'other_current_assets' : 'suppliers',
            $c2 === '41' || $c2 === '49' => $debit || $c2 === '49' ? 'receivables' : 'other_current_liabilities',
            in_array($c2, ['42', '43', '44', '45', '46', '47', '48'], true) => $debit ? 'other_current_assets' : 'other_current_liabilities',
            $c2 === '50' || $c2 === '52' => 'investments',
            $code === '5114' => 'bank_overdrafts',
            $c2 === '51' => 'cash',
            $c2 === '53' || $c2 === '54' => $debit ? 'cash' : 'bank_overdrafts',
            $c2 === '59' => 'investments',
            default => match ($type) {
                Account::TYPE_EQUITY => 'other_equity',
                Account::TYPE_LIABILITY => 'other_current_liabilities',
                default => 'other_current_assets',
            },
        };
    }

    /** Public access to account balances (liasse fiscale, notes). */
    public static function accountBalances(?string $from, string $to, bool $excludeClosing = false): array
    {
        return self::balances($from, $to, $excludeClosing);
    }

    /** Net (debit − credit) per account up to a date, optionally excluding closing entries. */
    private static function balances(?string $from, string $to, bool $excludeClosing = false): array
    {
        return DB::table('journal_entry_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->when($from, fn ($q) => $q->where('e.entry_date', '>=', $from))
            ->where('e.entry_date', '<=', $to)
            ->when($excludeClosing, fn ($q) => $q->where(fn ($w) => $w->whereNull('e.reference_type')->orWhere('e.reference_type', '!=', 'year_closing')))
            ->groupBy('a.code', 'a.name', 'a.type')->orderBy('a.code')
            ->get(['a.code', 'a.name', 'a.type', DB::raw('SUM(l.debit) - SUM(l.credit) as net')])
            ->map(fn ($r) => ['code' => $r->code, 'name' => $r->name, 'type' => $r->type, 'net' => self::r((float) $r->net)])
            ->all();
    }

    public static function yearStart(string $date): string
    {
        $y = \App\Models\FiscalYear::forDate($date);

        return $y ? Carbon::parse($y->starts_on)->toDateString() : Carbon::parse($date)->startOfYear()->toDateString();
    }

    /** Bilan at a date. */
    public static function balanceSheet(string $asOf): array
    {
        $start = self::yearStart($asOf);
        $lines = array_fill_keys(array_merge(array_keys(self::ASSET_LINES), array_keys(self::LIABILITY_LINES)), ['amount' => 0.0, 'accounts' => []]);

        foreach (self::balances(null, $asOf) as $a) {
            $line = self::classify($a['code'], $a['type'], $a['net']);
            if ($line === null) {
                continue;
            }
            $amount = array_key_exists($line, self::ASSET_LINES) ? $a['net'] : -$a['net'];
            if (abs($amount) < 0.0005) {
                continue;
            }
            $lines[$line]['amount'] += $amount;
            $lines[$line]['accounts'][] = ['code' => $a['code'], 'name' => $a['name'], 'amount' => self::r($amount)];
        }
        // Result of the current year: income − expense since the year start. Once
        // the year is closed, its closing entry has moved that result to 13, so
        // both figures include closing entries and nothing is counted twice.
        $pl = fn (array $rows) => -array_sum(array_map(
            fn ($a) => in_array($a['type'], [Account::TYPE_INCOME, Account::TYPE_EXPENSE], true) ? $a['net'] : 0.0, $rows));
        $result = $pl(self::balances($start, $asOf));
        // P&L balances still on the books from earlier, unclosed years.
        $priorResult = self::r($pl(self::balances(null, $asOf)) - $result);
        $lines['result']['amount'] = self::r($result);
        if (abs($priorResult) >= 0.0005) {
            $lines['retained']['amount'] += $priorResult;
            $lines['retained']['accounts'][] = ['code' => '—', 'name' => 'Résultats des exercices non clôturés', 'amount' => $priorResult];
        }

        $build = function (array $labels) use ($lines) {
            $out = [];
            foreach ($labels as $key => $label) {
                $out[$key] = ['label' => $label, 'amount' => self::r($lines[$key]['amount']), 'accounts' => $lines[$key]['accounts']];
            }

            return $out;
        };
        $assets = $build(self::ASSET_LINES);
        $liabilities = $build(self::LIABILITY_LINES);
        $groups = [];
        foreach (self::GROUPS as $g => $keys) {
            $groups[$g] = self::r(array_sum(array_map(fn ($k) => ($assets[$k] ?? $liabilities[$k])['amount'], $keys)));
        }
        $totalAssets = self::r($groups['non_current_assets'] + $groups['current_assets']);
        $totalLiabilities = self::r($groups['equity'] + $groups['non_current_liabilities'] + $groups['current_liabilities']);

        return [
            'as_of' => $asOf,
            'year_start' => $start,
            'assets' => $assets,
            'liabilities' => $liabilities,
            'groups' => $groups,
            'total_assets' => $totalAssets,
            'total_equity_and_liabilities' => $totalLiabilities,
            'difference' => self::r($totalAssets - $totalLiabilities),
        ];
    }

    /**
     * État des flux de trésorerie, indirect method (modèle autorisé):
     *   result + non-cash charges − Δ working capital  = flux d'exploitation
     *   − Δ gross fixed assets                          = flux d'investissement
     *   + Δ loans and equity                            = flux de financement
     * Their sum equals the change in cash and equivalents (net of overdrafts).
     */
    public static function cashFlow(string $from, string $to): array
    {
        $before = Carbon::parse($from)->subDay()->toDateString();
        $open = collect(self::balances(null, $before, true))->keyBy('code');
        $close = collect(self::balances(null, $to, true))->keyBy('code');
        $codes = $open->keys()->merge($close->keys())->unique();

        $buckets = ['result' => 0.0, 'non_cash' => 0.0, 'inventories' => 0.0, 'receivables' => 0.0, 'other_assets' => 0.0,
            'suppliers' => 0.0, 'other_liabilities' => 0.0, 'investing' => 0.0, 'loans' => 0.0, 'equity' => 0.0, 'cash' => 0.0, 'cash_open' => 0.0];
        foreach ($codes as $code) {
            $a = $close[$code] ?? $open[$code];
            $delta = (float) ($close[$code]['net'] ?? 0) - (float) ($open[$code]['net'] ?? 0);   // Δ(debit − credit)
            $line = self::classify($code, $a['type'], (float) ($close[$code]['net'] ?? 0));
            if ($line === null) {
                $buckets['result'] -= $delta;      // income − expense of the period
                continue;
            }
            $contra = str_starts_with($code, '28') || str_starts_with($code, '29') || str_starts_with($code, '39')
                || str_starts_with($code, '49') || str_starts_with($code, '59') || str_starts_with($code, '15');
            if ($line === 'cash' || $line === 'bank_overdrafts') {
                $buckets['cash'] += $delta;
                $buckets['cash_open'] += (float) ($open[$code]['net'] ?? 0);
                continue;
            }
            $key = match (true) {
                $contra => 'non_cash',
                $line === 'inventories' => 'inventories',
                $line === 'receivables' => 'receivables',
                in_array($line, ['other_current_assets', 'investments', 'other_non_current_assets'], true) => 'other_assets',
                $line === 'suppliers' => 'suppliers',
                $line === 'other_current_liabilities' => 'other_liabilities',
                in_array($line, ['intangible', 'tangible', 'financial_assets'], true) => 'investing',
                $line === 'loans' => 'loans',
                default => 'equity',
            };
            $buckets[$key] -= $delta;   // a rise in an asset uses cash; a rise in a liability brings it
        }
        $b = array_map(fn ($v) => self::r($v), $buckets);
        $operating = self::r($b['result'] + $b['non_cash'] + $b['inventories'] + $b['receivables'] + $b['other_assets'] + $b['suppliers'] + $b['other_liabilities']);
        $financing = self::r($b['loans'] + $b['equity']);
        $net = self::r($operating + $b['investing'] + $financing);

        return [
            'from' => $from, 'to' => $to,
            'operating' => [
                'result' => $b['result'], 'non_cash' => $b['non_cash'], 'inventories' => $b['inventories'], 'receivables' => $b['receivables'],
                'other_assets' => $b['other_assets'], 'suppliers' => $b['suppliers'], 'other_liabilities' => $b['other_liabilities'], 'total' => $operating,
            ],
            'investing' => ['fixed_assets' => $b['investing'], 'total' => $b['investing']],
            'financing' => ['loans' => $b['loans'], 'equity' => $b['equity'], 'total' => $financing],
            'net_change' => $net,
            'cash_open' => $b['cash_open'],
            'cash_close' => self::r($b['cash_open'] + $b['cash']),
            'difference' => self::r($b['cash'] - $net),
        ];
    }

    /** Grand livre: per account, opening balance, lines with running balance, closing. */
    public static function generalLedger(string $from, string $to, ?string $accountCode = null, ?string $partnerType = null, ?int $partnerId = null): array
    {
        $accounts = DB::table('accounts')->when($accountCode, fn ($q) => $q->where('code', $accountCode))->orderBy('code')->get(['id', 'code', 'name']);
        $out = [];
        foreach ($accounts as $acc) {
            $base = DB::table('journal_entry_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                ->where('l.account_id', $acc->id)
                ->when($partnerType, fn ($q) => $q->where('l.partner_type', $partnerType)->where('l.partner_id', $partnerId));
            $opening = (float) (clone $base)->where('e.entry_date', '<', $from)->sum(DB::raw('l.debit - l.credit'));
            $rows = (clone $base)->leftJoin('journals as j', 'j.id', '=', 'e.journal_id')
                ->whereBetween('e.entry_date', [$from, $to])->orderBy('e.entry_date')->orderBy('e.id')
                ->get(['e.entry_date', 'e.number', 'j.code as journal', 'l.label', 'e.memo', 'l.debit', 'l.credit', 'l.lettering', 'l.id as line_id']);
            if ($rows->isEmpty() && abs($opening) < 0.0005) {
                continue;
            }
            $running = $opening;
            $lines = [];
            foreach ($rows as $r) {
                $running += (float) $r->debit - (float) $r->credit;
                $lines[] = ['line_id' => $r->line_id, 'date' => $r->entry_date, 'number' => $r->number, 'journal' => $r->journal,
                    'label' => $r->label ?: $r->memo, 'debit' => self::r((float) $r->debit), 'credit' => self::r((float) $r->credit),
                    'balance' => self::r($running), 'lettering' => $r->lettering];
            }
            $out[] = ['code' => $acc->code, 'name' => $acc->name, 'opening' => self::r($opening), 'lines' => $lines,
                'total_debit' => self::r(array_sum(array_column($lines, 'debit'))), 'total_credit' => self::r(array_sum(array_column($lines, 'credit'))),
                'closing' => self::r($running)];
        }

        return ['from' => $from, 'to' => $to, 'accounts' => $out];
    }

    /** Journals: entries with their lines, by journal. */
    public static function journals(string $from, string $to, ?string $journalCode = null): array
    {
        $entries = DB::table('journal_entries as e')->leftJoin('journals as j', 'j.id', '=', 'e.journal_id')
            ->when($journalCode, fn ($q) => $q->where('j.code', $journalCode))
            ->whereBetween('e.entry_date', [$from, $to])->orderBy('j.code')->orderBy('e.entry_date')->orderBy('e.id')
            ->get(['e.id', 'e.number', 'e.entry_date', 'e.memo', 'j.code as journal', 'j.name_fr as journal_name']);
        $lines = DB::table('journal_entry_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->whereIn('l.journal_entry_id', $entries->pluck('id'))->orderBy('l.id')
            ->get(['l.journal_entry_id', 'a.code', 'a.name', 'l.label', 'l.debit', 'l.credit'])->groupBy('journal_entry_id');
        $out = [];
        foreach ($entries->groupBy(fn ($e) => $e->journal ?? '—') as $code => $group) {
            $rows = $group->map(fn ($e) => [
                'number' => $e->number, 'date' => $e->entry_date, 'memo' => $e->memo,
                'lines' => ($lines[$e->id] ?? collect())->map(fn ($l) => ['account' => $l->code, 'name' => $l->name, 'label' => $l->label,
                    'debit' => self::r((float) $l->debit), 'credit' => self::r((float) $l->credit)])->values()->all(),
            ])->values()->all();
            $debit = array_sum(array_map(fn ($r) => array_sum(array_column($r['lines'], 'debit')), $rows));
            $credit = array_sum(array_map(fn ($r) => array_sum(array_column($r['lines'], 'credit')), $rows));
            $out[] = ['code' => $code, 'name' => $group->first()->journal_name ?? '', 'entries' => $rows,
                'total_debit' => self::r($debit), 'total_credit' => self::r($credit)];
        }

        return ['from' => $from, 'to' => $to, 'journals' => $out];
    }
}
