<?php

declare(strict_types=1);

namespace GameOffers\Engine;

/** Tells the admin by email about new suggestions and price changes. Each kind is off until the admin turns it on. */
final class EmailAlerts
{
    public const SUGGESTIONS = 'email_suggestions';
    public const PRICES = 'email_prices';

    /** @param array<string, Store\Store> $stores by key */
    public function __construct(
        private readonly Settings $settings,
        private readonly Mailer $mailer,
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

    public function save(bool $suggestions, bool $prices, string $to, string $adminUrl): void
    {
        $this->settings->set(self::SUGGESTIONS, $suggestions ? '1' : '0');
        $this->settings->set(self::PRICES, $prices ? '1' : '0');
        $this->settings->set('email_to', $to);
        $this->settings->setAdminUrl($adminUrl);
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
                "A visitor suggested a game:\n\n$text\n\nReview it here:\n" . $this->settings->adminLink('suggestions'),
            );
        }
    }

    /** @param non-empty-list<array{title: string, changes: list<PriceChange>}> $games from one check, sent as one email */
    public function prices(array $games): void
    {
        if (!$this->isOn(self::PRICES)) {
            return;
        }
        $body = '';
        foreach ($games as $game) {
            $body .= "{$game['title']}\n";
            foreach ($game['changes'] as $change) {
                $body .= "  {$this->stores[$change->store]->label()}: {$change->summary()}\n  $change->url\n";
            }
            $body .= "\n";
        }
        $this->trySend(
            count($games) === 1 ? "Price change: {$games[0]['title']}" : 'Price changes: ' . count($games) . ' games',
            "{$body}See all your games:\n" . $this->settings->adminLink(),
        );
    }

    /** @throws UserError when it could not be sent */
    public function test(): void
    {
        $this->send('Test email from Game Offers', 'Emails from Game Offers are working.');
    }

    /** A visitor or a price check must not fail because of email, so the admin pages show the problem instead. */
    private function trySend(string $subject, string $body): void
    {
        try {
            $this->send($subject, "$body\n\nTo stop these emails, change the email settings:\n" . $this->settings->adminLink('email'));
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
