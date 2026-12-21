<?php

declare(strict_types=1);

namespace GameOffers\Engine;

/** A store could not be reached or sent something unexpected. The message is shown in the admin. */
final class StoreException extends \RuntimeException
{
    public static function forStatus(int $status): self
    {
        return new self($status === 429
            ? 'The store asked us to slow down (HTTP 429).'
            : "The store returned an error (HTTP $status).", $status);
    }
}
