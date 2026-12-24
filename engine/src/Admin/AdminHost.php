<?php

declare(strict_types=1);

namespace GameOffers\Engine\Admin;

use GameOffers\Engine\Release;
use GameOffers\Engine\UserError;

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

    /** Full address of the admin section, for links in emails. */
    public function fullUrl(): string;

    /** HTML for the settings that decide how email is sent, or a note on what the platform uses. */
    public function mailFields(): string;

    /**
     * Save what mailFields() asked for.
     *
     * @param array<string, mixed> $post unslashed
     * @param bool $needed false when no email will be sent, so nothing has to be filled in
     * @throws UserError when something is not valid, in which case nothing is saved
     */
    public function saveMailFields(array $post, bool $needed): void;

    /** HTML that lets the admin install this release, or says who can. */
    public function updateButton(Release $release): string;

    /** HTML telling the admin how updates can install by themselves on this platform. */
    public function updateHelp(): string;
}
