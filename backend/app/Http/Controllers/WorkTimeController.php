<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\Payslip;
use App\Models\SocialScheme;
use App\Models\WorkTimeEntry;
use App\Services\PayrollService;
use App\Services\WorkTimeService;
use App\Support\DrfPagination;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Hours, lateness and absences; social-security schemes; pay items (rubriques). */
class WorkTimeController extends Controller
{
    // ---------------- hours and absences ----------------

    public function index(Request $request)
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $query = WorkTimeEntry::with('employee')->orderByDesc('work_date')->orderByDesc('id')
            ->when($request->query('employee'), fn ($q, $e) => $q->where('employee_id', $e))
            ->when($request->query('kind'), fn ($q, $k) => $q->where('kind', $k))
            ->when($request->query('justified') !== null, fn ($q) => $q->where('justified', $request->boolean('justified')))
            ->when($request->query('month'), function ($q, $m) {
                $from = Carbon::parse("{$m}-01");
                $q->whereDate('work_date', '<=', $from->copy()->endOfMonth()->toDateString())
                    ->where(fn ($w) => $w->whereDate('work_date', '>=', $from->toDateString())->orWhereDate('end_date', '>=', $from->toDateString()));
            });

        return response()->json(DrfPagination::paginate($query, $request, fn (WorkTimeEntry $e) => $e->toApi()));
    }

    public function summary(Request $request)
    {
        $d = $request->validate(['month' => ['required', 'date_format:Y-m'], 'employee' => ['nullable', 'integer']]);

        return response()->json(WorkTimeService::summary("{$d['month']}-01", isset($d['employee']) ? (int) $d['employee'] : null));
    }

    public function suggestRate(Request $request)
    {
        $d = $request->validate(['date' => ['required', 'date']]);

        return response()->json(['rate_code' => WorkTimeService::suggestRate($d['date'])]);
    }

    public function store(Request $request)
    {
        $d = $this->entryData($request);

        return $this->run(fn () => WorkTimeService::record(Employee::findOrFail($d['employee']), $d, $request->user())->load('employee')->toApi(), 201);
    }

    public function update(Request $request, WorkTimeEntry $entry)
    {
        $d = $this->entryData($request);

        return $this->run(fn () => WorkTimeService::record(Employee::findOrFail($d['employee']), $d, $request->user(), $entry)->load('employee')->toApi());
    }

    public function destroy(WorkTimeEntry $entry)
    {
        return $this->run(function () use ($entry) {
            WorkTimeService::remove($entry);

            return null;
        }, 204);
    }

    private function entryData(Request $request): array
    {
        return $request->validate([
            'employee' => ['required', 'integer', 'exists:employees,id'],
            'kind' => ['required', Rule::in(WorkTimeEntry::KINDS)],
            'work_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date'],
            'hours' => ['nullable', 'numeric', 'min:0'],
            'days' => ['nullable', 'numeric', 'min:0', 'max:366'],
            'rate_code' => ['nullable', 'string', 'max:20'],
            'absence_type' => ['nullable', 'string', 'max:20'],
            'justified' => ['sometimes', 'boolean'],
            'certificate_ref' => ['nullable', 'string', 'max:120'],
            'certificate_date' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
    }

    // ---------------- social cover ----------------

    public function schemes()
    {
        return response()->json(SocialScheme::orderByDesc('fund')->orderBy('id')->get()->map(fn ($s) => $s->toApi())->all());
    }

    public function storeScheme(Request $request)
    {
        $d = $this->schemeData($request);

        return response()->json(SocialScheme::create($d + ['code' => 'custom_'.bin2hex(random_bytes(6))])->refresh()->toApi(), 201);
    }

    public function updateScheme(Request $request, SocialScheme $scheme)
    {
        $d = $this->schemeData($request);
        // The general CNSS rates live in the payroll settings, in one place.
        if (! $scheme->components && $scheme->code === 'cnss_rsna') {
            unset($d['components'], $d['base_mode'], $d['fixed_base'], $d['fund']);
        }
        $scheme->update($d);

        return response()->json($scheme->refresh()->toApi());
    }

    private function schemeData(Request $request): array
    {
        $d = $request->validate([
            'fund' => ['required', Rule::in(SocialScheme::FUNDS)],
            'name' => ['required', 'string', 'max:150'],
            'category' => ['nullable', 'string', 'max:60'],
            'base_mode' => ['required', Rule::in(['salary', 'fixed'])],
            'fixed_base' => ['nullable', 'required_if:base_mode,fixed', 'numeric', 'min:0'],
            'components' => ['required', 'array', 'min:1', 'max:10'],
            'components.*.label' => ['required', 'string', 'max:80'],
            'components.*.employee_rate' => ['required', 'numeric', 'between:0,100'],
            'components.*.employer_rate' => ['required', 'numeric', 'between:0,100'],
            'components.*.base' => ['required', Rule::in(['gross', 'permanent'])],
            'to_confirm' => ['sometimes', 'boolean'],
            'source' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $d['category'] ??= '';
        $d['source'] ??= '';

        return $d;
    }

    // ---------------- pay items ----------------

    public function items()
    {
        return response()->json(PayrollItem::orderBy('id')->get()->map(fn ($i) => $i->toApi())->all());
    }

    public function storeItem(Request $request)
    {
        return response()->json(PayrollItem::create($this->itemData($request))->refresh()->toApi(), 201);
    }

    public function updateItem(Request $request, PayrollItem $item)
    {
        $item->update($this->itemData($request, $item));

        return response()->json($item->refresh()->toApi());
    }

    private function itemData(Request $request, ?PayrollItem $item = null): array
    {
        $d = $request->validate([
            'code' => ['required', 'string', 'max:30', Rule::unique('payroll_items', 'code')->ignore($item?->id)],
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::in(['earning', 'deduction'])],
            'calc' => ['required', Rule::in(PayrollItem::CALCS)],
            'default_value' => ['required', 'numeric', 'min:0'],
            'social' => ['required', 'boolean'],
            'permanent' => ['required', 'boolean'],
            'taxable' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'one_off' => ['sometimes', 'boolean'],
        ]);
        $d['note'] ??= '';

        return $d;
    }

    public function addItem(Request $request, Payslip $payslip)
    {
        $d = $request->validate([
            'item' => ['required', 'integer', 'exists:payroll_items,id'],
            'value' => ['nullable', 'numeric', 'min:0'],
            'score' => ['nullable', 'numeric', 'between:0,200'],
        ]);

        return $this->run(fn () => PayrollService::addItem($payslip->load('run'), PayrollItem::findOrFail($d['item']),
            isset($d['value']) ? (float) $d['value'] : null, (float) ($d['score'] ?? 100))->load('lines')->toApi(withLines: true));
    }

    // ---------------- simulator ----------------

    public function simulate(Request $request)
    {
        return response()->json(PayrollService::simulate($request->validate([
            'base_salary' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'bonus' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'absence' => ['nullable', 'numeric', 'min:0'],
            'social_fund' => ['nullable', 'in:cnss,cnrps,none'],
            'social_scheme_id' => ['nullable', 'integer', 'exists:social_schemes,id'],
            'head_of_family' => ['sometimes', 'boolean'],
            'dependent_children' => ['sometimes', 'integer', 'between:0,20'],
        ])));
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
