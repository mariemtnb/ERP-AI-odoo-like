<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Equipment;
use App\Models\LeaveRequest;
use App\Models\MaintenanceCost;
use App\Models\MaintenanceRequest;
use App\Models\PosOrder;
use App\Models\Product;
use App\Models\ProductionLog;
use App\Models\PurchaseOrder;
use App\Models\Remark;
use App\Models\Sale;
use App\Models\Shipment;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Models\VendorBill;
use App\Models\WorkOrder;
use App\Models\WorkTimeEntry;
use App\Support\Money;
use Carbon\Carbon;

/**
 * Reports on the company's activity. Each one is a table (typed columns, rows,
 * a total) with a few headline figures, so one screen, one PDF and one
 * spreadsheet serve them all. Nothing here changes anything.
 */
class ActivityReportService
{
    public const KINDS = ['customers', 'suppliers', 'employees', 'production', 'maintenance', 'parts', 'remarks', 'demand', 'tracking', 'kpi'];

    /** Column key => type. The screen and the PDF have their own words for each key. */
    private const COLUMNS = [
        'customers' => ['name' => 'text', 'orders' => 'int', 'revenue' => 'money', 'returns' => 'money', 'average' => 'money', 'last_date' => 'date', 'balance' => 'money', 'overdue' => 'money', 'complaints' => 'int'],
        'suppliers' => ['name' => 'text', 'orders' => 'int', 'amount' => 'money', 'on_time' => 'percent', 'delay_days' => 'qty', 'late_now' => 'int', 'returned' => 'money', 'return_rate' => 'percent', 'complaints' => 'int'],
        'employees' => ['code' => 'text', 'name' => 'text', 'department' => 'text', 'days_present' => 'int', 'hours' => 'qty', 'overtime' => 'qty', 'late_hours' => 'qty', 'absences' => 'qty', 'leave_days' => 'qty', 'made' => 'qty', 'reports' => 'int', 'remarks' => 'int'],
        'production' => ['number' => 'text', 'product' => 'text', 'planned' => 'qty', 'good' => 'qty', 'scrap' => 'qty', 'scrap_rate' => 'percent', 'hours' => 'qty', 'material' => 'money', 'labour' => 'money', 'overhead' => 'money', 'cost' => 'money', 'unit_cost' => 'money', 'standard' => 'money', 'planned_end' => 'date', 'status' => 'wo_status'],
        'maintenance' => ['number' => 'text', 'name' => 'text', 'breakdowns' => 'int', 'services' => 'int', 'open' => 'int', 'days_stopped' => 'qty', 'repair_hours' => 'qty', 'parts_cost' => 'money', 'other_cost' => 'money', 'cost' => 'money'],
        'parts' => ['sku' => 'text', 'name' => 'text', 'used' => 'qty', 'cost' => 'money', 'in_stock' => 'qty', 'min_level' => 'qty'],
        'remarks' => ['subject' => 'subject', 'kind' => 'kind', 'total' => 'int', 'open' => 'int', 'late' => 'int', 'resolved' => 'int', 'days' => 'qty'],
        'demand' => ['sku' => 'text', 'name' => 'text', 'to_get' => 'qty', 'how' => 'how', 'monthly' => 'qty', 'trend' => 'percent', 'forecast' => 'qty', 'production' => 'qty', 'in_stock' => 'qty', 'incoming' => 'qty', 'min_level' => 'qty', 'coverage' => 'qty'],
        'tracking' => ['direction' => 'direction', 'number' => 'text', 'partner' => 'text', 'date' => 'date', 'expected' => 'date', 'late_days' => 'int', 'progress' => 'percent', 'amount' => 'money', 'state' => 'state'],
        'kpi' => ['indicator' => 'kpi', 'value' => 'mixed', 'before' => 'mixed', 'change' => 'change', 'verdict' => 'verdict'],
    ];

    /** @return array{kind:string, from:?string, to:?string, columns:array, rows:array, totals:array, cards:array} */
    public static function build(string $kind, ?string $from, ?string $to, array $options = []): array
    {
        [$rows, $totals, $cards] = match ($kind) {
            'customers' => self::customers($from, $to),
            'suppliers' => self::suppliers($from, $to),
            'employees' => self::employees($from, $to),
            'production' => self::production($from, $to),
            'maintenance' => self::maintenance($from, $to),
            'parts' => self::parts($from, $to),
            'remarks' => self::remarks($from, $to),
            'demand' => self::demand((int) ($options['past'] ?? 6), (int) ($options['ahead'] ?? 1)),
            'tracking' => self::tracking(),
            'kpi' => self::kpi($from, $to),
        };

        return ['kind' => $kind, 'from' => $from, 'to' => $to, 'rows' => $rows, 'totals' => $totals, 'cards' => $cards,
            'columns' => collect(self::COLUMNS[$kind])->map(fn ($type, $key) => ['key' => $key, 'type' => $type])->values()->all()];
    }

    private static function r(float $n, int $d = Money::SCALE): float
    {
        return round($n, $d);
    }

    private static function rate(float $part, float $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : null;
    }

    private static function sums(array $rows, array $keys): array
    {
        return collect($keys)->mapWithKeys(fn ($k) => [$k => self::r(array_sum(array_column($rows, $k)))])->all();
    }

    /** The whole days of a period in Tunisian time, as stored. */
    private static function moment(string $from, string $to): array
    {
        return [$from.' 00:00:00', $to.' 23:59:59'];
    }

    private static function net($doc): float
    {
        return $doc->lines->sum(fn ($l) => $l->subtotal() - $l->vatAmount());
    }

    private static function complaints(string $type, string $from, string $to): array
    {
        return Remark::where('subject_type', $type)->where('kind', 'complaint')->whereBetween('remark_date', [$from, $to])
            ->get()->countBy('subject_id')->all();
    }

    // ---------------- customers and suppliers ----------------

    private static function customers(string $from, string $to): array
    {
        $sales = Sale::with('lines')->where('status', Sale::STATUS_CONFIRMED)->whereBetween('sale_date', [$from, $to])->get()->groupBy('customer_id');
        $tickets = PosOrder::with('lines')->where('status', PosOrder::STATUS_PAID)->whereNotNull('customer_id')->whereBetween('created_at', self::moment($from, $to))->get()->groupBy('customer_id');
        $notes = CreditNote::with('lines')->whereBetween('created_at', self::moment($from, $to))->get()->groupBy('customer_id');
        $complaints = self::complaints('customer', $from, $to);
        $today = now('Africa/Tunis')->toDateString();
        $rows = [];
        foreach (Customer::orderBy('name')->get() as $c) {
            $s = $sales[$c->id] ?? collect();
            $p = $tickets[$c->id] ?? collect();
            $items = collect(CustomerCreditService::openItems($c));
            $gross = $s->sum(fn ($x) => self::net($x)) + $p->sum(fn ($x) => self::net($x));
            $back = ($notes[$c->id] ?? collect())->sum(fn ($x) => self::net($x));
            $count = $s->count() + $p->count();
            $balance = self::r($items->sum('open'));
            if (! $count && ! $back && ! $balance && empty($complaints[$c->id])) {
                continue;
            }
            $rows[] = ['id' => $c->id, 'name' => $c->name, 'orders' => $count, 'revenue' => self::r($gross - $back), 'returns' => self::r($back),
                'average' => $count ? self::r($gross / $count) : null,
                'last_date' => max($s->max(fn ($x) => $x->sale_date->format('Y-m-d')), $p->max(fn ($x) => $x->created_at->format('Y-m-d'))) ?: null,
                'balance' => $balance, 'overdue' => self::r($items->filter(fn ($i) => $i['due_date'] < $today)->sum('open')), 'complaints' => $complaints[$c->id] ?? 0];
        }
        usort($rows, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);
        $t = self::sums($rows, ['orders', 'revenue', 'returns', 'balance', 'overdue', 'complaints']);
        $active = count(array_filter($rows, fn ($r) => $r['orders'] > 0));

        return [$rows, $t, [['active_customers', $active, 'int'], ['revenue', $t['revenue'], 'money'], ['balance', $t['balance'], 'money'], ['overdue', $t['overdue'], 'money']]];
    }

    /** Orders fully received in the period against the date the supplier gave. */
    private static function deliveries(string $from, string $to)
    {
        return PurchaseOrder::where('status', PurchaseOrder::STATUS_RECEIVED)->whereNotNull('expected_date')->whereBetween('received_date', [$from, $to])->get();
    }

    private static function suppliers(string $from, string $to): array
    {
        $orders = PurchaseOrder::whereIn('status', [PurchaseOrder::STATUS_CONFIRMED, PurchaseOrder::STATUS_PARTIAL, PurchaseOrder::STATUS_RECEIVED])
            ->whereBetween('order_date', [$from, $to])->get()->groupBy('supplier_id');
        $delivered = self::deliveries($from, $to);
        $bySupplier = $delivered->groupBy('supplier_id');
        $late = PurchaseOrder::whereIn('status', [PurchaseOrder::STATUS_CONFIRMED, PurchaseOrder::STATUS_PARTIAL])->get()->filter->isLate()->countBy('supplier_id');
        $returns = SupplierReturn::whereBetween('return_date', [$from, $to])->get()->groupBy('supplier_id');
        $complaints = self::complaints('supplier', $from, $to);
        foreach (Remark::where('subject_type', 'purchase')->where('kind', 'complaint')->whereBetween('remark_date', [$from, $to])->pluck('subject_id') as $id) {
            if ($supplier = PurchaseOrder::whereKey($id)->value('supplier_id')) {
                $complaints[$supplier] = ($complaints[$supplier] ?? 0) + 1;
            }
        }
        $onTime = fn ($list) => self::rate($list->filter(fn ($o) => $o->received_date->lte($o->expected_date))->count(), $list->count());
        $delay = fn ($list) => $list->isEmpty() ? null : self::r($list->avg(fn ($o) => max(0, $o->expected_date->diffInDays($o->received_date, false))), 1);
        $rows = [];
        foreach (Supplier::orderBy('name')->get() as $s) {
            $o = $orders[$s->id] ?? collect();
            $d = $bySupplier[$s->id] ?? collect();
            $back = self::r(($returns[$s->id] ?? collect())->sum(fn ($x) => (float) $x->total_amount));
            if ($o->isEmpty() && $d->isEmpty() && ! $back && empty($late[$s->id]) && empty($complaints[$s->id])) {
                continue;
            }
            $amount = self::r($o->sum(fn ($x) => (float) $x->total_amount));
            $rows[] = ['id' => $s->id, 'name' => $s->name, 'orders' => $o->count(), 'amount' => $amount, 'on_time' => $onTime($d), 'delay_days' => $delay($d),
                'late_now' => $late[$s->id] ?? 0, 'returned' => $back, 'return_rate' => self::rate($back, $amount), 'complaints' => $complaints[$s->id] ?? 0];
        }
        usort($rows, fn ($a, $b) => $b['amount'] <=> $a['amount']);
        $t = self::sums($rows, ['orders', 'amount', 'late_now', 'returned', 'complaints']);

        return [$rows, $t, [['purchases', $t['amount'], 'money'], ['on_time', $onTime($delivered), 'percent'], ['late_now', $t['late_now'], 'int'], ['returned', $t['returned'], 'money']]];
    }

    // ---------------- staff ----------------

    private static function employees(string $from, string $to): array
    {
        $attendance = AttendanceRecord::whereBetween('work_date', [$from, $to])->get()->groupBy('employee_id');
        $entries = WorkTimeEntry::whereBetween('work_date', [$from, $to])->get()->groupBy('employee_id');
        $leaves = LeaveRequest::where('status', LeaveRequest::STATUS_APPROVED)->where('start_date', '<=', $to)->where('end_date', '>=', $from)->get()->groupBy('employee_id');
        $logs = ProductionLog::whereNotNull('employee_id')->whereBetween('log_date', [$from, $to])->get()->groupBy('employee_id');
        $remarks = Remark::where('subject_type', 'employee')->whereBetween('remark_date', [$from, $to])->get()->groupBy('subject_id');
        // Only the part of a leave that falls in the period.
        $leaveDays = fn ($l) => $l->start_date->toDateString() >= $from && $l->end_date->toDateString() <= $to ? (float) $l->days
            : min((float) $l->days, HolidayService::leaveDays(max($from, $l->start_date->toDateString()), min($to, $l->end_date->toDateString()), (bool) \App\Models\PayrollSetting::current()->leave_count_saturday));
        $rows = [];
        foreach (Employee::orderBy('first_name')->get() as $e) {
            $a = $attendance[$e->id] ?? collect();
            $w = $entries[$e->id] ?? collect();
            $k = $remarks[$e->id] ?? collect();
            $row = ['id' => $e->id, 'code' => $e->code, 'name' => trim("{$e->first_name} {$e->last_name}"), 'department' => $e->department,
                'days_present' => $a->unique(fn ($x) => $x->work_date->format('Y-m-d'))->count(), 'hours' => self::r($a->sum(fn ($x) => (float) $x->hours), 2),
                'overtime' => self::r($w->where('kind', WorkTimeEntry::OVERTIME)->sum(fn ($x) => (float) $x->hours), 2),
                'late_hours' => self::r($w->where('kind', WorkTimeEntry::LATE)->sum(fn ($x) => (float) $x->hours), 2),
                'absences' => self::r($w->where('kind', WorkTimeEntry::ABSENCE)->sum(fn ($x) => (float) $x->days), 2),
                'leave_days' => self::r(($leaves[$e->id] ?? collect())->sum($leaveDays), 2),
                'made' => self::r(($logs[$e->id] ?? collect())->sum(fn ($x) => (float) $x->good_qty)),
                'reports' => $k->where('kind', 'report')->count(), 'remarks' => $k->where('kind', '!=', 'report')->count()];
            if ($e->is_active || array_filter(array_slice($row, 4))) {
                $rows[] = $row;
            }
        }
        $t = self::sums($rows, ['days_present', 'hours', 'overtime', 'late_hours', 'absences', 'leave_days', 'made', 'reports', 'remarks']);

        return [$rows, $t, [['employees', count($rows), 'int'], ['hours', $t['hours'], 'qty'], ['absences', $t['absences'], 'qty'], ['leave_days', $t['leave_days'], 'qty']]];
    }

    // ---------------- production ----------------

    private static function production(string $from, string $to): array
    {
        $logs = ProductionLog::whereBetween('log_date', [$from, $to])->get()->groupBy('work_order_id');
        $orders = WorkOrder::with(['product', 'bom.components.component'])->findMany($logs->keys())->sortBy('id');
        $rows = [];
        foreach ($orders as $w) {
            $l = $logs[$w->id];
            $sum = fn (string $k) => self::r($l->sum(fn ($x) => (float) $x->{$k}));
            [$good, $scrap] = [$sum('good_qty'), $sum('scrap_qty')];
            [$m, $lab, $o] = [$sum('material_cost'), $sum('labour_cost'), $sum('overhead_cost')];
            $rows[] = ['id' => $w->id, 'number' => $w->number, 'product' => $w->product?->name, 'planned' => (float) $w->quantity, 'good' => $good, 'scrap' => $scrap,
                'scrap_rate' => self::rate($scrap, $good + $scrap), 'hours' => $sum('hours'), 'material' => $m, 'labour' => $lab, 'overhead' => $o, 'cost' => self::r($m + $lab + $o),
                'unit_cost' => $good > 0 ? self::r(($m + $lab + $o) / $good) : null, 'standard' => $w->bom ? ManufacturingService::standardCost($w->bom)['unit'] : null,
                'planned_end' => $w->planned_end?->format('Y-m-d'), 'status' => $w->status];
        }
        $t = self::sums($rows, ['good', 'scrap', 'hours', 'material', 'labour', 'overhead', 'cost']);
        $t['scrap_rate'] = self::rate($t['scrap'], $t['good'] + $t['scrap']);

        return [$rows, $t, [['made', $t['good'], 'qty'], ['scrap_rate', $t['scrap_rate'], 'percent'], ['production_cost', $t['cost'], 'money'], ['production_on_time', self::producedOnTime($from, $to), 'percent']]];
    }

    private static function producedOnTime(string $from, string $to): ?float
    {
        $done = WorkOrder::where('status', WorkOrder::STATUS_DONE)->whereNotNull('planned_end')->whereBetween('completed_at', self::moment($from, $to))->get();

        return self::rate($done->filter(fn ($w) => $w->completed_at->toDateString() <= $w->planned_end->toDateString())->count(), $done->count());
    }

    // ---------------- maintenance ----------------

    private static function maintenance(string $from, string $to): array
    {
        $in = self::moment($from, $to);
        $requests = MaintenanceRequest::where('status', '!=', MaintenanceRequest::CANCELLED)->whereBetween('created_at', $in)->get()->groupBy('equipment_id');
        $costs = MaintenanceCost::whereBetween('created_at', $in)->get();
        $owner = MaintenanceRequest::whereIn('id', $costs->pluck('maintenance_request_id')->unique())->pluck('equipment_id', 'id');
        $costs = $costs->groupBy(fn ($c) => $owner[$c->maintenance_request_id] ?? 0);
        // Time stood still inside the period, whenever the breakdown started.
        [$start, $end] = [Carbon::parse($in[0]), Carbon::parse($in[1])->min(now())];
        $stopped = MaintenanceRequest::where('stopped', true)->where('status', '!=', MaintenanceRequest::CANCELLED)->where('created_at', '<=', $in[1])
            ->where(fn ($q) => $q->whereNull('done_at')->orWhere('done_at', '>=', $in[0]))->get()->groupBy('equipment_id');
        $rows = [];
        foreach (Equipment::orderBy('name')->get() as $e) {
            $r = $requests[$e->id] ?? collect();
            $c = $costs[$e->id] ?? collect();
            $s = $stopped[$e->id] ?? collect();
            if ($r->isEmpty() && $c->isEmpty() && $s->isEmpty()) {
                continue;
            }
            $repaired = $r->where('kind', MaintenanceRequest::BREAKDOWN)->whereNotNull('done_at');
            $parts = self::r($c->whereNotNull('product_id')->sum(fn ($x) => (float) $x->amount));
            $all = self::r($c->sum(fn ($x) => (float) $x->amount));
            $rows[] = ['id' => $e->id, 'number' => $e->number, 'name' => $e->name, 'breakdowns' => $r->where('kind', MaintenanceRequest::BREAKDOWN)->count(),
                'services' => $r->where('kind', MaintenanceRequest::SERVICE)->count(), 'open' => $r->filter->isOpen()->count(),
                'days_stopped' => self::r($s->sum(fn ($x) => max(0, $x->created_at->max($start)->diffInMinutes(($x->done_at ?? now())->min($end), false))) / 1440, 1),
                'repair_hours' => $repaired->isEmpty() ? null : self::r($repaired->avg(fn ($x) => $x->created_at->diffInMinutes($x->done_at, true)) / 60, 1),
                'parts_cost' => $parts, 'other_cost' => self::r($all - $parts), 'cost' => $all];
        }
        usort($rows, fn ($a, $b) => $b['cost'] <=> $a['cost']);
        $t = self::sums($rows, ['breakdowns', 'services', 'open', 'days_stopped', 'parts_cost', 'other_cost', 'cost']);

        return [$rows, $t, [['breakdowns', $t['breakdowns'], 'int'], ['days_stopped', $t['days_stopped'], 'qty'], ['maintenance_cost', $t['cost'], 'money'], ['parts_cost', $t['parts_cost'], 'money']]];
    }

    private static function parts(string $from, string $to): array
    {
        $rows = MaintenanceCost::with('product')->whereNotNull('product_id')->whereBetween('created_at', self::moment($from, $to))->get()->groupBy('product_id')
            ->map(fn ($c) => ['sku' => $c[0]->product?->sku, 'name' => $c[0]->product?->name, 'used' => self::r($c->sum(fn ($x) => (float) $x->quantity)),
                'cost' => self::r($c->sum(fn ($x) => (float) $x->amount)), 'in_stock' => (float) $c[0]->product?->quantity_in_stock, 'min_level' => (float) $c[0]->product?->min_stock_level])
            ->sortByDesc('cost')->values()->all();
        $t = self::sums($rows, ['used', 'cost']);

        return [$rows, $t, [['parts_used', count($rows), 'int'], ['parts_cost', $t['cost'], 'money']]];
    }

    // ---------------- remarks ----------------

    private static function remarks(string $from, string $to): array
    {
        $all = Remark::whereBetween('remark_date', [$from, $to])->get();
        $days = fn ($list) => ($d = $list->whereNotNull('resolved_at'))->isEmpty() ? null : self::r($d->avg(fn ($r) => $r->created_at->diffInMinutes($r->resolved_at, true)) / 1440, 1);
        $rows = $all->groupBy(fn ($r) => "{$r->subject_type}|{$r->kind}")->map(fn ($g) => ['subject' => $g[0]->subject_type, 'kind' => $g[0]->kind, 'total' => $g->count(),
            'open' => $g->where('status', '!=', Remark::RESOLVED)->count(), 'late' => $g->filter->isLate()->count(), 'resolved' => $g->where('status', Remark::RESOLVED)->count(), 'days' => $days($g)])
            ->sortByDesc('total')->values()->all();
        $t = self::sums($rows, ['total', 'open', 'late', 'resolved']);

        return [$rows, $t, [['remarks', $t['total'], 'int'], ['complaints', $all->where('kind', 'complaint')->count(), 'int'], ['open', $t['open'], 'int'], ['resolution_days', $days($all), 'qty']]];
    }

    // ---------------- supply chain ----------------

    /**
     * What to buy or make for the coming months: average use (sales, till and
     * workshop) over whole past months, plus the minimum stock and what planned
     * production needs, less what is in stock and on its way.
     */
    private static function demand(int $past, int $ahead): array
    {
        $end = now('Africa/Tunis')->startOfMonth();
        $start = $end->copy()->subMonths($past);
        $half = $start->copy()->addMonths(intdiv($past, 2));
        $use = [];
        $add = function (int $product, string $date, float $qty) use (&$use, $half) {
            $use[$product] ??= [0.0, 0.0];
            $use[$product][$date < $half->toDateString() ? 0 : 1] += $qty;
        };
        $days = [$start->toDateString(), $end->copy()->subDay()->toDateString()];
        foreach (Sale::with('lines')->where('status', Sale::STATUS_CONFIRMED)->whereBetween('sale_date', $days)->get() as $s) {
            foreach ($s->lines as $l) {
                $add($l->product_id, $s->sale_date->format('Y-m-d'), (float) $l->quantity - (float) $l->closed_qty);
            }
        }
        foreach (PosOrder::with('lines')->where('status', PosOrder::STATUS_PAID)->whereBetween('created_at', self::moment(...$days))->get() as $p) {
            foreach ($p->lines as $l) {
                $add($l->product_id, $p->created_at->format('Y-m-d'), (float) $l->quantity);
            }
        }
        foreach (StockMovement::where('reference_type', 'work_order')->where('movement_type', StockMovement::TYPE_OUT)->whereBetween('created_at', self::moment(...$days))->get() as $m) {
            $add($m->product_id, Carbon::parse($m->created_at)->format('Y-m-d'), (float) $m->quantity);
        }
        $needs = collect(ManufacturingService::materialNeeds())->pluck('needed', 'product');
        $incoming = PurchaseOrder::incoming();
        foreach (WorkOrder::whereIn('status', WorkOrder::OPEN)->get() as $w) {
            $incoming[$w->product_id] = ($incoming[$w->product_id] ?? 0) + $w->remaining();
        }
        $rejected = StockRouteService::rejected();
        $made = \App\Models\BillOfMaterials::where('is_active', true)->pluck('product_id')->flip();
        $rows = [];
        foreach (Product::where('is_active', true)->orderBy('name')->get() as $p) {
            [$older, $recent] = $use[$p->id] ?? [0.0, 0.0];
            $monthly = ($older + $recent) / $past;
            $need = (float) ($needs[$p->id] ?? 0);
            $stock = (float) $p->quantity_in_stock - ($rejected[$p->id] ?? 0);
            $coming = (float) ($incoming[$p->id] ?? 0);
            $get = max(0, $monthly * $ahead + $need + (float) $p->min_stock_level - $stock - $coming);
            if ($monthly <= 0 && $need <= 0 && $get <= 0) {
                continue;
            }
            // Half periods of the same length only.
            $trend = $past % 2 === 0 && $older > 0 ? round(($recent - $older) / $older * 100, 1) : null;
            $rows[] = ['id' => $p->id, 'sku' => $p->sku, 'name' => $p->name, 'monthly' => self::r($monthly), 'trend' => $trend, 'forecast' => self::r($monthly * $ahead), 'production' => $need,
                'in_stock' => self::r($stock), 'incoming' => self::r($coming), 'min_level' => (float) $p->min_stock_level, 'coverage' => $monthly > 0 ? self::r($stock / $monthly * 30, 0) : null,
                // Whole units are bought or made, unless the product is sold by weight or length.
                'to_get' => in_array(mb_strtolower($p->unit), ['kg', 'g', 'l', 'litre', 'liter', 'm', 'm2', 'm3'], true) ? self::r($get) : ceil(round($get, 3)),
                'how' => isset($made[$p->id]) ? 'make' : 'buy'];
        }
        usort($rows, fn ($a, $b) => [$b['to_get'] > 0, $a['coverage'] ?? 9999] <=> [$a['to_get'] > 0, $b['coverage'] ?? 9999]);
        $short = array_filter($rows, fn ($r) => $r['to_get'] > 0);

        return [$rows, [], [['to_buy', count(array_filter($short, fn ($r) => $r['how'] === 'buy')), 'int'], ['to_make', count(array_filter($short, fn ($r) => $r['how'] === 'make')), 'int'],
            ['under_15_days', count(array_filter($rows, fn ($r) => $r['coverage'] !== null && $r['coverage'] < 15)), 'int']]];
    }

    /** Every order not finished: expected from suppliers, owed to customers. */
    private static function tracking(): array
    {
        $today = now('Africa/Tunis')->startOfDay();
        $late = fn ($date) => $date && $date->toDateString() < $today->toDateString() ? (int) Carbon::parse($date->toDateString())->diffInDays(Carbon::parse($today->toDateString())) : 0;
        $rows = [];
        foreach (PurchaseOrder::with(['supplier', 'lines'])->whereIn('status', [PurchaseOrder::STATUS_PENDING_APPROVAL, PurchaseOrder::STATUS_CONFIRMED, PurchaseOrder::STATUS_PARTIAL])->get() as $o) {
            $rows[] = ['id' => $o->id, 'direction' => 'in', 'number' => $o->number, 'partner' => $o->supplier?->name, 'date' => $o->order_date?->format('Y-m-d'), 'expected' => $o->expected_date?->format('Y-m-d'),
                'late_days' => $o->isLate() ? $late($o->expected_date) : 0, 'progress' => self::rate($o->lines->sum(fn ($l) => (float) $l->received_qty), $o->lines->sum(fn ($l) => (float) $l->quantity - (float) $l->closed_qty)),
                'amount' => (float) $o->total_amount, 'state' => $o->status];
        }
        $moving = Shipment::whereNotIn('status', ['delivered', 'cancelled'])->get()->groupBy('sale_id');
        foreach (Sale::with(['customer', 'lines'])->where('status', Sale::STATUS_CONFIRMED)->get() as $s) {
            $open = in_array($s->deliveryStatus(), ['pending', 'partial'], true);
            if (! $open && empty($moving[$s->id])) {
                continue;
            }
            $sent = $s->staged_delivery ? self::rate($s->lines->sum(fn ($l) => (float) $l->delivered_qty), $s->lines->sum(fn ($l) => (float) $l->quantity - (float) $l->closed_qty)) : (($moving[$s->id] ?? collect())->contains('status', 'shipped') ? 100.0 : 0.0);
            $rows[] = ['id' => $s->id, 'direction' => 'out', 'number' => $s->number, 'partner' => $s->customer?->name, 'date' => $s->sale_date?->format('Y-m-d'), 'expected' => null, 'late_days' => 0,
                'progress' => $sent, 'amount' => (float) $s->total_amount, 'state' => ($moving[$s->id] ?? collect())->contains('status', 'shipped') ? 'on_the_way' : ($s->deliveryStatus() === 'partial' ? 'partly_sent' : 'to_send')];
        }
        usort($rows, fn ($a, $b) => [$b['late_days'], $a['expected'] ?? '9999', $a['date']] <=> [$a['late_days'], $b['expected'] ?? '9999', $b['date']]);
        $in = array_filter($rows, fn ($r) => $r['direction'] === 'in');

        return [$rows, [], [['expected_orders', count($in), 'int'], ['late_now', count(array_filter($in, fn ($r) => $r['late_days'] > 0)), 'int'], ['no_date', count(array_filter($in, fn ($r) => ! $r['expected'])), 'int'],
            ['orders_to_deliver', count($rows) - count($in), 'int']]];
    }

    // ---------------- key figures ----------------

    /** Key figures of the period beside those of the same length just before. */
    private static function kpi(string $from, string $to): array
    {
        $a = Carbon::parse($from);
        $b = Carbon::parse($to);
        // Whole months are compared with whole months, other dates with as many days.
        $months = $a->day === 1 && $b->isLastOfMonth() ? ($b->year - $a->year) * 12 + $b->month - $a->month + 1 : 0;
        $before = $months ? [$a->copy()->subMonths($months)->toDateString(), $a->copy()->subDay()->toDateString()]
            : [$a->copy()->subDays((int) $a->diffInDays($b) + 1)->toDateString(), $a->copy()->subDay()->toDateString()];
        [$now, $old] = [self::figures($from, $to), self::figures(...$before)];
        $rows = [];
        foreach ($now as $key => [$value, $type, $good]) {
            $past = $old[$key][0];
            $change = $value === null || $past === null || ($type !== 'percent' && abs($past) < 0.0005) ? null
                : round($type === 'percent' ? $value - $past : ($value - $past) / abs($past) * 100, 1);
            $rows[] = ['indicator' => $key, 'value' => $value, 'before' => $past, 'type' => $type, 'change' => $change,
                'verdict' => $change === null ? null : (abs($change) < 0.05 ? 'same' : (($change > 0) === ($good === 'up') ? 'better' : 'worse'))];
        }

        return [$rows, [], [['better', count(array_filter($rows, fn ($r) => $r['verdict'] === 'better')), 'int'], ['worse', count(array_filter($rows, fn ($r) => $r['verdict'] === 'worse')), 'int']]];
    }

    /** @return array<string,array{0:?float,1:string,2:string}> value, type, and which way is better */
    private static function figures(string $from, string $to): array
    {
        $profit = ProfitabilityService::summary($from, $to);
        $in = self::moment($from, $to);
        $v = VatService::forPeriod($from, $to);
        $gross = $v['sales']['gross'] - $v['sales']['vat'] + $v['pos']['gross'] - $v['pos']['vat'];
        $back = $v['credit_notes']['gross'] - $v['credit_notes']['vat'];
        $count = $v['sales']['count'] + $v['pos']['count'];
        $deliveries = self::deliveries($from, $to);
        $logs = ProductionLog::whereBetween('log_date', [$from, $to])->get();
        [$good, $scrap] = [$logs->sum(fn ($l) => (float) $l->good_qty), $logs->sum(fn ($l) => (float) $l->scrap_qty)];
        $remarks = Remark::where('kind', 'complaint')->whereBetween('remark_date', [$from, $to])->get();
        $absent = (float) WorkTimeEntry::where('kind', WorkTimeEntry::ABSENCE)->whereBetween('work_date', [$from, $to])->sum('days');
        $staff = Employee::where('is_active', true)->where(fn ($q) => $q->whereNull('hire_date')->orWhere('hire_date', '<=', $to))->count();
        $workable = $staff * HolidayService::leaveDays($from, $to, (bool) \App\Models\PayrollSetting::current()->leave_count_saturday);
        $repairs = MaintenanceRequest::where('kind', MaintenanceRequest::BREAKDOWN)->where('status', '!=', MaintenanceRequest::CANCELLED)->whereBetween('created_at', $in)->count();
        $solved = $remarks->whereNotNull('resolved_at');

        return [
            'revenue' => [self::r($gross - $back), 'money', 'up'],
            'gross_margin' => [$profit['revenue'] > 0 ? (float) $profit['gross_margin_pct'] : null, 'percent', 'up'],
            'net_profit' => [(float) $profit['net_profit'], 'money', 'up'],
            'sales_count' => [(float) $count, 'int', 'up'],
            'average_sale' => [$count ? self::r($gross / $count) : null, 'money', 'up'],
            'return_share' => [self::rate($back, $gross), 'percent', 'down'],
            'supplier_on_time' => [self::rate($deliveries->filter(fn ($o) => $o->received_date->lte($o->expected_date))->count(), $deliveries->count()), 'percent', 'up'],
            'units_made' => [self::r($good), 'qty', 'up'],
            'scrap_share' => [self::rate($scrap, $good + $scrap), 'percent', 'down'],
            'production_on_time' => [self::producedOnTime($from, $to), 'percent', 'up'],
            'breakdowns' => [(float) $repairs, 'int', 'down'],
            'absence_rate' => [$workable > 0 ? round($absent / $workable * 100, 1) : null, 'percent', 'down'],
            'complaints' => [(float) $remarks->count(), 'int', 'down'],
            'complaint_days' => [$solved->isEmpty() ? null : self::r($solved->avg(fn ($r) => $r->created_at->diffInMinutes($r->resolved_at, true)) / 1440, 1), 'qty', 'down'],
        ];
    }
}
