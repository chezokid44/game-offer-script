<?php

declare(strict_types=1);

namespace GameOffers\Engine\Store;

use GameOffers\Engine\PriceQuote;
use GameOffers\Engine\Product;
use GameOffers\Engine\StoreException;

/** One shop. Adding a price source means adding another of these. */
interface Store
{
    /** Short name saved in the database, such as "steam". */
    public function key(): string;

    public function label(): string;

    /**
     * @return list<Product>
     * @throws StoreException
     */
    public function search(string $term, string $country): array;

    /** True when the text is a link to this store. */
    public function ownsLink(string $text): bool;

    /**
     * Find one game from its store link or its ID.
     *
     * @throws StoreException
     */
    public function find(string $linkOrId, string $country): ?Product;

    /**
     * The game's genres in English, or none when the store does not know the game.
     *
     * @return list<string>
     * @throws StoreException
     */
    public function genres(string $id): array;

    /** An example affiliate link for the settings page, or '' when the store has no affiliate programme. */
    public function affiliateExample(): string;

    /** Most IDs to send in one prices() call. */
    public function batchSize(): int;

    /**
     * Current prices, keyed by ID. A game with no price (free, unreleased or
     * no longer sold) maps to null.
     *
     * @param list<string> $ids
     * @return array<array-key, ?PriceQuote>
     * @throws StoreException
     */
    public function prices(array $ids, string $country): array;
}
