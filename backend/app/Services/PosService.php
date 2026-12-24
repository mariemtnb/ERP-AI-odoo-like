<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\PosOrder;
use App\Models\PosOrderLine;
use App\Models\PosPayment;
use App\Models\PosSession;
use App\Models\PosTicket;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Pos\RegisterService;
use Illuminate\Support\Facades\DB;
use App\Support\Money;

/**
 * Point of Sale lifecycle. Stock only ever moves through StockService, exactly
 * like sales and purchases, so a POS sale and a back-office sale hit the same
 * ledger with the same locking and atomicity.
 */
class PosService
{
    private const METHODS = [
        PosPayment::METHOD_CASH, PosPayment::METHOD_CARD, PosPayment::METHOD_CHEQUE,
    ];

    /** The cashier's currently open session, if any. */
    public static function openSessionFor(User $cashier): ?PosSession
    {
        return PosSession::where('user_id', $cashier->id)
            ->where('status', PosSession::STATUS_OPEN)
            ->latest('id')
            ->first();
    }

    /** Open a till. A cashier may only hold one open session at a time. */
    public static function openSession(User $cashier, float $openingFloat): PosSession
    {
        if (self::openSessionFor($cashier)) {
            throw new InvalidTransition('You already have an open till. Close it before opening another.');
        }
        if ($openingFloat < 0) {
            throw new InvalidTransition('Opening float cannot be negative.');
        }

        return PosSession::create([
            'user_id' => $cashier->id,
            'opening_float' => round($openingFloat, Money::SCALE),
            'opened_at' => now(),
        ]);
    }

    /**
     * Ring up an order: create it, decrement stock for each line, and record
     * the tender. Everything is atomic — an insufficient-stock line rolls the
     * whole sale back, so the till never records a half-sold basket.
     *
     * @param  array<int,array{product:int,quantity:int|float,unit_price:int|float}>  $lines
     * @param  array<int,array{method:string,amount:int|float}>  $payments
     */
    public static function checkout(
        PosSession $session,
        array $lines,
        array $payments,
        ?int $customerId,
        User $user,
        array $payer = [],
    ): PosOrder {
        if (! $session->isOpen()) {
            throw new InvalidTransition('This till is closed. Open a new session to keep selling.');
        }
        if ($lines === []) {
            throw new InvalidTransition('Cannot check out an empty basket.');
        }
        TaxDeclarationService::assertOpen(null, 'a POS sale');

        [$lines, $total] = self::priceLines($lines, $customerId);

        $paid = self::checkPayments($payments, $total);

        // Cash kept from the limit (5 000 TND): the client must be identified. Only a manager may override.
        $cash = (float) collect($payments)->where('method', 'cash')->sum('amount') - max(0.0, $paid - $total);
        $override = (bool) ($payer['override'] ?? false) && in_array($user->role, ['admin', 'manager', 'super_admin'], true);
        CashPaymentService::assertIdentified($cash, $customerId, $payer['identity'] ?? null, $override);

        return DB::transaction(function () use ($session, $lines, $payments, $customerId, $user, $total, $paid, $payer, $override) {
            $order = PosOrder::create([
                'number' => DocumentService::nextNumber('POS', PosOrder::class),
                'session_id' => $session->id,
                'customer_id' => $customerId,
                'total_amount' => $total,
                'paid_amount' => $paid,
                'change_due' => round($paid - $total, Money::SCALE),
                'payer_name' => (string) ($payer['name'] ?? ''),
                'payer_identity' => (string) ($payer['identity'] ?? ''),
                'identity_override' => $override,
                'created_by' => $user->id,
            ]);

            foreach ($lines as $line) {
                PosOrderLine::create([
                    'pos_order_id' => $order->id,
                    'product_id' => $line['product'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'discount_pct' => $line['discount_pct'] ?? 0,
                    'tax_rate' => $line['tax_rate'],
                    'line_total' => $line['_line_total'],
                    'fodec_rate' => \App\Models\Product::turnoverTaxRatesFor((int) $line['product'])[0],
                    'duty_rate' => \App\Models\Product::turnoverTaxRatesFor((int) $line['product'])[1],
                ]);
                // Throws InsufficientStock, rolling back the whole basket.
                StockService::recordMovement(
                    productId: $line['product'],
                    movementType: StockMovement::TYPE_OUT,
                    quantity: $line['quantity'],
                    user: $user,
                    reason: "POS sale {$order->number}",
                    referenceType: 'pos',
                    referenceId: $order->id,
                );
            }

            foreach ($payments as $p) {
                PosPayment::create([
                    'pos_order_id' => $order->id,
                    'method' => $p['method'],
                    'amount' => round((float) $p['amount'], Money::SCALE),
                ]);
            }

            // Recognise the sale in the ledger: cash in, revenue, and cost of
            // goods sold relieving inventory at the moving-average cost — the
            // same books discipline the confirmed-sale flow uses.
            AccountingService::postPosSale($order->load('lines.product'), $user);
            RegisterService::recordOrder($order, $user);

            return $order->load(['lines.product', 'payments', 'customer', 'creator', 'ticket']);
        });
    }

    /**
     * Resolve the price from the pricelist when the till didn't send one, apply
     * any per-line discount, and cache the line total so the sum and the stored
     * rows agree.
     *
     * @return array{0: array, 1: float}
     */
    private static function priceLines(array $lines, ?int $customerId): array
    {
        // On-site consumption: prices and TVA rates come from the catalogue only (décret 2019-1126, art. 4).
        $locked = (bool) \App\Models\CompanyProfile::current()->pos_onsite;
        $customer = $customerId ? \App\Models\Customer::find($customerId) : null;
        $total = 0.0;
        foreach ($lines as $i => $line) {
            $product = \App\Models\Product::find($line['product']);
            $listed = \App\Services\PricingService::priceFor($product, (float) $line['quantity'], $customer);
            $price = (float) ($line['unit_price'] ?? $listed);
            $rate = (float) \App\Models\Product::vatRateFor((int) $line['product']);
            if ($locked) {
                $known = array_filter([$listed, (float) $product->sale_price], fn ($p) => abs($p - $price) < Money::EPSILON);
                if ($known === [] || (isset($line['tax_rate']) && abs((float) $line['tax_rate'] - $rate) > 0.0001)) {
                    throw new InvalidTransition("The price and TVA rate of {$product->name} are set in the catalogue and cannot be changed at the till.");
                }
            }
            $discount = (float) ($line['discount_pct'] ?? 0);
            $lineTotal = round((float) $line['quantity'] * $price * (1 - $discount / 100), Money::SCALE);

            $lines[$i]['unit_price'] = $price;
            $lines[$i]['discount_pct'] = $discount;
            $lines[$i]['tax_rate'] = (float) ($line['tax_rate'] ?? $rate);
            $lines[$i]['_line_total'] = $lineTotal;
            $total += $lineTotal;
        }

        return [$lines, round($total, Money::SCALE)];
    }

    /** The amount tendered, once known to cover the total. */
    private static function checkPayments(array $payments, float $total): float
    {
        $paid = 0.0;
        foreach ($payments as $p) {
            if (! in_array($p['method'], self::METHODS, true)) {
                throw new InvalidTransition("Unknown payment method: {$p['method']}.");
            }
            $paid += (float) $p['amount'];
        }
        $paid = round($paid, Money::SCALE);

        if ($paid + 0.001 < $total) {
            throw new InvalidTransition(
                "Payment {$paid} does not cover the total {$total}."
            );
        }

        return $paid;
    }

    /** Training or pro-forma ticket: recorded in the journal, without stock, money or accounting. */
    public static function simulate(PosSession $session, string $mode, array $lines, array $payments, ?int $customerId, User $user): PosTicket
    {
        [$lines, $total] = self::priceLines($lines, $customerId);
        $training = $mode === PosTicket::TRAINING;
        if ($training) {
            self::checkPayments($payments, $total);
        }
        $models = collect($lines)->map(function ($l) {
            [$fodec, $duty] = \App\Models\Product::turnoverTaxRatesFor((int) $l['product']);

            return (new PosOrderLine([
                'product_id' => $l['product'], 'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'],
                'discount_pct' => $l['discount_pct'], 'tax_rate' => $l['tax_rate'], 'line_total' => $l['_line_total'],
                'fodec_rate' => $fodec, 'duty_rate' => $duty,
            ]))->load('product');
        });

        return RegisterService::record(
            operation: $training ? PosTicket::TRAINING : PosTicket::SALE,
            kind: $training ? PosTicket::NORMAL : PosTicket::PROFORMA,
            lines: $models, payments: $training ? $payments : [], user: $user, sessionId: $session->id,
        );
    }

    /**
     * Give back all or part of a sale. The sale is never changed: a second order
     * with negative amounts is recorded, so TVA, revenue and the drawer follow.
     *
     * @param  array<int,array{line:int,quantity:int|float}>|null  $lines  null = everything left
     */
    public static function refund(PosOrder $order, ?array $lines, string $method, string $reason, User $user): PosOrder
    {
        if ($order->refund_of_id) {
            throw new InvalidTransition('A refund cannot be refunded.');
        }
        if (! in_array($method, self::METHODS, true)) {
            throw new InvalidTransition("Unknown payment method: {$method}.");
        }
        TaxDeclarationService::assertOpen(null, 'a POS refund');
        $session = self::openSessionFor($user) ?? ($order->session->isOpen() ? $order->session : null);
        if (! $session) {
            throw new InvalidTransition('Open a till before refunding a ticket.');
        }

        return DB::transaction(function () use ($order, $lines, $method, $reason, $user, $session) {
            PosOrder::lockForUpdate()->findOrFail($order->id);
            $sold = $order->lines()->with('product')->get()->keyBy('id');
            $back = PosOrderLine::whereIn('refund_of_line_id', $sold->keys())->get()->groupBy('refund_of_line_id');
            $left = $sold->map(fn ($l) => round((float) $l->quantity + (float) ($back[$l->id] ?? collect())->sum(fn ($b) => (float) $b->quantity), 3));
            $wanted = $lines === null ? $left->filter(fn ($q) => $q > 0)->all() : [];
            foreach ($lines ?? [] as $l) {
                $wanted[$l['line']] = round(($wanted[$l['line']] ?? 0) + (float) $l['quantity'], 3);
            }
            if ($wanted === []) {
                throw new InvalidTransition('This ticket has already been refunded in full.');
            }

            $rows = [];
            foreach ($wanted as $id => $qty) {
                if (! isset($sold[$id])) {
                    throw new InvalidTransition('That line does not belong to this ticket.');
                }
                if ($qty > $left[$id] + 0.0001) {
                    throw new InvalidTransition("Only {$left[$id]} of {$sold[$id]->product->name} can still be refunded.");
                }
                $line = $sold[$id];
                // The last units take the rounding, so a full refund gives back the exact amount.
                $given = (float) ($back[$id] ?? collect())->sum(fn ($b) => (float) $b->line_total);
                $amount = abs($qty - $left[$id]) < 0.0001
                    ? round((float) $line->line_total + $given, Money::SCALE)
                    : round((float) $line->line_total * $qty / (float) $line->quantity, Money::SCALE);
                $rows[] = [$line, $qty, $amount];
            }
            $total = round(array_sum(array_column($rows, 2)), Money::SCALE);

            $refund = PosOrder::create([
                'number' => DocumentService::nextNumber('POS', PosOrder::class),
                'session_id' => $session->id, 'customer_id' => $order->customer_id,
                'total_amount' => -$total, 'paid_amount' => -$total, 'change_due' => 0,
                'refund_of_id' => $order->id, 'refund_reason' => $reason, 'created_by' => $user->id,
            ]);
            foreach ($rows as [$line, $qty, $amount]) {
                PosOrderLine::create([
                    'pos_order_id' => $refund->id, 'product_id' => $line->product_id, 'refund_of_line_id' => $line->id,
                    'quantity' => -$qty, 'unit_price' => $line->unit_price, 'discount_pct' => $line->discount_pct,
                    'tax_rate' => $line->tax_rate, 'line_total' => -$amount,
                    'fodec_rate' => $line->fodec_rate, 'duty_rate' => $line->duty_rate,
                ]);
                StockService::recordMovement(
                    productId: $line->product_id, movementType: StockMovement::TYPE_IN, quantity: $qty, user: $user,
                    reason: "POS refund {$refund->number}", referenceType: 'pos', referenceId: $refund->id,
                );
            }
            PosPayment::create(['pos_order_id' => $refund->id, 'method' => $method, 'amount' => -$total]);
            AccountingService::postPosRefund($refund->load('lines.product'), $user);
            RegisterService::recordOrder($refund, $user);

            return $refund->load(['lines.product', 'payments', 'customer', 'creator', 'ticket']);
        });
    }

    /**
     * Close the till. expected_cash = opening float + cash tendered − change
     * handed back − cash refunds (card/cheque never enter the drawer). The variance against the
     * counted cash is what a manager reviews.
     */
    public static function closeSession(PosSession $session, float $countedCash): PosSession
    {
        if (! $session->isOpen()) {
            throw new InvalidTransition('This session is already closed.');
        }

        $cashTaken = (float) PosPayment::whereIn(
            'pos_order_id', $session->orders()->select('id')
        )->where('method', PosPayment::METHOD_CASH)->sum('amount') - (float) $session->orders()->sum('change_due');

        $session->update([
            'status' => PosSession::STATUS_CLOSED,
            'expected_cash' => round((float) $session->opening_float + $cashTaken, Money::SCALE),
            'closing_counted' => round($countedCash, Money::SCALE),
            'closed_at' => now(),
        ]);

        return $session;
    }
}
