<?php

namespace App\Models\Concerns;

use App\Support\Money;

/**
 * VAT contained in a document line whose price is VAT-inclusive.
 * The model needs a `tax_rate` attribute (percent) and a subtotal() method
 * returning the inclusive line total.
 */
trait HasInclusiveVat
{
    public function vatAmount(): float
    {
        $rate = (float) $this->tax_rate;

        return $rate > 0 ? round($this->subtotal() * $rate / (100 + $rate), Money::SCALE) : 0.0;
    }
}
