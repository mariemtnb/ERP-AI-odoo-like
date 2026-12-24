<?php

namespace App\Services\Liasse;

use App\Models\DepreciationEntry;
use App\Models\FixedAsset;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\User;
use App\Services\FinancialStatementService;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Notes aux états financiers (NCT 01): the tables come from the books, the
 * written parts (accounting policies, key events, events after closing…) are
 * typed once per year and kept.
 */
class FinancialNotesService
{
    /** Written sections, in print order, with the text proposed the first time. */
    public const TEXTS = [
        'basis' => "Les états financiers sont établis conformément au système comptable des entreprises (loi n° 96-112 du 30 décembre 1996) et à la norme comptable générale NCT 01. Ils sont présentés en dinars tunisiens.",
        'policies' => "Immobilisations : enregistrées au coût d'acquisition hors TVA récupérable et amorties selon le mode linéaire sur leur durée d'utilité.\nStocks : évalués au coût moyen pondéré, hors TVA récupérable ; un inventaire physique est réalisé à la clôture.\nCréances : les créances douteuses sont isolées et provisionnées selon le risque estimé.\nRevenus : constatés à la livraison des biens ou à la réalisation des services.",
        'key_events' => '',
        'after_closing' => "Aucun événement significatif n'est survenu entre la date de clôture et la date d'arrêté des états financiers.",
        'other' => '',
    ];

    /** @return array<string,string> the written sections for a year */
    public static function texts(int $year): array
    {
        $saved = DB::table('financial_statement_notes')->where('year', $year)->pluck('body', 'key')->all();

        return array_replace(self::TEXTS, array_intersect_key($saved, self::TEXTS));
    }

    public static function saveText(int $year, string $key, string $body, User $user): void
    {
        DB::table('financial_statement_notes')->updateOrInsert(
            ['year' => $year, 'key' => $key],
            ['body' => $body, 'updated_by' => $user->id, 'updated_at' => now(), 'created_at' => now()],
        );
    }

    /** Every note of a year: written sections and generated tables. */
    public static function compute(int $year): array
    {
        [$start, $end] = LiasseService::period($year);

        return [
            'year' => $year,
            'start' => $start,
            'end' => $end,
            'texts' => self::texts($year),
            'fixed_assets' => self::fixedAssets($start, $end),
            'provisions' => self::provisions($start, $end),
            'debts' => self::debts($end),
            'commitments' => self::commitments($end),
        ];
    }

    /** Movements of fixed assets and their depreciation over the year. */
    private static function fixedAssets(string $start, string $end): array
    {
        $rows = FixedAsset::where('acquisition_date', '<=', $end)
            ->where(fn ($q) => $q->whereNull('disposed_date')->orWhere('disposed_date', '>=', $start))
            ->orderBy('category')->orderBy('acquisition_date')->get()
            ->map(function (FixedAsset $a) use ($start, $end) {
                $cost = (float) $a->acquisition_cost;
                $acquired = $a->acquisition_date && $a->acquisition_date->toDateString() >= $start;
                $disposed = $a->disposed_date && $a->disposed_date->toDateString() <= $end;
                $depBefore = (float) DepreciationEntry::where('fixed_asset_id', $a->id)->where('period', '<', $start)->sum('amount');
                $depYear = (float) DepreciationEntry::where('fixed_asset_id', $a->id)->whereBetween('period', [$start, $end])->sum('amount');

                return [
                    'name' => $a->name,
                    'category' => $a->category,
                    'gross_open' => $acquired ? 0.0 : $cost,
                    'additions' => $acquired ? $cost : 0.0,
                    'disposals' => $disposed ? $cost : 0.0,
                    'gross_close' => $disposed ? 0.0 : $cost,
                    'dep_open' => round($depBefore, Money::SCALE),
                    'dep_year' => round($depYear, Money::SCALE),
                    'dep_close' => $disposed ? 0.0 : round($depBefore + $depYear, Money::SCALE),
                    'net' => $disposed ? 0.0 : round($cost - $depBefore - $depYear, Money::SCALE),
                ];
            })->values();

        $total = [];
        foreach (['gross_open', 'additions', 'disposals', 'gross_close', 'dep_open', 'dep_year', 'dep_close', 'net'] as $k) {
            $total[$k] = round($rows->sum($k), Money::SCALE);
        }

        return ['rows' => $rows->all(), 'total' => $total];
    }

    /** Provision and depreciation-of-current-assets accounts at the opening and the closing. */
    private static function provisions(string $start, string $end): array
    {
        $open = collect(FinancialStatementService::accountBalances(null, Carbon::parse($start)->subDay()->toDateString(), true))->keyBy('code');
        $close = collect(FinancialStatementService::accountBalances(null, $end, true))->keyBy('code');
        $rows = [];
        foreach ($open->keys()->merge($close->keys())->unique()->sort() as $code) {
            if (! preg_match('/^(15|29|39|49|59)/', (string) $code)) {
                continue;
            }
            $o = -(float) ($open[$code]['net'] ?? 0);
            $c = -(float) ($close[$code]['net'] ?? 0);
            if (abs($o) < 0.0005 && abs($c) < 0.0005) {
                continue;
            }
            $rows[] = ['code' => $code, 'name' => ($close[$code] ?? $open[$code])['name'],
                'open' => round($o, Money::SCALE), 'change' => round($c - $o, Money::SCALE), 'close' => round($c, Money::SCALE)];
        }

        return $rows;
    }

    /** Loans and leasing still owed, split by maturity (within a year, 1–5 years, beyond). */
    private static function debts(string $end): array
    {
        $one = Carbon::parse($end)->addYear()->toDateString();
        $five = Carbon::parse($end)->addYears(5)->toDateString();
        $rows = [];
        // Every contract started (drafts have no debt yet); what is still owed is the principal of the instalments due after the date.
        foreach (Loan::where('status', '!=', 'draft')->get() as $loan) {
            $remaining = LoanInstallment::where('loan_id', $loan->id)->where('due_date', '>', $end);
            $within = (float) (clone $remaining)->where('due_date', '<=', $one)->sum('principal');
            $mid = (float) (clone $remaining)->where('due_date', '>', $one)->where('due_date', '<=', $five)->sum('principal');
            $beyond = (float) (clone $remaining)->where('due_date', '>', $five)->sum('principal');
            if ($within + $mid + $beyond < 0.0005) {
                continue;
            }
            $rows[] = ['number' => $loan->number, 'kind' => $loan->kind, 'lender' => $loan->lender,
                'within_one' => round($within, Money::SCALE), 'one_to_five' => round($mid, Money::SCALE), 'beyond_five' => round($beyond, Money::SCALE),
                'total' => round($within + $mid + $beyond, Money::SCALE)];
        }

        return $rows;
    }

    /** Off-balance-sheet commitments: traites discounted not yet due, future leasing rents. */
    private static function commitments(string $end): array
    {
        $row = collect(FinancialStatementService::accountBalances(null, $end, true))->firstWhere('code', '5114');
        $discounted = -(float) ($row['net'] ?? 0);
        $leasing = (float) LoanInstallment::whereIn('loan_id', Loan::where('kind', 'leasing')->pluck('id'))
            ->where('due_date', '>', $end)->sum('total');

        return [
            'discounted_bills' => round(max(0.0, $discounted), Money::SCALE),
            'leasing_rents' => round($leasing, Money::SCALE),
        ];
    }
}
