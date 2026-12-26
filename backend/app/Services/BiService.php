<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use Illuminate\Support\Facades\DB;
use App\Support\Money;

/**
 * Report builder. Runs a small, safe query spec (source / group-by dimension /
 * measure) against the operational tables and returns labelled rows the UI can
 * table or chart. Only whitelisted dimensions and measures are accepted, so the
 * spec can come straight from the client.
 */
class BiService
{
    public const GROUPS = ['day', 'month', 'year', 'customer', 'product'];
    public const MEASURES = ['total', 'count'];

    /**
     * @return array<int,array{label:string,value:float}>
     */
    public static function run(string $source, string $groupBy, string $measure, ?string $from = null, ?string $to = null): array
    {
        if ($source !== 'sales') {
            throw new InvalidTransition("Unknown report source: {$source}.");
        }
        if (! in_array($groupBy, self::GROUPS, true)) {
            throw new InvalidTransition("Unknown grouping: {$groupBy}.");
        }
        if (! in_array($measure, self::MEASURES, true)) {
            throw new InvalidTransition("Unknown measure: {$measure}.");
        }

        return match ($groupBy) {
            'day', 'month', 'year' => self::byDate($groupBy, $measure, $from, $to),
            'customer' => self::byCustomer($measure, $from, $to),
            'product' => self::byProduct($measure, $from, $to),
        };
    }

    /** Sales that count, over the chosen dates (both ends included). */
    private static function between($query, ?string $from, ?string $to)
    {
        return $query->where('sales.status', '!=', 'cancelled')
            ->when($from, fn ($q) => $q->whereDate('sales.sale_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('sales.sale_date', '<=', $to));
    }

    private static function byDate(string $by, string $measure, ?string $from, ?string $to): array
    {
        $value = $measure === 'total' ? 'coalesce(sum(total_amount),0)' : 'count(*)';
        // Date buckets differ by driver: Postgres in production, SQLite in tests.
        $format = ['day' => ['%Y-%m-%d', 'YYYY-MM-DD'], 'month' => ['%Y-%m', 'YYYY-MM'], 'year' => ['%Y', 'YYYY']][$by];
        $bucket = DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('{$format[0]}', sale_date)"
            : "to_char(sale_date, '{$format[1]}')";
        $rows = self::between(DB::table('sales'), $from, $to)
            ->selectRaw("{$bucket} as label, {$value} as value")
            ->groupBy('label')->orderBy('label')->get();

        return self::shape($rows);
    }

    private static function byCustomer(string $measure, ?string $from, ?string $to): array
    {
        $value = $measure === 'total' ? 'coalesce(sum(sales.total_amount),0)' : 'count(*)';
        $rows = self::between(DB::table('sales')
            ->join('customers', 'customers.id', '=', 'sales.customer_id'), $from, $to)
            ->selectRaw("customers.name as label, {$value} as value")
            ->groupBy('customers.name')->orderByDesc('value')->get();

        return self::shape($rows);
    }

    private static function byProduct(string $measure, ?string $from, ?string $to): array
    {
        $value = $measure === 'total'
            ? 'coalesce(sum(sale_lines.quantity * sale_lines.unit_price),0)'
            : 'coalesce(sum(sale_lines.quantity),0)';
        $rows = self::between(DB::table('sale_lines')
            ->join('sales', 'sales.id', '=', 'sale_lines.sale_id')
            ->join('products', 'products.id', '=', 'sale_lines.product_id'), $from, $to)
            ->selectRaw("products.name as label, {$value} as value")
            ->groupBy('products.name')->orderByDesc('value')->get();

        return self::shape($rows);
    }

    private static function shape($rows): array
    {
        return $rows->map(fn ($r) => [
            'label' => (string) $r->label,
            'value' => round((float) $r->value, Money::SCALE),
        ])->values()->all();
    }
}
