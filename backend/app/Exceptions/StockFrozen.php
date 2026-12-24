<?php

namespace App\Exceptions;

use App\Models\Product;

/**
 * A stock movement refused because the product is being counted in that
 * warehouse. Extends InsufficientStock so every caller that already turns a
 * stock refusal into a 4xx answer handles it the same way.
 */
class StockFrozen extends InsufficientStock
{
    public function __construct(Product $product, string $countNumber)
    {
        parent::__construct($product, 0);
        $this->message = "{$product->sku} is being counted ({$countNumber}): its stock in this warehouse is frozen until the count is validated or cancelled.";
    }
}
