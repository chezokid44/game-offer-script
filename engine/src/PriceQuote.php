<?php

declare(strict_types=1);

namespace GameOffers\Engine;

/** A price in minor units (pence, cents). */
final readonly class PriceQuote
{
    public function __construct(
        public int $base,
        public int $sale,
        public int $discount,
        public string $currency,
    ) {
    }
}
