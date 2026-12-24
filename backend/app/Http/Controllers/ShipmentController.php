<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientStock;
use App\Exceptions\InvalidTransition;
use App\Models\Shipment;
use App\Services\ShippingService;
use App\Support\DrfPagination;
use Illuminate\Http\Request;

class ShipmentController extends Controller
{
    public const WITH = ['sale', 'customer', 'warehouse', 'backorderOf', 'lines.product', 'tasks.lines'];

    public function index(Request $request)
    {
        $query = Shipment::with(self::WITH)->orderByDesc('id');
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        return response()->json(DrfPagination::paginate($query, $request, fn (Shipment $s) => $s->toApi()));
    }

    public function show(Shipment $shipment)
    {
        return response()->json($shipment->load(self::WITH)->toApi());
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'sale' => ['nullable', 'integer', 'exists:sales,id'],
            'customer' => ['nullable', 'integer', 'exists:customers,id'],
            'carrier' => ['required', 'string', 'max:80'],
            'address' => ['nullable', 'string', 'max:255'],
            'warehouse' => ['nullable', 'integer', \App\Models\Warehouse::storage()],
            'lines' => ['sometimes', 'array', 'min:1'],
            'lines.*.line' => ['required', 'integer', 'distinct'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0'],
        ]);

        return $this->guard(fn () => ShippingService::create(
            $data['sale'] ?? null, $data['customer'] ?? null,
            $data['carrier'], $data['address'] ?? '', $request->user(),
            self::quantities($data), $data['warehouse'] ?? null,
        )->load(self::WITH)->toApi(), 201);
    }

    public function ship(Request $request, Shipment $shipment)
    {
        $data = $request->validate([
            'tracking_number' => ['nullable', 'string', 'max:80'],
            'carrier' => ['sometimes', 'nullable', 'string', 'max:80'],
            'warehouse' => ['nullable', 'integer', \App\Models\Warehouse::storage()],
            'backorder' => ['sometimes', 'boolean'],
            'lines' => ['sometimes', 'array', 'min:1'],
            'lines.*.line' => ['required', 'integer', 'distinct'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0'],
        ]);

        return $this->guard(fn () => ShippingService::ship(
            $shipment, $data['tracking_number'] ?? null, $request->user(),
            self::quantities($data), (bool) ($data['backorder'] ?? false), $data['warehouse'] ?? null, $data['carrier'] ?? null,
        )
            ->load(self::WITH)->toApi());
    }

    public function deliver(Shipment $shipment)
    {
        return $this->guard(fn () => ShippingService::deliver($shipment)->load(self::WITH)->toApi());
    }

    public function cancel(Request $request, Shipment $shipment)
    {
        return $this->guard(fn () => ShippingService::cancel($shipment, $request->user())->load(self::WITH)->toApi());
    }

    /** Delivery note, for the customer to sign. */
    public function note(Shipment $shipment)
    {
        return $this->pdf($shipment, 'delivery-note', 'BL');
    }

    /** Picking list, for the warehouse. */
    public function picking(Shipment $shipment)
    {
        return $this->pdf($shipment, 'picking-list', 'Preparation');
    }

    private function pdf(Shipment $shipment, string $view, string $prefix)
    {
        $shipment->load([...self::WITH, 'sale.lines.product']);
        // A parcel-only shipment has no lines of its own: show the goods of its sale.
        $lines = $shipment->lines->isNotEmpty() ? $shipment->lines : ($shipment->sale?->lines ?? collect());
        if ($lines->isEmpty()) {
            return response()->json(['detail' => 'This shipment is not linked to any goods.'], 409);
        }

        return \Barryvdh\DomPDF\Facade\Pdf::loadView("reports.{$view}", [
            's' => $shipment, 'lines' => $lines, 'company' => \App\Models\CompanyProfile::current(),
            'warehouse' => $shipment->warehouse ?? \App\Models\Warehouse::defaultWarehouse(),
        ])->download("{$prefix}-{$shipment->number}.pdf");
    }

    /** @return array<int,float>|null */
    private static function quantities(array $data): ?array
    {
        return isset($data['lines'])
            ? collect($data['lines'])->mapWithKeys(fn ($l) => [(int) $l['line'] => (float) $l['quantity']])->all()
            : null;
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
