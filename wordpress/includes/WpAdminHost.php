<?php

declare(strict_types=1);

namespace GameOffers\WordPress;

use GameOffers\Engine\Admin\AdminHost;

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
}
