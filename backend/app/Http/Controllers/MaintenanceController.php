<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStock;
use App\Exceptions\InvalidTransition;
use App\Models\Employee;
use App\Models\Equipment;
use App\Models\FixedAsset;
use App\Models\MaintenanceCost;
use App\Models\MaintenancePlan;
use App\Models\MaintenanceRequest;
use App\Models\Supplier;
use App\Models\User;
use App\Models\VendorBill;
use App\Services\DocumentService;
use App\Services\MaintenanceService;
use App\Support\DrfPagination;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Everyone sees equipment and reports breakdowns; managers run the rest; the person assigned starts and finishes. */
class MaintenanceController extends Controller
{
    private const EQUIPMENT_WITH = ['employee', 'supplier', 'plans', 'requests', 'asset'];

    // ---------------- equipment ----------------

    public function equipment(Request $request)
    {
        $query = Equipment::with(self::EQUIPMENT_WITH)->where('status', $request->query('status') === Equipment::RETIRED ? Equipment::RETIRED : Equipment::ACTIVE)
            ->when(trim((string) $request->query('search')), fn ($q, $s) => $q->where(fn ($w) => collect(['name', 'number', 'serial_number', 'category', 'location'])
                ->each(fn ($c) => $w->orWhereRaw("LOWER({$c}) LIKE ?", ['%'.mb_strtolower($s).'%']))))
            ->orderBy('name')->orderBy('id');

        return response()->json(DrfPagination::paginate($query, $request, fn (Equipment $e) => $e->toApi()));
    }

    public function showEquipment(Request $request, Equipment $equipment)
    {
        $user = $request->user();
        $equipment->load(self::EQUIPMENT_WITH);

        return response()->json($equipment->toApi() + [
            'plans' => $equipment->plans->map(fn ($p) => $p->toApi())->all(),
            'requests' => $equipment->requests()->with(MaintenanceRequest::WITH)->limit(50)->get()->map(fn ($r) => $r->toApi($user))->all(),
            'summary' => $user->isManagerial() ? MaintenanceService::summary($equipment) : null,
        ]);
    }

    public function storeEquipment(Request $request)
    {
        $data = $this->equipmentData($request);
        $equipment = Equipment::create($data + ['number' => DocumentService::nextNumber('EQ', Equipment::class), 'created_by' => $request->user()->id]);

        return response()->json($equipment->load(self::EQUIPMENT_WITH)->toApi(), 201);
    }

    public function updateEquipment(Request $request, Equipment $equipment)
    {
        $equipment->update($this->equipmentData($request, $equipment));

        return response()->json($equipment->refresh()->load(self::EQUIPMENT_WITH)->toApi());
    }

    public function retire(Equipment $equipment)
    {
        return $this->guard(fn () => MaintenanceService::retire($equipment)->load(self::EQUIPMENT_WITH)->toApi());
    }

    private function equipmentData(Request $request, ?Equipment $equipment = null): array
    {
        $in = $request->validate([
            'name' => [$equipment ? 'sometimes' : 'required', 'string', 'max:120'],
            'category' => ['sometimes', 'nullable', 'string', 'max:60'],
            'serial_number' => ['sometimes', 'nullable', 'string', 'max:80'],
            'location' => ['sometimes', 'nullable', 'string', 'max:120'],
            'fixed_asset' => ['sometimes', 'nullable', 'integer', 'exists:fixed_assets,id', Rule::unique('equipment', 'fixed_asset_id')->ignore($equipment?->id)],
            'employee' => ['sometimes', 'nullable', 'integer', 'exists:employees,id'],
            'supplier' => ['sometimes', 'nullable', 'integer', 'exists:suppliers,id'],
            'purchase_date' => ['sometimes', 'nullable', 'date'],
            'purchase_cost' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
            'warranty_until' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $names = ['fixed_asset' => 'fixed_asset_id', 'employee' => 'employee_id', 'supplier' => 'supplier_id'];
        $data = [];
        foreach ($in as $key => $value) {
            $data[$names[$key] ?? $key] = in_array($key, ['category', 'serial_number', 'location'], true) ? (string) $value : $value;
        }

        return $data;
    }

    /** What the manager's forms offer. */
    public function options()
    {
        return response()->json([
            'users' => User::where('is_active', true)->orderBy('email')->get(['id', 'email', 'first_name', 'last_name'])
                ->map(fn ($u) => ['id' => $u->id, 'name' => trim("{$u->first_name} {$u->last_name}") ?: $u->email])->all(),
            'employees' => Employee::where('is_active', true)->orderBy('first_name')->get(['id', 'first_name', 'last_name'])
                ->map(fn ($e) => ['id' => $e->id, 'name' => trim("{$e->first_name} {$e->last_name}")])->all(),
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name'])->map->only('id', 'name')->all(),
            'assets' => FixedAsset::where('status', FixedAsset::STATUS_ACTIVE)->orderBy('name')->get()
                ->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'date' => $a->acquisition_date?->format('Y-m-d'), 'cost' => $a->acquisition_cost, 'category' => $a->category])->all(),
            'bills' => VendorBill::with('supplier', 'lines')->where('status', '!=', VendorBill::STATUS_CANCELLED)->orderByDesc('bill_date')->orderByDesc('id')->limit(50)->get()
                ->map(fn ($b) => ['id' => $b->id, 'name' => implode(' — ', array_filter([$b->number, $b->supplier?->name, $b->bill_date?->format('d/m/Y')])), 'left' => MaintenanceService::billLeft($b)])
                ->filter(fn ($b) => $b['left'] > 0)->values()->all(),
        ]);
    }

    // ---------------- planned services ----------------

    public function storePlan(Request $request, Equipment $equipment)
    {
        return $this->guard(function () use ($request, $equipment) {
            $data = $this->planData($request, true);
            if ($equipment->status !== Equipment::ACTIVE) {
                throw new InvalidTransition("{$equipment->name} is no longer in use.");
            }

            return $equipment->plans()->create($data)->toApi();
        }, 201);
    }

    public function updatePlan(Request $request, MaintenancePlan $plan)
    {
        $plan->update($this->planData($request, false));

        return response()->json($plan->refresh()->toApi());
    }

    private function planData(Request $request, bool $new): array
    {
        $must = $new ? 'required' : 'sometimes';

        return $request->validate([
            'name' => [$must, 'string', 'max:120'],
            'every' => [$must, 'integer', 'between:1,1000'],
            'unit' => [$must, Rule::in(['day', 'month'])],
            'next_date' => [$must, 'date'],
            'remind_days' => ['sometimes', 'integer', 'between:0,180'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    // ---------------- requests ----------------

    public function index(Request $request)
    {
        $status = $request->query('status', 'open');
        $query = MaintenanceRequest::with(MaintenanceRequest::WITH)
            ->when($status === 'open', fn ($q) => $q->whereIn('status', MaintenanceRequest::OPEN)
                ->orderByDesc('urgent')->orderByDesc('stopped')->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END')->orderBy('due_date')->orderBy('id'),
                fn ($q) => $q->whereIn('status', [MaintenanceRequest::DONE, MaintenanceRequest::CANCELLED])->orderByDesc('updated_at')->orderByDesc('id'))
            ->when($request->query('mine'), fn ($q) => $q->where('assigned_to', $request->user()->id));

        return response()->json(DrfPagination::paginate($query, $request, fn (MaintenanceRequest $r) => $r->toApi($request->user())));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'equipment' => ['required', 'integer', 'exists:equipment,id'],
            'kind' => ['sometimes', Rule::in([MaintenanceRequest::BREAKDOWN, MaintenanceRequest::SERVICE])],
            'title' => ['required', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'urgent' => ['sometimes', 'boolean'],
            'stopped' => ['sometimes', 'boolean'],
            'due_date' => ['sometimes', 'nullable', 'date'],
        ]);
        $equipment = Equipment::findOrFail($data['equipment']);
        unset($data['equipment']);

        return $this->guard(fn () => MaintenanceService::report($equipment, $data + ['kind' => MaintenanceRequest::BREAKDOWN], $request->user())
            ->load(MaintenanceRequest::WITH)->toApi($request->user()), 201);
    }

    public function assign(Request $request, MaintenanceRequest $maintenance)
    {
        $data = $request->validate([
            'user' => ['present', 'nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'supplier' => ['present', 'nullable', 'integer', 'exists:suppliers,id'],
            'due_date' => ['present', 'nullable', 'date'],
        ]);

        return $this->change($request, fn () => MaintenanceService::assign($maintenance, $data['user'], $data['supplier'], $data['due_date']));
    }

    public function start(Request $request, MaintenanceRequest $maintenance)
    {
        $this->mayWork($request, $maintenance);

        return $this->change($request, fn () => MaintenanceService::start($maintenance));
    }

    public function finish(Request $request, MaintenanceRequest $maintenance)
    {
        $this->mayWork($request, $maintenance);
        $data = $request->validate(['resolution' => ['sometimes', 'nullable', 'string', 'max:2000']]);

        return $this->change($request, fn () => MaintenanceService::finish($maintenance, (string) ($data['resolution'] ?? ''), $request->user()));
    }

    public function cancel(Request $request, MaintenanceRequest $maintenance)
    {
        return $this->change($request, fn () => MaintenanceService::cancel($maintenance));
    }

    public function addCost(Request $request, MaintenanceRequest $maintenance)
    {
        $data = $request->validate([
            'label' => ['sometimes', 'nullable', 'string', 'max:200'],
            'amount' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:9999999999'],
            'vendor_bill' => ['sometimes', 'nullable', 'integer', 'exists:vendor_bills,id'],
            'product' => ['sometimes', 'nullable', 'integer', 'exists:products,id', 'prohibits:vendor_bill'],
            'quantity' => ['required_with:product', 'nullable', 'numeric', 'gt:0', 'max:999999'],
        ]);

        return $this->change($request, function () use ($maintenance, $data, $request) {
            MaintenanceService::addCost($maintenance, $data, $request->user());

            return $maintenance->refresh();
        });
    }

    public function removeCost(Request $request, MaintenanceCost $cost)
    {
        return $this->change($request, function () use ($cost, $request) {
            $maintenance = $cost->request;
            MaintenanceService::removeCost($cost, $request->user());

            return $maintenance->refresh();
        });
    }

    // ---------------- internals ----------------

    private function mayWork(Request $request, MaintenanceRequest $maintenance): void
    {
        abort_unless($request->user()->isManagerial() || $maintenance->assigned_to === $request->user()->id, 403, 'This request is not assigned to you.');
    }

    private function change(Request $request, callable $fn)
    {
        return $this->guard(fn () => $fn()->load(MaintenanceRequest::WITH)->toApi($request->user()));
    }

    private function guard(callable $fn, int $status = 200)
    {
        try {
            return response()->json($fn(), $status);
        } catch (InvalidTransition|InsufficientStock $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }
    }
}
