<?php

namespace App\Http\Controllers;

use App\Services\CashPaymentService;
use Illuminate\Http\Request;

/** Cash payments from the limit (5 000 TND): fines on expenses, identity of clients. */
class CashPaymentController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate(['year' => ['sometimes', 'integer', 'min:2000', 'max:2100'], 'format' => ['sometimes', 'in:json,csv']]);
        $l = CashPaymentService::listing((int) ($data['year'] ?? now()->year));
        if (($data['format'] ?? 'json') !== 'csv') {
            return response()->json($l);
        }

        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        $n = fn ($v) => number_format((float) $v, 3, '.', '');
        fputcsv($out, ['Sens', 'Date', 'Pièce', 'Tiers', 'Identité', 'Montant espèces', 'Amende / pénalité'], ';');
        foreach ($l['suppliers'] as $r) {
            fputcsv($out, ['Fournisseur', $r['date'], $r['number'], $r['party'], '', $n($r['amount']), $n($r['fine'])], ';');
        }
        foreach ($l['customers'] as $r) {
            fputcsv($out, ['Client', $r['date'], $r['number'], $r['party'], $r['identity'], $n($r['amount']), $n($r['penalty'])], ';');
        }
        rewind($out);

        return response(stream_get_contents($out), 200, ['Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"especes-{$l['year']}.csv\""]);
    }
}
