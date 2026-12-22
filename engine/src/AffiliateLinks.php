<?php

declare(strict_types=1);

namespace GameOffers\Engine;

use GameOffers\Engine\Store\Store;

/** Turns a game's store link into one that goes through the site owner's affiliate link. */
final class AffiliateLinks
{
    /** Stands for the game's address in an affiliate link. */
    public const PLACEHOLDER = '{url}';

    public function __construct(private readonly Settings $settings)
    {
    }

    public function isEnabled(Store $store): bool
    {
        return $store->affiliateExample() !== '' && $this->settings->get('affiliate_on_' . $store->key()) === '1';
    }

    /** The affiliate link as the admin entered it. */
    public function saved(Store $store): string
    {
        return $this->settings->get('affiliate_link_' . $store->key());
    }

    public function save(Store $store, bool $enabled, string $link): void
    {
        if ($link !== '' && self::apply($link, 'https://www.gog.com/en/game/example') === null) {
            throw new UserError(
                "That {$store->label()} affiliate link cannot be used. It must start with https:// and look like {$store->affiliateExample()}. "
                . 'For any other kind of link, put ' . self::PLACEHOLDER . ' where the address of the game belongs.',
            );
        }
        $this->settings->set('affiliate_on_' . $store->key(), $enabled ? '1' : '0');
        $this->settings->set('affiliate_link_' . $store->key(), $link);
    }

    /** The affiliate link to one game, or null to link straight to the store. */
    public function forGame(Store $store, string $gameUrl): ?string
    {
        $link = $this->saved($store);

        return $link !== '' && $this->isEnabled($store) ? self::apply($link, $gameUrl) : null;
    }

    /** Returns null when it is not clear how the link should carry the game's address. */
    public static function apply(string $link, string $gameUrl): ?string
    {
        $parts = parse_url($link);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host']) || preg_match('/[\s"<>]/', $link)) {
            return null;
        }
        if (str_contains($link, self::PLACEHOLDER)) {
            return str_replace(self::PLACEHOLDER, rawurlencode($gameUrl), $link);
        }
        parse_str($parts['query'] ?? '', $query);
        if ($query === []) {
            return null;
        }

        // The store's own affiliate address, such as af.gog.com/?as=123: keep the host and code, add the game's path.
        $game = parse_url($gameUrl);
        $storeDomain = implode('.', array_slice(explode('.', $game['host']), -2));
        $host = strtolower($parts['host']);
        if ($host === $storeDomain || str_ends_with($host, ".$storeDomain")) {
            return "https://$host$game[path]?" . http_build_query($query);
        }

        // A network's tracking link with the destination in "url". Adtraction's general link leaves it out. It uses
        // several domains, such as go.adt256.com, so know it by its shape. "url" has to be the last parameter.
        $isAdtraction = ($parts['path'] ?? '') === '/t/t' && isset($query['a'], $query['as']);
        if (isset($query['url']) || $isAdtraction) {
            unset($query['url']);

            return "https://$host" . ($parts['path'] ?? '/') . '?' . http_build_query($query + ['url' => $gameUrl]);
        }

        return null;
    }
}
