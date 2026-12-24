<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Reads a bank statement file (CSV, text or XLSX) into a grid of cells, and
 * turns the grid into statement lines using a column mapping. Every bank lays
 * its export out differently, so the mapping is guessed from the headers and
 * can be corrected and saved per bank account.
 */
class StatementFileService
{
    public const COLUMNS = ['date', 'value_date', 'label', 'reference', 'amount', 'debit', 'credit', 'balance'];

    public const DATE_FORMATS = ['auto', 'dmy', 'mdy', 'ymd'];

    private const MAX_ROWS = 20000;

    private const MAX_COLUMNS = 60;

    /** An .xlsx is a zip: refuse one that unpacks to something unreasonable. */
    private const MAX_XML_BYTES = 40 * 1024 * 1024;

    private const ALIASES = [
        'date' => ['date', 'date operation', "date d'operation", 'operation_date', 'date_operation', 'date op', 'date comptable', 'date ope'],
        'value_date' => ['date valeur', 'date de valeur', 'value date', 'value_date', 'date_valeur', 'valeur'],
        'label' => ['libelle', 'libelle operation', "libelle de l'operation", 'label', 'description', 'designation', 'operation', 'nature'],
        'reference' => ['reference', 'ref', 'piece', 'numero', 'n piece', 'reference operation'],
        'amount' => ['montant', 'amount', 'mouvement', 'montant (tnd)', 'montant tnd'],
        'debit' => ['debit', 'debits', 'montant debit', 'debit (tnd)', 'debit tnd'],
        'credit' => ['credit', 'credits', 'montant credit', 'credit (tnd)', 'credit tnd'],
        'balance' => ['solde', 'balance', 'running_balance', 'solde progressif'],
    ];

    // ---------------- file → grid ----------------

    /** @return array<int, string[]> */
    public static function grid(string $contents, string $extension): array
    {
        return match (strtolower($extension)) {
            'csv', 'txt' => self::csvGrid($contents),
            'xlsx' => self::xlsxGrid($contents),
            'xls' => throw new InvalidTransition('Old .xls files cannot be read. Open the file in Excel and save it as .xlsx or CSV.'),
            default => throw new InvalidTransition('Upload a CSV, text or .xlsx file.'),
        };
    }

    /** @return array<int, string[]> */
    public static function csvGrid(string $contents): array
    {
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents);
        if (! mb_check_encoding($contents, 'UTF-8')) {
            // What Excel and most bank portals write in French.
            $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');
        }
        $lines = array_values(array_filter(
            preg_split('/\r\n|\r|\n/', trim($contents)) ?: [],
            fn ($l) => trim($l) !== ''
        ));

        $sample = array_slice($lines, 0, 20);
        $delimiter = ',';
        foreach ([';', "\t", '|'] as $candidate) {
            if (substr_count(implode("\n", $sample), $candidate) >= max(1, count($sample))) {
                $delimiter = $candidate;
                break;
            }
        }

        return array_map(
            fn ($line) => array_map(fn ($c) => trim((string) $c), array_slice(str_getcsv($line, $delimiter, '"', '\\'), 0, self::MAX_COLUMNS)),
            array_slice($lines, 0, self::MAX_ROWS)
        );
    }

    /** First worksheet of an .xlsx, read directly: no spreadsheet library needed. @return array<int, string[]> */
    private static function xlsxGrid(string $contents): array
    {
        $path = tempnam(sys_get_temp_dir(), 'stmt');
        file_put_contents($path, $contents);
        $zip = new \ZipArchive;
        try {
            if ($zip->open($path) !== true) {
                throw new InvalidTransition('This .xlsx file cannot be opened.');
            }

            try {
                $strings = [];
                if ($shared = self::xml($zip, 'xl/sharedStrings.xml')) {
                    foreach ($shared->si as $si) {
                        $strings[] = self::text($si);
                    }
                }

                $sheet = self::xml($zip, self::firstSheetPath($zip));
                if (! $sheet) {
                    throw new InvalidTransition('This .xlsx file has no readable sheet.');
                }

                $grid = [];
                foreach ($sheet->sheetData->row as $row) {
                    $cells = [];
                    $next = 0;
                    foreach ($row->c as $c) {
                        $col = preg_match('/^([A-Z]+)/', (string) $c['r'], $m) ? self::columnIndex($m[1]) : $next;
                        $next = $col + 1;
                        if ($col >= self::MAX_COLUMNS) {
                            continue;
                        }
                        $type = (string) $c['t'];
                        $value = (string) $c->v;
                        $cells[$col] = trim(match (true) {
                            $type === 's' => $strings[(int) $value] ?? '',
                            $type === 'inlineStr' => self::text($c->is),
                            // Excel may store 1200.5 as 1.2005E3.
                            $type === '' && is_numeric($value) && stripos($value, 'e') !== false => number_format((float) $value, 3, '.', ''),
                            default => $value,
                        });
                    }
                    if (array_filter($cells, fn ($v) => $v !== '')) {
                        $grid[] = array_map(fn ($i) => $cells[$i] ?? '', range(0, max(array_keys($cells))));
                    }
                    if (count($grid) >= self::MAX_ROWS) {
                        break;
                    }
                }

                return $grid;
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($path);
        }
    }

    private static function firstSheetPath(\ZipArchive $zip): string
    {
        $workbook = self::xml($zip, 'xl/workbook.xml');
        $rels = self::xml($zip, 'xl/_rels/workbook.xml.rels');
        if ($workbook && $rels && isset($workbook->sheets->sheet[0])) {
            $id = (string) $workbook->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            foreach ($rels->Relationship as $rel) {
                if ((string) $rel['Id'] === $id) {
                    $target = (string) $rel['Target'];

                    return str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    private static function xml(\ZipArchive $zip, string $name): ?\SimpleXMLElement
    {
        $stat = $zip->statName($name);
        if ($stat === false) {
            return null;
        }
        if ($stat['size'] > self::MAX_XML_BYTES) {
            throw new InvalidTransition('This .xlsx file is too large.');
        }
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string((string) $zip->getFromName($name, self::MAX_XML_BYTES), \SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $xml === false ? null : $xml;
    }

    /** Plain or rich text of a shared or inline string. */
    private static function text(?\SimpleXMLElement $node): string
    {
        if (! $node) {
            return '';
        }
        $text = (string) $node->t;
        foreach ($node->r as $run) {
            $text .= (string) $run->t;
        }

        return $text;
    }

    private static function columnIndex(string $letters): int
    {
        $n = 0;
        foreach (str_split($letters) as $l) {
            $n = $n * 26 + ord($l) - 64;
        }

        return $n - 1;
    }

    // ---------------- mapping ----------------

    private static function normalise(string $header): string
    {
        return trim(preg_replace('/\s+/', ' ', str_replace(['°', '"'], ' ', strtolower(Str::ascii($header)))), " \t'.:");
    }

    /** Identifies a file layout, so a saved mapping is only reused on the same one. */
    public static function signature(array $row): string
    {
        return rtrim(implode('|', array_map(self::normalise(...), $row)), '|');
    }

    /** Best guess from the header names; columns stay null when nothing fits. */
    public static function guess(array $grid): array
    {
        $best = null;
        $bestFound = 0;
        foreach (array_slice($grid, 0, 25, true) as $index => $row) {
            $headers = array_map(self::normalise(...), $row);
            $columns = [];
            foreach (self::ALIASES as $key => $names) {
                $columns[$key] = null;
                foreach ($names as $name) {
                    $at = array_search($name, $headers, true);
                    if ($at !== false && ! in_array($at, $columns, true)) {
                        $columns[$key] = $at;
                        break;
                    }
                }
            }
            $found = count(array_filter($columns, fn ($c) => $c !== null));
            if ($found > $bestFound) {
                $bestFound = $found;
                $best = ['header_row' => $index, 'columns' => $columns];
            }
        }

        return ($best ?? ['header_row' => 0, 'columns' => array_fill_keys(self::COLUMNS, null)])
            + ['date_format' => 'auto', 'inverted' => false];
    }

    /** The saved mapping when this file has the same headers, else a guess. @return array{0:array,1:bool} */
    public static function resolve(array $grid, ?array $saved): array
    {
        if ($saved && ($saved['signature'] ?? '') !== '') {
            foreach (array_slice($grid, 0, 40, true) as $index => $row) {
                if (self::signature($row) === $saved['signature']) {
                    return [['header_row' => $index] + $saved, true];
                }
            }
        }

        return [self::guess($grid), false];
    }

    // ---------------- grid → lines ----------------

    /** @return array{rows: array<int, array<string,mixed>>, ignored: int} */
    public static function parse(array $grid, array $mapping): array
    {
        if (count($grid) < 2) {
            throw new InvalidTransition('The file has no data rows.');
        }
        $cols = $mapping['columns'] + array_fill_keys(self::COLUMNS, null);
        if ($cols['date'] === null) {
            throw new InvalidTransition('No date column found. Expected one of: date, date operation, operation_date.');
        }
        if ($cols['amount'] === null && $cols['debit'] === null && $cols['credit'] === null) {
            throw new InvalidTransition('No amount column found. Expected "montant"/"amount", or "debit" and "credit".');
        }

        $format = $mapping['date_format'] ?? 'auto';
        $sign = ($mapping['inverted'] ?? false) ? -1 : 1;
        $rows = [];
        $ignored = 0;
        foreach (array_slice($grid, (int) $mapping['header_row'] + 1) as $cells) {
            $get = fn (string $key) => $cols[$key] !== null ? trim((string) ($cells[$cols[$key]] ?? '')) : '';

            // Totals, opening balances and footers have no date or no amount.
            $date = self::date($get('date'), $format);
            $amount = $get('amount') !== ''
                ? $sign * ReconciliationService::parseAmount($get('amount'))
                : ReconciliationService::parseAmount($get('credit')) - abs(ReconciliationService::parseAmount($get('debit')));
            if (! $date || abs($amount) < 0.0005) {
                $ignored++;

                continue;
            }

            $rows[] = [
                'operation_date' => $date,
                'value_date' => self::date($get('value_date'), $format),
                'label' => mb_substr($get('label'), 0, 255),
                'reference' => mb_substr($get('reference'), 0, 80),
                'amount' => round($amount, 3),
                'running_balance' => $get('balance') !== '' ? ReconciliationService::parseAmount($get('balance')) : null,
            ];
        }

        if (! $rows) {
            throw new InvalidTransition('No usable rows found in the file.');
        }

        return ['rows' => $rows, 'ignored' => $ignored];
    }

    private static function date(string $value, string $format): ?string
    {
        // Excel stores dates as a number of days since 30/12/1899.
        if (preg_match('/^\d{5}(\.\d+)?$/', $value) && (int) $value > 20000 && (int) $value < 80000) {
            return Carbon::create(1899, 12, 30)->addDays((int) $value)->toDateString();
        }
        // Drop a time after the date.
        $value = preg_replace('/[T ]\d{1,2}:\d{2}.*$/', '', $value);

        $formats = [
            'dmy' => ['d/m/Y', 'd-m-Y', 'd.m.Y', 'd/m/y', 'dmY'],
            'mdy' => ['m/d/Y', 'm-d-Y', 'm.d.Y', 'm/d/y'],
            'ymd' => ['Y-m-d', 'Y/m/d', 'Ymd'],
        ][$format] ?? null;

        return ReconciliationService::parseDate($value, $formats);
    }
}
