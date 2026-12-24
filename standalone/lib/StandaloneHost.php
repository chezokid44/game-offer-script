<?php

declare(strict_types=1);

use GameOffers\Engine\Admin\AdminHost;
use GameOffers\Engine\Format;
use GameOffers\Engine\Release;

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
        $url = Format::html(self::base() . '/cron.php?key=' . $this->app->engine->settings->get('cron_key'));

        return '<p>Add this cron job in your hosting control panel. It runs every 15 minutes, and only checks prices that are due.</p>'
            . "<pre><code>*/15 * * * * php $file</code></pre>"
            . '<p>If your host can only open a web address on a schedule, use this one instead. Keep it private.</p>'
            . "<pre><code>$url</code></pre>";
    }

    public function fullUrl(): string
    {
        return self::base() . '/admin.php';
    }

    public function mailFields(): string
    {
        return (new StandaloneMailer($this->app))->fields();
    }

    public function saveMailFields(array $post, bool $needed): void
    {
        (new StandaloneMailer($this->app))->save($post, $needed);
    }

    private static function base(): string
    {
        return (App::isHttps() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'example.com')
            . rtrim(dirname((string) $_SERVER['SCRIPT_NAME']), '/');
    }

    public function updateButton(Release $release): string
    {
        $error = (new Updater($this->app))->lastError();

        return '<form method="post" action="admin.php">' . App::tokenField()
            . '<button class="button button-primary" name="update" value="1">Update now</button></form>'
            . ($error === '' ? '' : '<p class="go-error">The last automatic update failed: ' . Format::html($error) . '</p>');
    }

    public function updateHelp(): string
    {
        $on = (new Updater($this->app))->isAutomatic() ? ' checked' : '';

        return '<form method="post" action="admin.php">' . App::tokenField()
            . "<p><label><input type=\"checkbox\" name=\"auto\" value=\"1\"$on> Install new versions automatically</label>"
            . '<small>The cron job above does this, so it must be running.</small></p>'
            . '<p><button class="button button-primary" name="update_settings" value="1">Save</button></p></form>';
    }
}
