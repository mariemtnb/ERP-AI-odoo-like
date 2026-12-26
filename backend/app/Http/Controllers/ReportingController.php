<?php

namespace App\Http\Controllers;

use App\Models\CompanyProfile;
use App\Models\PosOrder;
use App\Models\CreditNote;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\VendorBill;
use App\Services\VatService;
use App\Support\PrintPdf as Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\Money;

/** Dashboard stats and reports — same payloads as the Django reporting app. */
class ReportingController extends Controller
{
    private static function range(Request $request): array
    {
        $from = date_create($request->query('from', '')) ?: now()->subDays(30);
        $to = date_create($request->query('to', '')) ?: now();

        return [$from->format('Y-m-d'), $to->format('Y-m-d')];
    }

    public function dashboard(Request $request)
    {
        [$from, $to] = self::range($request);

        $sales = Sale::where('status', Sale::STATUS_CONFIRMED)
            ->whereBetween('sale_date', [$from, $to]);
        $purchases = PurchaseOrder::where('status', '!=', PurchaseOrder::STATUS_CANCELLED)
            ->whereBetween('order_date', [$from, $to]);

        $topProducts = SaleLine::query()
            ->join('sales', 'sales.id', '=', 'sale_lines.sale_id')
            ->join('products', 'products.id', '=', 'sale_lines.product_id')
            ->where('sales.status', Sale::STATUS_CONFIRMED)
            ->whereBetween('sales.sale_date', [$from, $to])
            ->groupBy('products.id', 'products.sku', 'products.name')
            ->orderByDesc(DB::raw('SUM(sale_lines.quantity)'))
            ->limit(5)
            ->get([
                'products.id as product__id',
                'products.sku as product__sku',
                'products.name as product__name',
                DB::raw('SUM(sale_lines.quantity) as quantity_sold'),
                DB::raw('SUM(sale_lines.quantity * sale_lines.unit_price) as revenue'),
            ]);

        $lowStock = Product::where('is_active', true)
            ->whereColumn('quantity_in_stock', '<=', 'min_stock_level')
            ->get(['id', 'sku', 'name', 'quantity_in_stock', 'min_stock_level']);

        // Revenue is counted like the ledger and the profitability view:
        // confirmed sales + paid POS tickets - customer returns (credit notes),
        // excluding TVA and timbre (collected for the State, not revenue).
        $v = VatService::forPeriod($from, $to);
        $net = fn (array $b) => round($b['gross'] - $b['vat'], Money::SCALE);
        $salesRevenue = $net($v['sales']);
        $posRevenue = $net($v['pos']);
        $returns = $net($v['credit_notes']);

        return response()->json([
            'date_from' => $from,
            'date_to' => $to,
            'revenue' => round($salesRevenue + $posRevenue - $returns, Money::SCALE),
            'revenue_incl_vat' => $v['output_gross'],
            'revenue_breakdown' => [
                'sales' => round($salesRevenue, Money::SCALE),
                'pos' => round($posRevenue, Money::SCALE),
                'returns' => round($returns, Money::SCALE),
            ],
            'sales_count' => $sales->clone()->count(),
            'purchases_count' => $purchases->clone()->count(),
            'purchases_amount' => (float) $purchases->clone()->sum('total_amount'),
            'series_by' => self::seriesStep($from, $to),
            'series' => self::series($from, $to),
            'top_products' => $topProducts->map(fn ($p) => [
                'product__id' => $p->product__id,
                'product__sku' => $p->product__sku,
                'product__name' => $p->product__name,
                'quantity_sold' => (float) $p->quantity_sold,
                'revenue' => (float) $p->revenue,
            ])->values()->all(),
            'low_stock' => $lowStock->map(fn ($p) => [
                'id' => $p->id,
                'sku' => $p->sku,
                'name' => $p->name,
                'quantity_in_stock' => $p->quantity_in_stock,
                'min_stock_level' => $p->min_stock_level,
            ])->values()->all(),
        ]);
    }

    /** Up to two months are shown day by day, longer periods month by month. */
    private static function seriesStep(string $from, string $to): string
    {
        return Carbon::parse($from)->diffInDays(Carbon::parse($to)) > 62 ? 'month' : 'day';
    }

    /**
     * The same figures as above, one row per day or month. Months to come are left out.
     *
     * @return array<int, array{date: string, revenue: float, sales_count: int, purchases_count: int, purchases_amount: float}>
     */
    private static function series(string $from, string $to): array
    {
        $length = self::seriesStep($from, $to) === 'month' ? 7 : 10;
        $end = min($to, max($from, now('Africa/Tunis')->toDateString()));
        $rows = [];
        for ($d = Carbon::parse($from); $d->toDateString() <= $end; $length === 7 ? $d->addMonthNoOverflow()->startOfMonth() : $d->addDay()) {
            $rows[substr($d->toDateString(), 0, $length)] = ['revenue' => 0.0, 'sales_count' => 0, 'purchases_count' => 0, 'purchases_amount' => 0.0];
        }
        $add = function (string $date, string $key, float $value) use (&$rows, $length) {
            $k = substr($date, 0, $length);
            if (isset($rows[$k])) {
                $rows[$k][$key] += $value;
            }
        };
        $net = fn ($doc) => $doc->lines->sum(fn ($l) => $l->subtotal() - $l->vatAmount());

        foreach (Sale::with('lines')->where('status', Sale::STATUS_CONFIRMED)->whereBetween('sale_date', [$from, $to])->get() as $s) {
            $add($s->sale_date->format('Y-m-d'), 'revenue', $net($s));
            $add($s->sale_date->format('Y-m-d'), 'sales_count', 1);
        }
        $moment = [$from.' 00:00:00', $to.' 23:59:59'];
        foreach (PosOrder::with('lines')->where('status', PosOrder::STATUS_PAID)->whereBetween('created_at', $moment)->get() as $o) {
            $add($o->created_at->format('Y-m-d'), 'revenue', $net($o));
        }
        foreach (CreditNote::with('lines')->whereBetween('created_at', $moment)->get() as $c) {
            $add($c->created_at->format('Y-m-d'), 'revenue', -$net($c));
        }
        foreach (PurchaseOrder::where('status', '!=', PurchaseOrder::STATUS_CANCELLED)->whereBetween('order_date', [$from, $to])->get() as $p) {
            $add($p->order_date->format('Y-m-d'), 'purchases_count', 1);
            $add($p->order_date->format('Y-m-d'), 'purchases_amount', (float) $p->total_amount);
        }

        return collect($rows)->map(fn ($r, $k) => [
            'date' => (string) $k, 'revenue' => round($r['revenue'], Money::SCALE), 'sales_count' => (int) $r['sales_count'],
            'purchases_count' => (int) $r['purchases_count'], 'purchases_amount' => round($r['purchases_amount'], Money::SCALE),
        ])->values()->all();
    }

    private function respond(Request $request, array $data)
    {
        if ($request->query('export') === 'pdf') {
            $slug = str_replace(' ', '_', strtolower($data['title']));
            $pdf = Pdf::loadView('reports.report', $data);

            return $pdf->download("{$slug}.pdf");
        }

        return response()->json($data);
    }

    public function salesReport(Request $request)
    {
        [$from, $to] = self::range($request);
        $rows = Sale::with('customer')
            ->where('status', '!=', Sale::STATUS_DRAFT)
            ->whereBetween('sale_date', [$from, $to])
            ->orderBy('sale_date')->orderBy('number')->get()
            ->map(fn (Sale $s) => [
                'number' => $s->number,
                'date' => $s->sale_date->format('Y-m-d'),
                'customer' => $s->customer->name,
                'status' => $s->status,
                'total' => (float) $s->total_amount,
            ]);
        $confirmed = $rows->where('status', Sale::STATUS_CONFIRMED);

        return $this->respond($request, [
            'title' => 'Sales report',
            'date_from' => $from,
            'date_to' => $to,
            'rows' => $rows->values()->all(),
            'count' => $confirmed->count(),
            'total' => (float) $confirmed->sum('total'),
        ]);
    }

    public function purchasesReport(Request $request)
    {
        [$from, $to] = self::range($request);
        $rows = PurchaseOrder::with('supplier')
            ->where('status', '!=', PurchaseOrder::STATUS_DRAFT)
            ->whereBetween('order_date', [$from, $to])
            ->orderBy('order_date')->orderBy('number')->get()
            ->map(fn (PurchaseOrder $p) => [
                'number' => $p->number,
                'date' => $p->order_date->format('Y-m-d'),
                'customer' => $p->supplier->name, // column shared with sales template
                'status' => $p->status,
                'total' => (float) $p->total_amount,
            ]);
        $active = $rows->where('status', '!=', PurchaseOrder::STATUS_CANCELLED);

        return $this->respond($request, [
            'title' => 'Purchases report',
            'date_from' => $from,
            'date_to' => $to,
            'rows' => $rows->values()->all(),
            'count' => $active->count(),
            'total' => (float) $active->sum('total'),
        ]);
    }

    /**
     * VAT return (TVA) for a period.
     *
     * Output VAT (TVA collectée) = VAT in confirmed sales + paid POS tickets
     * − VAT reversed by credit notes (at the original sale rate).
     * Input VAT (TVA déductible) = VAT on accepted vendor bills — the invoice is
     * the legal basis for deduction, not the purchase order. Bills still in
     * exception and goods received without a bill are reported for information
     * but not deducted.
     * Crédit de TVA reporté: the credit left over from earlier months, folded
     * month by month from the first document; pass `credit_carried` to use the
     * figure from the last filed declaration instead.
     * Prices are VAT-inclusive everywhere; each line carries its own rate.
     */
    public function vatReturn(Request $request)
    {
        $request->validate(['credit_carried' => ['sometimes', 'nullable', 'numeric', 'min:0']]);
        [$from, $to] = self::range($request);
        $p = VatService::forPeriod($from, $to);

        if ($request->filled('credit_carried')) {
            $carried = round((float) $request->query('credit_carried'), Money::SCALE);
            $carriedSource = 'manual';
        } else {
            $carried = VatService::creditBefore($from);
            $carriedSource = 'computed';
        }

        $beforeCredit = round($p['output_vat'] - $p['input_vat'], Money::SCALE);
        $net = round($beforeCredit - $carried, Money::SCALE);

        return response()->json([
            'title' => 'VAT return',
            'date_from' => $from,
            'date_to' => $to,
            'rate' => CompanyProfile::defaultVatRate(), // default, for reference
            // Output side, by source.
            'sales' => $p['sales'],
            'pos' => $p['pos'],
            'credit_notes' => $p['credit_notes'],
            'sales_gross' => $p['output_gross'],
            'sales_net' => round($p['output_gross'] - $p['output_vat'], Money::SCALE),
            'output_vat' => $p['output_vat'],
            'output_by_rate' => $p['output_by_rate'],
            // Input side.
            'bills' => $p['bills'],
            'imports' => $p['imports'],
            'financing' => $p['financing'],
            'purchases_gross' => round($p['bills']['gross'] + $p['imports']['base'] + $p['imports']['vat'] + $p['financing']['base'] + $p['financing']['vat'], Money::SCALE),
            'purchases_net' => round($p['bills']['gross'] - $p['bills']['vat'] + $p['imports']['base'] + $p['financing']['base'], Money::SCALE),
            'input_vat' => $p['input_vat'],
            'input_by_rate' => $p['bills']['by_rate'],
            // For information only — not deducted.
            'pending_bills' => $p['pending_bills'],
            'unbilled_receipts' => $p['unbilled_receipts'],
            // Result.
            'vat_before_credit' => $beforeCredit,
            'credit_carried' => $carried,
            'credit_carried_source' => $carriedSource,
            'net_vat_due' => max(0.0, $net),
            'vat_credit' => max(0.0, -$net),
        ]);
    }

    /**
     * Predictive analytics (Phase 3):
     * - revenue forecast: least-squares trend over the last 30 days of
     *   confirmed sales, projected 14 days ahead;
     * - stockout risk: average daily consumption (OUT movements, last 30
     *   days) per product → estimated days until stockout.
     */
    public function forecast(Request $request)
    {
        $days = 30;
        $horizon = 14;
        $from = now()->subDays($days - 1)->format('Y-m-d');

        // --- revenue trend ---
        $daily = Sale::where('status', Sale::STATUS_CONFIRMED)
            ->where('sale_date', '>=', $from)
            ->groupBy('sale_date')
            ->orderBy('sale_date')
            ->get(['sale_date', DB::raw('SUM(total_amount) as revenue')])
            ->map(fn ($r) => [
                'date' => $r->sale_date->format('Y-m-d'),
                'revenue' => (float) $r->revenue,
            ]);

        // Least squares y = a + b*x over day index (missing days count as 0).
        $series = [];
        for ($i = 0; $i < $days; $i++) {
            $date = now()->subDays($days - 1 - $i)->format('Y-m-d');
            $series[] = (float) ($daily->firstWhere('date', $date)['revenue'] ?? 0);
        }
        $n = count($series);
        $sumX = $n * ($n - 1) / 2;
        $sumY = array_sum($series);
        $sumXY = 0;
        $sumX2 = 0;
        foreach ($series as $x => $y) {
            $sumXY += $x * $y;
            $sumX2 += $x * $x;
        }
        $den = $n * $sumX2 - $sumX * $sumX;
        $b = $den != 0 ? ($n * $sumXY - $sumX * $sumY) / $den : 0;
        $a = ($sumY - $b * $sumX) / $n;

        $projection = [];
        for ($i = 0; $i < $horizon; $i++) {
            $x = $n + $i;
            $projection[] = [
                'date' => now()->addDays($i + 1)->format('Y-m-d'),
                'revenue' => round(max(0, $a + $b * $x), Money::SCALE),
            ];
        }

        // --- stockout risk ---
        $consumption = DB::table('stock_movements')
            ->where('movement_type', 'out')
            ->where('reference_type', '!=', 'transfer') // moved between places, not consumed
            ->where('created_at', '>=', $from)
            ->groupBy('product_id')
            ->pluck(DB::raw('SUM(quantity) as consumed'), 'product_id');

        $risk = Product::where('is_active', true)->get()
            ->map(function (Product $p) use ($consumption, $days) {
                $perDay = (float) ($consumption[$p->id] ?? 0) / $days;
                $daysLeft = $perDay > 0
                    ? (int) floor((float) $p->quantity_in_stock / $perDay)
                    : null;

                return [
                    'id' => $p->id,
                    'sku' => $p->sku,
                    'name' => $p->name,
                    'quantity_in_stock' => $p->quantity_in_stock,
                    'daily_consumption' => round($perDay, 3),
                    'days_until_stockout' => $daysLeft,
                ];
            })
            ->filter(fn ($r) => $r['days_until_stockout'] !== null)
            ->sortBy('days_until_stockout')
            ->values()
            ->take(10);

        return response()->json([
            'window_days' => $days,
            'horizon_days' => $horizon,
            'daily_revenue' => $daily->values()->all(),
            'trend_per_day' => round($b, Money::SCALE),
            'projection' => $projection,
            'projected_total' => round(array_sum(array_column($projection, 'revenue')), Money::SCALE),
            'stockout_risk' => $risk->all(),
        ]);
    }

    public function stockReport(Request $request)
    {
        $rows = Product::with('category')
            ->where('is_active', true)
            ->orderBy('name')->get()
            ->map(fn (Product $p) => [
                'sku' => $p->sku,
                'name' => $p->name,
                'category' => $p->category?->name ?? '—',
                'quantity' => $p->quantity_in_stock,
                'min_level' => $p->min_stock_level,
                'value' => (float) $p->quantity_in_stock * (float) $p->cost_price,
                'low' => $p->isLowStock(),
            ]);

        return $this->respond($request, [
            'title' => 'Stock report',
            'rows' => $rows->values()->all(),
            'count' => $rows->count(),
            'total' => (float) $rows->sum('value'),
        ]);
    }
}
