<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Models\Budget;
use App\Services\BudgetService;
use Carbon\Carbon;
use Illuminate\Http\Request;

/** Budgets by account and month, compared with the ledger. */
class BudgetController extends Controller
{
    public function index()
    {
        return response()->json(['results' => Budget::with('approver')->orderByDesc('starts_on')->orderByDesc('id')->get()->map->toApi()->values()->all()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after:starts_on'],
        ]);

        return $this->run(function () use ($data, $request) {
            if (Carbon::parse($data['ends_on'])->gte(Carbon::parse($data['starts_on'])->addMonthsNoOverflow(18))) {
                throw new InvalidTransition('A budget covers 18 months at most.');
            }

            return BudgetService::report(Budget::create($data + ['created_by' => $request->user()->id])->refresh());
        }, 201);
    }

    public function show(Request $request, Budget $budget)
    {
        $data = $request->validate(['as_of' => ['sometimes', 'nullable', 'date_format:Y-m-d']]);

        return response()->json(BudgetService::report($budget, $data['as_of'] ?? null));
    }

    public function update(Request $request, Budget $budget)
    {
        $data = $request->validate([
            'lines' => ['present', 'array', 'max:300'],
            'lines.*.account_id' => ['required', 'integer', 'distinct', 'exists:accounts,id'],
            'lines.*.amounts' => ['present', 'array'],
            'lines.*.amounts.*' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
        ]);

        return $this->run(fn () => BudgetService::report(BudgetService::saveLines($budget, $data['lines'])));
    }

    public function destroy(Budget $budget)
    {
        return $this->run(function () use ($budget) {
            BudgetService::assertDraft($budget);
            $budget->delete();

            return ['detail' => 'Deleted.'];
        });
    }

    /** Suggestion only: nothing is saved. */
    public function previousYear(Request $request, Budget $budget)
    {
        $data = $request->validate(['pct' => ['sometimes', 'numeric', 'min:-100', 'max:1000']]);

        return response()->json(['lines' => BudgetService::fromPreviousYear($budget, (float) ($data['pct'] ?? 0))]);
    }

    public function approve(Request $request, Budget $budget)
    {
        return $this->run(fn () => BudgetService::report(BudgetService::approve($budget, $request->user())));
    }

    public function reopen(Budget $budget)
    {
        return $this->run(fn () => BudgetService::report(BudgetService::reopen($budget)));
    }

    private function run(callable $fn, int $status = 200)
    {
        try {
            return response()->json($fn(), $status);
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }
    }
}
