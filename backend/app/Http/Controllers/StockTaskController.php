<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStock;
use App\Exceptions\InvalidTransition;
use App\Models\StockTask;
use App\Models\StockTaskLine;
use App\Services\StockRouteService;
use App\Support\DrfPagination;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The warehouse's to-do list: check, store, pick, pack, and what to do with rejects. */
class StockTaskController extends Controller
{
    public function index(Request $request)
    {
        $in = $request->validate([
            'status' => ['sometimes', Rule::in([StockTask::OPEN, StockTask::DONE, StockTask::CANCELLED])],
            'kind' => ['sometimes', Rule::in(StockTask::KINDS)],
        ]);
        $status = $in['status'] ?? StockTask::OPEN;
        $query = StockTask::with(StockTask::WITH)->where('status', $status)
            ->when($in['kind'] ?? null, fn ($q, $k) => $q->where('kind', $k));
        // The oldest work first; history the other way round.
        $status === StockTask::OPEN ? $query->orderBy('id') : $query->orderByDesc('done_at')->orderByDesc('id');

        return response()->json(DrfPagination::paginate($query, $request, fn (StockTask $t) => $t->toApi()) + [
            'counts' => (object) (StockTask::where('status', StockTask::OPEN)->groupBy('kind')->selectRaw('kind, COUNT(*) as n')->pluck('n', 'kind')->all()
                + ['reject' => $this->rejectQuery()->count()]),
        ]);
    }

    public function complete(Request $request, StockTask $task)
    {
        $data = $request->validate([
            'lines' => ['sometimes', 'array', 'min:1'],
            'lines.*.line' => ['required', 'integer', 'distinct'],
            'lines.*.done' => ['required', 'numeric', 'min:0'],
            'lines.*.rejected' => ['sometimes', 'numeric', 'min:0'],
            'lines.*.note' => ['sometimes', 'nullable', 'string', 'max:255'],
            'packages' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000'],
            'weight' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000'],
        ]);
        $entries = isset($data['lines']) ? collect($data['lines'])->keyBy('line')->all() : null;

        return $this->guard(fn () => StockRouteService::complete($task, $entries, $request->user(), $data['packages'] ?? null,
            isset($data['weight']) ? (float) $data['weight'] : null)->load(StockTask::WITH)->toApi());
    }

    public function rejects()
    {
        return response()->json(['results' => $this->rejectQuery()->with('product', 'task.purchaseOrder.supplier', 'task.warehouse')->orderBy('id')->get()
            ->map(fn (StockTaskLine $l) => $l->toApi() + ['source' => $l->task->source(), 'warehouse_name' => $l->task->warehouse?->name,
                'done_at' => $l->task->done_at?->toISOString()])->all()]);
    }

    public function settle(Request $request, StockTaskLine $line)
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['release', 'return', 'scrap'])],
            'quantity' => ['required', 'numeric', 'gt:0'],
        ]);

        return $this->guard(fn () => StockRouteService::settleReject($line, $data['action'], (float) $data['quantity'], $request->user())->toApi());
    }

    private function rejectQuery()
    {
        return StockTaskLine::whereColumn('rejected_qty', '>', 'settled_qty');
    }

    private function guard(callable $fn)
    {
        try {
            return response()->json($fn());
        } catch (InvalidTransition|InsufficientStock $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }
    }
}
