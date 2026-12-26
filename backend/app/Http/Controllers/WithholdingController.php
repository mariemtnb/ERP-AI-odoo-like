<?php

namespace App\Http\Controllers;

use App\Models\CompanyProfile;
use App\Models\Payment;
use App\Models\WithholdingRate;
use App\Services\WithholdingService;
use App\Support\PrintPdf as Pdf;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Retenue à la source: rate table, yearly listing, certificates. */
class WithholdingController extends Controller
{
    public function rates()
    {
        return response()->json([
            'results' => WithholdingRate::orderBy('rate')->orderBy('code')->get()
                ->map(fn (WithholdingRate $r) => $r->toApi())->values()->all(),
        ]);
    }

    public function storeRate(Request $request)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', 'alpha_dash', 'unique:withholding_rates,code'],
            'label' => ['required', 'string', 'max:120'],
            'rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'threshold' => ['sometimes', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'declaration_line' => ['sometimes', 'nullable', 'string', 'max:10'],
            'tej_operation_code' => ['sometimes', 'nullable', 'string', 'regex:/^RS\d{1,2}_\d{6}$/'],
        ]);

        return response()->json(WithholdingRate::create($data)->toApi(), 201);
    }

    public function updateRate(Request $request, WithholdingRate $rate)
    {
        $rate->update($request->validate([
            'label' => ['sometimes', 'string', 'max:120'],
            'rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'threshold' => ['sometimes', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'declaration_line' => ['sometimes', 'nullable', 'string', 'max:10'],
            'tej_operation_code' => ['sometimes', 'nullable', 'string', 'regex:/^RS\d{1,2}_\d{6}$/'],
        ]));

        return response()->json($rate->toApi());
    }

    /** All retenues of a year: `direction=outbound` (withheld by us) or `inbound` (suffered). */
    public function index(Request $request)
    {
        [$year, $direction] = $this->filters($request);

        return response()->json(WithholdingService::listing($year, $direction));
    }

    /** Same listing as CSV, for the accountant / the annual declaration. */
    public function export(Request $request)
    {
        [$year, $direction] = $this->filters($request);
        $data = WithholdingService::listing($year, $direction);

        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel reads accents
        fputcsv($out, ['Date', 'Paiement', 'Certificat', 'Tiers', 'Matricule fiscal', 'Type', 'Taux %', 'Montant brut', 'Retenue', 'Montant net'], ';');
        foreach ($data['rows'] as $r) {
            fputcsv($out, [$r['date'], $r['payment_number'], $r['certificate_number'], $r['party_name'], $r['party_tax_id'],
                $r['code'], $r['rate'], number_format($r['gross'], 3, '.', ''), number_format($r['withholding'], 3, '.', ''),
                number_format($r['net'], 3, '.', '')], ';');
        }
        fputcsv($out, ['TOTAL', '', '', '', '', '', '', number_format($data['total_gross'], 3, '.', ''),
            number_format($data['total_withholding'], 3, '.', ''), ''], ';');
        rewind($out);
        $csv = stream_get_contents($out);

        $name = $direction === Payment::DIRECTION_OUT ? 'retenues-operees' : 'retenues-subies';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"{$name}-{$year}.csv\"",
        ]);
    }

    /** Certificat de retenue for a payment where we withheld tax. */
    public function certificate(Payment $payment)
    {
        if ($payment->direction !== Payment::DIRECTION_OUT || (float) $payment->withholding_amount <= 0) {
            return response()->json(['detail' => 'No retenue was withheld on this payment.'], 404);
        }
        $payment->load('supplier');
        $rate = $payment->withholding_code ? WithholdingRate::where('code', $payment->withholding_code)->first() : null;

        $pdf = Pdf::loadView('reports.withholding-certificate', [
            'payment' => $payment,
            'company' => CompanyProfile::current(),
            'rateLabel' => $rate?->label ?? 'Retenue à la source',
            'gross' => (float) $payment->amount + (float) $payment->withholding_amount,
        ]);

        return $pdf->download("{$payment->certificate_number}.pdf");
    }

    private function filters(Request $request): array
    {
        $data = $request->validate([
            'year' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
            'direction' => ['sometimes', Rule::in(Payment::DIRECTIONS)],
        ]);

        return [(int) ($data['year'] ?? now()->year), $data['direction'] ?? Payment::DIRECTION_OUT];
    }
}
