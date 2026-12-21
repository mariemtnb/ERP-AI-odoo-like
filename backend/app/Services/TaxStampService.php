<?php

namespace App\Services;

use App\Models\CompanyProfile;
use App\Models\Sale;
use App\Support\Money;

/**
 * Timbre fiscal on customer invoices.
 *
 * Off unless enabled in Settings → Localization. The amount is the flat
 * `stamp_duty_amount` (1 TND in general), or — when `stamp_duty_brackets` is
 * set — the bracket for the invoice amount: a list of {from, amount}, the last
 * bracket whose `from` is ≤ the invoice total applies (Loi de finances 2026:
 * large stores pay 1 / 1.5 / 2 TND by amount). Customers can be exempt.
 * POS tickets are not invoices and carry no stamp.
 */
class TaxStampService
{
    public static function forAmount(float $invoiceTotal): float
    {
        $profile = CompanyProfile::current();
        if (! $profile->stamp_duty_enabled) {
            return 0.0;
        }

        $brackets = collect($profile->stamp_duty_brackets ?? [])
            ->filter(fn ($b) => isset($b['from'], $b['amount']))
            ->sortBy(fn ($b) => (float) $b['from'])
            ->values();
        if ($brackets->isEmpty()) {
            return round((float) $profile->stamp_duty_amount, Money::SCALE);
        }

        $amount = 0.0;
        foreach ($brackets as $b) {
            if ($invoiceTotal + Money::EPSILON >= (float) $b['from']) {
                $amount = (float) $b['amount'];
            }
        }

        return round($amount, Money::SCALE);
    }

    public static function forSale(Sale $sale): float
    {
        if ($sale->customer?->stamp_exempt) {
            return 0.0;
        }

        return self::forAmount((float) $sale->lines->sum(fn ($l) => $l->subtotal()));
    }
}
