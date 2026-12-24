<?php

declare(strict_types=1);

namespace GameOffers\Engine;

use GameOffers\Engine\Store\Store;

/** Tells the admin by email about new suggestions and price changes. Each kind is off until the admin turns it on. */
final class EmailAlerts
{
    public const SUGGESTIONS = 'email_suggestions';
    public const PRICES = 'email_prices';

    /** @param array<string, Store> $stores by key */
    public function __construct(
        private readonly Settings $settings,
        private readonly Mailer $mailer,
        private readonly GameRepository $games,
        private readonly array $stores,
    ) {
    }

    /** @param self::SUGGESTIONS|self::PRICES $kind */
    public function isOn(string $kind): bool
    {
        return $this->settings->get($kind) === '1';
    }

    /** The address entered by the admin, or '' to use the site's own. */
    public function savedRecipient(): string
    {
        return $this->settings->get('email_to');
    }

    public function defaultRecipient(): string
    {
        return $this->mailer->defaultRecipient();
    }

    /**
     * @param string $adminUrl full address of the admin section. Saved because scheduled checks do not know it,
     *                         and a visitor's request could name the wrong site.
     */
    public function save(bool $suggestions, bool $prices, string $to, string $adminUrl): void
    {
        $this->settings->set(self::SUGGESTIONS, $suggestions ? '1' : '0');
        $this->settings->set(self::PRICES, $prices ? '1' : '0');
        $this->settings->set('email_to', $to);
        $this->settings->set('email_admin_url', $adminUrl);
    }

    /** Why the last email could not be sent, or '' if it was. */
    public function lastError(): string
    {
        return $this->settings->get('email_error');
    }

    public function suggestion(string $text): void
    {
        if ($this->isOn(self::SUGGESTIONS)) {
            $this->trySend(
                "New game suggestion: $text",
                "A visitor suggested a game:\n\n$text\n\nReview it here:\n" . $this->adminLink('suggestions'),
            );
        }
    }

    /** @param list<PriceChange> $changes from one check, sent as one email */
    public function prices(array $changes): void
    {
        if ($changes === [] || !$this->isOn(self::PRICES)) {
            return;
        }
        $byGame = [];
        foreach ($changes as $change) {
            $byGame[$change->gameId][] = $change;
        }
        $titles = [];
        $body = '';
        foreach (array_intersect_key($this->games->all(), $byGame) as $id => $game) {
            $titles[] = $game['title'];
            $body .= "{$game['title']}\n";
            foreach ($byGame[$id] as $change) {
                $body .= $this->line($change);
            }
            $body .= "\n";
        }
        if ($titles === []) {
            return;
        }
        $this->trySend(
            count($titles) === 1 ? "Price change: $titles[0]" : 'Price changes: ' . count($titles) . ' games',
            "{$body}See all your games:\n" . $this->adminLink(),
        );
    }

    /** @throws UserError when it could not be sent */
    public function test(): void
    {
        $this->send('Test email from Game Offers', 'Emails from Game Offers are working.');
    }

    private function line(PriceChange $change): string
    {
        $now = $change->now;
        $line = sprintf(
            '  %s: %s to %s, was %s',
            $this->stores[$change->store]->label(),
            $now->sale < $change->before ? 'down' : 'up',
            Format::price($now->sale, $now->currency),
            Format::price($change->before, $now->currency),
        );
        if ($now->sale < $now->base) {
            $line .= sprintf(' (%d%% off the full price of %s)', $now->discount, Format::price($now->base, $now->currency));
        }

        return "$line\n  $change->url\n";
    }

    private function adminLink(string $view = ''): string
    {
        $url = $this->settings->get('email_admin_url');

        return $view === '' ? $url : $url . (str_contains($url, '?') ? '&' : '?') . "go_view=$view";
    }

    /** A visitor or a price check must not fail because of email, so the admin pages show the problem instead. */
    private function trySend(string $subject, string $body): void
    {
        try {
            $this->send($subject, "$body\n\nTo stop these emails, change the email settings:\n" . $this->adminLink('email'));
        } catch (UserError $e) {
            $this->settings->set('email_error', $e->getMessage());
        }
    }

    private function send(string $subject, string $body): void
    {
        $this->mailer->send($this->savedRecipient() ?: $this->defaultRecipient(), $subject, $body);
        if ($this->lastError() !== '') {
            $this->settings->delete('email_error');
        }
    }
}
