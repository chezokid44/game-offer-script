<?php

declare(strict_types=1);

namespace GameOffers\Engine;

/** Games and their store listings, as plain rows. Each game row has "listings" keyed by store, and "genres". */
final class GameRepository
{
    private readonly string $games;
    private readonly string $listings;
    private readonly string $prices;
    private readonly string $genres;
    private readonly string $genreChecks;

    public function __construct(private readonly Database $db)
    {
        $this->games = $db->prefix() . 'go_games';
        $this->listings = $db->prefix() . 'go_listings';
        $this->prices = $db->prefix() . 'go_prices';
        $this->genres = $db->prefix() . 'go_genres';
        $this->genreChecks = $db->prefix() . 'go_genre_checks';
    }

    /** @return array<int, array<string, mixed>> keyed by game ID, in title order */
    public function all(): array
    {
        return $this->withDetails(
            $this->db->select("SELECT * FROM {$this->games} ORDER BY LOWER(title), id"),
            $this->db->select("SELECT * FROM {$this->listings} ORDER BY id"),
            $this->db->select("SELECT * FROM {$this->genres} ORDER BY LOWER(name), id"),
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->withDetails(
            $this->db->select("SELECT * FROM {$this->games} WHERE id = ?", [$id]),
            $this->db->select("SELECT * FROM {$this->listings} WHERE game_id = ?", [$id]),
            $this->db->select("SELECT * FROM {$this->genres} WHERE game_id = ? ORDER BY LOWER(name), id", [$id]),
        )[$id] ?? null;
    }

    /** @param list<Product> $products at most one per store */
    public function add(string $title, array $products): int
    {
        if ($products === []) {
            throw new UserError('Choose a match on at least one store.');
        }
        foreach ($products as $product) {
            $this->assertFree($product, 0);
        }
        $cover = '';
        foreach ($products as $product) {
            $cover = $cover ?: $product->image;
        }
        $this->db->execute(
            "INSERT INTO {$this->games} (title, cover_url, active, created_at) VALUES (?, ?, 1, ?)",
            [self::clip($title ?: $products[0]->title), $cover, time()],
        );
        $id = $this->db->lastInsertId();
        foreach ($products as $product) {
            $this->insertListing($id, $product);
        }

        return $id;
    }

    /** @param array<string, ?Product> $products by store; null removes the listing, a missing store is left alone */
    public function update(int $id, string $title, string $cover, array $products): void
    {
        $game = $this->find($id) ?? throw new UserError('That game no longer exists.');
        $remaining = array_filter(array_merge($game['listings'], $products));
        if ($remaining === []) {
            throw new UserError('A game needs a match on at least one store. Delete the game instead?');
        }
        foreach (array_filter($products) as $product) {
            $this->assertFree($product, $id);
        }
        $this->db->execute("UPDATE {$this->games} SET title = ?, cover_url = ? WHERE id = ?", [self::clip($title), $cover, $id]);
        foreach ($products as $store => $product) {
            $current = $game['listings'][$store] ?? null;
            if ($current !== null && $current['store_id'] === $product?->id) {
                continue;
            }
            if ($current !== null) {
                $this->db->execute("DELETE FROM {$this->prices} WHERE listing_id = ?", [$current['id']]);
                $this->db->execute("DELETE FROM {$this->listings} WHERE id = ?", [$current['id']]);
            }
            if ($product !== null) {
                $this->insertListing($id, $product);
            }
        }
    }

    /** @param list<string> $names */
    public function setGenres(int $id, array $names): void
    {
        $this->db->execute("DELETE FROM {$this->genres} WHERE game_id = ?", [$id]);
        foreach ($names as $name) {
            $this->db->execute("INSERT INTO {$this->genres} (game_id, name) VALUES (?, ?)", [$id, $name]);
        }
    }

    /** @return array<int, array{by_admin: bool, checked_at: int}> by game ID, without games never looked up or edited */
    public function genreChecks(): array
    {
        $result = [];
        foreach ($this->db->select("SELECT * FROM {$this->genreChecks}") as $row) {
            $result[(int) $row['game_id']] = ['by_admin' => (bool) $row['by_admin'], 'checked_at' => (int) $row['checked_at']];
        }

        return $result;
    }

    public function saveGenreCheck(int $id, bool $byAdmin, int $checkedAt): void
    {
        $this->db->execute("REPLACE INTO {$this->genreChecks} (game_id, by_admin, checked_at) VALUES (?, ?, ?)", [$id, (int) $byAdmin, $checkedAt]);
    }

    public function setActive(int $id, bool $active): void
    {
        $this->db->execute("UPDATE {$this->games} SET active = ? WHERE id = ?", [(int) $active, $id]);
    }

    public function delete(int $id): void
    {
        $this->db->execute("DELETE FROM {$this->prices} WHERE listing_id IN (SELECT id FROM {$this->listings} WHERE game_id = ?)", [$id]);
        $this->db->execute("DELETE FROM {$this->listings} WHERE game_id = ?", [$id]);
        $this->db->execute("DELETE FROM {$this->genres} WHERE game_id = ?", [$id]);
        $this->db->execute("DELETE FROM {$this->genreChecks} WHERE game_id = ?", [$id]);
        $this->db->execute("DELETE FROM {$this->games} WHERE id = ?", [$id]);
    }

    /**
     * Every price change, oldest first.
     *
     * @return array<int, list<array{int, int, int, string, string, int}>> by listing ID:
     *         normal price, sale price, discount, currency, country and time
     */
    public function priceHistory(): array
    {
        $result = [];
        foreach ($this->db->select("SELECT * FROM {$this->prices} ORDER BY id") as $row) {
            $result[(int) $row['listing_id']][] = [
                (int) $row['base_price'], (int) $row['sale_price'], (int) $row['discount'],
                $row['currency'], $row['country'], (int) $row['checked_at'],
            ];
        }

        return $result;
    }

    /** @param list<array<string, mixed>> $games as Backup reads them */
    public function replaceAll(array $games): void
    {
        foreach ([$this->prices, $this->listings, $this->genres, $this->genreChecks, $this->games] as $table) {
            $this->db->execute("DELETE FROM $table");
        }
        foreach ($games as $game) {
            $this->db->execute(
                "INSERT INTO {$this->games} (title, cover_url, active, created_at) VALUES (?, ?, ?, ?)",
                [$game['title'], $game['cover_url'], (int) $game['active'], $game['created_at']],
            );
            $id = $this->db->lastInsertId();
            $this->setGenres($id, $game['genres']);
            $this->saveGenreCheck($id, $game['genres_by_admin'], $game['genres_checked_at']);
            foreach ($game['listings'] as $store => $listing) {
                $this->db->execute(
                    "INSERT INTO {$this->listings} (game_id, store, store_id, title, url, base_price, sale_price, discount, currency, country, attempted_at, checked_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        $id, $store, $listing['store_id'], $listing['title'], $listing['url'], $listing['base_price'], $listing['sale_price'],
                        $listing['discount'], $listing['currency'], $listing['country'], $listing['checked_at'], $listing['checked_at'],
                    ],
                );
                $listingId = $this->db->lastInsertId();
                // Many rows at a time, because a long history is slow to add one by one.
                foreach (array_chunk($listing['history'], 100) as $rows) {
                    $this->db->execute(
                        "INSERT INTO {$this->prices} (listing_id, base_price, sale_price, discount, currency, country, checked_at) VALUES "
                        . implode(', ', array_fill(0, count($rows), '(?, ?, ?, ?, ?, ?, ?)')),
                        array_merge(...array_map(static fn (array $row): array => [$listingId, ...$row], $rows)),
                    );
                }
            }
        }
    }

    /** Make every price due for a check. */
    public function expireAll(): void
    {
        $this->db->execute("UPDATE {$this->listings} SET attempted_at = 0");
    }

    /**
     * Listings of active games last tried at or before $before, or that failed
     * and were last tried at or before $retryBefore. Oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function due(int $before, int $retryBefore): array
    {
        return $this->castListings($this->db->select(
            "SELECT l.* FROM {$this->listings} l INNER JOIN {$this->games} g ON g.id = l.game_id
             WHERE g.active = 1 AND (l.attempted_at <= ? OR (l.error <> '' AND l.attempted_at <= ?))
             ORDER BY l.attempted_at, l.id",
            [$before, $retryBefore],
        ));
    }

    /**
     * @param array<string, mixed> $listing
     * @return int|null the sale price that $quote replaces, or null when there is nothing to compare it with
     */
    public function savePrice(array $listing, ?PriceQuote $quote, string $country, int $now): ?int
    {
        $changed = $quote !== null && (
            $listing['base_price'] !== $quote->base
            || $listing['sale_price'] !== $quote->sale
            || $listing['currency'] !== $quote->currency
        );
        $this->db->execute(
            "UPDATE {$this->listings} SET base_price = ?, sale_price = ?, discount = ?, currency = ?, country = ?,
             attempted_at = ?, checked_at = ?, error = '' WHERE id = ?",
            [$quote?->base, $quote?->sale, $quote->discount ?? 0, $quote->currency ?? '', $country, $now, $now, $listing['id']],
        );
        if (!$changed) {
            return null;
        }
        // From the history, because a listing without a price for a while has lost its last one.
        $last = $this->db->select(
            "SELECT sale_price, currency, country FROM {$this->prices} WHERE listing_id = ? ORDER BY id DESC LIMIT 1",
            [$listing['id']],
        )[0] ?? null;
        $this->db->execute(
            "INSERT INTO {$this->prices} (listing_id, base_price, sale_price, discount, currency, country, checked_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)",
            [$listing['id'], $quote->base, $quote->sale, $quote->discount, $quote->currency, $country, $now],
        );

        return $last !== null && $last['currency'] === $quote->currency && $last['country'] === $country ? (int) $last['sale_price'] : null;
    }

    /** Keep the last price and record why it could not be refreshed. */
    public function saveError(int $listingId, string $error, int $now): void
    {
        $this->db->execute(
            "UPDATE {$this->listings} SET attempted_at = ?, error = ? WHERE id = ?",
            [$now, self::clip($error), $listingId],
        );
    }

    private function assertFree(Product $product, int $gameId): void
    {
        $rows = $this->db->select(
            "SELECT g.title FROM {$this->listings} l INNER JOIN {$this->games} g ON g.id = l.game_id
             WHERE l.store = ? AND l.store_id = ? AND l.game_id <> ?",
            [$product->store, $product->id, $gameId],
        );
        if ($rows !== []) {
            throw new UserError(sprintf('"%s" is already in your list, under "%s".', $product->title, $rows[0]['title']));
        }
    }

    private function insertListing(int $gameId, Product $product): void
    {
        $this->db->execute(
            "INSERT INTO {$this->listings} (game_id, store, store_id, title, url) VALUES (?, ?, ?, ?, ?)",
            [$gameId, $product->store, $product->id, self::clip($product->title), $product->url],
        );
    }

    /**
     * @param list<array<string, mixed>> $games
     * @param list<array<string, mixed>> $listings
     * @param list<array<string, mixed>> $genres
     * @return array<int, array<string, mixed>>
     */
    private function withDetails(array $games, array $listings, array $genres): array
    {
        $result = [];
        foreach ($games as $game) {
            $game['id'] = (int) $game['id'];
            $game['active'] = (bool) $game['active'];
            $game['listings'] = [];
            $game['genres'] = [];
            $result[$game['id']] = $game;
        }
        foreach ($this->castListings($listings) as $listing) {
            if (isset($result[$listing['game_id']])) {
                $result[$listing['game_id']]['listings'][$listing['store']] = $listing;
            }
        }
        foreach ($genres as $genre) {
            if (isset($result[(int) $genre['game_id']])) {
                $result[(int) $genre['game_id']]['genres'][] = $genre['name'];
            }
        }

        return $result;
    }

    /**
     * WordPress and Joomla return every column as a string.
     *
     * @param list<array<string, mixed>> $listings
     * @return list<array<string, mixed>>
     */
    private function castListings(array $listings): array
    {
        foreach ($listings as &$listing) {
            foreach (['id', 'game_id', 'discount', 'attempted_at', 'checked_at'] as $column) {
                $listing[$column] = (int) $listing[$column];
            }
            foreach (['base_price', 'sale_price'] as $column) {
                $listing[$column] = $listing[$column] === null ? null : (int) $listing[$column];
            }
        }

        return $listings;
    }

    private static function clip(string $text): string
    {
        return mb_substr(trim($text), 0, 255);
    }
}
