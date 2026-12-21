<?php

namespace App\Support;

/** Amounts written out in French, as Tunisian invoices require. */
class FrenchAmount
{
    private const UNITS = ['zéro', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf', 'dix', 'onze', 'douze',
        'treize', 'quatorze', 'quinze', 'seize', 'dix-sept', 'dix-huit', 'dix-neuf'];

    private const TENS = [2 => 'vingt', 3 => 'trente', 4 => 'quarante', 5 => 'cinquante', 6 => 'soixante', 7 => 'soixante', 8 => 'quatre-vingt', 9 => 'quatre-vingt'];

    public static function dinars(float $amount): string
    {
        $millimes = (int) round(abs($amount) * 1000);
        $d = intdiv($millimes, 1000);
        $m = $millimes % 1000;
        $of = $d >= 1000000 && $d % 1000000 === 0 ? ' de' : '';
        $text = self::number($d).$of.' dinar'.($d > 1 ? 's' : '');
        if ($m > 0) {
            $text .= ' et '.self::number($m).' millime'.($m > 1 ? 's' : '');
        }

        return $text;
    }

    public static function number(int $n): string
    {
        if ($n < 1000) {
            return self::hundreds($n, true);
        }
        $parts = [];
        foreach ([1000000000 => 'milliard', 1000000 => 'million'] as $size => $name) {
            if ($q = intdiv($n, $size)) {
                $parts[] = self::number($q).' '.$name.($q > 1 ? 's' : '');
                $n %= $size;
            }
        }
        if ($q = intdiv($n, 1000)) {
            // "mille" never takes an s, and cent/vingt lose theirs before it.
            $parts[] = ($q > 1 ? self::hundreds($q, false).' ' : '').'mille';
            $n %= 1000;
        }
        if ($n > 0) {
            $parts[] = self::hundreds($n, true);
        }

        return implode(' ', $parts);
    }

    private static function hundreds(int $n, bool $final): string
    {
        $h = intdiv($n, 100);
        $r = $n % 100;
        if ($h === 0) {
            return self::tens($r, $final);
        }
        $text = ($h > 1 ? self::UNITS[$h].' ' : '').'cent'.($h > 1 && $r === 0 && $final ? 's' : '');

        return $r > 0 ? $text.' '.self::tens($r, $final) : $text;
    }

    private static function tens(int $n, bool $final): string
    {
        if ($n < 20) {
            return self::UNITS[$n];
        }
        $t = intdiv($n, 10);
        $u = $n % 10;
        if ($n === 80) {
            return $final ? 'quatre-vingts' : 'quatre-vingt';
        }
        if ($t === 7 || $t === 9) {
            return self::TENS[$t].($n === 71 ? ' et ' : '-').self::UNITS[10 + $u];
        }

        return match (true) {
            $u === 0 => self::TENS[$t],
            $u === 1 && $t < 8 => self::TENS[$t].' et un',
            default => self::TENS[$t].'-'.self::UNITS[$u],
        };
    }
}
