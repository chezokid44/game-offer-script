<?php

declare(strict_types=1);

namespace GameOffers\Engine\Admin;

use GameOffers\Engine\Release;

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

    /** HTML that lets the admin install this release, or says who can. */
    public function updateButton(Release $release): string;

    /** HTML telling the admin how updates can install by themselves on this platform. */
    public function updateHelp(): string;
}
