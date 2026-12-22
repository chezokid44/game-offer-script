<?php

declare(strict_types=1);

use GameOffers\Engine\Release;
use GameOffers\Engine\UserError;

/** Replaces the standalone script's own files with those of a newer release. */
final class Updater
{
    private const RETRY_AFTER = 86400;

    public function __construct(private readonly App $app)
    {
    }

    public function isAutomatic(): bool
    {
        return $this->app->engine->settings->get('update_auto') === '1';
    }

    /** What went wrong with the last automatic update, or an empty string. */
    public function lastError(): string
    {
        return $this->app->engine->settings->get('update_error');
    }

    /** For cron. Returns a line to print, or an empty string when there was nothing to do. */
    public function runAutomatic(): string
    {
        $settings = $this->app->engine->settings;
        $release = $this->app->engine->updates->available();
        if (!$this->isAutomatic() || $release === null || !$release->runsHere()
            || (int) $settings->get('update_tried') > time() - self::RETRY_AFTER) {
            return '';
        }
        $settings->set('update_tried', (string) time());
        try {
            $this->install($release);
        } catch (UserError $e) {
            $settings->set('update_error', $e->getMessage());

            return "Update to $release->version failed: {$e->getMessage()}";
        }

        return "Updated to $release->version.";
    }

    /**
     * Until this returns, either every file is the old one or every file is the
     * new one, apart from the moment it takes to rename them. The data folder is
     * left alone. The caller should finish the request without loading any more
     * classes, since the files on disk no longer match the running code.
     */
    public function install(Release $release): void
    {
        if (!$release->runsHere()) {
            throw new UserError("Version $release->version needs PHP $release->php or newer. This server runs PHP " . PHP_VERSION . '.');
        }
        if (!class_exists(ZipArchive::class)) {
            throw new UserError('The PHP extension "zip" is missing. Ask your host to turn it on, or update by hand.');
        }
        $settings = $this->app->engine->settings;
        // The same lock as price checks, so that cron does not start one halfway through.
        $lock = $settings->lock(600) ?? throw new UserError('A price check is running. Try again in a few minutes.');
        ignore_user_abort(true);
        set_time_limit(300);
        $root = (string) realpath(GO_ROOT);
        // The random name keeps the unpacked files private on servers that ignore .htaccess.
        $work = "$root/data/update-" . bin2hex(random_bytes(16));
        try {
            foreach (glob("$root/data/update-*", GLOB_ONLYDIR) ?: [] as $leftover) {
                self::remove($leftover);
            }
            $zip = $this->app->engine->updates->download($release, 'standalone');
            if (!@mkdir("$work/old", 0755, true)) {
                throw new UserError('The "data" folder is not writable.');
            }
            self::swap($root, self::unpack($zip, $work, $root), "$work/old");
            $settings->delete('update_error');
            $settings->delete('update_tried');
        } finally {
            self::remove($work);
            $settings->unlock($lock);
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }

    /** Returns the folder holding the new files. */
    private static function unpack(string $zip, string $work, string $root): string
    {
        $archive = new ZipArchive();
        if (file_put_contents("$work/update.zip", $zip) !== strlen($zip) || $archive->open("$work/update.zip") !== true) {
            throw new UserError('The update could not be opened. Check that there is free disk space.');
        }
        $unpacked = $archive->extractTo("$work/new");
        $archive->close();
        $new = "$work/new/game-offers";
        if (!$unpacked || !is_file("$new/admin.php") || !is_file("$new/lib/bootstrap.php") || !is_file("$new/engine/autoload.php")) {
            throw new UserError('The update could not be unpacked. Check that there is free disk space.');
        }
        // New files under another owner could be unreadable to the web server, or impossible to replace later.
        if (fileowner("$new/admin.php") !== fileowner("$root/admin.php")) {
            throw new UserError('The files of this script belong to another user on the server, so it cannot replace them. '
                . 'Run "php cli.php update" as that user, or update by hand.');
        }
        // Cron can run with stricter defaults than the web server needs, so copy the current permissions.
        $fileMode = fileperms("$root/admin.php") & 0777;
        $folderMode = fileperms("$root/lib") & 0777;
        foreach (self::contents($new) as $item) {
            @chmod($item->getPathname(), $item->isDir() ? $folderMode : $fileMode);
        }

        return $new;
    }

    /** Move the new files into place and the current ones to $old, or put everything back. */
    private static function swap(string $root, string $new, string $old): void
    {
        $names = array_diff(scandir($new) ?: [], ['.', '..', 'data']);
        foreach ($names as $name) {
            if (is_link("$root/$name") || is_dir("$root/$name") && !is_writable("$root/$name")) {
                throw new UserError("\"$name\" cannot be replaced. Check its permissions, or update by hand.");
            }
        }
        $undo = [];
        foreach ($names as $name) {
            $moves = file_exists("$root/$name") ? [["$root/$name", "$old/$name"]] : [];
            $moves[] = ["$new/$name", "$root/$name"];
            foreach ($moves as [$from, $to]) {
                if (@rename($from, $to)) {
                    $undo[] = [$to, $from];
                    continue;
                }
                foreach (array_reverse($undo) as [$back, $original]) {
                    @rename($back, $original);
                }
                throw new UserError("\"$name\" could not be replaced, so the current version was kept. Check that the web server may write to the script's folder, or update by hand.");
            }
        }
    }

    private static function remove(string $folder): void
    {
        if (!is_dir($folder)) {
            return;
        }
        foreach (self::contents($folder) as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($folder);
    }

    /** @return iterable<SplFileInfo> everything inside, with the contents of a folder before the folder */
    private static function contents(string $folder): iterable
    {
        return new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
    }
}
