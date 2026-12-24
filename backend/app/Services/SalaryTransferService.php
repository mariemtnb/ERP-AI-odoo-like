<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\BankAccount;
use App\Models\CompanyProfile;
use App\Models\PayrollRun;
use App\Support\LegalValidation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Salary transfer file. Banks do not publish a common layout, so the file is
 * described per bank account by three templates (header, one line per
 * employee, footer) made of tokens:
 *
 *   {name}        the value as is
 *   {name:30}     cut or padded with spaces to 30 characters
 *   {amount_millimes:012}  padded with zeros on the left to 12
 *   {total:>15}   padded with spaces on the left to 15
 *   {date|dmY}    a date in the given format
 *
 * which covers both separated and fixed-width files.
 */
class SalaryTransferService
{
    public const LINE_TOKENS = ['seq', 'name', 'rib', 'bank_code', 'amount', 'amount_comma', 'amount_millimes', 'code', 'cin'];

    public const COMMON_TOKENS = ['company_name', 'company_rib', 'company_bank_code', 'date', 'label', 'reference', 'count', 'total', 'total_comma', 'total_millimes'];

    private const TOKEN = '/\{([a-z_]+)(?:\|([A-Za-z\/\-.]+))?(?::([0>]?)(\d{1,3}))?\}/';

    public const DEFAULT_FORMAT = [
        'extension' => 'csv',
        'encoding' => 'utf-8',
        'uppercase' => false,
        'header' => 'RIB;BENEFICIAIRE;MONTANT;MOTIF;REFERENCE',
        'line' => '{rib};{name};{amount};{label};{code}',
        'footer' => '',
    ];

    public static function format(BankAccount $account): array
    {
        return array_merge(self::DEFAULT_FORMAT, $account->transfer_format ?? []);
    }

    /** @return string[] what is wrong in a template */
    public static function templateErrors(array $format): array
    {
        $errors = [];
        foreach (['header' => self::COMMON_TOKENS, 'line' => [...self::LINE_TOKENS, ...self::COMMON_TOKENS], 'footer' => self::COMMON_TOKENS] as $part => $allowed) {
            $template = (string) ($format[$part] ?? '');
            preg_match_all(self::TOKEN, $template, $found);
            foreach (array_diff($found[1], $allowed) as $token) {
                $errors[] = "Unknown field {{$token}} in the {$part}.";
            }
            if (preg_match('/[{}]/', preg_replace(self::TOKEN, '', $template))) {
                $errors[] = "A field is not written correctly in the {$part}.";
            }
        }

        return array_values(array_unique($errors));
    }

    /** Who will be paid, and what stops the file from being made. */
    public static function preview(PayrollRun $run, BankAccount $account): array
    {
        if (! in_array($run->status, [PayrollRun::STATUS_APPROVED, PayrollRun::STATUS_PAID], true)) {
            throw new InvalidTransition('Approve the pay run first: its amounts can still change.');
        }

        $problems = [];
        if (! LegalValidation::isValidRib($account->rib)) {
            $problems[] = ['who' => $account->label, 'problem' => 'company_rib'];
        }

        $lines = [];
        foreach ($run->payslips()->with('employee')->get()->sortBy(fn ($p) => $p->employee?->code) as $slip) {
            $net = round((float) $slip->net_pay, 3);
            if ($net <= 0) {
                continue;
            }
            $rib = preg_replace('/[\s-]/', '', (string) $slip->employee?->rib);
            $problem = match (true) {
                $rib === '' => 'missing_rib',
                ! LegalValidation::isValidRib($rib) => 'invalid_rib',
                default => null,
            };
            $line = [
                'code' => (string) $slip->employee?->code,
                'name' => (string) $slip->employee?->fullName(),
                'cin' => (string) $slip->employee?->cin,
                'rib' => $rib,
                'amount' => $net,
                'problem' => $problem,
            ];
            if ($problem) {
                $problems[] = ['who' => $line['name'], 'problem' => $problem];
            }
            $lines[] = $line;
        }

        return [
            'lines' => $lines,
            'count' => count($lines),
            'total' => round(array_sum(array_column($lines, 'amount')), 3),
            'problems' => $problems,
        ];
    }

    /** Refuses to produce anything while a RIB is missing or wrong. */
    public static function assertReady(array $preview): void
    {
        if (! $preview['lines']) {
            throw new InvalidTransition('This pay run has nothing to transfer.');
        }
        if ($preview['problems']) {
            throw new InvalidTransition('Fix the RIB of: '.implode(', ', array_unique(array_column($preview['problems'], 'who'))).'.');
        }
    }

    /** @return array{name:string, content:string} */
    public static function file(PayrollRun $run, BankAccount $account, string $date, string $label): array
    {
        $preview = self::preview($run, $account);
        self::assertReady($preview);
        $format = self::format($account);
        $company = CompanyProfile::current();
        $rib = preg_replace('/\D/', '', $account->rib);

        $common = [
            'company_name' => $company->legal_name ?: $company->trade_name,
            'company_rib' => $rib,
            'company_bank_code' => substr($rib, 0, 2),
            'date' => Carbon::parse($date),
            'label' => $label,
            'reference' => $run->number,
            'count' => $preview['count'],
        ] + self::amounts('total', $preview['total']);

        $out = [];
        if ($format['header'] !== '') {
            $out[] = self::render($format['header'], $common, $format);
        }
        foreach ($preview['lines'] as $n => $line) {
            $out[] = self::render($format['line'], [
                'seq' => $n + 1,
                'name' => $line['name'],
                'rib' => $line['rib'],
                'bank_code' => substr($line['rib'], 0, 2),
                'code' => $line['code'],
                'cin' => $line['cin'],
            ] + self::amounts('amount', $line['amount']) + $common, $format);
        }
        if ($format['footer'] !== '') {
            $out[] = self::render($format['footer'], $common, $format);
        }

        $content = implode("\r\n", $out)."\r\n";
        $content = match ($format['encoding']) {
            'windows-1252' => mb_convert_encoding($content, 'Windows-1252', 'UTF-8'),
            default => $content,
        };

        return ['name' => "virement-{$run->number}.{$format['extension']}", 'content' => $content];
    }

    private static function amounts(string $key, float $amount): array
    {
        return [
            $key => number_format($amount, 3, '.', ''),
            "{$key}_comma" => number_format($amount, 3, ',', ''),
            "{$key}_millimes" => (string) (int) round($amount * 1000),
        ];
    }

    private static function render(string $template, array $values, array $format): string
    {
        return preg_replace_callback(self::TOKEN, function ($m) use ($values, $format) {
            $value = $values[$m[1]] ?? '';
            if ($value instanceof Carbon) {
                $value = $value->format(($m[2] ?? '') !== '' ? $m[2] : 'd/m/Y');
            } elseif (in_array($m[1], ['name', 'company_name', 'label', 'code', 'cin', 'reference'], true)) {
                // A separator inside a name would shift every following column,
                // and a leading = would run as a formula in Excel.
                $value = ltrim(trim(preg_replace('/[;,|"\s]+/u', ' ', (string) $value)), '=+-@');
                if ($format['encoding'] === 'ascii') {
                    $value = Str::ascii($value);
                }
                if ($format['uppercase']) {
                    $value = mb_strtoupper($value);
                }
            }
            $value = (string) $value;
            if (! isset($m[4])) {
                return $value;
            }

            $width = (int) $m[4];
            $exact = $m[3] !== '' || in_array($m[1], ['rib', 'company_rib', 'seq', 'count'], true) || str_starts_with($m[1], 'amount') || str_starts_with($m[1], 'total');
            if ($exact && mb_strlen($value) > $width) {
                // Cutting an amount or a RIB would pay the wrong sum or person.
                throw new InvalidTransition("The field {{$m[1]}} needs more than {$width} characters. Widen it in the file format.");
            }
            $value = mb_substr($value, 0, $width);
            $pad = str_repeat($m[3] === '0' ? '0' : ' ', $width - mb_strlen($value));

            return $m[3] === '' ? $value.$pad : $pad.$value;
        }, $template);
    }
}
