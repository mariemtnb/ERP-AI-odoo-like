<?php

namespace App\Support;

/**
 * The language of a printed document: French, Arabic, or both on one page.
 * Chosen per print with ?print_lang=fr|ar|both. Labels are written in French in
 * the views and looked up in resources/print/ar.php; one without a translation
 * stays in French.
 */
class PrintLang
{
    public const CHOICES = ['fr', 'ar', 'both'];

    private static ?string $forced = null;

    private static ?array $dictionary = null;

    public static function current(): string
    {
        $asked = self::$forced ?? request()->query('print_lang');

        return in_array($asked, self::CHOICES, true) ? $asked : 'fr';
    }

    /** Run $fn with a fixed language, whatever the request says. */
    public static function using(string $lang, callable $fn): mixed
    {
        $before = self::$forced;
        self::$forced = $lang;
        try {
            return $fn();
        } finally {
            self::$forced = $before;
        }
    }

    public static function fr(): bool
    {
        return self::current() !== 'ar';
    }

    public static function ar(): bool
    {
        return self::current() !== 'fr';
    }

    public static function rtl(): bool
    {
        return self::current() === 'ar';
    }

    public static function dictionary(): array
    {
        return self::$dictionary ??= require resource_path('print/ar.php');
    }

    /** Plain text in the current language; {a}, {b}… are filled in order. */
    public static function text(?string $fr, mixed ...$args): string
    {
        return implode(' / ', self::versions((string) $fr, $args));
    }

    /** Same, escaped for HTML. */
    public static function html(?string $fr, mixed ...$args): string
    {
        $parts = array_map('e', self::versions((string) $fr, $args));
        if (count($parts) < 2) {
            return $parts[0];
        }

        // A whole sentence takes its own line.
        return $parts[0].(mb_strlen((string) $fr) > 70 ? '<br>' : ' / ').$parts[1];
    }

    /** For titles and column heads: the Arabic goes on its own line under the French. */
    public static function block(?string $fr, mixed ...$args): string
    {
        return implode('<br>', array_map('e', self::versions((string) $fr, $args)));
    }

    /** A longer text with line breaks: each language in its own paragraph, as HTML. */
    public static function paragraphs(?string $fr, mixed ...$args): string
    {
        $parts = array_map(fn ($s) => nl2br(e($s)), self::versions((string) $fr, $args));

        return $parts[0].(isset($parts[1]) ? '<div dir="rtl" style="text-align:right;margin-top:10px">'.$parts[1].'</div>' : '');
    }

    /** The chart created by the first version of the app names a few accounts in English. */
    public static function account(?string $name): string
    {
        return [
            'Cash' => 'Caisse', 'Accounts receivable' => 'Créances clients', 'Inventory' => 'Stocks',
            'Accounts payable' => 'Dettes fournisseurs', 'Owner equity' => "Capitaux propres de l'exploitant",
            'Sales revenue' => 'Ventes', 'Cost of goods sold' => 'Coût des marchandises vendues',
            'Operating expenses' => "Charges d'exploitation",
        ][$name] ?? (string) $name;
    }

    /** An amount in words. */
    public static function words(float $amount): string
    {
        return match (self::current()) {
            'ar' => ArabicAmount::dinars($amount),
            'both' => FrenchAmount::dinars($amount).' / '.ArabicAmount::dinars($amount),
            default => FrenchAmount::dinars($amount),
        };
    }

    /** @return list<string> */
    private static function versions(string $fr, array $args): array
    {
        $ar = self::dictionary()[$fr] ?? null;
        // Words passed as arguments (a kind, a month) are translated too.
        $fill = fn (string $s, bool $arabic) => strtr($s, collect($args)->mapWithKeys(fn ($v, $i) => [
            '{'.chr(97 + $i).'}' => (string) ($arabic ? (self::dictionary()[(string) $v] ?? $v) : $v),
        ])->all());

        return match (true) {
            $ar === null, $ar === $fr => [$fill($fr, self::rtl())],
            self::current() === 'ar' => [$fill($ar, true)],
            // Marks around the Arabic keep its brackets, and the text after it, in the right order.
            self::current() === 'both' => [$fill($fr, false), "\u{200F}".$fill($ar, true)."\u{200F}\u{200E}"],
            default => [$fill($fr, false)],
        };
    }
}
