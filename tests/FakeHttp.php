<?php

declare(strict_types=1);

use GameOffers\Engine\HttpClient;
use GameOffers\Engine\StoreException;

/** Plays both stores, in the reply formats seen on 21 December 2026. */
final class FakeHttp implements HttpClient
{
    /** @var array<string, array{int, int}> Steam ID => [normal, sale] */
    public array $steam = [];
    /** @var array<string, array{int, int}> GOG ID => [normal, sale] */
    public array $gog = [];
    /** @var array<string, list<string>> genres by ID, for both stores */
    public array $genres = [];
    /** @var array<string, string> GOG slug => ID, in the catalogue */
    public array $catalog = [];
    /** The updates.json of the newest release. */
    public string $feed = '';
    /** The zip attached to it. */
    public string $zip = '';
    /** Host that answers with HTTP 429. */
    public string $failing = '';
    /** @var list<string> */
    public array $requests = [];

    /** @var list<array{string, array<string, mixed>}> URL and message of each post */
    public array $posts = [];
    /** @var list<array{int, string}> replies to the next posts, before going back to success */
    public array $replies = [];

    public function postJson(string $url, string $json): array
    {
        $this->posts[] = [$url, json_decode($json, true, flags: JSON_THROW_ON_ERROR)];

        return array_shift($this->replies) ?? [200, '{}'];
    }

    public function get(string $url): string
    {
        $this->requests[] = $url;
        $host = (string) parse_url($url, PHP_URL_HOST);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        if ($host === $this->failing) {
            throw StoreException::forStatus(429);
        }

        if ($host === 'github.com') {
            return str_ends_with($url, '/updates.json') ? $this->feed : $this->zip;
        }

        return json_encode(match (true) {
            str_contains($url, 'appdetails') && $query['filters'] === 'basic' => $this->steamDetails($query['appids']),
            str_contains($url, 'appdetails') && $query['filters'] === 'genres' => [$query['appids'] => ['success' => true, 'data' => [
                'genres' => array_map(static fn (string $name): array => ['id' => '1', 'description' => $name], $this->genres[$query['appids']] ?? []),
            ]]],
            (bool) preg_match('~/v2/games/(\d+)~', $url, $m) => ['_embedded' => [
                'tags' => array_map(static fn (string $name): array => ['id' => 1, 'name' => $name], $this->genres[$m[1]] ?? []),
            ]],
            str_contains($url, 'appdetails') => $this->steamPrices(explode(',', $query['appids']), $query['cc']),
            str_contains($url, 'storesearch') => ['items' => [
                ['type' => 'app', 'id' => 10, 'name' => 'Game™ One', 'tiny_image' => 'https://img.example/10.jpg'],
                ['type' => 'sub', 'id' => 11, 'name' => 'Game One Bundle'],
            ]],
            str_contains($url, 'products/prices') => $this->gogPrices(explode(',', $query['ids']), $query['currency']),
            $host === 'catalog.gog.com' => ['products' => array_map(
                static fn (string $slug, string $id): array => ['id' => $id, 'slug' => $slug, 'title' => "GOG $id", 'productType' => 'game'],
                array_keys($this->catalog),
                $this->catalog,
            )],
            (bool) preg_match('~^/products/(\d+)$~', (string) parse_url($url, PHP_URL_PATH), $m) => [
                'title' => "GOG $m[1]", 'slug' => "gog_$m[1]", 'images' => ['logo2x' => '//img.example/g.jpg'],
            ],
        }, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function steamDetails(string $id): array
    {
        return [$id => isset($this->steam[$id])
            ? ['success' => true, 'data' => ['name' => "Steam $id", 'header_image' => "https://img.example/$id.jpg"]]
            : ['success' => false]];
    }

    /**
     * @param list<string> $ids
     * @return array<string, mixed>
     */
    private function steamPrices(array $ids, string $country): array
    {
        $reply = [];
        foreach ($ids as $id) {
            // Free and unreleased games come back with an empty list.
            $reply[$id] = ['success' => true, 'data' => []];
            if (isset($this->steam[$id])) {
                [$base, $sale] = $this->steam[$id];
                $reply[$id]['data'] = ['price_overview' => [
                    'currency' => $country === 'gb' ? 'GBP' : 'EUR',
                    'initial' => $base,
                    'final' => $sale,
                    'discount_percent' => (int) round(($base - $sale) * 100 / $base),
                ]];
            }
        }

        return $reply;
    }

    /**
     * @param list<string> $ids
     * @return array<string, mixed>
     */
    private function gogPrices(array $ids, string $currency): array
    {
        $items = [];
        foreach (array_intersect_key($this->gog, array_flip($ids)) as $id => [$base, $sale]) {
            $items[] = ['_embedded' => [
                'prices' => [['currency' => ['code' => $currency], 'basePrice' => "$base $currency", 'finalPrice' => "$sale $currency"]],
                'product' => ['id' => $id],
            ]];
        }

        return ['_embedded' => ['items' => $items]];
    }
}
