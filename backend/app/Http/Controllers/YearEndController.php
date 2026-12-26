<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Models\CompanyProfile;
use App\Services\FinancialStatementService;
use App\Services\Liasse\FinancialNotesService;
use App\Services\Liasse\LiasseSchema;
use App\Services\Liasse\LiasseService;
use App\Support\PrintPdf as Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use ZipArchive;

/** Year-end filings: NCT income statement, notes, liasse fiscale, RNE pack. */
class YearEndController extends Controller
{
    private function year(Request $request): int
    {
        return (int) ($request->validate(['year' => ['sometimes', 'integer', 'min:2000', 'max:2100']])['year'] ?? now()->year - 1);
    }

    /** Income statement rows (reference model) from the F6003 lines: N and N-1 in TND. */
    private static function incomeRows(array $f3): array
    {
        $schema = LiasseSchema::load('F6003');
        $totals = array_flip(array_column($schema->sums, 'target'));
        $rows = [];
        for ($i = 1; $i <= 89; $i++) {
            $code = sprintf('F6003%04d', $i);
            $n = LiasseService::toTnd($f3[$code] ?? 0);
            $p = LiasseService::toTnd($f3[sprintf('F6003%04d', $i + 89)] ?? 0);
            $total = isset($totals[$code]);
            if ($total || abs($n) > 0.0004 || abs($p) > 0.0004) {
                $rows[] = ['code' => $code, 'label' => preg_replace('/\s*\(Net Exercice\)\s*$/u', '', $schema->lines[$code]['label']),
                    'n' => $n, 'p' => $p, 'total' => $total];
            }
        }

        return $rows;
    }

    public function show(Request $request)
    {
        $year = $this->year($request);
        $data = LiasseService::compute($year);
        $files = [];
        $error = null;
        try {
            $built = LiasseService::build($year);
            foreach (LiasseService::FORMS as $form => $meta) {
                $name = LiasseService::filename($form, $year);
                $files[] = ['form' => $form, 'label' => $meta['label'], 'filename' => $name, 'errors' => $built['errors'][$name] ?? []];
            }
        } catch (InvalidTransition $e) {
            $error = $e->getMessage();
        }
        $f1 = $data['forms']['F6001'];
        $f2 = $data['forms']['F6002'];
        $f4 = $data['forms']['F6004'];

        return response()->json([
            'year' => $year, 'start' => $data['start'], 'end' => $data['end'], 'unit' => $data['unit'],
            'income_statement' => self::incomeRows($data['forms']['F6003']),
            'checks' => [
                'total_assets' => LiasseService::toTnd($f1['F60012068']),
                'total_liabilities' => LiasseService::toTnd($f2['F60020053']),
                'cash_change' => LiasseService::toTnd($f4['F60040025']),
                'cash_other' => LiasseService::toTnd($f4['F60040010']),
            ],
            'unmapped' => $data['unmapped'],
            'files' => $files,
            'liasse_error' => $error,
            // The only refusal at this stage: the 13-character matricule fiscal is incomplete.
            'liasse_error_code' => $error ? 'matricule' : null,
            'deadlines' => [
                'rne' => Carbon::parse($data['end'])->addMonthsNoOverflow(7)->endOfMonth()->toDateString(),
            ],
        ]);
    }

    public function incomeStatementPdf(Request $request)
    {
        $year = $this->year($request);
        $data = LiasseService::compute($year);

        return Pdf::loadView('reports.income-statement-nct', ['company' => CompanyProfile::current(), 'd' => [
            'year' => $year, 'start' => $data['start'], 'end' => $data['end'], 'rows' => self::incomeRows($data['forms']['F6003']),
        ]])->setPaper('a4')->download("etat-de-resultat-{$year}.pdf");
    }

    public function notes(Request $request)
    {
        return response()->json(FinancialNotesService::compute($this->year($request)));
    }

    public function saveNote(Request $request)
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'key' => ['required', 'in:'.implode(',', array_keys(FinancialNotesService::TEXTS))],
            'body' => ['present', 'nullable', 'string', 'max:20000'],
        ]);
        FinancialNotesService::saveText((int) $data['year'], $data['key'], (string) ($data['body'] ?? ''), $request->user());

        return response()->json(FinancialNotesService::compute((int) $data['year']));
    }

    public function notesPdf(Request $request)
    {
        $year = $this->year($request);

        return Pdf::loadView('reports.financial-notes', ['company' => CompanyProfile::current(), 'd' => FinancialNotesService::compute($year)])
            ->setPaper('a4')->download("notes-etats-financiers-{$year}.pdf");
    }

    /** The liasse fiscale files (zip), to upload on TEJ. */
    public function liasse(Request $request)
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'nature' => ['sometimes', 'in:P,D'],
            'act' => ['sometimes', 'integer', 'in:0,1,2'],
        ]);
        try {
            $path = LiasseService::zip((int) $data['year'], $data['nature'] ?? 'D', (int) ($data['act'] ?? 0));
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }

        return response()->download($path, "liasse-fiscale-{$data['year']}.zip", ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /** The financial statements as PDFs (bilan, résultat, flux, notes), for the RNE filing. */
    public function pack(Request $request)
    {
        $year = $this->year($request);
        $data = LiasseService::compute($year);
        $company = CompanyProfile::current();
        $pdfs = [
            "1-bilan-{$year}.pdf" => Pdf::loadView('reports.balance-sheet', ['d' => FinancialStatementService::balanceSheet($data['end']), 'company' => $company]),
            "2-etat-de-resultat-{$year}.pdf" => Pdf::loadView('reports.income-statement-nct', ['company' => $company, 'd' => [
                'year' => $year, 'start' => $data['start'], 'end' => $data['end'], 'rows' => self::incomeRows($data['forms']['F6003']),
            ]]),
            "3-flux-de-tresorerie-{$year}.pdf" => Pdf::loadView('reports.cash-flow', ['d' => FinancialStatementService::cashFlow($data['start'], $data['end']), 'company' => $company]),
            "4-notes-{$year}.pdf" => Pdf::loadView('reports.financial-notes', ['d' => FinancialNotesService::compute($year), 'company' => $company]),
        ];
        $path = tempnam(sys_get_temp_dir(), 'efin');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($pdfs as $name => $pdf) {
            $zip->addFromString($name, $pdf->setPaper('a4')->output());
        }
        $zip->close();

        return response()->download($path, "etats-financiers-{$year}.zip", ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }
}
