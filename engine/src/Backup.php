<?php

declare(strict_types=1);

namespace GameOffers\Engine;

use GameOffers\Engine\Store\Store;

/**
 * Copies the data of one site to another through a file that every version of the script can read.
 *
 * The file leaves out what belongs to one site: logins, passwords, the cron key, Discord webhooks, how email is sent, and update checks.
 */
final class Backup
{
    private const FORMAT = 'game-offers-backup';
    /** Raise this when older versions of the script could no longer read the file correctly. */
    private const VERSION = 1;
    private const SETTINGS = [
        'country', 'interval_hours', 'min_discount', 'sort', 'layout', 'per_page', 'suggestions',
        'genres', 'genres_replaced', EmailAlerts::SUGGESTIONS, EmailAlerts::PRICES, 'email_to',
        DiscordAlerts::SUGGESTIONS, DiscordAlerts::PRICES,
    ];
    /** Longest a restore may keep price checks waiting, in seconds. */
    private const LOCK = 300;

    /** @param array<string, Store> $stores by key */
    public function __construct(
        private readonly Database $db,
        private readonly Settings $settings,
        private readonly GameRepository $games,
        private readonly Suggestions $suggestions,
        private readonly array $stores,
    ) {
    }

    public function create(): string
    {
        $history = $this->games->priceHistory();
        $checks = $this->games->genreChecks();
        $games = [];
        foreach ($this->games->all() as $id => $game) {
            $listings = [];
            foreach ($game['listings'] as $store => $listing) {
                $listings[$store] = [
                    'store_id' => $listing['store_id'],
                    'title' => $listing['title'],
                    'url' => $listing['url'],
                    'base_price' => $listing['base_price'],
                    'sale_price' => $listing['sale_price'],
                    'discount' => $listing['discount'],
                    'currency' => $listing['currency'],
                    'country' => $listing['country'],
                    'checked_at' => $listing['checked_at'],
                    'history' => $history[$listing['id']] ?? [],
                ];
            }
            $games[] = [
                'title' => $game['title'],
                'cover_url' => $game['cover_url'],
                'active' => $game['active'],
                'created_at' => (int) $game['created_at'],
                'genres' => $game['genres'],
                'genres_by_admin' => $checks[$id]['by_admin'] ?? false,
                'genres_checked_at' => $checks[$id]['checked_at'] ?? 0,
                'listings' => (object) $listings,
            ];
        }
        $settings = [];
        foreach ($this->settingNames() as $name) {
            $settings[$name] = $this->settings->get($name);
        }

        return json_encode([
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'created_at' => time(),
            'settings' => $settings,
            'suggestions' => array_map(
                static fn (array $s): array => ['text' => $s['text'], 'created_at' => $s['created_at']],
                $this->suggestions->all(),
            ),
            'games' => $games,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Replace this site's games, prices, suggestions and settings with those in the file, or change nothing at all.
     *
     * @return array{games: int, created_at: int} what was in the file
     * @throws UserError
     */
    public function restore(string $file): array
    {
        $data = json_decode($file, true);
        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT) {
            throw new UserError('That file is not a Game Offers backup. Nothing was changed.');
        }
        if (!is_int($data['version'] ?? null) || $data['version'] > self::VERSION) {
            throw new UserError('That backup comes from a newer version of Game Offers. Update this site first. Nothing was changed.');
        }
        // Everything is checked before anything is replaced.
        $createdAt = self::time($data['created_at'] ?? null);
        $games = array_map($this->game(...), self::items($data['games'] ?? null));
        $suggestions = array_map(static fn (mixed $s): array => [
            'text' => self::text(self::items($s)['text'] ?? null, 255, true),
            'created_at' => self::time($s['created_at'] ?? null),
        ], self::items($data['suggestions'] ?? null));
        $settings = $this->settings($data['settings'] ?? null);
        $used = [];
        foreach ($games as $game) {
            foreach ($game['listings'] as $store => $listing) {
                self::check(!isset($used["$store $listing[store_id]"]));
                $used["$store $listing[store_id]"] = true;
            }
        }

        $token = $this->settings->lock(self::LOCK)
            ?? throw new UserError('Prices are being checked right now. Wait a minute and restore again. Nothing was changed.');
        try {
            $this->db->transaction(function () use ($games, $suggestions, $settings): void {
                $this->games->replaceAll($games);
                $this->suggestions->replaceAll($suggestions);
                foreach ($settings as $name => $value) {
                    if ($value === '') {
                        $this->settings->delete($name);
                    } else {
                        $this->settings->set($name, $value);
                    }
                }
            });
        } finally {
            $this->settings->unlock($token);
        }

        return ['games' => count($games), 'created_at' => $createdAt];
    }

    /** @return list<string> */
    private function settingNames(): array
    {
        $names = self::SETTINGS;
        foreach ($this->stores as $key => $store) {
            if ($store->affiliateExample() !== '') {
                array_push($names, "affiliate_on_$key", "affiliate_link_$key");
            }
        }

        return $names;
    }

    /** @return array<string, mixed> */
    private function game(mixed $game): array
    {
        $game = self::items($game);
        $listings = [];
        foreach (self::items($game['listings'] ?? null) as $key => $listing) {
            self::check(isset($this->stores[$key]));
            $listings[$key] = $this->listing($this->stores[$key], self::items($listing));
        }
        self::check($listings !== []);
        // A cover that is not https is never shown, so it is no reason to refuse the file.
        $cover = self::text($game['cover_url'] ?? null, 1000);
        $genres = [];
        foreach (self::items($game['genres'] ?? null) as $name) {
            $genres[] = self::genre($name);
        }

        return [
            'title' => self::text($game['title'] ?? null, 255, true),
            'cover_url' => str_starts_with($cover, 'https://') ? $cover : '',
            'active' => (bool) ($game['active'] ?? true),
            'created_at' => self::time($game['created_at'] ?? null),
            'genres' => array_values(array_unique($genres)),
            'genres_by_admin' => (bool) ($game['genres_by_admin'] ?? false),
            'genres_checked_at' => self::time($game['genres_checked_at'] ?? 0),
            'listings' => $listings,
        ];
    }

    /**
     * @param array<array-key, mixed> $listing
     * @return array<string, mixed>
     */
    private function listing(Store $store, array $listing): array
    {
        $id = self::text($listing['store_id'] ?? null, 20, true);
        $url = self::text($listing['url'] ?? null, 1000);
        self::check(ctype_digit($id) && str_starts_with($url, 'https://') && $store->ownsLink($url));
        $base = $listing['base_price'] ?? null;
        $sale = $listing['sale_price'] ?? null;
        self::check(($base === null) === ($sale === null));

        return [
            'store_id' => $id,
            'title' => self::text($listing['title'] ?? null, 255),
            'url' => $url,
            'base_price' => $base === null ? null : self::number($base),
            'sale_price' => $sale === null ? null : self::number($sale),
            'discount' => self::discount($listing['discount'] ?? null),
            'currency' => self::code($listing['currency'] ?? null, 3, $base === null),
            'country' => self::code($listing['country'] ?? null, 2, $base === null),
            'checked_at' => self::time($listing['checked_at'] ?? null),
            'history' => array_map(static function (mixed $row): array {
                $row = self::items($row);

                return [
                    self::number($row[0] ?? null),
                    self::number($row[1] ?? null),
                    self::discount($row[2] ?? null),
                    self::code($row[3] ?? null, 3),
                    self::code($row[4] ?? null, 2),
                    self::time($row[5] ?? null),
                ];
            }, array_values(self::items($listing['history'] ?? null))),
        ];
    }

    /** @return array<string, string> every setting that a backup holds; '' for one to put back to its default */
    private function settings(mixed $saved): array
    {
        $saved = self::items($saved);
        $settings = [];
        foreach ($this->settingNames() as $name) {
            $value = self::text($saved[$name] ?? '', 65535);
            self::check($value === '' || match (true) {
                $name === 'country' => Region::isValid($value),
                $name === 'interval_hours' => isset(Settings::INTERVALS[$value]),
                $name === 'min_discount' => ctype_digit($value) && (int) $value >= 1 && (int) $value <= 100,
                $name === 'sort' => isset(Settings::SORTS[$value]),
                $name === 'layout' => isset(Settings::LAYOUTS[$value]),
                $name === 'per_page' => ctype_digit($value) && (int) $value <= Settings::MAX_PER_PAGE,
                $name === 'email_to' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
                $name === 'genres' => array_map(self::genre(...), self::items(json_decode($value, true))) !== [] || $value === '[]',
                $name === 'genres_replaced' => array_filter(self::items(json_decode($value, true)), static fn (mixed $to): bool => $to !== '' && self::genre($to) === '') === [],
                str_starts_with($name, 'affiliate_link_') => AffiliateLinks::apply($value, 'https://www.gog.com/en/game/example') !== null,
                default => $value === '0' || $value === '1',
            });
            $settings[$name] = $value;
        }

        return $settings;
    }

    private static function check(bool $ok): void
    {
        if (!$ok) {
            throw new UserError('That backup is damaged or has been edited, so it cannot be used. Nothing was changed.');
        }
    }

    /** @return array<array-key, mixed> */
    private static function items(mixed $value): array
    {
        self::check(is_array($value));

        return $value;
    }

    private static function text(mixed $value, int $length, bool $required = false): string
    {
        self::check(is_string($value) && mb_strlen($value) <= $length && (!$required || trim($value) !== ''));

        return $value;
    }

    private static function genre(mixed $value): string
    {
        $value = self::text($value, Genres::MAX_LENGTH, true);
        self::check($value === Genres::tidy($value));

        return $value;
    }

    private static function number(mixed $value): int
    {
        self::check(is_int($value) && $value >= 0 && $value <= 2147483647);

        return $value;
    }

    /** A percentage, which is negative if a store asks more than the normal price. */
    private static function discount(mixed $value): int
    {
        self::check(is_int($value) && $value >= -2147483647 && $value <= 100);

        return $value;
    }

    /** A time in the future, from a server whose clock is wrong, would put off the next price check. */
    private static function time(mixed $value): int
    {
        self::check(is_int($value) && $value >= 0);

        return min($value, time());
    }

    /** A currency or country code. */
    private static function code(mixed $value, int $length, bool $optional = false): string
    {
        $value = self::text($value, $length);
        self::check($optional && $value === '' || preg_match("/^[A-Z]{{$length}}$/D", $value) === 1);

        return $value;
    }
}
