<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Exceptions\UnbalancedEntry;
use App\Models\Deferral;
use App\Models\DeliveryCutoff;
use App\Services\DeferralService;
use App\Services\DeliveryCutoffService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Prepaid expenses, deferred income, and undelivered sales at a closing date. */
class DeferralController extends Controller
{
    public function index()
    {
        return response()->json([
            'results' => Deferral::with('lines', 'account')->orderByDesc('id')->get()->map->toApi()->values()->all(),
            'cutoffs' => DeliveryCutoff::orderByDesc('cutoff_date')->orderByDesc('id')->get()->map->toApi()->values()->all(),
        ]);
    }

    private function terms(Request $request): array
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'recorded_on' => ['required', 'date_format:Y-m-d'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after:starts_on'],
            'method' => ['required', Rule::in(Deferral::METHODS)],
        ]);
        abort_if(strtotime($data['ends_on']) > strtotime($data['starts_on'].' +20 years'), 422, 'The period is longer than 20 years.');

        return $data;
    }

    public function preview(Request $request)
    {
        $t = $this->terms($request);

        return response()->json(['lines' => DeferralService::schedule((float) $t['amount'], $t['starts_on'], $t['ends_on'], $t['method'], $t['recorded_on'])]);
    }

    public function store(Request $request)
    {
        $data = $this->terms($request) + $request->validate([
            'kind' => ['required', Rule::in(Deferral::KINDS)],
            'label' => ['required', 'string', 'max:160'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:80'],
            'account_id' => ['required', 'integer', 'exists:accounts,id'],
        ]);
        $data['reference'] ??= '';

        return $this->run(fn () => DeferralService::create($data, $request->user())->toApi(), 201);
    }

    public function postDue(Request $request)
    {
        return response()->json(DeferralService::postDue(null, $request->user()));
    }

    public function stop(Request $request, Deferral $deferral)
    {
        $data = $request->validate(['date' => ['sometimes', 'nullable', 'date_format:Y-m-d']]);

        return $this->run(fn () => DeferralService::stop($deferral, $request->user(), $data['date'] ?? null)->toApi());
    }

    private function cutoffDate(Request $request): string
    {
        return $request->validate(['date' => ['required', 'date_format:Y-m-d']])['date'];
    }

    public function cutoffPreview(Request $request)
    {
        return response()->json(DeliveryCutoffService::preview($this->cutoffDate($request)));
    }

    public function cutoffStore(Request $request)
    {
        $date = $this->cutoffDate($request);

        return $this->run(fn () => DeliveryCutoffService::post($date, $request->user())->toApi(), 201);
    }

    public function cutoffCancel(Request $request, DeliveryCutoff $cutoff)
    {
        return $this->run(fn () => DeliveryCutoffService::cancel($cutoff, $request->user())->toApi());
    }

    private function run(callable $fn, int $status = 200)
    {
        try {
            return response()->json($fn(), $status);
        } catch (InvalidTransition|UnbalancedEntry $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }
    }
}
