<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\BankAccount;
use App\Models\CompanyProfile;
use App\Models\PaymentInstrument;
use App\Support\ArabicAmount;
use App\Support\ArabicShaper;
use App\Support\FrenchAmount;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Prints the variable parts of a cheque or traite onto the bank's own
 * pre-printed form. Positions are millimetres from the top left corner and
 * are saved per bank account, because forms differ from bank to bank.
 */
class InstrumentPrintService
{
    private const MM = 72 / 25.4;   // points per millimetre

    /** Starting positions only: to be adjusted on a real form. x, y, width, font size. */
    private const DEFAULTS = [
        'cheque' => [
            'width' => 175, 'height' => 80,
            'fields' => [
                'amount' => [130, 8, 40, 11],
                'words' => [20, 22, 145, 10],
                'beneficiary' => [20, 38, 110, 10],
                'place' => [95, 47, 35, 9],
                'issue_date' => [135, 47, 35, 9],
            ],
        ],
        'traite' => [
            'width' => 200, 'height' => 105,
            'fields' => [
                'due_date' => [15, 12, 35, 9],
                'place' => [60, 12, 35, 9],
                'issue_date' => [100, 12, 35, 9],
                'amount' => [150, 12, 40, 11],
                'beneficiary' => [40, 26, 110, 10],
                'words' => [15, 36, 170, 10],
                'drawee_rib' => [15, 54, 80, 10],
                'domiciliation' => [115, 54, 70, 9],
                'drawee_name' => [15, 66, 80, 10],
                'drawee_address' => [15, 73, 80, 8],
                'drawer_name' => [115, 66, 70, 10],
                'reference' => [15, 88, 60, 8],
            ],
        ],
    ];

    public static function fieldKeys(string $kind): array
    {
        return array_keys(self::DEFAULTS[$kind]['fields']);
    }

    /** The account's saved positions over the defaults. */
    public static function layout(?BankAccount $account, string $kind): array
    {
        $saved = $account?->print_layouts[$kind] ?? [];
        $layout = [
            'width' => (float) ($saved['width'] ?? self::DEFAULTS[$kind]['width']),
            'height' => (float) ($saved['height'] ?? self::DEFAULTS[$kind]['height']),
            'offset_x' => (float) ($saved['offset_x'] ?? 0),
            'offset_y' => (float) ($saved['offset_y'] ?? 0),
            'line_height' => (float) ($saved['line_height'] ?? 7),
            'fields' => [],
        ];
        foreach (self::DEFAULTS[$kind]['fields'] as $key => [$x, $y, $width, $size]) {
            $field = $saved['fields'][$key] ?? [];
            $layout['fields'][$key] = [
                'show' => (bool) ($field['show'] ?? true),
                'x' => (float) ($field['x'] ?? $x),
                'y' => (float) ($field['y'] ?? $y),
                'width' => (float) ($field['width'] ?? $width),
                'size' => (float) ($field['size'] ?? $size),
            ];
        }

        return $layout;
    }

    public static function instrument(PaymentInstrument $i, string $lang): \Barryvdh\DomPDF\PDF
    {
        $incoming = $i->isIncoming();
        if ($incoming && $i->kind === PaymentInstrument::KIND_CHEQUE) {
            throw new InvalidTransition("A customer's cheque is written by the customer: only your own cheques can be printed.");
        }
        if (in_array($i->status, [PaymentInstrument::STATUS_CANCELLED, PaymentInstrument::STATUS_BOUNCED], true)) {
            throw new InvalidTransition('A cancelled or returned instrument cannot be printed.');
        }

        $i->loadMissing(['customer', 'supplier', 'bankAccount.bank', 'draweeBank']);
        $company = CompanyProfile::current();
        $us = $company->legal_name ?: $company->trade_name;
        $them = $i->counterpartyLabel();
        // On a traite the drawee owes the money: the customer when it is ours to collect, us otherwise.
        $values = [
            'amount' => '#'.number_format((float) $i->amount, 3, ',', ' ').'#',
            'words' => self::words((float) $i->amount, $lang),
            'beneficiary' => $incoming ? $us : $them,
            'place' => $i->place_of_issue ?: $company->city,
            'issue_date' => $i->issue_date?->format('d/m/Y'),
            'due_date' => $i->due_date?->format('d/m/Y'),
            'drawee_rib' => self::spacedRib($incoming ? $i->drawee_rib : $i->bankAccount?->rib),
            'domiciliation' => $incoming
                ? $i->draweeBank?->name
                : trim(($i->bankAccount?->bank?->name ?? '').' '.($i->bankAccount?->branch ?? '')),
            'drawee_name' => $incoming ? $them : $us,
            'drawee_address' => $incoming ? $i->customer?->address : trim("{$company->address} {$company->postal_code} {$company->city}"),
            'drawer_name' => $incoming ? $us : $them,
            'reference' => $i->instrument_reference ?: $i->number,
        ];

        return self::pdf(self::layout($i->bankAccount ?? BankAccount::default(), $i->kind), $values, false);
    }

    /** Dummy values with a frame around each field, to line up with a real form on plain paper. */
    public static function test(BankAccount $account, string $kind, string $lang): \Barryvdh\DomPDF\PDF
    {
        $values = [
            'amount' => '#12 345,678#',
            'words' => self::words(12345.678, $lang),
            'beneficiary' => 'BENEFICIAIRE TEST', 'place' => 'Tunis',
            'issue_date' => '01/01/2027', 'due_date' => '31/03/2027',
            'drawee_rib' => self::spacedRib(str_repeat('0', 20)), 'domiciliation' => 'BANQUE - AGENCE',
            'drawee_name' => 'TIRE TEST', 'drawee_address' => 'Adresse du tiré', 'drawer_name' => 'TIREUR TEST', 'reference' => 'TEST',
        ];

        return self::pdf(self::layout($account, $kind), $values, true);
    }

    private static function words(float $amount, string $lang): string
    {
        return $lang === 'ar' ? ArabicAmount::dinars($amount) : mb_ucfirst(FrenchAmount::dinars($amount));
    }

    private static function spacedRib(?string $rib): string
    {
        $rib = preg_replace('/\D/', '', (string) $rib);

        return strlen($rib) === 20
            ? substr($rib, 0, 2).' '.substr($rib, 2, 3).' '.substr($rib, 5, 13).' '.substr($rib, 18)
            : $rib;
    }

    private static function pdf(array $layout, array $values, bool $frames): \Barryvdh\DomPDF\PDF
    {
        $items = [];
        foreach ($layout['fields'] as $key => $field) {
            $text = trim((string) ($values[$key] ?? ''));
            if (! $field['show'] || $text === '') {
                continue;
            }
            foreach (self::wrap($text, $field['width'], $field['size']) as $n => $line) {
                $items[] = [
                    'text' => ArabicShaper::visual($line),
                    'rtl' => (bool) preg_match('/\p{Arabic}/u', $line),
                    'x' => $field['x'] + $layout['offset_x'],
                    'y' => $field['y'] + $layout['offset_y'] + $n * $layout['line_height'],
                    'width' => $field['width'],
                    'size' => $field['size'],
                ];
            }
        }

        return Pdf::loadView('reports.instrument-print', ['items' => $items, 'frames' => $frames])
            ->setPaper([0, 0, $layout['width'] * self::MM, $layout['height'] * self::MM]);
    }

    /** Split on words so each line fits the field: an amount must never run off the form. @return string[] */
    private static function wrap(string $text, float $widthMm, float $size): array
    {
        $metrics = Pdf::loadHTML('')->getDomPDF()->getFontMetrics();
        $font = $metrics->getFont('DejaVu Sans', 'normal');
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/u', $text) as $word) {
            $try = $line === '' ? $word : "{$line} {$word}";
            if ($line !== '' && $metrics->getTextWidth(ArabicShaper::visual($try), $font, $size) > $widthMm * self::MM) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $try;
            }
        }
        $lines[] = $line;

        return $lines;
    }
}
