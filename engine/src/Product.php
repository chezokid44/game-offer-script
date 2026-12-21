<?php

declare(strict_types=1);

namespace GameOffers\Engine;

/** A game as listed by one store. */
final readonly class Product
{
    public function __construct(
        public string $store,
        public string $id,
        public string $title,
        public string $url,
        public string $image = '',
        public string $note = '',
    ) {
    }
}
