<?php

namespace App\Support;

/** Amounts written out in Arabic, for cheques and traites. */
class ArabicAmount
{
    private const UNITS = ['', 'واحد', 'اثنان', 'ثلاثة', 'أربعة', 'خمسة', 'ستة', 'سبعة', 'ثمانية', 'تسعة', 'عشرة', 'أحد عشر', 'اثنا عشر'];

    private const TENS = [2 => 'عشرون', 3 => 'ثلاثون', 4 => 'أربعون', 5 => 'خمسون', 6 => 'ستون', 7 => 'سبعون', 8 => 'ثمانون', 9 => 'تسعون'];

    private const HUNDREDS = ['', 'مائة', 'مائتان', 'ثلاثمائة', 'أربعمائة', 'خمسمائة', 'ستمائة', 'سبعمائة', 'ثمانمائة', 'تسعمائة'];

    /** [one, two, 3–10, 11–99, after a hundred] */
    private const DINAR = ['دينار واحد', 'ديناران', 'دنانير', 'دينارا', 'دينار'];

    private const MILLIME = ['مليم واحد', 'مليمان', 'مليمات', 'مليما', 'مليم'];

    private const THOUSAND = ['ألف', 'ألفان', 'آلاف', 'ألفا', 'ألف'];

    private const MILLION = ['مليون', 'مليونان', 'ملايين', 'مليونا', 'مليون'];

    private const BILLION = ['مليار', 'ملياران', 'مليارات', 'مليارا', 'مليار'];

    public static function dinars(float $amount): string
    {
        $millimes = (int) round(abs($amount) * 1000);
        $d = intdiv($millimes, 1000);
        $m = $millimes % 1000;

        $parts = [];
        if ($d > 0 || $m === 0) {
            $parts[] = $d === 0 ? 'صفر دينار' : self::counted($d, self::DINAR);
        }
        if ($m > 0) {
            $parts[] = self::counted($m, self::MILLIME);
        }

        return implode(' و', $parts);
    }

    /** A number followed by its noun, in the form the number requires. */
    private static function counted(int $n, array $noun): string
    {
        [$one, $two, $few, $many, $hundred] = $noun;
        if ($n === 1) {
            return $one;
        }
        if ($n === 2) {
            return $two;
        }

        $r = $n % 100;
        if ($r === 1 || $r === 2) {
            // 101 = "a hundred and one dinar"
            return self::number($n - $r).' و'.($r === 1 ? $one : $two);
        }
        $text = self::number($n);

        return match (true) {
            // Before what it counts, the dual loses its final nun (مائتا دينار)
            // and an accusative its alef (خمسة عشر ألف دينار).
            $r === 0 => (str_ends_with($text, 'ان')
                ? mb_substr($text, 0, -1)
                : preg_replace('/(ألف|مليون|مليار)ا$/u', '$1', $text)).' '.$hundred,
            $r <= 10 => "{$text} {$few}",
            default => "{$text} {$many}",
        };
    }

    public static function number(int $n): string
    {
        $parts = [];
        foreach ([[1000000000, self::BILLION], [1000000, self::MILLION], [1000, self::THOUSAND]] as [$size, $noun]) {
            if ($q = intdiv($n, $size)) {
                $parts[] = self::counted($q, $noun);
                $n %= $size;
            }
        }
        if ($h = intdiv($n, 100)) {
            $parts[] = self::HUNDREDS[$h];
            $n %= 100;
        }
        if ($n > 0) {
            $parts[] = self::tens($n);
        }

        return implode(' و', $parts);
    }

    private static function tens(int $n): string
    {
        if ($n <= 12) {
            return self::UNITS[$n];
        }
        if ($n < 20) {
            return self::UNITS[$n - 10].' عشر';
        }
        $u = $n % 10;

        return ($u ? self::UNITS[$u].' و' : '').self::TENS[intdiv($n, 10)];
    }
}
