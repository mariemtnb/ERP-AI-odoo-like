<?php

namespace App\Services;

use App\Exceptions\CreditBlocked;
use App\Exceptions\InvalidTransition;
use App\Models\CompanyProfile;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\InstallmentPlan;
use App\Models\OnlinePayment;
use App\Models\Payment;
use App\Models\PaymentInstrument;
use App\Models\Sale;
use App\Models\User;
use App\Support\Money;
use Carbon\Carbon;

/**
 * What each customer owes, item by item, and the credit decisions built on it.
 *
 * Open items:
 *  - invoices (confirmed sales not financed by an installment plan): total −
 *    credit notes, due after the payment terms (customer's own, else the
 *    company default);
 *  - installments of active plans (their own due dates; late interest notes
 *    are installments too).
 * Money received is applied to its invoice when it names one (payment, online
 * payment, cheque/traite referencing the sale), the rest to the oldest invoices
 * first. Instruments count while open or cleared — a bounced one does not, so
 * its invoice is unpaid again. Amounts written off reduce the oldest items.
 */
class CustomerCreditService
{
    private static function r(float $n): float
    {
        return round($n, Money::SCALE);
    }

    public static function termsDays(Customer $c): int
    {
        return (int) ($c->payment_terms_days ?? CompanyProfile::current()->default_payment_terms_days ?? 0);
    }

    /** @return array<int,array<string,mixed>> */
    public static function openItems(Customer $c, ?Carbon $asOf = null): array
    {
        $asOf = ($asOf ?? now())->copy()->startOfDay();
        $terms = self::termsDays($c);

        $financed = InstallmentPlan::where('reference_type', 'sale')->whereNotNull('reference_id')
            ->where('customer_id', $c->id)->pluck('reference_id')->all();

        // ---- invoices
        $invoices = [];
        $sales = Sale::where('customer_id', $c->id)->where('status', Sale::STATUS_CONFIRMED)
            ->whereNotIn('id', $financed)->orderBy('sale_date')->orderBy('id')->get();
        $credits = CreditNote::where('customer_id', $c->id)->get()->groupBy('sale_id');
        foreach ($sales as $s) {
            $amount = (float) $s->total_amount - (float) ($credits[$s->id] ?? collect())->sum('total_amount');
            $invoices[$s->id] = [
                'type' => 'invoice', 'id' => $s->id, 'number' => $s->number,
                'date' => $s->sale_date?->toDateString(),
                'due_date' => $s->sale_date?->copy()->addDays($terms)->toDateString(),
                'amount' => self::r($amount), 'paid' => 0.0,
            ];
        }

        // ---- money received (not tied to an installment)
        $pool = 0.0;
        $apply = function (?int $saleId, float $amount) use (&$invoices, &$pool) {
            if ($saleId && isset($invoices[$saleId])) {
                $room = $invoices[$saleId]['amount'] - $invoices[$saleId]['paid'];
                $use = min($room, $amount);
                $invoices[$saleId]['paid'] += $use;
                $amount -= $use;
            }
            $pool += $amount;
        };
        foreach (Payment::where('customer_id', $c->id)->where('direction', Payment::DIRECTION_IN)
            ->whereNull('installment_id')->where('is_advance', false)
            ->whereNotIn('method', [Payment::METHOD_CHEQUE, Payment::METHOD_TRAITE])->get() as $p) {
            $apply($p->reference_type === 'sale' ? (int) $p->reference_id : null, (float) $p->amount + (float) $p->withholding_amount + (float) $p->vat_withholding_amount);
        }
        foreach (OnlinePayment::whereIn('sale_id', array_keys($invoices))->where('status', 'paid')->get() as $op) {
            $apply((int) $op->sale_id, (float) $op->amount);
        }
        foreach (PaymentInstrument::where('customer_id', $c->id)->where('direction', 'incoming')
            ->whereIn('status', [PaymentInstrument::STATUS_RECEIVED, PaymentInstrument::STATUS_DEPOSITED,
                PaymentInstrument::STATUS_PENDING, PaymentInstrument::STATUS_CLEARED, PaymentInstrument::STATUS_DISCOUNTED])
            ->where('reference_type', '!=', 'installment')->get() as $i) {
            $apply($i->reference_type === 'sale' ? (int) $i->reference_id : null, (float) $i->amount);
        }
        $pool += (float) $c->written_off_amount;

        // Oldest first.
        foreach ($invoices as &$inv) {
            $use = min($pool, $inv['amount'] - $inv['paid']);
            $inv['paid'] += $use;
            $pool -= $use;
        }
        unset($inv);

        $items = [];
        foreach ($invoices as $inv) {
            $items[] = $inv;
        }

        // ---- installments
        $plans = InstallmentPlan::with('installments')->where('customer_id', $c->id)
            ->where('status', InstallmentPlan::STATUS_ACTIVE)->get();
        foreach ($plans as $plan) {
            foreach ($plan->installments as $inst) {
                $items[] = [
                    'type' => $inst->is_interest ? 'interest' : 'installment', 'id' => $inst->id,
                    'number' => "{$plan->number}/{$inst->sequence}", 'plan_id' => $plan->id,
                    'date' => $inst->due_date?->toDateString(), 'due_date' => $inst->due_date?->toDateString(),
                    'amount' => self::r((float) $inst->amount), 'paid' => self::r((float) $inst->paid_amount),
                ];
            }
        }

        $out = [];
        foreach ($items as $it) {
            $open = self::r($it['amount'] - $it['paid']);
            if ($open <= 0.0005) {
                continue;
            }
            $it['paid'] = self::r($it['paid']);
            $it['open'] = $open;
            $it['days_overdue'] = max(0, (int) Carbon::parse($it['due_date'])->diffInDays($asOf, false));
            $out[] = $it;
        }
        usort($out, fn ($a, $b) => strcmp($a['due_date'], $b['due_date']));

        return $out;
    }

    /**
     * Balance, overdue, exposure (balance + cheques not yet cleared) and the
     * problems that block new credit.
     */
    public static function status(Customer $c, float $additional = 0.0): array
    {
        $items = self::openItems($c);
        $grace = (int) (CompanyProfile::current()->late_payment_grace_days ?? 0);
        $balance = self::r(array_sum(array_column($items, 'open')));
        $overdue = array_filter($items, fn ($i) => $i['days_overdue'] > 0);
        $late = array_filter($items, fn ($i) => $i['days_overdue'] > $grace);
        $uncleared = (float) PaymentInstrument::where('customer_id', $c->id)->where('direction', 'incoming')
            ->whereIn('status', [PaymentInstrument::STATUS_RECEIVED, PaymentInstrument::STATUS_DEPOSITED, PaymentInstrument::STATUS_PENDING, PaymentInstrument::STATUS_DISCOUNTED])
            ->sum('amount');
        $exposure = self::r($balance + $uncleared);

        $issues = [];
        if ($c->credit_hold) {
            $issues[] = ['code' => 'hold', 'message' => 'Customer is on credit hold.'];
        }
        if ($c->is_doubtful) {
            $issues[] = ['code' => 'doubtful', 'message' => 'Customer is classified as doubtful.'];
        }
        if ($late) {
            $issues[] = ['code' => 'overdue', 'message' => sprintf('%s TND overdue for more than %d day(s).',
                number_format(array_sum(array_column($late, 'open')), 3, '.', ''), $grace)];
        }
        if ($c->credit_limit !== null && $exposure + $additional > (float) $c->credit_limit + 0.0005) {
            $issues[] = ['code' => 'limit', 'message' => sprintf('Credit limit %s TND exceeded: exposure %s + this sale %s.',
                number_format((float) $c->credit_limit, 3, '.', ''), number_format($exposure, 3, '.', ''), number_format($additional, 3, '.', ''))];
        }

        return [
            'customer_id' => $c->id,
            'credit_limit' => $c->credit_limit !== null ? (float) $c->credit_limit : null,
            'credit_hold' => (bool) $c->credit_hold,
            'is_doubtful' => (bool) $c->is_doubtful,
            'balance' => $balance,
            'overdue' => self::r(array_sum(array_column($overdue, 'open'))),
            'uncleared_instruments' => self::r($uncleared),
            'exposure' => $exposure,
            'available' => $c->credit_limit !== null ? self::r((float) $c->credit_limit - $exposure) : null,
            'issues' => $issues,
            'items' => $items,
        ];
    }

    /**
     * Refuse new credit when there is an issue, unless a manager/admin
     * overrides it with a reason (recorded on the sale).
     */
    public static function assertCanSell(Sale $sale, User $user, bool $override = false, string $reason = ''): void
    {
        $c = $sale->customer;
        if (! $c) {
            return;
        }
        $s = self::status($c, (float) $sale->lines->sum(fn ($l) => $l->subtotal()));
        if (! $s['issues']) {
            return;
        }
        if (! $override) {
            throw new CreditBlocked($s['issues']);
        }
        if (! in_array($user->role, ['admin', 'manager'], true)) {
            throw new InvalidTransition('Only a manager can override a credit block.');
        }
        if (trim($reason) === '') {
            throw new InvalidTransition('Give a reason to override the credit block.');
        }
        $sale->credit_override_by = $user->id;
        $sale->credit_override_reason = mb_substr($reason, 0, 255);
    }

    /** Aged balance: open amounts by days past due, per customer. */
    public static function aging(): array
    {
        $buckets = ['not_due' => 0.0, 'd1_30' => 0.0, 'd31_60' => 0.0, 'd61_90' => 0.0, 'over_90' => 0.0];
        $rows = [];
        foreach (Customer::orderBy('name')->get() as $c) {
            $items = self::openItems($c);
            if (! $items) {
                continue;
            }
            $b = $buckets;
            foreach ($items as $i) {
                $d = $i['days_overdue'];
                $key = $d <= 0 ? 'not_due' : ($d <= 30 ? 'd1_30' : ($d <= 60 ? 'd31_60' : ($d <= 90 ? 'd61_90' : 'over_90')));
                $b[$key] += $i['open'];
            }
            $b = array_map(fn ($v) => self::r($v), $b);
            $rows[] = ['customer_id' => $c->id, 'name' => $c->name, 'is_doubtful' => (bool) $c->is_doubtful,
                'credit_limit' => $c->credit_limit !== null ? (float) $c->credit_limit : null,
                'total' => self::r(array_sum($b)), 'oldest_days' => max(array_column($items, 'days_overdue'))] + $b;
        }
        $totals = [];
        foreach (array_keys($buckets) as $k) {
            $totals[$k] = self::r(array_sum(array_column($rows, $k)));
        }
        $totals['total'] = self::r(array_sum(array_column($rows, 'total')));

        return ['as_of' => now()->toDateString(), 'rows' => $rows, 'totals' => $totals];
    }
}
