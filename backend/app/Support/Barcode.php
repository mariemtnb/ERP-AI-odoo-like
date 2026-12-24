<?php

namespace App\Support;

/** Barcodes: EAN-13 (shop products) and Code 128 (any other code), drawn as SVG. */
class Barcode
{
    private const EAN_L = ['0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011'];
    private const EAN_PARITY = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL'];

    /** Code 128 element widths, values 0 to 105, then the stop pattern. */
    private const CODE128 = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213', '221312', '231212',
        '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132', '221231', '213212', '223112', '312131',
        '311222', '321122', '321221', '312212', '322112', '322211', '212123', '212321', '232121', '111323', '131123', '131321',
        '112313', '132113', '132311', '211313', '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121',
        '313121', '211331', '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214', '112412', '122114',
        '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111', '111242', '121142', '121241', '114212',
        '124112', '124211', '411212', '421112', '421211', '212141', '214121', '412121', '111143', '111341', '131141', '114113',
        '114311', '411113', '411311', '113141', '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    /** Check digit of an EAN/UPC code given without it. */
    public static function checkDigit(string $digits): int
    {
        $sum = 0;
        foreach (array_reverse(str_split($digits)) as $k => $d) {
            $sum += (int) $d * ($k % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10;
    }

    public static function isEan13(string $code): bool
    {
        return preg_match('/^\d{13}$/', $code) === 1 && self::checkDigit(substr($code, 0, 12)) === (int) $code[12];
    }

    /** One spelling per code: a UPC-A (12 digits) is the EAN-13 starting with 0, and scanners send either. */
    public static function normalize(?string $code): ?string
    {
        $code = trim((string) $code);
        if ($code === '') {
            return null;
        }

        return preg_match('/^\d{12}$/', $code) && self::isEan13('0'.$code) ? '0'.$code : $code;
    }

    /** What is wrong with a code, or null. */
    public static function problem(string $code): ?string
    {
        if (! preg_match('/^[\x21-\x7E]([\x20-\x7E]*[\x21-\x7E])?$/', $code)) {
            return 'A barcode can only hold letters without accents, digits and common signs.';
        }
        if (preg_match('/^\d{13}$/', $code) && ! self::isEan13($code)) {
            return 'This 13-digit barcode has a wrong check digit: scan it, or check the figures.';
        }

        return null;
    }

    /** In-store EAN-13 of a product without a manufacturer's code (GS1 keeps 20–29 for internal use). */
    public static function internal(int $productId): string
    {
        $body = '200'.str_pad((string) $productId, 9, '0', STR_PAD_LEFT);

        return $body.self::checkDigit($body);
    }

    /** Bars and spaces, one character per module: 1 = bar. */
    public static function modules(string $code): string
    {
        return self::isEan13($code) ? self::ean13($code) : self::code128($code);
    }

    private static function ean13(string $code): string
    {
        $flip = fn (string $s) => strtr($s, '01', '10');
        $parity = self::EAN_PARITY[(int) $code[0]];
        $out = '101';
        for ($k = 1; $k <= 6; $k++) {
            $l = self::EAN_L[(int) $code[$k]];
            $out .= $parity[$k - 1] === 'L' ? $l : strrev($flip($l));
        }
        $out .= '01010';
        for ($k = 7; $k <= 12; $k++) {
            $out .= $flip(self::EAN_L[(int) $code[$k]]);
        }

        return $out.'101';
    }

    private static function code128(string $code): string
    {
        // Set C packs digits by pairs; set B takes any printable character.
        if (preg_match('/^(\d\d){2,}$/', $code)) {
            $values = array_merge([105], array_map('intval', str_split($code, 2)));
        } else {
            $values = array_merge([104], array_map(fn ($c) => ord($c) - 32, str_split($code)));
        }
        $sum = $values[0];
        foreach (array_slice($values, 1) as $k => $v) {
            $sum += $v * ($k + 1);
        }
        $values[] = $sum % 103;
        $values[] = 106;

        $out = '';
        foreach ($values as $v) {
            foreach (str_split(self::CODE128[$v]) as $k => $width) {
                $out .= str_repeat($k % 2 === 0 ? '1' : '0', (int) $width);
            }
        }

        return $out;
    }

    /** SVG as a data URI, quiet zones included; stretched to the size of the <img>. */
    public static function dataUri(string $code): string
    {
        $modules = self::modules($code);
        $quiet = 10;
        $bars = '';
        preg_match_all('/1+/', $modules, $runs, PREG_OFFSET_CAPTURE);
        foreach ($runs[0] as [$run, $at]) {
            $bars .= '<rect x="'.($at + $quiet).'" y="0" width="'.strlen($run).'" height="40" fill="#000"/>';
        }
        $w = strlen($modules) + 2 * $quiet;

        return 'data:image/svg+xml;base64,'.base64_encode(
            '<svg xmlns="http://www.w3.org/2000/svg" width="'.$w.'" height="40" viewBox="0 0 '.$w.' 40" preserveAspectRatio="none">'.$bars.'</svg>');
    }
}
