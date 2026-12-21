<?php

declare(strict_types=1);

namespace GameOffers\Engine\Admin;

/** What the admin pages need from the site they run in. */
interface AdminHost
{
    /**
     * Link to an admin page, unescaped.
     *
     * @param array<string, string|int> $params
     */
    public function url(array $params = []): string;

    /** Hidden form field that protects against forged requests. */
    public function tokenField(): string;

    public function timezone(): \DateTimeZone;

    /** HTML telling the admin what runs the automatic checks on this platform. */
    public function scheduleHelp(): string;
}
