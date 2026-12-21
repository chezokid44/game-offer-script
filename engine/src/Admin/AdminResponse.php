<?php

declare(strict_types=1);

namespace GameOffers\Engine\Admin;

/** After a form is sent: where to go next and what to tell the admin. */
final readonly class AdminResponse
{
    /** @param array<string, string|int> $params */
    public function __construct(
        public string $message,
        public bool $ok = true,
        public array $params = [],
    ) {
    }
}
