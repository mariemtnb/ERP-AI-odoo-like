<?php

namespace App\Services;

use App\Models\CreditNote;
use App\Models\PosOrder;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\TaxDeclaration;
use App\Models\VendorBill;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * TVA figures shared by the VAT report and the monthly declaration.
 *
 * Output VAT: confirmed sales + paid POS tickets − credit notes (each line at
 * its own rate). Input VAT: accepted vendor bills. Prices are VAT-inclusive.
 */
class VatService
{
    /** Every VAT figure of one period [from, to] (dates, inclusive). */
    public static function forPeriod(string $from, string $to): array
    {
        $start = $from.' 00:00:00';
        $end = $to.' 23:59:59';

        $sales = self::block(Sale::with('lines')->where('status', Sale::STATUS_CONFIRMED)
            ->whereBetween('sale_date', [$from, $to])->get());
        $pos = self::block(PosOrder::with('lines')->where('status', PosOrder::STATUS_PAID)
            ->whereBetween('created_at', [$start, $end])->get());
        $notes = self::block(CreditNote::with('lines')
            ->whereBetween('created_at', [$start, $end])->get());

        $accepted = [VendorBill::STATUS_MATCHED, VendorBill::STATUS_APPROVED, VendorBill::STATUS_PAID];
        $bills = self::block(VendorBill::with('lines')->whereIn('status', $accepted)
            ->whereBetween('bill_date', [$from, $to])->get());
        $pending = self::block(VendorBill::with('lines')->where('status', VendorBill::STATUS_EXCEPTION)
            ->whereBetween('bill_date', [$from, $to])->get());
        $unbilled = self::block(PurchaseOrder::with('lines')
            ->whereIn('status', [PurchaseOrder::STATUS_RECEIVED, PurchaseOrder::STATUS_PARTIAL])
            ->whereBetween(DB::raw('COALESCE(received_date, order_date)'), [$from, $to])
            ->whereNotIn('id', VendorBill::whereNotNull('purchase_order_id')->select('purchase_order_id'))
            ->get());

        return [
            'sales' => $sales,
            'pos' => $pos,
            'credit_notes' => $notes,
            'output_gross' => round($sales['gross'] + $pos['gross'] - $notes['gross'], Money::SCALE),
            'output_vat' => round($sales['vat'] + $pos['vat'] - $notes['vat'], Money::SCALE),
            'output_by_rate' => self::mergeRates([[$sales['by_rate'], 1], [$pos['by_rate'], 1], [$notes['by_rate'], -1]]),
            'bills' => $bills,
            'input_vat' => $bills['vat'],
            'pending_bills' => $pending,
            'unbilled_receipts' => $unbilled,
        ];
    }

    /**
     * VAT credit still available at the start of $from.
     *
     * A declared month (locked, filed or paid) is authoritative: start from
     * the credit it carried out. Otherwise start from the first dated
     * document. Then walk month by month: a month's credit is used up by the
     * next months' VAT due, and what is left carries forward.
     */
    public static function creditBefore(string $from): float
    {
        $stop = \Carbon\Carbon::parse($from)->subDay();
        $last = TaxDeclaration::whereIn('status', TaxDeclaration::DECLARED)
            ->where('period', '<', substr($from, 0, 7))
            ->orderByDesc('period')->first();

        if ($last) {
            $credit = (float) $last->vat_credit_out;
            $cursor = \Carbon\Carbon::parse($last->period.'-01')->addMonthNoOverflow()->startOfMonth();
        } else {
            $firsts = array_filter([
                Sale::where('status', Sale::STATUS_CONFIRMED)->where('sale_date', '<', $from)->min('sale_date'),
                PosOrder::where('status', PosOrder::STATUS_PAID)->where('created_at', '<', $from.' 00:00:00')->min('created_at'),
                CreditNote::where('created_at', '<', $from.' 00:00:00')->min('created_at'),
                VendorBill::where('bill_date', '<', $from)->min('bill_date'),
            ]);
            if ($firsts === []) {
                return 0.0;
            }
            $credit = 0.0;
            $cursor = \Carbon\Carbon::parse(min(array_map(fn ($d) => substr((string) $d, 0, 10), $firsts)))->startOfMonth();
        }

        while ($cursor->lte($stop)) {
            $end = $cursor->copy()->endOfMonth()->min($stop);
            $p = self::forPeriod($cursor->toDateString(), $end->toDateString());
            $due = $p['output_vat'] - $p['input_vat'] - $credit;
            $credit = $due < 0 ? -$due : 0.0;
            $cursor = $cursor->addMonthNoOverflow()->startOfMonth();
        }

        return round($credit, Money::SCALE);
    }

    /**
     * Gross, VAT and per-rate breakdown over documents whose lines expose
     * subtotal(), vatAmount() and tax_rate.
     *
     * @return array{count: int, gross: float, vat: float, by_rate: array<int,array{rate: float, base: float, vat: float}>}
     */
    public static function block($documents): array
    {
        $gross = 0.0;
        $vat = 0.0;
        $byRate = [];
        foreach ($documents as $doc) {
            foreach ($doc->lines as $line) {
                $sub = $line->subtotal();
                $v = $line->vatAmount();
                $key = (string) (float) $line->tax_rate;
                $gross += $sub;
                $vat += $v;
                $byRate[$key] ??= ['base' => 0.0, 'vat' => 0.0];
                $byRate[$key]['base'] += $sub - $v;
                $byRate[$key]['vat'] += $v;
            }
        }

        return [
            'count' => count($documents),
            'gross' => round($gross, Money::SCALE),
            'vat' => round($vat, Money::SCALE),
            'by_rate' => self::rateRows($byRate),
        ];
    }

    /** Signed sum of several per-rate breakdowns. */
    public static function mergeRates(array $sets): array
    {
        $byRate = [];
        foreach ($sets as [$rows, $sign]) {
            foreach ($rows as $r) {
                $key = (string) (float) $r['rate'];
                $byRate[$key] ??= ['base' => 0.0, 'vat' => 0.0];
                $byRate[$key]['base'] += $sign * $r['base'];
                $byRate[$key]['vat'] += $sign * $r['vat'];
            }
        }

        return self::rateRows($byRate);
    }

    private static function rateRows(array $byRate): array
    {
        $rows = [];
        foreach ($byRate as $rate => $sums) {
            $rows[] = ['rate' => (float) $rate, 'base' => round($sums['base'], Money::SCALE), 'vat' => round($sums['vat'], Money::SCALE)];
        }
        usort($rows, fn ($a, $b) => $a['rate'] <=> $b['rate']);

        return $rows;
    }

}
