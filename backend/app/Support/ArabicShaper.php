<?php

namespace App\Support;

/**
 * The PDF engine neither joins Arabic letters nor writes right to left. This
 * replaces each letter by its joined form and puts the line in visual order.
 * Give it one line at a time: wrapping afterwards would reverse the lines.
 */
class ArabicShaper
{
    /** letter => code point of its isolated form, and how many forms it has (4 joins both sides, 2 only the previous one) */
    private const FORMS = [
        'ء' => [0xFE80, 1], 'آ' => [0xFE81, 2], 'أ' => [0xFE83, 2], 'ؤ' => [0xFE85, 2], 'إ' => [0xFE87, 2],
        'ئ' => [0xFE89, 4], 'ا' => [0xFE8D, 2], 'ب' => [0xFE8F, 4], 'ة' => [0xFE93, 2], 'ت' => [0xFE95, 4],
        'ث' => [0xFE99, 4], 'ج' => [0xFE9D, 4], 'ح' => [0xFEA1, 4], 'خ' => [0xFEA5, 4], 'د' => [0xFEA9, 2],
        'ذ' => [0xFEAB, 2], 'ر' => [0xFEAD, 2], 'ز' => [0xFEAF, 2], 'س' => [0xFEB1, 4], 'ش' => [0xFEB5, 4],
        'ص' => [0xFEB9, 4], 'ض' => [0xFEBD, 4], 'ط' => [0xFEC1, 4], 'ظ' => [0xFEC5, 4], 'ع' => [0xFEC9, 4],
        'غ' => [0xFECD, 4], 'ف' => [0xFED1, 4], 'ق' => [0xFED5, 4], 'ك' => [0xFED9, 4], 'ل' => [0xFEDD, 4],
        'م' => [0xFEE1, 4], 'ن' => [0xFEE5, 4], 'ه' => [0xFEE9, 4], 'و' => [0xFEED, 2], 'ى' => [0xFEEF, 2],
        'ي' => [0xFEF1, 4],
    ];

    /** lam followed by one of these is written as a single sign */
    private const LAM_ALEF = ['آ' => 0xFEF5, 'أ' => 0xFEF7, 'إ' => 0xFEF9, 'ا' => 0xFEFB];

    public static function visual(string $line): string
    {
        if (! preg_match('/\p{Arabic}/u', $line)) {
            return $line;
        }

        // Vowel marks are not used on forms and would break the joins.
        $chars = mb_str_split(preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', $line));
        $out = [];
        for ($i = 0, $n = count($chars); $i < $n; $i++) {
            $c = $chars[$i];
            if (! isset(self::FORMS[$c])) {
                $out[] = $c;

                continue;
            }
            $before = $i > 0 && (self::FORMS[$chars[$i - 1]][1] ?? 0) === 4;
            $next = $chars[$i + 1] ?? '';
            if ($c === 'ل' && isset(self::LAM_ALEF[$next])) {
                $out[] = mb_chr(self::LAM_ALEF[$next] + ($before ? 1 : 0));
                $i++;

                continue;
            }
            [$base, $forms] = self::FORMS[$c];
            $before = $before && $forms > 1;
            $after = $forms === 4 && (self::FORMS[$next][1] ?? 0) > 1;
            // Unicode order: isolated, final, initial, medial.
            $out[] = mb_chr($base + ($before ? 1 : 0) + ($after ? 2 : 0));
        }

        $reversed = implode('', array_reverse($out));

        // Figures and Latin words keep reading left to right.
        return preg_replace_callback('/[0-9A-Za-zÀ-ÿ][0-9A-Za-zÀ-ÿ.,\/\-]*/u',
            fn ($m) => implode('', array_reverse(mb_str_split($m[0]))), $reversed);
    }
}
