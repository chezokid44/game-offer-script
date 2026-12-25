<?php

declare(strict_types=1);

namespace GameOffers\Engine;

use GameOffers\Engine\Store\GogStore;
use GameOffers\Engine\Store\SteamStore;
use GameOffers\Engine\Store\Store;

/** Puts the parts together. Each platform creates one of these with its own database. */
final class Engine
{
    public readonly Settings $settings;
    public readonly GameRepository $games;
    public readonly PriceChecker $checker;
    public readonly Genres $genres;
    public readonly Offers $offers;
    public readonly AffiliateLinks $affiliates;
    public readonly EmailAlerts $alerts;
    public readonly DiscordAlerts $discord;
    public readonly Suggestions $suggestions;
    public readonly Updates $updates;
    public readonly Backup $backup;
    /** @var array<string, Store> */
    public readonly array $stores;

    public function __construct(
        Database $db,
        Mailer $mailer,
        HttpClient $http = new CurlHttpClient(),
        int $pauseMs = 1000,
        string $version = Version::NUMBER,
    ) {
        $this->settings = new Settings($db);
        $this->games = new GameRepository($db);
        $this->stores = ['steam' => new SteamStore($http), 'gog' => new GogStore($http)];
        $this->alerts = new EmailAlerts($this->settings, $mailer, $this->stores);
        $this->discord = new DiscordAlerts($this->settings, $http, $this->stores);
        $alerts = new Alerts($this->games, $this->alerts, $this->discord);
        $this->checker = new PriceChecker($this->games, $this->settings, $this->stores, $alerts, $pauseMs);
        $this->genres = new Genres($this->games, $this->settings, $this->stores, min($pauseMs, 250));
        $this->offers = new Offers($this->games, $this->settings);
        $this->affiliates = new AffiliateLinks($this->settings);
        $this->suggestions = new Suggestions($db, $this->settings, $this->games, $alerts);
        $this->updates = new Updates($this->settings, $http, $version);
        $this->backup = new Backup($db, $this->settings, $this->games, $this->suggestions, $this->stores);
    }
}
