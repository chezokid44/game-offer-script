<?php

declare(strict_types=1);

namespace GameOffers\WordPress;

use GameOffers\Engine\Admin\AdminHost;
use GameOffers\Engine\Release;

final class WpAdminHost implements AdminHost
{
    public function url(array $params = []): string
    {
        return admin_url('admin.php?' . http_build_query(['page' => Plugin::PAGE] + $params));
    }

    public function tokenField(): string
    {
        return wp_nonce_field(Plugin::PAGE, 'go_nonce', false, false);
    }

    public function timezone(): \DateTimeZone
    {
        return wp_timezone();
    }

    public function scheduleHelp(): string
    {
        return '<p>WordPress runs the checks by itself, but only when someone visits the site. On a quiet site, add this cron job in your hosting control panel:</p>'
            . '<pre><code>*/15 * * * * php ' . esc_html(ABSPATH . 'wp-cron.php') . '</code></pre>'
            . '<h2>Show the offers</h2><p>Add the <strong>Game Offers</strong> block to a page, or use the shortcode <code>[game_offers]</code>. '
            . 'Options: <code>[game_offers store="steam" sort="price" limit="6" layout="list" filters="no"]</code></p>';
    }

    public function fullUrl(): string
    {
        return $this->url();
    }

    public function mailFields(): string
    {
        return '<p>WordPress sends these the same way as its other emails, so an SMTP plugin applies to them too.</p>';
    }

    public function saveMailFields(array $post, bool $needed): void
    {
    }

    public function updateButton(Release $release): string
    {
        if (!current_user_can('update_plugins')) {
            return '<p>Someone who can update plugins on this site needs to install it.</p>';
        }

        return '<form method="post" action="' . esc_url($this->url()) . '">' . $this->tokenField()
            . '<button class="button button-primary" name="go_action" value="update">Update now</button></form>';
    }

    public function updateHelp(): string
    {
        return '<p>To install new versions automatically, choose <strong>Enable auto-updates</strong> next to Game Offers on the <a href="'
            . esc_url(network_admin_url('plugins.php')) . '">Plugins page</a>.</p>';
    }
}
