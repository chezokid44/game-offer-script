<?php

declare(strict_types=1);

use GameOffers\Engine\Engine;
use GameOffers\Engine\Format;
use GameOffers\Engine\PdoDatabase;
use GameOffers\Engine\Schema;

/** Config, database, sessions and page layout for the standalone version. */
final class App
{
    private const MAX_FAILURES = 5;
    private const LOCKOUT = 900;

    public readonly Engine $engine;

    /** @param array<string, string> $config */
    private function __construct(public readonly array $config)
    {
        $db = self::database($config);
        $this->engine = new Engine($db, new StandaloneMailer($this));
        try {
            $version = (int) $this->engine->settings->get('schema_version');
        } catch (PDOException) {
            $version = 0;
        }
        if ($version < Schema::VERSION) {
            Schema::install($db);
        }
    }

    public static function configFile(): string
    {
        return GO_ROOT . '/data/config.php';
    }

    public static function isInstalled(): bool
    {
        return is_file(self::configFile());
    }

    public static function boot(): self
    {
        if (!self::isInstalled()) {
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, "Open install.php in a browser first.\n");
                exit(1);
            }
            header('Location: install.php');
            exit;
        }

        return new self(require self::configFile());
    }

    /** @param array<string, string> $config */
    public static function database(array $config): PdoDatabase
    {
        if ($config['driver'] === 'mysql') {
            $dsn = "mysql:host={$config['host']};dbname={$config['name']};charset=utf8mb4";
            if ($config['port'] !== '') {
                $dsn .= ";port={$config['port']}";
            }

            return new PdoDatabase($dsn, $config['user'], $config['password'], $config['prefix']);
        }

        return new PdoDatabase('sqlite:' . GO_ROOT . '/data/' . $config['file']);
    }

    public function timezone(): DateTimeZone
    {
        return new DateTimeZone($this->config['timezone']);
    }

    public static function isHttps(): bool
    {
        return ($_SERVER['HTTPS'] ?? 'off') !== 'off' && ($_SERVER['HTTPS'] ?? '') !== ''
            || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    public static function startSession(): void
    {
        session_name('game_offers');
        session_start([
            'use_strict_mode' => true,
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
            'cookie_secure' => self::isHttps(),
        ]);
        $_SESSION['token'] ??= bin2hex(random_bytes(32));
    }

    public static function tokenField(): string
    {
        return '<input type="hidden" name="token" value="' . Format::html($_SESSION['token']) . '">';
    }

    public static function requireToken(): void
    {
        $token = $_POST['token'] ?? '';
        if (!is_string($token) || !hash_equals($_SESSION['token'], $token)) {
            http_response_code(400);
            self::layout('Form expired', '<p>This form has expired. Go back, reload the page and try again.</p>');
            exit;
        }
    }

    public function isLoggedIn(): bool
    {
        // Tied to the password hash, so changing the password logs out other sessions.
        return hash_equals($this->loginMark(), (string) ($_SESSION['login'] ?? ''));
    }

    /** Returns an error message, or null once logged in. */
    public function logIn(string $user, string $password): ?string
    {
        $settings = $this->engine->settings;
        $key = 'login_' . hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        [$failures, $since] = array_map(intval(...), explode(':', $settings->get($key) . ':0')) + [0, 0];
        if ($since < time() - self::LOCKOUT) {
            $failures = 0;
        }
        if ($failures >= self::MAX_FAILURES) {
            return 'Too many failed attempts. Try again in 15 minutes.';
        }
        $passwordOk = password_verify($password, $settings->get('admin_password'));
        if (!$passwordOk || !hash_equals($settings->get('admin_user'), $user)) {
            $settings->set($key, ($failures + 1) . ':' . time());

            return 'That username or password is not right.';
        }
        $settings->delete($key);
        session_regenerate_id(true);
        $_SESSION['token'] = bin2hex(random_bytes(32));
        $_SESSION['login'] = $this->loginMark();

        return null;
    }

    public function setPassword(string $password): void
    {
        $this->engine->settings->set('admin_password', password_hash($password, PASSWORD_DEFAULT));
    }

    /** Returns an error message, or null when the password is acceptable. */
    public static function passwordProblem(string $password): ?string
    {
        return match (true) {
            strlen($password) < 10 => 'The password needs at least 10 characters.',
            // bcrypt ignores anything after this, so refuse it rather than pretend.
            strlen($password) > 72 => 'The password can be at most 72 characters.',
            default => null,
        };
    }

    public function refreshLogin(): void
    {
        $_SESSION['login'] = $this->loginMark();
    }

    private function loginMark(): string
    {
        return hash('sha256', 'login:' . $this->engine->settings->get('admin_password'));
    }

    /** @param string $body trusted HTML */
    public static function layout(string $title, string $body, string $header = '', bool $public = false): void
    {
        header("Content-Security-Policy: default-src 'none'; img-src https:; style-src 'self'; form-action 'self'; base-uri 'none'"
            . ($public ? '' : "; frame-ancestors 'none'"));
        header('X-Content-Type-Options: nosniff');
        // Affiliate networks may need to see which site a visitor came from.
        header('Referrer-Policy: ' . ($public ? 'strict-origin-when-cross-origin' : 'same-origin'));
        if (!$public) {
            header('Cache-Control: no-store');
        }
        $engine = is_dir(GO_ROOT . '/engine') ? 'engine' : '../engine';
        $css = $public ? 'offers.css' : 'admin.css';
        $title = Format::html($title);
        echo <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>$title</title>
            <link rel="stylesheet" href="$engine/assets/$css">
            <link rel="stylesheet" href="assets/site.css">
            </head>
            <body>
            <header class="site-header"><h1>$title</h1>$header</header>
            <main>$body</main>
            </body>
            </html>
            HTML;
    }

    public static function notice(string $message, bool $ok): string
    {
        return $message === '' ? '' : sprintf(
            '<p class="site-notice%s" role="%s">%s</p>',
            $ok ? '' : ' site-problem',
            $ok ? 'status' : 'alert',
            Format::html($message),
        );
    }
}
