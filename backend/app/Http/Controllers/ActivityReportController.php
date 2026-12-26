<?php

namespace App\Http\Controllers;

use App\Models\CompanyProfile;
use App\Services\ActivityReportService;
use App\Support\ActivityLabels;
use App\Support\PrintPdf;
use Illuminate\Http\Request;

/** Reports on customers, suppliers, staff, workshop, maintenance, remarks and supply, on screen, on paper or in a spreadsheet. */
class ActivityReportController extends Controller
{
    /** These describe today, not a period. */
    private const UNDATED = ['demand', 'tracking'];

    public function show(Request $request, string $kind)
    {
        abort_unless(in_array($kind, ActivityReportService::KINDS, true), 404);
        $dated = ! in_array($kind, self::UNDATED, true);
        $d = $request->validate([
            'from' => [$dated ? 'required' : 'nullable', 'date_format:Y-m-d'], 'to' => [$dated ? 'required' : 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'past' => ['sometimes', 'integer', 'in:3,6,12'], 'ahead' => ['sometimes', 'integer', 'between:1,6'], 'export' => ['sometimes', 'nullable', 'in:pdf,csv'],
        ]);
        $report = ActivityReportService::build($kind, $dated ? $d['from'] : null, $dated ? $d['to'] : null, $d);
        $name = "rapport-{$kind}".($dated ? "-{$d['from']}_{$d['to']}" : '-'.now('Africa/Tunis')->toDateString());

        return match ($d['export'] ?? null) {
            'pdf' => PrintPdf::loadView('reports.activity', ['d' => $report, 'company' => CompanyProfile::current()])
                ->setPaper(count($report['columns']) > 6 ? [0, 0, 841.89, 595.28] : 'a4')->numbered()->download("{$name}.pdf"),
            'csv' => $this->csv($report, $name),
            default => response()->json($report),
        };
    }

    public function production(Request $request)
    {
        return $this->show($request, 'production');
    }

    public function supply(Request $request, string $kind)
    {
        return $this->show($request, $kind);
    }

    private function csv(array $report, string $name)
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_map(fn ($c) => ActivityLabels::COLUMNS[$c['key']], $report['columns']), ';', '"', '');
        foreach ($report['rows'] as $r) {
            fputcsv($out, array_map(function ($c) use ($r) {
                $v = $r[$c['key']];
                if (is_int($v) || is_float($v)) {
                    return str_replace('.', ',', (string) $v);
                }
                $v = $v === null ? '' : ($c['type'] === 'date' ? $v : (ActivityLabels::WORDS[$c['type']][$v] ?? $v));

                // A name must never run as a formula in the spreadsheet.
                return preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'".$v : (string) $v;
            }, $report['columns']), ';', '"', '');
        }
        rewind($out);

        return response(stream_get_contents($out), 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => "attachment; filename=\"{$name}.csv\""]);
    }
}
