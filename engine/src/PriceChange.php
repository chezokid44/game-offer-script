<?php

declare(strict_types=1);

namespace GameOffers\Engine;

/** The price of one listing before and after a check, in minor units. */
final readonly class PriceChange
{
    public function __construct(
        public int $gameId,
        public string $store,
        public string $url,
        public int $before,
        public PriceQuote $now,
    ) {
    }
}
