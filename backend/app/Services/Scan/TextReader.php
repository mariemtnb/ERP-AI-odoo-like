<?php

namespace App\Services\Scan;

use Illuminate\Support\Str;

/**
 * Finds the figures of a paper in its printed text, with plain rules: no AI.
 * It is the second opinion the model's reading is checked against, and it is
 * enough alone for well-printed papers of known issuers (STEG, SONEDE…).
 */
class TextReader
{
    /** Issuers met everywhere in Tunisia: pattern (on folded text) => [name, category]. */
    private const ISSUERS = [
        '/\bs\.?t\.?e\.?g\b|tunisienne de l.?electricite/' => ['STEG', 'electricity_gas'],
        '/\bs\.?o\.?n\.?e\.?d\.?e\b|nationale d.?exploitation et de distribution des eaux/' => ['SONEDE', 'water'],
        '/tunisie\s*telecom/' => ['Tunisie Telecom', 'telecom'],
        '/\booredoo\b/' => ['Ooredoo', 'telecom'],
        '/orange\s+tunisie/' => ['Orange Tunisie', 'telecom'],
        '/\btopnet\b/' => ['Topnet', 'telecom'],
        '/\bglobal\s?net\b/' => ['GlobalNet', 'telecom'],
        '/\bhexabyte\b/' => ['Hexabyte', 'telecom'],
        '/la\s+poste\s+tunisienne/' => ['La Poste Tunisienne', 'postage'],
        '/\bagil\b|\bsndp\b/' => ['AGIL', 'fuel'],
    ];

    private const ISSUERS_AR = [
        '/الشركة\s+التونسية\s+للكهرباء/u' => ['STEG', 'electricity_gas'],
        '/استغلال\s+و\s?توزيع\s+المياه/u' => ['SONEDE', 'water'],
        '/اتصالات\s+تونس/u' => ['Tunisie Telecom', 'telecom'],
    ];

    /** Words that tell what a paper is for when its issuer is not known. */
    private const HINTS = [
        '/\b(librairie|papeterie|fournitures\s+de\s+bureau)\b/' => 'office_supplies',
        '/\b(honoraires?|cabinet\s+comptable|expert.comptable|avocat|notaire|huissier)\b/' => 'fees',
        '/\b(loyers?|quittance\s+de\s+loyer)\b/' => 'rent',
        '/\b(assurances?|police\s+d.assurance)\b/' => 'insurance',
        '/\b(gasoil|gazole|sans\s+plomb|carburant|station.service)\b/' => 'fuel',
        '/\b(restaurant|pizzeria|cafeteria|salon\s+de\s+the)\b/' => 'restaurant',
        '/\b(hotel|agence\s+de\s+voyages?)\b/' => 'travel',
        '/\b(imprimerie|publicite|enseigne)\b/' => 'advertising',
        '/\b(transport\s+de\s+marchandises?|frais\s+de\s+transport|messagerie)\b/' => 'transport',
        '/\b(reparations?|garage|entretien|maintenance|plomberie|climatisation)\b/' => 'maintenance',
    ];

    /** An amount: 91,250 · 1 234,567 · 1.234,567 · 1234.500 — never a bare integer. */
    private const AMOUNT = '/(?<![\d.,\/-])(\d{1,3}(?:[ .,]\d{3})+(?:[.,]\d{1,3})?|\d+[.,]\d{1,3})(?![\d\/%-]|[.,]\d|\s*%)/';

    /** @return array<string,mixed> */
    public static function read(string $raw): array
    {
        $raw = str_replace(["\u{00A0}", "\u{202F}", "\t"], ' ', $raw);
        $lines = array_values(array_filter(array_map('trim', explode("\n", $raw)), fn ($l) => $l !== ''));
        $folded = array_map(self::fold(...), $lines);
        $all = implode("\n", $folded);
        $head = implode("\n", array_slice($folded, 0, 15));

        $issuer = null;
        foreach (self::ISSUERS as $re => $found) {
            if (preg_match($re, $head)) {
                $issuer = $found;
                break;
            }
        }
        foreach ($issuer ? [] : self::ISSUERS_AR as $re => $found) {
            if (preg_match($re, implode("\n", array_slice($lines, 0, 15)))) {
                $issuer = $found;
                break;
            }
        }

        $kind = match (true) {
            (bool) preg_match('/\b(facture\s+d.?avoir|note\s+de\s+credit|avoir\s+n)/', $head) => 'credit_note',
            (bool) preg_match('/\b(devis|facture\s+pro\s?-?forma|proforma)\b/', $head) => 'quote',
            (bool) preg_match('/\bbon\s+de\s+(livraison|commande)\b/', $head) && ! preg_match('/\bfacture\b/', $head) => 'delivery_note',
            (bool) preg_match('/\b(quittance|recu\s+de\s+(paiement|versement)|recu\s+n|attestation\s+de\s+paiement)\b/', $head) => 'receipt',
            in_array($issuer[1] ?? '', ['electricity_gas', 'water', 'telecom'], true) => 'utility_bill',
            (bool) preg_match('/\bfacture\b/', $head) => 'invoice',
            (bool) preg_match('/وصل/u', $raw) => 'receipt',
            default => null,
        };
        $arabic = [];
        foreach ($lines as $line) {
            if (preg_match('/المبلغ|المجموع|الجملي/u', $line) && ($a = self::amounts(self::fold($line)))) {
                $arabic[] = end($a);
            }
        }

        $hint = preg_match('/كراء/u', $raw) ? 'rent' : null;
        foreach ($hint ? [] : self::HINTS as $re => $category) {
            if (preg_match($re, $all)) {
                $hint = $category;
                break;
            }
        }

        return [
            'hint' => $hint,
            'issuer_name' => $issuer[0] ?? null,
            'category' => $issuer[1] ?? null,
            'kind' => $kind,
            'totals' => array_merge(self::labelled($folded, [
                '/(net|montant|total|somme|reste)\s+(total\s+)?a\s+(payer|regler)|total\s+t\.?\s?t\.?\s?c|montant\s+t\.?\s?t\.?\s?c|total\s+general|recu\s+la\s+somme|montant\s+(paye|encaisse|verse)/',
                '/^\W*(total|montant)\b(?!.*(\bh\.?\s?t\b|hors|tva|taxe|remise|timbre))/',
            ]), $arabic),
            'nets' => self::labelled($folded, ['/(total|montant|net)\s+(h\.?\s?t\b|hors\s+(tva|taxe))/']),
            'stamps' => self::labelled($folded, ['/timbre/']),
            'vat' => self::vat($folded),
            'mentions_vat' => (bool) preg_match('/\bt\.?v\.?a\b.*\d/', $all),
            'amounts' => array_values(array_unique(array_merge(...array_map(self::amounts(...), $folded ?: [''])))),
            'dates' => self::dates($all),
            'date' => self::dateOf($folded, '/\bdate\b|\ble\s+\d/', '/limite|echeance|avant|periode|\bdu\b.*\bau\b/'),
            'due_date' => self::dateOf($folded, '/limite|echeance|avant\s+le/', '/(?!)/'),
            'number' => self::number($folded),
            'paid' => self::paid($all) || (bool) preg_match('/وصل\s+خلاص|خالص/u', $raw),
            'method' => match (true) {
                (bool) preg_match('/\b(especes?|cash)\b/', $all) || preg_match('/نقد/u', $raw) => 'cash',
                (bool) preg_match('/\b(tpe|carte\s+(bancaire|de\s+paiement|visa|mastercard))\b/', $all) => 'card',
                default => null,
            },
            'foreign' => (bool) preg_match('/(€|\beur\b|\busd\b|\$\s?\d)/', $all) && ! preg_match('/\b(tnd|dinars?|dt)\b/', $all),
            'folded' => $all,
            'digits' => preg_replace('/\D/', '', $raw),
        ];
    }

    public static function fold(string $s): string
    {
        return trim(preg_replace('/ +/', ' ', strtolower(Str::ascii($s))));
    }

    /**
     * A printed amount in dinars. Tunisian papers have three decimals, so one
     * separator before three digits is the decimal one: 91,250 = 91 DT 250.
     */
    public static function amount(mixed $s): ?float
    {
        if (is_int($s) || is_float($s)) {
            return round((float) $s, 3);
        }
        if (! is_string($s) || ! preg_match('/\d[\d .,\x{00A0}\x{202F}]*/u', $s, $m)) {
            return null;
        }
        $n = rtrim(preg_replace('/[\s\x{00A0}\x{202F}]/u', '', $m[0]), '.,');
        if (! preg_match('/^(.*)[.,](\d{1,3})$/', $n, $p)) {
            // Digits only, or something like 1,2345: not an amount we can be sure of.
            return ctype_digit($n) && strlen($n) <= 9 ? (float) $n : null;
        }

        return round((float) (preg_replace('/\D/', '', $p[1]).'.'.$p[2]), 3);
    }

    /** YYYY-MM-DD from 2026-04-12, 12/04/2026, 12.04.26… */
    public static function date(mixed $s): ?string
    {
        if (! is_string($s)) {
            return null;
        }
        if (preg_match('/\b(20\d\d)-(\d\d)-(\d\d)\b/', $s, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#\b(\d{1,2})\s?[/.-]\s?(\d{1,2})\s?[/.-]\s?(20\d\d|\d\d)\b#', $s, $m)) {
            [$y, $mo, $d] = [(int) $m[3] + ($m[3] < 100 ? 2000 : 0), (int) $m[2], (int) $m[1]];
        } else {
            return null;
        }

        return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    /** @return float[] */
    private static function amounts(string $line): array
    {
        preg_match_all(self::AMOUNT, $line, $m);

        return array_values(array_filter(array_map(self::amount(...), $m[1]), fn ($a) => $a !== null));
    }

    /** Amounts printed after a label, best label first. */
    private static function labelled(array $lines, array $patterns): array
    {
        $found = [];
        foreach ($patterns as $re) {
            foreach ($lines as $i => $line) {
                if (! preg_match($re, $line, $m, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                $here = self::amounts(substr($line, $m[0][1]));
                // Label alone on its line: the amount is printed under it.
                if ($here === [] && isset($lines[$i + 1]) && preg_match('/^[\W\d]*(dt|tnd|dinars?)?\W*$/', $lines[$i + 1])) {
                    $here = self::amounts($lines[$i + 1]);
                }
                if ($here !== []) {
                    $found[] = end($here);
                }
            }
        }

        return array_values(array_unique($found));
    }

    /** One row per TVA rate: "TVA 19 % 100,000 19,000". */
    private static function vat(array $lines): array
    {
        $rows = [];
        foreach ($lines as $line) {
            if (! preg_match('/\bt\.?\s?v\.?\s?a\b/', $line) || ! preg_match('/\b(7|13|19)(?:[.,]0+)?\s*%/', $line, $r)) {
                continue;
            }
            $a = self::amounts(preg_replace('/\b(7|13|19)(?:[.,]0+)?\s*%/', ' | ', $line));
            if ($a !== []) {
                $rows[] = ['rate' => (float) $r[1], 'base' => count($a) > 1 ? $a[0] : null, 'amount' => end($a)];
            }
        }

        return $rows;
    }

    private static function dates(string $text): array
    {
        preg_match_all('#\b\d{1,2}\s?[/.-]\s?\d{1,2}\s?[/.-]\s?(?:20\d\d|\d\d)\b|\b20\d\d-\d\d-\d\d\b#', $text, $m);

        return array_values(array_unique(array_filter(array_map(self::date(...), $m[0]))));
    }

    private static function dateOf(array $lines, string $want, string $not): ?string
    {
        foreach ($lines as $line) {
            if (preg_match($want, $line) && ! preg_match($not, $line) && ($d = self::dates($line))) {
                return $d[0];
            }
        }

        return null;
    }

    private static function number(array $lines): ?string
    {
        // Never "référence": on STEG and SONEDE bills that is the contract, the same every time.
        foreach ($lines as $line) {
            if (preg_match('/\b(?:facture|quittance|recu|ticket|avis)\b\s*(?:n[o0deg.]*|num(?:ero)?|#)?\s*[.:]*\s*([a-z0-9][a-z0-9\/_-]{2,30})/', $line, $m)
                && preg_match('/\d{2}/', $m[1]) && self::date($m[1]) === null) {
                return strtoupper($m[1]);
            }
        }

        return null;
    }

    private static function paid(string $text): bool
    {
        // "si non payée avant", "à payer", "impayé" do not count.
        $text = preg_replace('/\b(non|pas|si|etre|sera|doit)\s+(\w+\s+)?(payee?|reglee?|acquittee?)\b|impayee?s?/', ' ', $text);

        return (bool) preg_match('/\b(payee?|acquittee?|reglee?|recu\s+la\s+somme|montant\s+encaisse)\b/', $text);
    }
}
