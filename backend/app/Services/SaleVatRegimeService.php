<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\Customer;
use App\Models\Sale;
use App\Support\Money;
use App\Support\PrintLang;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sales outside the normal TVA: in suspension (art. 11 of the Code de la TVA
 * — exporters, totally exporting companies, on a purchase order stamped by
 * the tax office) or exempt (customer holding an exemption attestation).
 *
 * Applied when the sale is confirmed: the customer's document must be valid
 * on the sale date. Each line keeps its price before TVA (prices are TVA-
 * inclusive, so the TVA part is taken out), its rate is set to 0 and the rate
 * it would have carried is kept; for a suspension the TVA left uncharged is
 * recorded, as the invoice must show it.
 */
class SaleVatRegimeService
{
    public static function regimeFor(Customer $c): string
    {
        return in_array($c->vat_regime, ['suspension', 'exempt'], true) ? $c->vat_regime : 'normal';
    }

    /** @throws InvalidTransition when the customer's visa / attestation is missing or not valid on the sale date */
    public static function apply(Sale $sale): void
    {
        $c = $sale->customer;
        if (! $c || self::regimeFor($c) === 'normal' || $sale->vat_regime !== 'normal') {
            return;
        }
        $date = Carbon::parse($sale->sale_date ?? now())->startOfDay();
        $what = $c->vat_regime === 'suspension' ? 'purchase order stamped for suspension of TVA' : 'TVA exemption attestation';
        if (trim((string) $c->vat_document_number) === '') {
            throw new InvalidTransition("{$c->name} is set to sell {$c->vat_regime}: enter the number of the {$what} on the customer.");
        }
        if ($c->vat_document_valid_until && $c->vat_document_valid_until->lt($date)) {
            throw new InvalidTransition("The {$what} of {$c->name} ({$c->vat_document_number}) expired on {$c->vat_document_valid_until->format('d/m/Y')}.");
        }
        if ($c->vat_document_date && $c->vat_document_date->gt($date)) {
            throw new InvalidTransition("The {$what} of {$c->name} is dated after the sale.");
        }

        DB::transaction(function () use ($sale, $c) {
            $suspended = 0.0;
            foreach ($sale->lines as $line) {
                $rate = (float) $line->tax_rate;
                if ($rate <= 0) {
                    continue;
                }
                $before = $line->vatAmount();
                $suspended += $before;
                $line->update([
                    'unit_price' => round((float) $line->unit_price * 100 / (100 + $rate), Money::SCALE),
                    'suspended_rate' => $rate,
                    'tax_rate' => 0,
                ]);
            }
            $sale->update([
                'vat_regime' => $c->vat_regime,
                'vat_document_number' => $c->vat_document_number,
                'suspended_vat' => $c->vat_regime === 'suspension' ? round($suspended, Money::SCALE) : 0,
            ]);
            $sale->load('lines');
        });
    }

    /** Mention printed on the invoice, or null. */
    public static function mention(Sale $sale): ?string
    {
        return match ($sale->vat_regime) {
            'suspension' => PrintLang::text('Vente en suspension de TVA (art. 11 du Code de la TVA) — bon de commande visé n° {a}. TVA suspendue : {b} TND.',
                $sale->vat_document_number, number_format((float) $sale->suspended_vat, Money::SCALE, ',', ' ')),
            'exempt' => PrintLang::text("Vente exonérée de TVA — attestation d'exonération n° {a}.", $sale->vat_document_number),
            default => null,
        };
    }
}
