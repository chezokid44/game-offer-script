<?php

declare(strict_types=1);

namespace GameOffers\Engine;

/** A published version of the script, as described by the updates.json attached to it. */
final readonly class Release
{
    /** @param array<string, array{url: string, sha256: string}> $zips edition => download */
    private function __construct(
        public string $version,
        public string $php,
        public string $wordpress,
        public array $zips,
    ) {
    }

    /** Returns null unless the text is a complete description with downloads from our own releases. */
    public static function fromJson(string $json): ?self
    {
        $data = json_decode($json, true);
        $text = static fn (mixed $value): string => is_string($value) ? $value : '';
        $version = is_array($data) ? $text($data['version'] ?? null) : '';
        $php = is_array($data) ? $text($data['php'] ?? null) : '';
        if (!preg_match('/^\d+\.\d+\.\d+$/D', $version) || !preg_match('/^\d+(\.\d+)*$/D', $php) || !is_array($data['zips'] ?? null)) {
            return null;
        }
        $zips = [];
        foreach ($data['zips'] as $edition => $zip) {
            $url = is_array($zip) ? $text($zip['url'] ?? null) : '';
            $sha256 = is_array($zip) ? $text($zip['sha256'] ?? null) : '';
            if (!str_starts_with($url, Updates::REPOSITORY . "/releases/download/v$version/") || !preg_match('/^[0-9a-f]{64}$/D', $sha256)) {
                return null;
            }
            $zips[(string) $edition] = ['url' => $url, 'sha256' => $sha256];
        }

        return new self($version, $php, $text($data['wordpress'] ?? null), $zips);
    }

    public function notesUrl(): string
    {
        return Updates::REPOSITORY . "/releases/tag/v$this->version";
    }

    public function runsHere(): bool
    {
        return version_compare(PHP_VERSION, $this->php, '>=');
    }
}
