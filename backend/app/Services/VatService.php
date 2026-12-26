<?php

namespace App\Services;

use App\Models\CreditNote;
use App\Models\PosOrder;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\SupplierReturn;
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
        // Import invoices carry no TVA: theirs is on the customs declaration, below.
        $bills = self::block(VendorBill::with('lines')->whereIn('status', $accepted)->where('currency_code', '')
            ->whereBetween('bill_date', [$from, $to])->get());
        // Billed goods sent back to a supplier: their TVA is no longer deductible.
        $returned = self::block(SupplierReturn::with('lines')->whereBetween('return_date', [$from, $to])
            ->whereIn('vendor_bill_id', VendorBill::whereIn('status', $accepted)->select('id'))->get());
        if ($returned['count']) {
            $bills = ['gross' => round($bills['gross'] - $returned['gross'], Money::SCALE), 'vat' => round($bills['vat'] - $returned['vat'], Money::SCALE),
                'by_rate' => self::mergeRates([[$bills['by_rate'], 1], [$returned['by_rate'], -1]])] + $bills;
        }
        $pending = self::block(VendorBill::with('lines')->where('status', VendorBill::STATUS_EXCEPTION)
            ->whereBetween('bill_date', [$from, $to])->get());
        $unbilled = self::block(PurchaseOrder::with('lines')
            ->whereIn('status', [PurchaseOrder::STATUS_RECEIVED, PurchaseOrder::STATUS_PARTIAL])
            ->whereBetween(DB::raw('COALESCE(received_date, order_date)'), [$from, $to])
            ->whereNotIn('id', VendorBill::whereNotNull('purchase_order_id')->where('status', '!=', VendorBill::STATUS_CANCELLED)->select('purchase_order_id'))
            ->get()
            // Only what arrived, not what was ordered (in memory, never saved).
            ->each(fn ($po) => $po->lines->each(fn ($l) => $l->forceFill(['quantity' => $l->received_qty, 'closed_qty' => 0]))));

        // Sales outside the normal TVA (rate 0 on their lines): suspension and exemption.
        $special = Sale::with('lines')->where('status', Sale::STATUS_CONFIRMED)->whereIn('vat_regime', ['suspension', 'exempt'])
            ->whereBetween('sale_date', [$from, $to])->get();
        $regime = fn (string $r) => [
            'count' => $special->where('vat_regime', $r)->count(),
            'base' => round($special->where('vat_regime', $r)->sum(fn ($s) => $s->lines->sum(fn ($l) => $l->subtotal())), Money::SCALE),
            'suspended_vat' => round($special->where('vat_regime', $r)->sum(fn ($s) => (float) $s->suspended_vat), Money::SCALE),
        ];
        // Deductions besides purchase TVA: TVA withheld by public customers, TVA recovered on bad debts.
        $withheld = round((float) \App\Models\Payment::where('direction', \App\Models\Payment::DIRECTION_IN)
            ->whereBetween('payment_date', [$from, $to])->sum('vat_withholding_amount'), Money::SCALE);
        $adjustments = round((float) DB::table('vat_adjustments')->whereBetween('adjustment_date', [$from, $to])->sum('vat_amount'), Money::SCALE);

        $imports = ImportFileService::vatForPeriod($from, $to);
        $financing = self::financing($from, $to);

        return [
            'imports' => $imports,
            'financing' => $financing,
            'suspension' => $regime('suspension'),
            'exempt' => $regime('exempt'),
            'vat_withheld' => $withheld,
            'vat_adjustments' => $adjustments,
            'sales' => $sales,
            'pos' => $pos,
            'credit_notes' => $notes,
            'output_gross' => round($sales['gross'] + $pos['gross'] - $notes['gross'], Money::SCALE),
            'output_vat' => round($sales['vat'] + $pos['vat'] - $notes['vat'], Money::SCALE),
            'output_by_rate' => self::mergeRates([[$sales['by_rate'], 1], [$pos['by_rate'], 1], [$notes['by_rate'], -1]]),
            'bills' => $bills,
            'input_vat' => round($bills['vat'] + $imports['vat'] + $financing['vat'] + $withheld + $adjustments, Money::SCALE),
            'pending_bills' => $pending,
            'unbilled_receipts' => $unbilled,
        ];
    }

    /** TVA paid to banks and leasing companies: rents and buy-outs paid, commissions on discounted traites. */
    private static function financing(string $from, string $to): array
    {
        $rents = \App\Models\LoanInstallment::with('loan')->where('status', 'paid')->where('vat', '>', 0)
            ->whereDate('paid_at', '>=', $from)->whereDate('paid_at', '<=', $to)->get();
        $agios = \App\Models\PaymentInstrument::where('discount_commission_vat', '>', 0)
            ->whereDate('discounted_at', '>=', $from)->whereDate('discounted_at', '<=', $to)->get();

        return [
            'count' => $rents->count() + $agios->count(),
            'base' => round($rents->sum(fn ($r) => $r->loan->kind === 'leasing' ? (float) $r->total - (float) $r->vat : (float) $r->penalty) + $agios->sum(fn ($i) => (float) $i->discount_commission), Money::SCALE),
            'vat' => round($rents->sum(fn ($r) => (float) $r->vat) + $agios->sum(fn ($i) => (float) $i->discount_commission_vat), Money::SCALE),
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
                SupplierReturn::whereNotNull('vendor_bill_id')->where('return_date', '<', $from)->min('return_date'),
                VendorBill::where('bill_date', '<', $from)->min('bill_date'),
                \App\Models\LoanInstallment::where('status', 'paid')->where('vat', '>', 0)->where('paid_at', '<', $from)->min('paid_at'),
                \App\Models\PaymentInstrument::where('discount_commission_vat', '>', 0)->where('discounted_at', '<', $from)->min('discounted_at'),
                \App\Models\ImportFile::where('status', 'validated')->where('declaration_date', '<', $from)->min('declaration_date'),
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
        $fodec = ['base' => 0.0, 'amount' => 0.0];
        $duty = ['base' => 0.0, 'amount' => 0.0];
        $byRate = [];
        foreach ($documents as $doc) {
            foreach ($doc->lines as $line) {
                $sub = $line->subtotal();
                $v = $line->vatAmount();
                if (method_exists($line, 'fodecAmount') && (float) $line->fodec_rate > 0) {
                    $fodec['base'] += $line->htAmount();
                    $fodec['amount'] += $line->fodecAmount();
                }
                if (method_exists($line, 'dutyAmount') && (float) $line->duty_rate > 0) {
                    $duty['base'] += $line->htAmount();
                    $duty['amount'] += $line->dutyAmount();
                }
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
            'fodec' => array_map(fn ($x) => round($x, Money::SCALE), $fodec),
            'duty' => array_map(fn ($x) => round($x, Money::SCALE), $duty),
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
