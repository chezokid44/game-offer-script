<?php

declare(strict_types=1);

namespace GameOffers\Engine\Store;

use GameOffers\Engine\HttpClient;
use GameOffers\Engine\PriceQuote;
use GameOffers\Engine\Product;
use GameOffers\Engine\Region;
use GameOffers\Engine\StoreException;

final class GogStore implements Store
{
    public function __construct(private readonly HttpClient $http)
    {
    }

    public function key(): string
    {
        return 'gog';
    }

    public function label(): string
    {
        return 'GOG';
    }

    public function affiliateExample(): string
    {
        return 'https://go.adt256.com/t/t?a=1578845458&as=1234567890&t=2&tk=1';
    }

    public function batchSize(): int
    {
        return 20;
    }

    public function search(string $term, string $country): array
    {
        return array_map(
            static fn (array $item): Product => new Product(
                'gog',
                (string) $item['id'],
                $item['title'],
                'https://www.gog.com/en/game/' . $item['slug'],
                $item['coverHorizontal'] ?? '',
                match ($item['productType'] ?? '') {
                    'dlc' => 'DLC',
                    'extras' => 'Extras',
                    default => '',
                },
            ),
            $this->catalog($term, $country, 12),
        );
    }

    public function ownsLink(string $text): bool
    {
        return (bool) preg_match('~^(https?://)?(www\.)?gog\.com/~i', $text);
    }

    public function find(string $linkOrId, string $country): ?Product
    {
        if ($this->ownsLink($linkOrId)) {
            if (!preg_match('~/game/([a-z0-9_-]+)~i', $linkOrId, $match)) {
                return null;
            }
            $linkOrId = $this->idFromSlug(strtr(strtolower($match[1]), '-', '_'), $country);
        }
        if ($linkOrId === null || !preg_match('/^\d{1,20}$/', $linkOrId)) {
            return null;
        }
        try {
            $data = Json::decode($this->http->get("https://api.gog.com/products/$linkOrId?locale=en-US"));
        } catch (StoreException $e) {
            if ($e->getCode() === 404) {
                return null;
            }
            throw $e;
        }
        if (!isset($data['title'], $data['slug'])) {
            return null;
        }
        $image = $data['images']['logo2x'] ?? '';

        return new Product(
            'gog',
            $linkOrId,
            $data['title'],
            'https://www.gog.com/en/game/' . $data['slug'],
            str_starts_with($image, '//') ? "https:$image" : $image,
        );
    }

    public function genres(string $id): array
    {
        try {
            $data = Json::decode($this->http->get("https://api.gog.com/v2/games/$id?locale=en-US"));
        } catch (StoreException $e) {
            if ($e->getCode() === 404) {
                return [];
            }
            throw $e;
        }

        return array_column($data['_embedded']['tags'] ?? [], 'name');
    }

    public function prices(array $ids, string $country): array
    {
        $currency = Region::currency($country);
        $data = Json::decode($this->http->get('https://api.gog.com/products/prices?' . http_build_query([
            'ids' => implode(',', $ids),
            'countryCode' => $country,
            'currency' => $currency,
        ])));
        if (!isset($data['_embedded']['items'])) {
            throw new StoreException('GOG sent a reply without prices.');
        }
        // GOG silently leaves out games it does not sell.
        $quotes = array_fill_keys($ids, null);
        foreach ($data['_embedded']['items'] as $item) {
            $id = (string) ($item['_embedded']['product']['id'] ?? '');
            foreach ($item['_embedded']['prices'] ?? [] as $price) {
                if (($price['currency']['code'] ?? '') !== $currency || !array_key_exists($id, $quotes)) {
                    continue;
                }
                // Amounts look like "1599 GBP", in minor units.
                $base = (int) $price['basePrice'];
                $sale = (int) $price['finalPrice'];
                if ($base > 0) {
                    $quotes[$id] = new PriceQuote($base, $sale, (int) round(($base - $sale) * 100 / $base), $currency);
                }
            }
        }

        return $quotes;
    }

    /**
     * GOG has no lookup by slug, so search for the words in it. A game can be
     * renamed after its slug was made, so drop words from the end until it shows up.
     */
    private function idFromSlug(string $slug, string $country): ?string
    {
        $words = array_slice(array_values(array_filter(explode('_', $slug), strlen(...))), 0, 8);
        for ($attempt = 0; $words !== [] && $attempt < 5; $attempt++) {
            foreach ($this->catalog(implode(' ', $words), $country, 48) as $item) {
                if ($item['slug'] === $slug) {
                    return (string) $item['id'];
                }
            }
            $words = array_slice($words, 0, count($words) > 4 ? -2 : -1);
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function catalog(string $term, string $country, int $limit): array
    {
        $data = Json::decode($this->http->get('https://catalog.gog.com/v1/catalog?' . http_build_query([
            'query' => 'like:' . $term,
            'countryCode' => $country,
            'currencyCode' => Region::currency($country),
            'locale' => 'en-US',
            'limit' => $limit,
        ])));

        return array_values(array_filter(
            $data['products'] ?? [],
            static fn (mixed $item): bool => is_array($item) && isset($item['id'], $item['slug'], $item['title']),
        ));
    }
}
