<?php

declare(strict_types=1);

namespace GameOffers\Engine;

/** Decides which games are on offer, using saved prices only. */
final class Offers
{
    /** A price older than this is too old to call an offer. */
    public const MAX_AGE = 86400;

    public function __construct(private readonly GameRepository $games, private readonly Settings $settings)
    {
    }

    /**
     * @param string $store only offers at this store, or '' for all
     * @param string $sort one of Settings::SORTS, or '' for the site's setting
     * @return list<array<string, mixed>> games whose "offers" hold the discounted listings, cheapest first
     */
    public function current(string $store = '', string $sort = ''): array
    {
        $result = [];
        foreach ($this->games->all() as $game) {
            if (!$game['active']) {
                continue;
            }
            $offers = array_values(array_filter(
                $game['listings'],
                fn (array $l): bool => ($store === '' || $l['store'] === $store) && $this->isOffer($l),
            ));
            if ($offers === []) {
                continue;
            }
            usort($offers, static fn (array $a, array $b): int => $a['sale_price'] <=> $b['sale_price']);
            $game['offers'] = $offers;
            $result[] = $game;
        }
        $sort = isset(Settings::SORTS[$sort]) ? $sort : $this->settings->sort();
        // all() is in name order and usort is stable, so ties stay in name order.
        if ($sort === 'price') {
            usort($result, static fn (array $a, array $b): int => $a['offers'][0]['sale_price'] <=> $b['offers'][0]['sale_price']);
        } elseif ($sort === 'discount') {
            $best = static fn (array $game): int => max(array_column($game['offers'], 'discount'));
            usort($result, static fn (array $a, array $b): int => $best($b) <=> $best($a));
        }

        return $result;
    }

    /** @param array<string, mixed> $listing */
    public function isOffer(array $listing): bool
    {
        return $listing['sale_price'] !== null
            && $listing['sale_price'] < $listing['base_price']
            && $listing['discount'] >= $this->settings->minDiscount()
            && $listing['country'] === $this->settings->country()
            && $listing['checked_at'] > time() - self::MAX_AGE;
    }
}
