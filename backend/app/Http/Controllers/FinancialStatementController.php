<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Exceptions\UnbalancedEntry;
use App\Models\CompanyProfile;
use App\Models\FiscalYear;
use App\Services\FinancialStatementService as FS;
use App\Services\LetteringService;
use App\Services\YearEndService;
use App\Support\PrintPdf as Pdf;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** États financiers, grand livre, journaux, lettrage, affectation du résultat. */
class FinancialStatementController extends Controller
{
    private function period(Request $request): array
    {
        $d = $request->validate(['from' => ['sometimes', 'date'], 'to' => ['sometimes', 'date']]);

        return [$d['from'] ?? now()->startOfYear()->toDateString(), $d['to'] ?? now()->toDateString()];
    }

    private function pdf(string $view, array $data, string $name)
    {
        return Pdf::loadView($view, $data + ['company' => CompanyProfile::current()])->setPaper('a4')->download($name);
    }

    private static function csv(array $rows, array $header, string $name)
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $header, ';');
        foreach ($rows as $r) {
            fputcsv($out, $r, ';');
        }
        rewind($out);

        return response(stream_get_contents($out), 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => "attachment; filename=\"{$name}\""]);
    }

    public function balanceSheet(Request $request)
    {
        $asOf = $request->validate(['as_of' => ['sometimes', 'date']])['as_of'] ?? now()->toDateString();
        $data = FS::balanceSheet($asOf);

        return $request->query('export') === 'pdf' ? $this->pdf('reports.balance-sheet', ['d' => $data], "bilan-{$asOf}.pdf") : response()->json($data);
    }

    public function cashFlow(Request $request)
    {
        [$from, $to] = $this->period($request);
        $data = FS::cashFlow($from, $to);

        return $request->query('export') === 'pdf' ? $this->pdf('reports.cash-flow', ['d' => $data], "flux-tresorerie-{$from}-{$to}.pdf") : response()->json($data);
    }

    public function generalLedger(Request $request)
    {
        [$from, $to] = $this->period($request);
        $f = $request->validate([
            'account' => ['sometimes', 'nullable', 'string', 'max:10'],
            'partner_type' => ['sometimes', 'nullable', Rule::in(['customer', 'supplier'])],
            'partner_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        $data = FS::generalLedger($from, $to, $f['account'] ?? null, $f['partner_type'] ?? null, isset($f['partner_id']) ? (int) $f['partner_id'] : null);
        $export = $request->query('export');
        if ($export === 'pdf') {
            return $this->pdf('reports.general-ledger', ['d' => $data], "grand-livre-{$from}-{$to}.pdf");
        }
        if ($export === 'csv') {
            $rows = [];
            foreach ($data['accounts'] as $a) {
                $rows[] = [$a['code'], $a['name'], $from, '', 'Solde à nouveau', '', '', number_format($a['opening'], 3, '.', ''), ''];
                foreach ($a['lines'] as $l) {
                    $rows[] = [$a['code'], $a['name'], $l['date'], $l['number'], $l['label'], number_format($l['debit'], 3, '.', ''),
                        number_format($l['credit'], 3, '.', ''), number_format($l['balance'], 3, '.', ''), $l['lettering']];
                }
            }

            return self::csv($rows, ['Compte', 'Intitulé', 'Date', 'Pièce', 'Libellé', 'Débit', 'Crédit', 'Solde', 'Lettrage'], "grand-livre-{$from}-{$to}.csv");
        }

        return response()->json($data);
    }

    public function journals(Request $request)
    {
        [$from, $to] = $this->period($request);
        $journal = $request->validate(['journal' => ['sometimes', 'nullable', 'string', 'max:10']])['journal'] ?? null;
        $data = FS::journals($from, $to, $journal);
        $export = $request->query('export');
        if ($export === 'pdf') {
            return $this->pdf('reports.journals', ['d' => $data], "journaux-{$from}-{$to}.pdf");
        }
        if ($export === 'csv') {
            $rows = [];
            foreach ($data['journals'] as $j) {
                foreach ($j['entries'] as $e) {
                    foreach ($e['lines'] as $l) {
                        $rows[] = [$j['code'], $e['date'], $e['number'], $l['account'], $l['label'] ?: $e['memo'],
                            number_format($l['debit'], 3, '.', ''), number_format($l['credit'], 3, '.', '')];
                    }
                }
            }

            return self::csv($rows, ['Journal', 'Date', 'Pièce', 'Compte', 'Libellé', 'Débit', 'Crédit'], "journaux-{$from}-{$to}.csv");
        }

        return response()->json($data);
    }

    // ---------------- lettrage
    public function letteringPartners()
    {
        return response()->json(['results' => LetteringService::partners()]);
    }

    public function letteringLines(Request $request, string $type, int $id)
    {
        abort_unless(in_array($type, ['customer', 'supplier'], true), 404);

        return response()->json(['results' => LetteringService::lines($type, $id, ! $request->boolean('all'))]);
    }

    public function letter(Request $request)
    {
        $data = $request->validate(['line_ids' => ['required', 'array', 'min:2'], 'line_ids.*' => ['integer']]);

        return $this->run(fn () => ['lettering' => LetteringService::letter($data['line_ids'])]);
    }

    public function autoLetter(string $type, int $id)
    {
        abort_unless(in_array($type, ['customer', 'supplier'], true), 404);

        return $this->run(fn () => ['matches' => LetteringService::auto($type, $id)]);
    }

    public function unletter(string $type, int $id, string $code)
    {
        return response()->json(['cleared' => LetteringService::unletter($type, $id, $code)]);
    }

    // ---------------- affectation du résultat
    public function yearResult(FiscalYear $fiscalYear)
    {
        return response()->json($fiscalYear->toApi() + ['result' => YearEndService::closedResult($fiscalYear)]);
    }

    public function allocate(Request $request, FiscalYear $fiscalYear)
    {
        $d = $request->validate([
            'reserves' => ['required', 'numeric', 'min:0'],
            'dividends' => ['required', 'numeric', 'min:0'],
            'date' => ['required', 'date'],
        ]);

        return $this->run(fn () => YearEndService::allocate($fiscalYear, (float) $d['reserves'], (float) $d['dividends'], $d['date'], $request->user())->toApi());
    }

    private function run(callable $fn)
    {
        try {
            return response()->json($fn());
        } catch (InvalidTransition|UnbalancedEntry $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }
    }
}
