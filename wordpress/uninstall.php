<?php

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/engine/autoload.php';
require_once __DIR__ . '/includes/WpdbDatabase.php';

(static function (): void {
    $sites = is_multisite() ? get_sites(['fields' => 'ids', 'number' => 0]) : [0];
    foreach ($sites as $site) {
        if ($site) {
            switch_to_blog($site);
        }
        GameOffers\Engine\Schema::uninstall(new GameOffers\WordPress\WpdbDatabase($GLOBALS['wpdb']));
        delete_option('game_offers_schema');
        if ($site) {
            restore_current_blog();
        }
    }
})();
