<?php

declare(strict_types=1);

namespace GameOffers\Engine;

use GameOffers\Engine\Store\Store;

/**
 * Tells the admin on Discord about new suggestions and price changes. Each kind is off until the admin turns it on.
 *
 * Anyone who has a webhook's address can post to its channel, so it is treated like a password:
 * it is never shown again after saving, and it is not in backups.
 */
final class DiscordAlerts
{
    public const SUGGESTIONS = 'discord_suggestions';
    public const PRICES = 'discord_prices';
    public const WEBHOOK = 'discord_webhook';
    /** Used for price changes instead of WEBHOOK, when there is one. */
    public const PRICES_WEBHOOK = 'discord_webhook_prices';

    /** Discord allows 4096 characters. It may count some of them, such as emoji, as two. */
    private const MAX_TEXT = 3500;
    /** Most messages for one price check, to stay well inside Discord's rate limit. */
    private const MAX_MESSAGES = 5;
    /** Longest to wait, in seconds, when Discord asks for a pause. A visitor may be waiting too. */
    private const MAX_PAUSE = 3;
    private const COLOUR = 0x5865F2;

    /** @param array<string, Store> $stores by key */
    public function __construct(
        private readonly Settings $settings,
        private readonly HttpClient $http,
        private readonly array $stores,
    ) {
    }

    /** @param self::SUGGESTIONS|self::PRICES $kind */
    public function isOn(string $kind): bool
    {
        return $this->settings->get($kind) === '1';
    }

    /** @param self::WEBHOOK|self::PRICES_WEBHOOK $name */
    public function hasWebhook(string $name): bool
    {
        return $this->settings->get($name) !== '';
    }

    /** True when an alert is on that has no webhook to go to, as after restoring a backup. */
    public function needsWebhook(): bool
    {
        return $this->isOn(self::SUGGESTIONS) && $this->webhook(self::SUGGESTIONS) === ''
            || $this->isOn(self::PRICES) && $this->webhook(self::PRICES) === '';
    }

    /**
     * @param array<self::WEBHOOK|self::PRICES_WEBHOOK, string> $webhooks the ones to change; '' removes one
     * @param bool $test true when a test message is about to be sent
     * @throws UserError when something is not valid, in which case nothing is saved
     */
    public function save(bool $suggestions, bool $prices, array $webhooks, string $adminUrl, bool $test = false): void
    {
        foreach ($webhooks as $name => $address) {
            $webhooks[$name] = $address === '' ? '' : self::tidy($address);
        }
        $webhooks += [
            self::WEBHOOK => $this->settings->get(self::WEBHOOK),
            self::PRICES_WEBHOOK => $this->settings->get(self::PRICES_WEBHOOK),
        ];
        $any = implode('', $webhooks) !== '';
        if ($suggestions && $webhooks[self::WEBHOOK] === '' || ($prices || $test) && !$any) {
            throw new UserError('Paste the address of a Discord webhook first.');
        }
        $this->settings->set(self::SUGGESTIONS, $suggestions ? '1' : '0');
        $this->settings->set(self::PRICES, $prices ? '1' : '0');
        foreach ($webhooks as $name => $address) {
            if ($address !== $this->settings->get($name)) {
                $this->settings->set($name, $address);
                // It was about the old address.
                $this->settings->delete('discord_error');
            }
        }
        $this->settings->setAdminUrl($adminUrl);
    }

    /** Why the last message could not be sent, or '' if it was. */
    public function lastError(): string
    {
        return $this->settings->get('discord_error');
    }

    public function suggestion(string $text): void
    {
        if ($this->isOn(self::SUGGESTIONS)) {
            $this->trySend(self::SUGGESTIONS, [[
                'New game suggestion',
                $this->suggested($text) . "\n\n" . self::link('Review it', $this->settings->adminLink('suggestions')),
            ]]);
        }
    }

    /** @param non-empty-list<array{title: string, changes: list<PriceChange>}> $games from one check */
    public function prices(array $games): void
    {
        if (!$this->isOn(self::PRICES)) {
            return;
        }
        $texts = [''];
        $listed = 0;
        foreach ($games as $game) {
            $block = '**' . self::escape($game['title']) . "**\n";
            foreach ($game['changes'] as $change) {
                $block .= self::link($this->stores[$change->store]->label(), $change->url) . ': ' . $change->summary() . "\n";
            }
            $last = array_key_last($texts);
            if ($texts[$last] !== '' && mb_strlen($texts[$last] . $block) > self::MAX_TEXT) {
                if (count($texts) === self::MAX_MESSAGES) {
                    break;
                }
                $texts[++$last] = '';
            }
            $texts[$last] .= "$block\n";
            $listed++;
        }
        $left = count($games) - $listed;
        $texts[array_key_last($texts)] .= ($left === 0 ? '' : "And $left more.\n") . self::link('See all your games', $this->settings->adminLink());
        $title = count($games) === 1 ? 'Price change' : 'Price changes: ' . count($games) . ' games';
        $this->trySend(self::PRICES, array_map(static fn (string $text): array => [$title, $text], $texts));
    }

    /**
     * Send a message to each saved webhook.
     *
     * @return int how many there are
     * @throws UserError when one could not be sent
     */
    public function test(): int
    {
        $webhooks = array_unique(array_filter([$this->settings->get(self::WEBHOOK), $this->settings->get(self::PRICES_WEBHOOK)]));
        foreach ($webhooks as $webhook) {
            $this->send($webhook, 'Test from Game Offers', 'Discord alerts from Game Offers are working.');
        }
        $this->settings->delete('discord_error');

        return count($webhooks);
    }

    /** @param self::SUGGESTIONS|self::PRICES $kind */
    private function webhook(string $kind): string
    {
        $own = $kind === self::PRICES ? $this->settings->get(self::PRICES_WEBHOOK) : '';

        return $own ?: $this->settings->get(self::WEBHOOK);
    }

    /**
     * A visitor or a price check must not fail because of Discord, so the admin pages show the problem instead.
     *
     * @param self::SUGGESTIONS|self::PRICES $kind
     * @param list<array{string, string}> $messages title and text of each
     */
    private function trySend(string $kind, array $messages): void
    {
        $webhook = $this->webhook($kind);
        if ($webhook === '') {
            return;
        }
        try {
            foreach ($messages as [$title, $text]) {
                $this->send($webhook, $title, $text);
            }
            if ($this->lastError() !== '') {
                $this->settings->delete('discord_error');
            }
        } catch (UserError $e) {
            $this->settings->set('discord_error', $e->getMessage());
        }
    }

    private function send(string $webhook, string $title, string $text): void
    {
        $body = json_encode([
            'embeds' => [['title' => $title, 'description' => $text, 'color' => self::COLOUR]],
            // Nobody is pinged, whatever a visitor or a store puts in a name.
            'allowed_mentions' => ['parse' => []],
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        // Without "wait", Discord does not say when it failed to post the message.
        $url = $webhook . (str_contains($webhook, '?') ? '&' : '?') . 'wait=true';
        try {
            [$status, $reply] = $this->http->postJson($url, $body);
            if ($status === 429) {
                $pause = json_decode($reply, true)['retry_after'] ?? null;
                if (is_numeric($pause) && $pause >= 0 && $pause <= self::MAX_PAUSE) {
                    usleep((int) ceil($pause * 1000000));
                    [$status] = $this->http->postJson($url, $body);
                }
            }
        } catch (StoreException $e) {
            throw new UserError('The Discord message could not be sent. ' . $e->getMessage());
        }
        if ($status < 200 || $status > 299) {
            throw new UserError('The Discord message could not be sent. ' . match (true) {
                $status === 401, $status === 404 => 'Discord does not know that webhook. It may have been deleted, or part of its address is missing.',
                $status === 429 => 'Discord asked us to slow down (HTTP 429).',
                default => "Discord returned an error (HTTP $status).",
            });
        }
    }

    /** Check a pasted address and write it in one way. Only Discord is accepted, so the site cannot be made to call others. */
    private static function tidy(string $address): string
    {
        if (!preg_match('~^https://(?:(?:canary|ptb)\.)?discord(?:app)?\.com/api/(?:v\d+/)?webhooks/(\d{5,25})/([\w-]{20,200})/?(?:\?(.*))?$~Di', $address, $match)) {
            throw new UserError('That is not a Discord webhook address. It looks like https://discord.com/api/webhooks/ followed by a number and a long code.');
        }
        parse_str($match[3] ?? '', $query);
        $thread = $query['thread_id'] ?? '';

        return "https://discord.com/api/webhooks/$match[1]/$match[2]" . (is_string($thread) && ctype_digit($thread) ? "?thread_id=$thread" : '');
    }

    /** A store link stays a link. Anything else is shown exactly as the visitor typed it. */
    private function suggested(string $text): string
    {
        if (preg_match('~^https://[\w./?=&%+-]+$~D', $text)) {
            foreach ($this->stores as $store) {
                if ($store->ownsLink($text)) {
                    return $text;
                }
            }
        }

        return self::escape($text);
    }

    private static function link(string $label, string $url): string
    {
        return "[$label](" . strtr($url, ['(' => '%28', ')' => '%29', ' ' => '%20']) . ')';
    }

    /** Keep Discord from reading formatting or links into someone else's text. */
    private static function escape(string $text): string
    {
        return addcslashes($text, '\\*_~`|<>[]()#');
    }
}
