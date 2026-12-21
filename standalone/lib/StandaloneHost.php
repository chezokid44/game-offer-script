<?php

declare(strict_types=1);

use GameOffers\Engine\Admin\AdminHost;
use GameOffers\Engine\Format;

final class StandaloneHost implements AdminHost
{
    public function __construct(private readonly App $app)
    {
    }

    public function url(array $params = []): string
    {
        return 'admin.php' . ($params === [] ? '' : '?' . http_build_query($params));
    }

    public function tokenField(): string
    {
        return App::tokenField();
    }

    public function timezone(): DateTimeZone
    {
        return $this->app->timezone();
    }

    public function scheduleHelp(): string
    {
        $file = Format::html((string) realpath(GO_ROOT . '/cron.php'));
        $base = (App::isHttps() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'example.com')
            . rtrim(dirname((string) $_SERVER['SCRIPT_NAME']), '/');
        $url = Format::html($base . '/cron.php?key=' . $this->app->engine->settings->get('cron_key'));

        return '<p>Add this cron job in your hosting control panel. It runs every 15 minutes, and only checks prices that are due.</p>'
            . "<pre><code>*/15 * * * * php $file</code></pre>"
            . '<p>If your host can only open a web address on a schedule, use this one instead. Keep it private.</p>'
            . "<pre><code>$url</code></pre>";
    }
}
