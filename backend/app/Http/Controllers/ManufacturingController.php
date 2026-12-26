<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStock;
use App\Exceptions\InvalidTransition;
use App\Models\BillOfMaterials;
use App\Models\BomComponent;
use App\Models\WorkOrder;
use App\Services\ManufacturingService;
use App\Support\DrfPagination;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ManufacturingController extends Controller
{
    // ---------- bills of materials ----------

    public function bomIndex()
    {
        $boms = BillOfMaterials::with(['product', 'components.component'])->orderBy('id')->get();

        return response()->json(['results' => $boms->map(fn (BillOfMaterials $b) => $b->toApi())->values()]);
    }

    public function bomShow(BillOfMaterials $bom)
    {
        return response()->json($bom->load(['product', 'components.component'])->toApi());
    }

    public function bomStore(Request $request)
    {
        $data = $this->bomData($request);
        $bom = DB::transaction(function () use ($data, $request) {
            $bom = BillOfMaterials::create($data['bom'] + ['created_by' => $request->user()->id]);
            $this->components($bom, $data['components']);

            return $bom;
        });

        return response()->json($bom->load(['product', 'components.component'])->toApi(), 201);
    }

    /** Orders under way keep their own steps; what they still consume follows the new list. */
    public function bomUpdate(Request $request, BillOfMaterials $bom)
    {
        $data = $this->bomData($request, $bom);
        DB::transaction(function () use ($data, $bom) {
            $bom->update($data['bom']);
            $bom->components()->delete();
            $this->components($bom, $data['components']);
        });

        return response()->json($bom->load(['product', 'components.component'])->toApi());
    }

    private function bomData(Request $request, ?BillOfMaterials $bom = null): array
    {
        $data = $request->validate(($bom ? [] : ['product' => ['required', 'integer', 'exists:products,id', 'unique:bills_of_materials,product_id']]) + [
            'output_quantity' => ['nullable', 'numeric', 'gt:0'],
            'is_active' => ['sometimes', 'boolean'],
            'labour_cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'overhead_cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'steps' => ['sometimes', 'nullable', 'array', 'max:40'],
            'steps.*.name' => ['required', 'string', 'max:120'],
            'steps.*.minutes' => ['nullable', 'numeric', 'min:0'],
            'components' => ['required', 'array', 'min:1'],
            'components.*.component' => ['required', 'integer', 'distinct', 'exists:products,id', $bom ? 'not_in:'.$bom->product_id : 'different:product'],
            'components.*.quantity' => ['required', 'numeric', 'gt:0'],
        ]);
        $row = ['output_quantity' => $data['output_quantity'] ?? 1, 'labour_cost' => $data['labour_cost'] ?? 0, 'overhead_cost' => $data['overhead_cost'] ?? 0,
            'steps' => collect($data['steps'] ?? [])->map(fn ($s) => ['name' => $s['name'], 'minutes' => $s['minutes'] ?? null])->values()->all()];

        return ['components' => $data['components'], 'bom' => $row + (isset($data['is_active']) ? ['is_active' => $data['is_active']] : []) + ($bom ? [] : ['product_id' => $data['product']])];
    }

    private function components(BillOfMaterials $bom, array $rows): void
    {
        foreach ($rows as $c) {
            BomComponent::create(['bom_id' => $bom->id, 'component_product_id' => $c['component'], 'quantity' => $c['quantity']]);
        }
    }

    // ---------- work orders ----------

    private const WO_WITH = ['product', 'creator', 'equipment', 'employee', 'logs'];

    public function woIndex(Request $request)
    {
        $query = WorkOrder::with(self::WO_WITH)->orderByDesc('id');
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        return response()->json(DrfPagination::paginate($query, $request, fn (WorkOrder $w) => $w->toApi()));
    }

    public function woShow(WorkOrder $workOrder)
    {
        return response()->json($this->details($workOrder));
    }

    private function details(WorkOrder $wo): array
    {
        $wo->load(array_merge(self::WO_WITH, ['logs.employee']));
        $bom = $wo->bom()->with('components.component')->first();

        return $wo->toApi() + [
            'requirements' => $bom ? ManufacturingService::requirements($bom, (float) $wo->quantity) : [],
            'standard' => $bom ? ManufacturingService::standardCost($bom) : null,
            'logs' => $wo->logs->map(fn ($l) => $l->toApi())->values(),
        ];
    }

    private function plan(Request $request): array
    {
        $data = $request->validate([
            'planned_start' => ['sometimes', 'nullable', 'date'],
            'planned_end' => ['sometimes', 'nullable', 'date', 'after_or_equal:planned_start'],
            'priority' => ['sometimes', 'in:low,normal,high'],
            'workshop' => ['sometimes', 'nullable', 'string', 'max:80'],
            'equipment' => ['sometimes', 'nullable', 'integer', 'exists:equipment,id'],
            'employee' => ['sometimes', 'nullable', 'integer', 'exists:employees,id'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        foreach (['equipment', 'employee'] as $k) {
            if (array_key_exists($k, $data)) {
                $data["{$k}_id"] = $data[$k];
                unset($data[$k]);
            }
        }
        foreach (['workshop', 'notes'] as $k) {
            if (array_key_exists($k, $data)) {
                $data[$k] = (string) $data[$k];
            }
        }

        return $data;
    }

    public function woStore(Request $request)
    {
        $data = $request->validate([
            'bom' => ['required', 'integer', 'exists:bills_of_materials,id'],
            'quantity' => ['required', 'numeric', 'gt:0'],
        ]);
        $plan = $this->plan($request);
        $bom = BillOfMaterials::with('components')->findOrFail($data['bom']);

        return $this->guard(fn () => $this->details(ManufacturingService::createWorkOrder($bom, (float) $data['quantity'], $request->user(), $plan)), 201);
    }

    /** Change the plan of an order that is not finished; its quantity too, but never under what was made. */
    public function woUpdate(Request $request, WorkOrder $workOrder)
    {
        $plan = $this->plan($request);
        $plan += $request->validate(['quantity' => ['sometimes', 'numeric', 'gt:0']]);

        return $this->guard(function () use ($workOrder, $plan) {
            if (! in_array($workOrder->status, WorkOrder::OPEN, true)) {
                throw new InvalidTransition('A finished work order cannot be changed.');
            }
            if (isset($plan['quantity']) && (float) $plan['quantity'] <= (float) $workOrder->produced_qty) {
                throw new InvalidTransition('The quantity must stay above what was already made: close the order instead.');
            }
            $workOrder->update($plan);

            return $this->details($workOrder->refresh());
        });
    }

    public function woProduce(Request $request, WorkOrder $workOrder)
    {
        $data = $request->validate([
            'good_qty' => ['required', 'numeric', 'min:0'],
            'scrap_qty' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'log_date' => ['sometimes', 'date', 'before_or_equal:today'],
            'employee' => ['sometimes', 'nullable', 'integer', 'exists:employees,id'],
            'hours' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999'],
            'labour_cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'overhead_cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        $data['employee_id'] = $data['employee'] ?? null;
        $data['hours'] ??= 0;

        return $this->guard(fn () => $this->details(ManufacturingService::produce($workOrder, $data, $request->user())));
    }

    public function woStep(Request $request, WorkOrder $workOrder, int $index)
    {
        return $this->guard(fn () => $this->details(ManufacturingService::toggleStep($workOrder, $index, $request->user())));
    }

    public function woAction(Request $request, WorkOrder $workOrder, string $action)
    {
        return $this->guard(function () use ($workOrder, $action, $request) {
            $wo = match ($action) {
                'start' => ManufacturingService::start($workOrder),
                'complete' => ManufacturingService::complete($workOrder, $request->user()),
                'close' => ManufacturingService::close($workOrder),
                'cancel' => ManufacturingService::cancel($workOrder),
            };

            return $this->details($wo);
        });
    }

    /** Ordre de fabrication: the paper that follows the job in the workshop. */
    public function woPdf(WorkOrder $workOrder)
    {
        return \App\Support\PrintPdf::loadView('reports.work-order', ['w' => $this->details($workOrder), 'company' => \App\Models\CompanyProfile::current()])
            ->download("{$workOrder->number}.pdf");
    }

    public function needs()
    {
        return response()->json(['results' => ManufacturingService::materialNeeds()]);
    }

    /** Machines and people to plan with. */
    public function options()
    {
        return response()->json([
            'equipment' => \App\Models\Equipment::where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'employees' => \App\Models\Employee::where('is_active', true)->orderBy('first_name')->get()->map(fn ($e) => ['id' => $e->id, 'name' => trim("{$e->first_name} {$e->last_name}")]),
        ]);
    }

    private function guard(callable $fn, int $ok = 200)
    {
        try {
            return response()->json($fn(), $ok);
        } catch (InvalidTransition|InsufficientStock $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }
    }
}
