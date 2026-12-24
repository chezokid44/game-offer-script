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
        private string $fileName = '',
        private string $file = '',
    ) {
    }

    /** A file for the admin to download, instead of a page. */
    public static function file(string $name, string $content): self
    {
        return new self('', fileName: $name, file: $content);
    }

    /** Send the file, if there is one, and stop. Call this before redirecting and before any output. */
    public function sendFile(): void
    {
        if ($this->fileName === '') {
            return;
        }
        // Anything another extension has printed would damage the file.
        while (ob_get_level() > 0 && ob_end_clean()) {
        }
        header('Content-Type: application/json');
        header("Content-Disposition: attachment; filename=\"$this->fileName\"");
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo $this->file;
        exit;
    }
}
