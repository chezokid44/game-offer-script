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

    /** Such as "down to £5.00, was £8.00 (50% off the full price of £10.00)". */
    public function summary(): string
    {
        $now = $this->now;
        $text = sprintf(
            '%s to %s, was %s',
            $now->sale < $this->before ? 'down' : 'up',
            Format::price($now->sale, $now->currency),
            Format::price($this->before, $now->currency),
        );
        if ($now->sale < $now->base) {
            $text .= sprintf(' (%d%% off the full price of %s)', $now->discount, Format::price($now->base, $now->currency));
        }

        return $text;
    }
}
