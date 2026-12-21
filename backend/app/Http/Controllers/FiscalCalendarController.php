<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Models\FiscalCertificate;
use App\Models\FiscalObligation;
use App\Models\FiscalObligationFiling;
use App\Services\FiscalCalendarService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Fiscal calendar, obligation rules, attestations. */
class FiscalCalendarController extends Controller
{
    /** Deadlines in a window (default: 3 months back to 3 months ahead). */
    public function index(Request $request)
    {
        $data = $request->validate(['from' => ['sometimes', 'date'], 'to' => ['sometimes', 'date']]);
        $from = Carbon::parse($data['from'] ?? now()->subMonths(3)->startOfMonth());
        $to = Carbon::parse($data['to'] ?? now()->addMonths(3)->endOfMonth());

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'today' => now()->toDateString(),
            'results' => FiscalCalendarService::occurrences($from, $to),
        ]);
    }

    public function markDone(Request $request, string $code, string $dueMonth)
    {
        $o = FiscalObligation::where('code', $code)->firstOrFail();
        $data = $request->validate([
            'done_at' => ['required', 'date'],
            'amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'penalties' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:60'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        try {
            FiscalCalendarService::markDone($o, $dueMonth, array_map(fn ($v) => $v ?? '', $data), $request->user());
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }

        return response()->json(['detail' => 'ok']);
    }

    public function undo(string $code, string $dueMonth)
    {
        $o = FiscalObligation::where('code', $code)->firstOrFail();
        FiscalObligationFiling::where('fiscal_obligation_id', $o->id)->where('due_month', $dueMonth)->delete();

        return response()->json(['detail' => 'ok']);
    }

    /** What paying `amount` due on `due_date` would cost in penalties on `paid_on`. */
    public function penalty(Request $request)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0'],
            'due_date' => ['required', 'date'],
            'paid_on' => ['sometimes', 'date'],
        ]);

        return response()->json(FiscalCalendarService::penalty(
            (float) $data['amount'], Carbon::parse($data['due_date']), isset($data['paid_on']) ? Carbon::parse($data['paid_on']) : null,
        ));
    }

    // ---------------- obligation rules (admin) ----------------

    public function obligations()
    {
        return response()->json(['results' => FiscalObligation::orderBy('id')->get()->map->toApi()->values()->all()]);
    }

    public function updateObligation(Request $request, FiscalObligation $obligation)
    {
        $obligation->update($request->validate([
            'label' => ['sometimes', 'string', 'max:150'],
            'months' => ['sometimes', 'array', 'min:1'],
            'months.*' => ['integer', 'min:1', 'max:12'],
            'day' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:31'],
            'alert_days' => ['sometimes', 'integer', 'min:0', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
        ]));

        return response()->json($obligation->toApi());
    }

    // ---------------- attestations ----------------

    public function certificates()
    {
        return response()->json(['results' => FiscalCertificate::orderByDesc('expires_at')->get()->map->toApi()->values()->all()]);
    }

    public function storeCertificate(Request $request)
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(FiscalCertificate::TYPES)],
            'label' => ['sometimes', 'nullable', 'string', 'max:120'],
            'number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'issued_at' => ['required', 'date'],
            'expires_at' => ['required', 'date', 'after_or_equal:issued_at'],
            'alert_days' => ['sometimes', 'integer', 'min:0', 'max:120'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:255'],
            'file' => ['sometimes', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'],
        ]);
        $path = $request->hasFile('file') ? $request->file('file')->store('fiscal-certificates', 'local') : '';
        unset($data['file']);
        $c = FiscalCertificate::create(array_map(fn ($v) => $v ?? '', $data) + ['file_path' => $path, 'created_by' => $request->user()->id]);

        return response()->json($c->toApi(), 201);
    }

    public function destroyCertificate(FiscalCertificate $certificate)
    {
        if ($certificate->file_path) {
            Storage::disk('local')->delete($certificate->file_path);
        }
        $certificate->delete();

        return response()->noContent();
    }

    public function downloadCertificate(FiscalCertificate $certificate)
    {
        if (! $certificate->file_path || ! Storage::disk('local')->exists($certificate->file_path)) {
            return response()->json(['detail' => 'No file attached.'], 404);
        }

        return Storage::disk('local')->download($certificate->file_path,
            "attestation-{$certificate->expires_at->format('Y-m-d')}.".pathinfo($certificate->file_path, PATHINFO_EXTENSION));
    }
}
