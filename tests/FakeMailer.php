<?php

declare(strict_types=1);

use GameOffers\Engine\Mailer;
use GameOffers\Engine\UserError;

final class FakeMailer implements Mailer
{
    /** @var list<array{string, string, string}> recipient, subject and body */
    public array $sent = [];
    public bool $broken = false;
    public string $default = 'site@example.com';

    public function send(string $to, string $subject, string $body): void
    {
        if ($this->broken) {
            throw new UserError('No <mail> server.');
        }
        $this->sent[] = [$to, $subject, $body];
    }

    public function defaultRecipient(): string
    {
        return $this->default;
    }
}
