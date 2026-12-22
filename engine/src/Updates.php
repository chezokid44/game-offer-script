<?php

declare(strict_types=1);

namespace GameOffers\Engine;

/** Finds out whether a newer full release has been published. Installing it is up to each platform. */
final class Updates
{
    public const REPOSITORY = 'https://github.com/chezokid44/game-offer-script';

    /** GitHub sends this to the newest full release, never to a pull request's test build. */
    private const FEED = self::REPOSITORY . '/releases/latest/download/updates.json';
    private const INTERVAL = 12 * 3600;

    public function __construct(
        private readonly Settings $settings,
        private readonly HttpClient $http,
        public readonly string $installed = Version::NUMBER,
    ) {
    }

    /** False for a copy run from the repository, which is updated with git instead. */
    public function isSupported(): bool
    {
        return preg_match('/^\d/', $this->installed) === 1;
    }

    /** Ask GitHub now. The answer is kept for latest() and available(). */
    public function refresh(): void
    {
        // Saved first, so that a site which cannot reach GitHub does not retry on every page.
        $this->settings->set('update_checked', (string) time());
        try {
            $json = $this->http->get(self::FEED);
        } catch (StoreException $e) {
            throw new UserError('Could not check for updates: ' . self::reason($e));
        }
        if (Release::fromJson($json) === null) {
            throw new UserError('Could not check for updates: GitHub sent something unexpected.');
        }
        $this->settings->set('update_release', $json);
    }

    /** Ask GitHub if it has been a while. A failure is ignored, because the next try may well work. */
    public function refreshIfDue(): void
    {
        if (!$this->isSupported() || $this->checkedAt() > time() - self::INTERVAL) {
            return;
        }
        try {
            $this->refresh();
        } catch (UserError) {
        }
    }

    public function checkedAt(): int
    {
        return (int) $this->settings->get('update_checked');
    }

    /** The newest release seen so far, whether or not it is newer than this copy. */
    public function latest(): ?Release
    {
        return Release::fromJson($this->settings->get('update_release'));
    }

    public function available(): ?Release
    {
        $latest = $this->isSupported() ? $this->latest() : null;

        return $latest !== null && version_compare($latest->version, $this->installed, '>') ? $latest : null;
    }

    /** Fetch the zip for one edition and check that it arrived intact. */
    public function download(Release $release, string $edition): string
    {
        $zip = $release->zips[$edition] ?? throw new UserError('That release has no download for this version of the script.');
        try {
            $body = $this->http->get($zip['url']);
        } catch (StoreException $e) {
            throw new UserError('The update could not be downloaded: ' . self::reason($e));
        }
        if (!hash_equals($zip['sha256'], hash('sha256', $body))) {
            throw new UserError('The update did not download correctly, so it was not installed. Try again.');
        }

        return $body;
    }

    private static function reason(StoreException $e): string
    {
        return $e->getCode() > 0 ? "GitHub returned an error (HTTP {$e->getCode()})." : $e->getMessage();
    }
}
