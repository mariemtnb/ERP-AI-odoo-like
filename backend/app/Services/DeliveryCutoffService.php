<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\CreditNote;
use App\Models\DeliveryCutoff;
use App\Models\Journal;
use App\Models\Sale;
use App\Models\Shipment;
use App\Models\User;
use App\Support\AccountMap;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sales delivered in several parts are invoiced in full when confirmed. At a
 * closing date, the goods still to deliver are not income of the period yet:
 *   closing date   Dr sales / Cr 472 Produits constatés d'avance (excluding taxes)
 *   next day       the opposite entry
 * The TVA is not touched: it is due on the invoice.
 */
class DeliveryCutoffService
{
    /** @return array{date:string,total:float,sales:array<int,array<string,mixed>>} */
    public static function preview(string $date): array
    {
        $endOfDay = Carbon::parse($date, 'Africa/Tunis')->endOfDay()->utc();
        $sales = Sale::with('lines', 'customer')->where('staged_delivery', true)->whereDate('sale_date', '<=', $date)
            // A sale cancelled since then was still in the books on that date.
            ->where(fn ($q) => $q->where('status', Sale::STATUS_CONFIRMED)
                ->orWhere(fn ($w) => $w->where('status', Sale::STATUS_CANCELLED)->where('updated_at', '>', $endOfDay)))
            ->orderBy('id')->get();

        $out = [];
        foreach ($sales as $sale) {
            $gone = DB::table('shipment_lines as l')->join('shipments as s', 's.id', '=', 'l.shipment_id')
                ->where('s.sale_id', $sale->id)->where('s.shipped_at', '<=', $endOfDay)
                ->where(fn ($q) => $q->where('s.status', '!=', Shipment::STATUS_CANCELLED)->orWhere('s.updated_at', '>', $endOfDay))
                ->groupBy('l.sale_line_id')->selectRaw('l.sale_line_id, SUM(l.quantity) as q')->pluck('q', 'sale_line_id');
            // Remainder closed (and credited) after the date: it was still to deliver.
            $closed = ! CreditNote::where('sale_id', $sale->id)->where('undelivered', true)->where('created_at', '>', $endOfDay)->exists();

            $amount = 0.0;
            foreach ($sale->lines as $line) {
                $quantity = (float) $line->quantity;
                $left = $quantity - (float) ($gone[$line->id] ?? 0) - ($closed ? (float) $line->closed_qty : 0.0);
                if ($quantity > 0 && $left > 0.0005) {
                    $amount += $line->htAmount() * $left / $quantity;
                }
            }
            $amount = round($amount, Money::SCALE);
            if ($amount > 0) {
                $out[] = ['sale_id' => $sale->id, 'number' => $sale->number, 'customer' => $sale->customer?->name, 'amount' => $amount];
            }
        }

        return ['date' => $date, 'total' => round(array_sum(array_column($out, 'amount')), Money::SCALE), 'sales' => $out];
    }

    public static function post(string $date, User $user): DeliveryCutoff
    {
        if ($date > now('Africa/Tunis')->toDateString()) {
            throw new InvalidTransition('This date is not over: deliveries can still change the amount.');
        }

        return DB::transaction(function () use ($date, $user) {
            if (DeliveryCutoff::whereDate('cutoff_date', $date)->where('status', 'posted')->lockForUpdate()->exists()) {
                throw new InvalidTransition('Undelivered sales are already deferred at this date.');
            }
            $p = self::preview($date);
            if ($p['total'] <= 0) {
                throw new InvalidTransition('Every sale was delivered at this date: nothing to defer.');
            }
            $cutoff = DeliveryCutoff::create(['cutoff_date' => $date, 'amount' => $p['total'], 'detail' => $p['sales'], 'created_by' => $user->id]);
            [$entry, $reversal] = self::entries($cutoff, $user);
            $cutoff->update(['entry_id' => $entry->id, 'reversal_entry_id' => $reversal->id]);

            return $cutoff->refresh();
        });
    }

    /** Undo a cut-off with the opposite entries on both dates. */
    public static function cancel(DeliveryCutoff $cutoff, User $user): DeliveryCutoff
    {
        return DB::transaction(function () use ($cutoff, $user) {
            $cutoff = DeliveryCutoff::lockForUpdate()->findOrFail($cutoff->id);
            if ($cutoff->status !== 'posted') {
                throw new InvalidTransition('This cut-off is already cancelled.');
            }
            self::entries($cutoff, $user, cancel: true);
            $cutoff->update(['status' => 'cancelled']);

            return $cutoff->refresh();
        });
    }

    /** The entry of the closing date and the opposite one of the next day (or both undone). */
    private static function entries(DeliveryCutoff $cutoff, User $user, bool $cancel = false): array
    {
        $day = $cutoff->cutoff_date;
        $title = ($cancel ? 'Annulation — ' : '')."Ventes facturées non livrées au {$day->format('d/m/Y')}";
        $post = function (string $date, bool $defer, string $memo) use ($cutoff, $user) {
            [$sales, $waiting] = $defer ? ['debit', 'credit'] : ['credit', 'debit'];
            $lines = [['account' => AccountMap::code('revenue'), $sales => (float) $cutoff->amount, 'label' => $memo]];
            foreach ($cutoff->detail as $s) {
                $lines[] = ['account' => AccountMap::code('deferred_income'), $waiting => (float) $s['amount'], 'label' => "{$s['number']} non livré"];
            }

            return AccountingService::post(lines: $lines, user: $user, memo: $memo, referenceType: 'delivery_cutoff',
                referenceId: $cutoff->id, date: $date, journalCode: Journal::MISC);
        };

        return [
            $post($day->toDateString(), ! $cancel, $title),
            $post($day->copy()->addDay()->toDateString(), $cancel, $title.' (extourne)'),
        ];
    }
}
