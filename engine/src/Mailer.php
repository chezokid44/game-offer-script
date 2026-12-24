<?php

declare(strict_types=1);

namespace GameOffers\Engine;

/** Sends plain text email the way the site does. */
interface Mailer
{
    /** @throws UserError when the message could not be handed over */
    public function send(string $to, string $subject, string $body): void;

    /** The site's own admin address, or '' when the platform does not have one. */
    public function defaultRecipient(): string;
}
