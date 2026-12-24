<?php

/**
 * Plugin Name: Game Offers
 * Description: Tracks games on Steam and GOG and shows the ones on offer. Add the Game Offers block, or the [game_offers] shortcode, to any page.
 * Version: @VERSION@
 * Requires at least: 7.0
 * Requires PHP: 8.3
 * Update URI: https://github.com/chezokid44/game-offer-script
 * License: GPL-2.0-or-later
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

require_once __DIR__ . (is_dir(__DIR__ . '/engine') ? '/engine' : '/../engine') . '/autoload.php';
require_once __DIR__ . '/includes/WpdbDatabase.php';
require_once __DIR__ . '/includes/WpHttpClient.php';
require_once __DIR__ . '/includes/WpMailer.php';
require_once __DIR__ . '/includes/WpAdminHost.php';
require_once __DIR__ . '/includes/Plugin.php';

GameOffers\WordPress\Plugin::register(__FILE__);
