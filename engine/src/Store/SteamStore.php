<?php

declare(strict_types=1);

namespace GameOffers\Engine\Store;

use GameOffers\Engine\HttpClient;
use GameOffers\Engine\PriceQuote;
use GameOffers\Engine\Product;
use GameOffers\Engine\StoreException;

final class SteamStore implements Store
{
    private const API = 'https://store.steampowered.com/api/';

    public function __construct(private readonly HttpClient $http)
    {
    }

    public function key(): string
    {
        return 'steam';
    }

    public function label(): string
    {
        return 'Steam';
    }

    public function affiliateExample(): string
    {
        return '';
    }

    public function batchSize(): int
    {
        return 20;
    }

    public function search(string $term, string $country): array
    {
        $data = Json::decode($this->http->get(self::API . 'storesearch/?' . http_build_query([
            'term' => $term,
            'cc' => strtolower($country),
            'l' => 'en',
        ])));
        $products = [];
        foreach ($data['items'] ?? [] as $item) {
            // Bundles and packages have their own ID ranges, so only apps can be tracked.
            if (($item['type'] ?? '') !== 'app' || !isset($item['id'], $item['name'])) {
                continue;
            }
            $products[] = $this->product((string) $item['id'], $item['name'], $item['tiny_image'] ?? '');
        }

        return $products;
    }

    public function ownsLink(string $text): bool
    {
        return (bool) preg_match('~^(https?://)?(store\.steampowered\.com|steamcommunity\.com)/~i', $text);
    }

    public function find(string $linkOrId, string $country): ?Product
    {
        if ($this->ownsLink($linkOrId)) {
            if (!preg_match('~/app/(\d+)~', $linkOrId, $match)) {
                return null;
            }
            $linkOrId = $match[1];
        }
        if (!preg_match('/^\d{1,12}$/', $linkOrId)) {
            return null;
        }
        $data = Json::decode($this->http->get(self::API . 'appdetails?' . http_build_query([
            'appids' => $linkOrId,
            'cc' => strtolower($country),
            'l' => 'en',
            'filters' => 'basic',
        ])));
        $details = $data[$linkOrId]['data'] ?? null;
        if (!is_array($details) || !isset($details['name'])) {
            return null;
        }

        return $this->product($linkOrId, $details['name'], $details['header_image'] ?? '');
    }

    public function genres(string $id): array
    {
        $data = Json::decode($this->http->get(self::API . 'appdetails?' . http_build_query([
            'appids' => $id,
            'l' => 'en',
            'filters' => 'genres',
        ])));

        return array_column($data[$id]['data']['genres'] ?? [], 'description');
    }

    public function prices(array $ids, string $country): array
    {
        // Steam only accepts several IDs at once with this filter.
        $data = Json::decode($this->http->get(self::API . 'appdetails?' . http_build_query([
            'appids' => implode(',', $ids),
            'cc' => strtolower($country),
            'filters' => 'price_overview',
        ])));
        $quotes = [];
        foreach ($ids as $id) {
            if (!isset($data[$id])) {
                throw new StoreException('Steam left a game out of its reply.');
            }
            $price = $data[$id]['data']['price_overview'] ?? null;
            $quotes[$id] = is_array($price) ? new PriceQuote(
                (int) $price['initial'],
                (int) $price['final'],
                (int) $price['discount_percent'],
                (string) $price['currency'],
            ) : null;
        }

        return $quotes;
    }

    private function product(string $id, string $title, string $image): Product
    {
        return new Product('steam', $id, $title, "https://store.steampowered.com/app/$id/", $image);
    }
}
