<?php

namespace App\Models\Concerns;

use App\Support\Money;

/**
 * FODEC and droit de consommation inside a VAT-inclusive line.
 *
 * Both are computed on the price before tax (HT) and are part of the TVA
 * base, so the line total breaks down as:
 *   TTC = HT + FODEC + DC + TVA,  TVA = (HT + FODEC + DC) × t
 * Needs `fodec_rate`, `duty_rate`, `tax_rate`, subtotal() and vatAmount().
 */
trait HasTurnoverTaxes
{
    /** Price before TVA, FODEC and droit de consommation. */
    public function htAmount(): float
    {
        $f = (float) $this->fodec_rate;
        $d = (float) $this->duty_rate;
        $base = round($this->subtotal() - $this->vatAmount(), Money::SCALE);   // the TVA base

        return $f > 0 || $d > 0 ? round($base / (1 + $f / 100 + $d / 100), Money::SCALE) : $base;
    }

    public function fodecAmount(): float
    {
        $f = (float) $this->fodec_rate;
        if ($f <= 0) {
            return 0.0;
        }
        $base = round($this->subtotal() - $this->vatAmount(), Money::SCALE);

        // Without a droit de consommation the FODEC takes the rounding, so the parts add up exactly.
        return (float) $this->duty_rate > 0
            ? round($this->htAmount() * $f / 100, Money::SCALE)
            : round($base - $this->htAmount(), Money::SCALE);
    }

    public function dutyAmount(): float
    {
        if ((float) $this->duty_rate <= 0) {
            return 0.0;
        }
        $base = round($this->subtotal() - $this->vatAmount(), Money::SCALE);

        return round($base - $this->htAmount() - $this->fodecAmount(), Money::SCALE);
    }
}
