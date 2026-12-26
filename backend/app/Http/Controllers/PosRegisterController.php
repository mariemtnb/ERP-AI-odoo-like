<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStock;
use App\Exceptions\InvalidTransition;
use App\Models\CompanyProfile;
use App\Models\PosClosure;
use App\Models\PosIncident;
use App\Models\PosOrder;
use App\Models\PosTicket;
use App\Services\Pos\RegisterService;
use App\Services\PosService;
use App\Support\DrfPagination;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use App\Support\PrintPdf as Pdf;
use Illuminate\Http\Request;

/** Register journal: tickets, refunds, daily closings, breakdowns and control. */
class PosRegisterController extends Controller
{
    public function status()
    {
        return response()->json(RegisterService::status());
    }

    // ---------- tickets ----------

    public function tickets(Request $request)
    {
        $f = $request->validate([
            'date' => ['sometimes', 'nullable', 'date'],
            'operation' => ['sometimes', 'nullable', 'in:sale,refund,training'],
            'kind' => ['sometimes', 'nullable', 'in:normal,copy,proforma'],
        ]);
        $query = PosTicket::query()
            ->select('pos_tickets.*')
            ->selectRaw('exists(select 1 from pos_ticket_prints p where p.ticket_id = pos_tickets.id) as printed')
            // A cashier sees their own tickets; managers see all.
            ->when(! $this->manages($request), fn ($q) => $q->where('user_id', $request->user()->id))
            ->when($f['date'] ?? null, fn ($q, $d) => $q->where('issued_at', '>=', RegisterService::dayStart($d))->where('issued_at', '<', RegisterService::dayStart($d, 1)))
            ->when($f['operation'] ?? null, fn ($q, $o) => $q->where('operation', $o))
            ->when($f['kind'] ?? null, fn ($q, $k) => $q->where('kind', $k))
            ->orderByDesc('seq');

        return response()->json(DrfPagination::paginate($query, $request, fn (PosTicket $t) => $t->toApi()));
    }

    public function printTicket(Request $request, PosTicket $ticket)
    {
        abort_unless($this->manages($request) || $ticket->user_id === $request->user()->id, 403);
        $c = $ticket->content();
        $qr = empty($c['fiscal']['qr']) ? null : 'data:image/svg+xml;base64,'.base64_encode(
            (new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd)))->writeString($c['fiscal']['qr']));
        // 80 mm roll: the page is as long as the ticket.
        $height = 250 + array_sum(array_map(fn ($l) => 6 + 11 * (int) ceil(max(1, mb_strlen($l['name'])) / 16), $c['lines']))
            + 14 * (count($c['taxes']) + count($c['payments'])) + ($qr ? 140 : 0) + ($c['kind'] === 'normal' ? 0 : 60)
            + ($c['operation'] === 'sale' ? 0 : 60) + ($c['customer'] || $c['reason'] ? 40 : 0);
        $pdf = Pdf::loadView('reports.pos-ticket', ['ticket' => $ticket, 'c' => $c, 'qr' => $qr])
            ->setPaper([0, 0, 226.77, $height])->output();
        try {
            RegisterService::markPrinted($ticket, $request->user());
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }

        return response($pdf, 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"ticket-{$ticket->number()}.pdf\""]);
    }

    public function copy(Request $request, PosTicket $ticket)
    {
        abort_unless($this->manages($request) || $ticket->user_id === $request->user()->id, 403);
        try {
            return response()->json(RegisterService::copy($ticket, $request->user())->toApi(), 201);
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }
    }

    public function refund(Request $request, PosOrder $order)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:200'],
            'method' => ['required', 'in:cash,card,cheque'],
            'lines' => ['sometimes', 'array', 'min:1'],
            'lines.*.line' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
        ]);
        try {
            $refund = PosService::refund($order, $data['lines'] ?? null, $data['method'], $data['reason'], $request->user());
        } catch (InvalidTransition|InsufficientStock $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }

        return response()->json($refund->toApi() + ['ticket' => $refund->ticket?->toApi()], 201);
    }

    // ---------- closings ----------

    public function closures(Request $request)
    {
        return response()->json(DrfPagination::paginate(PosClosure::orderByDesc('seq'), $request, fn (PosClosure $c) => $c->toApi()));
    }

    public function close(Request $request)
    {
        $made = RegisterService::close($request->user());
        if ($made->isEmpty()) {
            return response()->json(['detail' => 'No ticket has been issued since the last closing.'], 409);
        }

        return response()->json(['results' => $made->map(fn ($c) => $c->toApi())->all()], 201);
    }

    public function closurePdf(PosClosure $closure)
    {
        return Pdf::loadView('reports.pos-closure', ['closure' => $closure, 'r' => $closure->content(), 'company' => CompanyProfile::current()])
            ->stream("cloture-{$closure->seq}.pdf");
    }

    // ---------- control ----------

    public function verify()
    {
        return response()->json(RegisterService::verify());
    }

    /** The whole journal, with the exact hashed text, for a tax inspector. */
    public function export(Request $request)
    {
        $f = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from']]);

        return response()->streamDownload(function () use ($f) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['numero', 'date', 'operation', 'type', 'total_ttc', 'empreinte_precedente', 'empreinte', 'contenu'], ';');
            foreach (PosTicket::where('issued_at', '>=', RegisterService::dayStart($f['from']))->where('issued_at', '<', RegisterService::dayStart($f['to'], 1))->lazyById(500, 'seq') as $t) {
                fputcsv($out, [$t->number(), $t->content()['issued_at'], $t->operation, $t->kind, $t->total, $t->prev_hash, $t->hash, $t->payload], ';');
            }
            fclose($out);
        }, "journal-caisse-{$f['from']}-{$f['to']}.csv", ['Content-Type' => 'text/csv; charset=utf-8']);
    }

    // ---------- breakdowns ----------

    public function incidents()
    {
        return response()->json(['results' => PosIncident::orderByDesc('started_at')->limit(100)->get()->map(fn ($i) => $i->toApi())->all()]);
    }

    public function storeIncident(Request $request)
    {
        $data = $request->validate([
            'started_at' => ['required', 'date', 'before_or_equal:now'],
            'description' => ['required', 'string', 'max:500'],
        ]);

        return response()->json(PosIncident::create($this->local($data) + ['created_by' => $request->user()->id])->toApi(), 201);
    }

    public function updateIncident(Request $request, PosIncident $incident)
    {
        $data = $request->validate([
            'ended_at' => ['sometimes', 'date', 'before_or_equal:now', 'after_or_equal:'.$incident->started_at->toDateTimeString()],
            'declared_at' => ['sometimes', 'date', 'before_or_equal:now'],
        ]);
        $incident->update($this->local($data));

        return response()->json($incident->toApi());
    }

    /** Browsers send times with their offset; columns hold the application's time. */
    private function local(array $data): array
    {
        foreach (['started_at', 'ended_at', 'declared_at'] as $k) {
            if (isset($data[$k])) {
                $data[$k] = \Carbon\Carbon::parse($data[$k])->setTimezone(config('app.timezone'));
            }
        }

        return $data;
    }

    private function manages(Request $request): bool
    {
        return in_array($request->user()->role, ['admin', 'manager', 'super_admin'], true);
    }
}
