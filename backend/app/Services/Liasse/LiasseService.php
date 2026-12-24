<?php

namespace App\Services\Liasse;

use App\Exceptions\InvalidTransition;
use App\Models\Account;
use App\Models\CompanyProfile;
use App\Models\FiscalYear;
use App\Services\EmployerDeclarationService;
use App\Services\FinancialStatementService;
use App\Support\Money;
use Carbon\Carbon;
use DOMDocument;
use ZipArchive;

/**
 * Liasse fiscale (cas général) built from the ledger, in the DGI format
 * (cahier des charges "Liasse fiscale — cas général", schemas of Nov. 2025):
 *
 *   F6001 bilan actif (gross, depreciation, net, net N-1)
 *   F6002 bilan capitaux propres et passif (N, N-1)
 *   F6003 état de résultat, modèle de référence (N, N-1)
 *   F6004 état de flux de trésorerie, modèle autorisé (N, N-1)
 *
 * Leaves come from the accounts (LiasseMapping); every total is computed from
 * the schema's own asserts (LiasseSchema). Amounts are whole numbers, in
 * millimes by default (setting).
 */
class LiasseService
{
    public const FORMS = [
        'F6001' => ['file' => 'F6001', 'label' => 'Bilan — actif'],
        'F6002' => ['file' => 'F6002', 'label' => 'Bilan — capitaux propres et passif'],
        'F6003' => ['file' => 'F6003', 'label' => 'État de résultat'],
        'F6004' => ['file' => 'F6004-MODELE-AUT', 'label' => 'État de flux de trésorerie (modèle autorisé)'],
    ];

    /** Offset between a line and the same line for N-1, per form. */
    private const PREVIOUS = ['F6002' => 53, 'F6003' => 89];

    /** [start, end] of a fiscal year. */
    public static function period(int $year): array
    {
        $fy = FiscalYear::whereYear('ends_on', $year)->orderBy('ends_on')->first();

        return $fy ? [Carbon::parse($fy->starts_on)->toDateString(), Carbon::parse($fy->ends_on)->toDateString()]
            : ["{$year}-01-01", "{$year}-12-31"];
    }

    public static function unit(): string
    {
        return CompanyProfile::current()->liasse_amount_unit === 'dinars' ? 'dinars' : 'millimes';
    }

    private static function amount(float $tnd): int
    {
        return (int) round(self::unit() === 'dinars' ? $tnd : $tnd * 1000);
    }

    // ------------------------------------------------------------------ leaves (TND)

    /**
     * Bilan at a date: asset lines (gross, depreciation) and liability lines.
     *
     * @return array{assets: array<string,array{gross: float, amort: float}>, liabilities: array<string,float>, unmapped: string[]}
     */
    public static function bilan(string $start, string $asOf): array
    {
        $assets = [];
        $liab = [];
        $unmapped = [];
        $contra = [];
        $addA = function (string $line, string $col, float $v) use (&$assets) {
            $assets[$line] ??= ['gross' => 0.0, 'amort' => 0.0];
            $assets[$line][$col] += $v;
        };
        $addL = function (string $line, float $v) use (&$liab) {
            $liab[$line] = ($liab[$line] ?? 0.0) + $v;
        };

        $pl = 0.0;
        foreach (FinancialStatementService::accountBalances(null, $asOf, true) as $a) {
            $code = $a['code'];
            $net = (float) $a['net'];
            if (abs($net) < 0.0005) {
                continue;
            }
            if (in_array($a['type'], [Account::TYPE_INCOME, Account::TYPE_EXPENSE], true)) {
                $pl -= $net;   // income − expense, all years not yet closed
                continue;
            }
            if (($lines = LiasseMapping::match($code, LiasseMapping::CONTRA)) && preg_match('/^(28|29|39|49|59)/', $code)) {
                $contra[] = [$lines, -$net];
                continue;
            }
            if ($dual = LiasseMapping::match($code, LiasseMapping::DUAL)) {
                $net >= 0 ? $addA($dual[0], 'gross', $net) : $addL($dual[1], -$net);
                continue;
            }
            if ($a['type'] === Account::TYPE_ASSET) {
                $line = LiasseMapping::match($code, LiasseMapping::ASSETS);
                if (! $line) {
                    $unmapped[] = $code;
                    $line = '055';
                }
                $addA($line, 'gross', $net);
                continue;
            }
            $line = LiasseMapping::match($code, LiasseMapping::LIABILITIES);
            if (! $line) {
                $unmapped[] = $code;
                $line = $a['type'] === Account::TYPE_EQUITY ? '004' : '043';
            }
            $addL($line, -$net);
        }

        // Depreciation and provisions reduce the lines that carry the gross amounts, in order.
        foreach ($contra as [$lines, $amount]) {
            foreach ($lines as $i => $line) {
                $room = ($assets[$line]['gross'] ?? 0.0) - ($assets[$line]['amort'] ?? 0.0);
                $take = $i === count($lines) - 1 ? $amount : min($amount, max(0.0, $room));
                if ($take > 0 || $i === count($lines) - 1) {
                    $addA($line, 'amort', $take);
                    $amount -= $take;
                }
                if ($amount <= 0.0005) {
                    break;
                }
            }
        }

        // Result of the year; earlier years not yet closed go to résultats reportés.
        $current = -array_sum(array_map(
            fn ($a) => in_array($a['type'], [Account::TYPE_INCOME, Account::TYPE_EXPENSE], true) ? (float) $a['net'] : 0.0,
            FinancialStatementService::accountBalances($start, $asOf, true)));
        $liab['007'] = $current;
        $addL('005', $pl - $current);

        return ['assets' => $assets, 'liabilities' => $liab, 'unmapped' => array_values(array_unique($unmapped))];
    }

    /**
     * État de résultat over a period: line => amount (TND, positive in its own sense).
     *
     * @return array{lines: array<string,float>, unmapped: string[]}
     */
    public static function result(string $from, string $to): array
    {
        $lines = [];
        $unmapped = [];
        foreach (FinancialStatementService::accountBalances($from, $to, true) as $a) {
            $net = (float) $a['net'];
            if (abs($net) < 0.0005) {
                continue;
            }
            if ($a['type'] === Account::TYPE_INCOME) {
                if ($line = LiasseMapping::match($a['code'], LiasseMapping::INCOME_DEDUCTIONS)) {
                    $lines[$line] = ($lines[$line] ?? 0) + $net;      // debit = deduction, shown positive
                    continue;
                }
                $line = LiasseMapping::match($a['code'], LiasseMapping::INCOME);
                if (! $line) {
                    $unmapped[] = $a['code'];
                    $line = '016';
                }
                $lines[$line] = ($lines[$line] ?? 0) - $net;
            } elseif ($a['type'] === Account::TYPE_EXPENSE) {
                if ($line = LiasseMapping::match($a['code'], LiasseMapping::EXPENSE_DEDUCTIONS)) {
                    $lines[$line] = ($lines[$line] ?? 0) - $net;
                    continue;
                }
                $line = LiasseMapping::match($a['code'], LiasseMapping::EXPENSES);
                if (! $line) {
                    $unmapped[] = $a['code'];
                    $line = '059';
                }
                $lines[$line] = ($lines[$line] ?? 0) + $net;
            }
        }

        return ['lines' => $lines, 'unmapped' => array_values(array_unique($unmapped))];
    }

    // ------------------------------------------------------------------ forms

    /**
     * Every line of the four forms for a year (integers in the liasse unit).
     *
     * @return array{forms: array<string,array<string,int>>, unmapped: string[], year: int, start: string, end: string}
     */
    public static function compute(int $year): array
    {
        [$start, $end] = self::period($year);
        [$pStart, $pEnd] = self::period($year - 1);
        [$ppStart, $ppEnd] = self::period($year - 2);

        $bilanN = self::bilan($start, $end);
        $bilanP = self::bilan($pStart, $pEnd);
        $bilanPP = self::bilan($ppStart, $ppEnd);
        $resN = self::result($start, $end);
        $resP = self::result($pStart, $pEnd);

        $f1 = LiasseSchema::load('F6001')->complete(self::assetLeaves($bilanN, $bilanP));
        $f2 = LiasseSchema::load('F6002')->complete(self::numbered('F6002', $bilanN['liabilities'], $bilanP['liabilities']));
        $f3 = LiasseSchema::load('F6003')->complete(self::numbered('F6003', $resN['lines'], $resP['lines']));
        // N-1 bilan lines of the year before (for the cash flow of N-1).
        $f1p = LiasseSchema::load('F6001')->complete(self::assetLeaves($bilanP, $bilanPP));
        $f2p = LiasseSchema::load('F6002')->complete(self::numbered('F6002', $bilanP['liabilities'], $bilanPP['liabilities']));
        $f4 = LiasseSchema::load('F6004', 'F6004-MODELE-AUT')->complete(array_merge(
            self::cashFlowLeaves('0', $f1, $f2, $f3, 0),
            self::cashFlowLeaves('1', $f1p, $f2p, $f3, 89),
        ));

        return [
            'year' => $year, 'start' => $start, 'end' => $end, 'unit' => self::unit(),
            'forms' => ['F6001' => $f1, 'F6002' => $f2, 'F6003' => $f3, 'F6004' => $f4],
            'unmapped' => array_values(array_unique(array_merge($bilanN['unmapped'], $resN['unmapped'], $bilanP['unmapped'], $resP['unmapped']))),
        ];
    }

    /** F6001 leaves: column 0 gross, 1 depreciation, 2 net, 3 net N-1. */
    private static function assetLeaves(array $n, array $p): array
    {
        $out = [];
        foreach ($n['assets'] as $line => $v) {
            $out["F60010{$line}"] = self::amount($v['gross']);
            $out["F60011{$line}"] = self::amount($v['amort']);
            $out["F60012{$line}"] = $out["F60010{$line}"] - $out["F60011{$line}"];
        }
        foreach ($p['assets'] as $line => $v) {
            $out["F60013{$line}"] = self::amount($v['gross']) - self::amount($v['amort']);
        }
        // Leaves present in only one year still need their other columns.
        foreach (array_keys($n['assets'] + $p['assets']) as $line) {
            foreach (['0', '1', '2', '3'] as $c) {
                $out["F6001{$c}{$line}"] ??= 0;
            }
        }

        return $out;
    }

    /** Leaves of a form numbered N = 0001…, N-1 = N + offset. */
    private static function numbered(string $form, array $n, array $p): array
    {
        $off = self::PREVIOUS[$form];
        $out = [];
        foreach ($n as $line => $v) {
            $out[sprintf('%s%04d', $form, (int) $line)] = self::amount($v);
        }
        foreach ($p as $line => $v) {
            $out[sprintf('%s%04d', $form, (int) $line + $off)] = self::amount($v);
        }

        return $out;
    }

    /**
     * Cash flow, modèle autorisé (indirect), for one column: "0" = N from the
     * bilan N/N-1, "1" = N-1 from the bilan N-1/N-2. Lines the ledger cannot
     * split (dividends, disposals) go to the "other" lines; the last one
     * reconciles to the change in cash, so the statement always ties.
     */
    private static function cashFlowLeaves(string $c, array $f1, array $f2, array $f3, int $r): array
    {
        $d = fn (string $line) => $f1["F60012{$line}"] - $f1["F60013{$line}"];                 // rise of a net asset
        $dl = fn (int $line) => $f2[sprintf('F6002%04d', $line)] - $f2[sprintf('F6002%04d', $line + 53)];  // rise of a liability
        $res = fn (int $line) => $f3[sprintf('F6003%04d', $line + $r)];

        $cashN = $f1['F60012064'] - $f2['F60020051'];
        $cashP = $f1['F60013064'] - $f2['F60020104'];

        // Equity flows: change in total equity less the result of the period (capital raised, dividends).
        $equity = $dl(1) - $res(84);
        $issued = max(0, $dl(2));
        $dividends = min(0, $equity - $issued);
        $leaves = [
            '002' => $res(84),
            '003' => $res(46) - $res(18),
            '004' => -$d('037'),
            '005' => -$d('044'),
            '006' => -($d('050') + $d('059')),
            '007' => $dl(32) + $dl(38),
            '008' => $res(73) - $res(70),
            '009' => 0,
            // Acquisitions of intangible and tangible assets: rise of their net book value plus the depreciation charge.
            '012' => -max(0, $d('003') + $d('012') + $res(47)),
            '013' => 0,
            '014' => -max(0, $d('021')),
            '015' => max(0, -$d('021')),
            '016' => 0,
            '018' => $issued,
            '019' => $dividends,
            '020' => max(0, $dl(10)),
            '021' => min(0, $dl(10)),
            '022' => ($equity - $issued - $dividends) + $dl(19) + $dl(47) - $dl(51),
            '023' => 0,
            '024' => 0,
            '026' => $cashP,
            '027' => $cashN,
        ];
        $operating = $leaves['002'] + $leaves['003'] + $leaves['004'] + $leaves['005'] + $leaves['006'] + $leaves['007'] + $leaves['008'] + $leaves['009'];
        $investing = $leaves['012'] + $leaves['013'] + $leaves['014'] + $leaves['015'] + $leaves['016'];
        $financing = $leaves['018'] + $leaves['019'] + $leaves['020'] + $leaves['021'] + $leaves['022'];
        // What the ledger cannot place elsewhere (provisions, other non-current items) stays in operating,
        // so the statement reconciles to the change in cash.
        $leaves['010'] = ($cashN - $cashP) - ($operating + $investing + $financing);

        $out = [];
        foreach ($leaves as $line => $v) {
            $out["F6004{$c}{$line}"] = (int) $v;
        }

        return $out;
    }

    // ------------------------------------------------------------------ XML

    /** @return array{0: string, 1: string} [7 digits + clé, 13-character matricule] */
    private static function matricule(): array
    {
        $p = CompanyProfile::current();
        $raw = ($p->tax_id ?? '').($p->vat_code ?? '').($p->category_code ?? '').($p->establishment_code ?? '');
        $full = EmployerDeclarationService::fullTaxId($raw);
        if (! $full) {
            throw new InvalidTransition("The liasse needs the full 13-character matricule fiscal: 7 digits, clé, code TVA, catégorie, établissement (e.g. 1234567A/B/M/000). In Localisation it reads \"{$raw}\": the matricule field takes the 7 digits and the clé, the code TVA field one of A, B, D, N, P.");
        }

        return [substr($full, 0, 8), $full];
    }

    public static function filename(string $form, int $year): string
    {
        return sprintf('%s-%s-%d.xml', $form, self::matricule()[0], $year);
    }

    /**
     * @param  string  $nature  P provisoire | D définitif
     * @param  int  $act  0 spontané | 1 rectification | 2 régularisation
     */
    public static function xml(string $form, array $values, int $year, string $start, string $end, string $nature, int $act): string
    {
        $p = CompanyProfile::current();
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $ns = LiasseSchema::NS;
        $root = $doc->createElementNS($ns, "lf:{$form}");
        $root->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:schemaLocation', "{$ns} ".self::FORMS[$form]['file'].'.xsd');
        $doc->appendChild($root);
        $el = function (\DOMElement $parent, string $name, ?string $text = null) use ($doc, $ns) {
            $e = $doc->createElementNS($ns, "lf:{$name}");
            if ($text !== null) {
                $e->appendChild($doc->createTextNode($text));
            }
            $parent->appendChild($e);

            return $e;
        };
        $el($root, 'VersionDocument', '1.0');
        $h = $el($root, 'Entete');
        $el($h, 'MatriculeFiscalDeclarant', self::matricule()[1]);
        $el($h, 'NometPrenomouRaisonSociale', mb_substr($p->legal_name ?: $p->trade_name ?: '—', 0, 250));
        $el($h, 'Activite', mb_substr($p->activity ?: '—', 0, 250));
        $el($h, 'Adresse', mb_substr(trim(implode(' ', array_filter([$p->address, $p->postal_code, $p->city]))) ?: '—', 0, 250));
        $el($h, 'Exercice', (string) $year);
        $el($h, 'DateDebutExercice', Carbon::parse($start)->format('d/m/Y'));
        $el($h, 'DateClotureExercice', Carbon::parse($end)->format('d/m/Y'));
        $el($h, 'ActeDeDepot', (string) $act);
        $el($h, 'NatureDepot', $nature);
        $details = $el($root, 'Details');
        foreach ($values as $code => $v) {
            $el($details, $code, (string) $v);
        }

        return $doc->saveXML();
    }

    /**
     * Build the four files of a year, each checked against its schema.
     *
     * @return array{files: array<string,string>, errors: array<string,string[]>, data: array}
     */
    public static function build(int $year, string $nature = 'D', int $act = 0): array
    {
        $data = self::compute($year);
        $files = [];
        $errors = [];
        foreach (self::FORMS as $form => $meta) {
            $name = self::filename($form, $year);
            $xml = self::xml($form, $data['forms'][$form], $year, $data['start'], $data['end'], $nature, $act);
            $files[$name] = $xml;
            if ($e = LiasseSchema::validate($xml, $meta['file'])) {
                $errors[$name] = $e;
            }
        }

        return ['files' => $files, 'errors' => $errors, 'data' => $data];
    }

    /** A zip of the files (refused if one does not match its schema). */
    public static function zip(int $year, string $nature, int $act): string
    {
        $b = self::build($year, $nature, $act);
        if ($b['errors']) {
            $first = array_key_first($b['errors']);
            throw new InvalidTransition("{$first}: ".implode(' ', array_slice($b['errors'][$first], 0, 3)));
        }
        $path = tempnam(sys_get_temp_dir(), 'liasse');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($b['files'] as $name => $xml) {
            $zip->addFromString($name, $xml);
        }
        $zip->close();

        return $path;
    }

    /** Lines of a form with labels, for screens and PDFs: [code, label, N, N-1]. */
    public static function table(string $form, array $values): array
    {
        $schema = LiasseSchema::load($form, self::FORMS[$form]['file']);
        $rows = [];
        foreach ($schema->lines as $code => $meta) {
            $rows[$code] = ['code' => $code, 'label' => $meta['label'], 'value' => $values[$code] ?? 0];
        }

        return $rows;
    }

    public static function toTnd(int $v): float
    {
        return round(self::unit() === 'dinars' ? $v : $v / 1000, Money::SCALE);
    }
}
