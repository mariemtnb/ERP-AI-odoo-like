<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\CompanyProfile;
use App\Models\Payment;
use App\Models\Supplier;
use App\Models\WithholdingRate;
use App\Support\Money;
use Carbon\Carbon;

/**
 * Déclaration de l'employeur (annual), per the DGI "cahier des charges —
 * dépôt de la déclaration d'employeur sur support magnétique" (2022-2023):
 *
 *   DECEMP_YY       summary: 49 records of 38 characters
 *   ANXEMP_1_YY_1   annex I  — salaries (E1 header, one L1 per employee, T1 total)
 *   ANXEMP_2_YY_1   annex II — honoraires, commissions, loyers (E2, L2…, T2)
 *
 * Numbers right-aligned with leading zeros, text left-aligned padded with
 * spaces, amounts in millimes, rates as 999V99 (2.5 % → 00250), dates
 * DDMMYYYY, plain ASCII. Annexes III–VII (capital income, etc.) have no data
 * in the ERP and are declared "not filed".
 */
class EmployerDeclarationService
{
    /**
     * Annex record length. The layouts end at position 399 but the general
     * rules state 405; the extra positions are spaces. Change here if the
     * DGI validator says otherwise.
     */
    public const ANNEX_RECORD_LENGTH = 405;

    /** Summary records 01–47: [record type, rate (999V99)], from the cahier des charges. */
    public const SUMMARY = [
        1 => ['010', '00000'], 2 => ['170', '02000'], 3 => ['300', null], 4 => ['021', '01000'], 5 => ['022', '01000'],
        6 => ['023', '01500'], 7 => ['024', '01500'], 8 => ['027', '01000'], 9 => ['030', '00300'], 10 => ['400', '00500'],
        11 => ['040', '00500'], 12 => ['260', '01000'], 13 => ['060', '02000'], 14 => ['071', '02000'], 15 => ['072', '02000'],
        16 => ['073', '02000'], 17 => ['074', '02000'], 18 => ['241', '01000'], 19 => ['242', '01000'], 20 => ['091', '02000'],
        21 => ['092', '02000'], 22 => ['093', '02000'], 23 => ['094', '02000'], 24 => ['100', '01500'], 25 => ['110', '01000'],
        26 => ['121', '00250'], 27 => ['122', '00250'], 28 => ['123', '01000'], 29 => ['132', '00100'], 30 => ['133', '00050'],
        31 => ['134', '00050'], 32 => ['135', '00150'], 33 => ['140', '02500'], 34 => ['150', '10000'], 35 => ['160', '00000'],
        36 => ['270', '02500'], 37 => ['271', '01500'], 38 => ['200', '00100'], 39 => ['191', '01000'], 40 => ['192', '01500'],
        41 => ['051', '01500'], 42 => ['052', '01500'], 43 => ['220', '02500'], 44 => ['250', '00150'], 45 => ['251', '00100'],
        46 => ['280', '02500'], 47 => ['290', '00300'],
    ];

    /** Short labels of the summary lines the ERP fills. */
    public const SUMMARY_LABELS = [
        1 => 'Traitements et salaires (régime commun)', 3 => 'CSS sur salaires',
        4 => 'Commissions, loyers, activités non commerciales — personnes physiques', 5 => 'Commissions, loyers, activités non commerciales — personnes morales',
        8 => 'Honoraires — personnes physiques hors régime réel', 9 => 'Honoraires — personnes morales et régime réel',
        11 => 'Loyers des hôtels', 29 => 'Acquisitions ≥ 1 000 D — entreprises à l’IS 15 %', 30 => 'Acquisitions ≥ 1 000 D — entreprises à l’IS 10 %',
        32 => 'Acquisitions ≥ 1 000 D — autres entreprises',
    ];

    private static function r(float $n): float
    {
        return round($n, Money::SCALE);
    }

    private static function n(float|int $value, int $len): string
    {
        return str_pad((string) max(0, (int) $value), $len, '0', STR_PAD_LEFT);
    }

    private static function m(float $amount, int $len = 15): string
    {
        return self::n((int) round($amount * 1000), $len);   // millimes
    }

    private static function x(?string $s, int $len): string
    {
        return str_pad(substr(PayrollDeclarationService::ascii($s), 0, $len), $len);
    }

    /**
     * Matricule fiscal → [7 digits, clé, catégorie, établissement].
     *
     * Accepts the full form "1234567A/B/M/000" (with the code TVA) and the
     * short form "1234567/A/M/000" written without it.
     *
     * @return array{0: string, 1: string, 2: string, 3: string}|null
     */
    public static function parseTaxId(?string $s): ?array
    {
        $flat = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', (string) $s));
        if (! preg_match('/^(\d{7})([A-Z])[A-Z]?([A-Z])(\d{3})$/', $flat, $m)) {
            return null;
        }

        return [$m[1], $m[2], $m[3], $m[4]];
    }

    /**
     * The 13-character matricule (MAT-CLE-TVA-CAT-ETB) the DGI's files require,
     * or null when a part is missing (often the code TVA).
     */
    public static function fullTaxId(?string $s): ?string
    {
        $flat = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', (string) $s));

        return preg_match('/^\d{7}[ABCDEFGHJKLMNPQRSTVWXYZ][ABDNP][CMNP]\d{3}$/', $flat) ? $flat : null;
    }

    private static function companyId(): string
    {
        $p = CompanyProfile::current();
        $mf = self::parseTaxId(($p->tax_id ?? '').($p->vat_code ?? '').($p->category_code ?? '').($p->establishment_code ?? ''));
        if (! $mf) {
            throw new InvalidTransition('Complete the company matricule fiscal (7 digits, clé, catégorie, établissement) in Localisation.');
        }

        return implode('', $mf);   // 12 characters
    }

    /** Which summary line and annex II columns a supplier retenue belongs to. */
    private static function classify(?string $code, float $rate, ?Supplier $supplier): array
    {
        $legal = (self::parseTaxId($supplier?->tax_id)[2] ?? '') === 'M';

        return match ($code) {
            'fees_real' => ['summary' => 9, 'annex_type' => 1, 'column' => 'fees_real'],
            'fees_flat' => ['summary' => $legal ? 9 : 8, 'annex_type' => 1, 'column' => null],
            'rent' => ['summary' => $legal ? 5 : 4, 'annex_type' => 4, 'column' => null],
            'rent_hotel' => ['summary' => 11, 'annex_type' => 4, 'column' => 'hotel'],
            'purchases' => ['summary' => abs($rate - 1) < 0.001 ? 29 : (abs($rate - 0.5) < 0.001 ? 30 : 32), 'annex_type' => null, 'column' => null],
            default => ['summary' => null, 'annex_type' => null, 'column' => null],
        };
    }

    public static function compute(int $year): array
    {
        $from = "{$year}-01-01";
        $to = "{$year}-12-31";

        // ---- Annex I: one row per employee
        $annex1 = [];
        foreach (PayrollDeclarationService::payslips($from, $to)->groupBy('employee_id') as $group) {
            $e = $group->first()->employee;
            $start = max(Carbon::parse($from), $e?->hire_date ? Carbon::parse($e->hire_date) : Carbon::parse($from));
            $end = min(Carbon::parse($to), $e?->end_date ? Carbon::parse($e->end_date) : Carbon::parse($to));
            $taxable = self::r($group->sum('gross_pay') - $group->sum('cnss_employee'));
            $annex1[] = [
                'employee_id' => $e?->id,
                'name' => $e?->fullName(),
                'id_type' => $e?->id_type ?: '2',
                'cin' => $e?->cin ?? '',
                'job' => $e?->job_title ?? '',
                'address' => $e?->address ?? '',
                'marital_status' => (int) ($e?->marital_status ?: 1),
                'children' => (int) ($e?->dependent_children ?? 0),
                'start' => $start->toDateString(),
                'end' => $end->toDateString(),
                'days' => min(365, (int) $start->diffInDays($end) + 1),
                'gross' => self::r($group->sum('gross_pay')),
                'taxable' => $taxable,          // revenu imposable: brut − CNSS salariale
                'irpp' => self::r($group->sum('irpp')),
                'css' => self::r($group->sum('css')),
                'net' => self::r($group->sum('net_pay')),
            ];
        }
        usort($annex1, fn ($a, $b) => strcmp((string) $a['name'], (string) $b['name']));

        // ---- Supplier retenues → annex II rows and summary lines
        $rates = WithholdingRate::all()->keyBy('code');
        $summary = array_fill_keys(array_keys(self::SUMMARY), ['base' => 0.0, 'amount' => 0.0]);
        $annex2 = [];
        $payments = Payment::with('supplier')->where('direction', Payment::DIRECTION_OUT)
            ->where('withholding_amount', '>', 0)->whereBetween('payment_date', [$from, $to])->get();
        foreach ($payments as $p) {
            $gross = (float) $p->amount + (float) $p->withholding_amount;
            $c = self::classify($p->withholding_code, (float) $p->withholding_rate, $p->supplier);
            if ($c['summary']) {
                $summary[$c['summary']]['base'] += $gross;
                $summary[$c['summary']]['amount'] += (float) $p->withholding_amount;
            }
            if ($c['annex_type']) {
                $key = $p->supplier_id.'|'.$c['annex_type'];
                $annex2[$key] ??= [
                    'supplier_id' => $p->supplier_id, 'name' => $p->supplier?->name, 'tax_id' => $p->supplier?->tax_id ?? '',
                    'address' => $p->supplier?->address ?? '', 'type' => $c['annex_type'],
                    'label' => $rates[$p->withholding_code]?->label ?? $p->withholding_code,
                    'gross' => 0.0, 'fees_real' => 0.0, 'hotel' => 0.0, 'withholding' => 0.0, 'net' => 0.0,
                ];
                $annex2[$key]['gross'] += $gross;
                if ($c['column']) {
                    $annex2[$key][$c['column']] += $gross;
                }
                $annex2[$key]['withholding'] += (float) $p->withholding_amount;
                $annex2[$key]['net'] += (float) $p->amount;
            }
        }
        $annex2 = array_values(array_map(fn ($r) => array_merge($r, array_map(
            fn ($v) => is_float($v) ? self::r($v) : $v, array_intersect_key($r, array_flip(['gross', 'fees_real', 'hotel', 'withholding', 'net']))
        )), $annex2));

        $summary[1] = ['base' => self::r(array_sum(array_column($annex1, 'taxable'))), 'amount' => self::r(array_sum(array_column($annex1, 'irpp')))];
        $summary[3] = ['base' => 0.0, 'amount' => self::r(array_sum(array_column($annex1, 'css')))];
        $summary = array_map(fn ($s) => ['base' => self::r($s['base']), 'amount' => self::r($s['amount'])], $summary);

        $lines = [];
        foreach ($summary as $n => $s) {
            if ($s['base'] > 0 || $s['amount'] > 0) {
                $lines[] = ['line' => $n, 'code' => self::SUMMARY[$n][0], 'label' => self::SUMMARY_LABELS[$n] ?? "Ligne {$n}",
                    'rate' => self::SUMMARY[$n][1] !== null ? ((int) self::SUMMARY[$n][1]) / 100 : null] + $s;
            }
        }

        return [
            'year' => $year,
            'annex1' => $annex1,
            'annex2' => $annex2,
            'summary' => $summary,
            'summary_lines' => $lines,
            'total_withholdings' => self::r(array_sum(array_column($summary, 'amount'))),
            'warnings' => array_values(array_filter([
                ...array_map(fn ($r) => $r['cin'] === '' ? "CIN manquant : {$r['name']}" : null, $annex1),
                ...array_map(fn ($r) => $r['tax_id'] === '' ? "Matricule fiscal manquant : {$r['name']}" : null, $annex2),
            ])),
        ];
    }

    /**
     * The files to deposit, keyed by their official name.
     *
     * @return array<string,string>
     */
    public static function files(int $year, string $act = '0'): array
    {
        $d = self::compute($year);
        $mf = self::companyId();
        $p = CompanyProfile::current();
        $yy = substr((string) $year, -2);
        $hasA1 = count($d['annex1']) > 0;
        $hasA2 = count($d['annex2']) > 0;
        $pad = fn (string $line) => str_pad($line, self::ANNEX_RECORD_LENGTH);

        // ---- DECEMP_YY: 49 records of 38 characters
        $dec = ['000'.$mf.$year.($hasA1 ? '0' : '1').($hasA2 ? '0' : '1').'11111'.str_repeat(' ', 12)];
        foreach (self::SUMMARY as $n => [$type, $rate]) {
            $s = $d['summary'][$n];
            $dec[] = $rate === null
                ? $type.str_repeat(' ', 20).self::m($s['amount'])
                : $type.self::m($s['base']).$rate.self::m($s['amount']);
        }
        $dec[] = '999'.str_repeat(' ', 20).self::m($d['total_withholdings']);

        $files = ["DECEMP_{$yy}" => implode("\r\n", $dec)."\r\n"];

        $header = fn (int $annex, int $count) => $pad(
            'E'.$annex.$mf.$year.'An'.$annex.$act.self::n($count, 6)
            .self::x($p->legal_name ?: $p->trade_name, 40).self::x($p->activity, 40)
            .self::x($p->city, 40).self::x($p->address, 72).self::n(0, 4)
            .self::n((int) PayrollDeclarationService::digits($p->postal_code), 4).str_repeat(' ', 171)
        );

        // ---- Annex I
        if ($hasA1) {
            $rows = [$header(1, count($d['annex1']))];
            foreach ($d['annex1'] as $i => $r) {
                $rows[] = $pad('L1'.$mf.$year.self::n($i + 1, 6).$r['id_type'].self::x($r['cin'], 13)
                    .self::x($r['name'], 40).self::x($r['job'], 40).self::x($r['address'], 120)
                    .self::n($r['marital_status'], 1).self::n($r['children'], 2)
                    .Carbon::parse($r['start'])->format('dmY').Carbon::parse($r['end'])->format('dmY').self::n($r['days'], 3)
                    .self::m($r['taxable']).self::m(0).self::m($r['taxable']).self::m(0)
                    .self::m($r['irpp']).self::m(0).self::m($r['css']).self::m($r['net']).str_repeat(' ', 19));
            }
            $sum = fn ($k) => array_sum(array_column($d['annex1'], $k));
            $rows[] = $pad('T1'.$mf.$year.str_repeat(' ', 242)
                .self::m($sum('taxable')).self::m(0).self::m($sum('taxable')).self::m(0)
                .self::m($sum('irpp')).self::m(0).self::m($sum('css')).self::m($sum('net')).str_repeat(' ', 19));
            $files["ANXEMP_1_{$yy}_1"] = implode("\r\n", $rows)."\r\n";
        }

        // ---- Annex II
        if ($hasA2) {
            $rows = [$header(2, count($d['annex2']))];
            foreach ($d['annex2'] as $i => $r) {
                $parsed = self::parseTaxId($r['tax_id']);
                $rows[] = $pad('L2'.$mf.$year.self::n($i + 1, 6).($parsed ? '1' : '2')
                    .self::x($parsed ? implode('', $parsed) : PayrollDeclarationService::digits($r['tax_id']), 13)
                    .self::x($r['name'], 40).self::x('', 40).self::x($r['address'], 120).(string) $r['type']
                    .self::m($r['gross']).self::m($r['fees_real']).self::m(0).self::m(0).self::m(0)
                    .self::m($r['hotel']).self::m(0).self::m(0).self::m($r['withholding']).self::m($r['net']).str_repeat(' ', 10));
            }
            $sum = fn ($k) => array_sum(array_column($d['annex2'], $k));
            $rows[] = $pad('T2'.$mf.$year.str_repeat(' ', 221)
                .self::m($sum('gross')).self::m($sum('fees_real')).self::m(0).self::m(0).self::m(0)
                .self::m($sum('hotel')).self::m(0).self::m(0).self::m($sum('withholding')).self::m($sum('net')).str_repeat(' ', 10));
            $files["ANXEMP_2_{$yy}_1"] = implode("\r\n", $rows)."\r\n";
        }

        return $files;
    }
}
