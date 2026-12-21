<?php

declare(strict_types=1);

namespace GameOffers\WordPress;

use GameOffers\Engine\Admin\AdminApp;
use GameOffers\Engine\Engine;
use GameOffers\Engine\OffersView;
use GameOffers\Engine\Schema;

final class Plugin
{
    public const PAGE = 'game-offers';
    private const CRON = 'game_offers_check';
    private const CAPABILITY = 'manage_options';
    private const DEFAULTS = ['store' => '', 'sort' => '', 'limit' => 0, 'layout' => 'cards', 'filters' => true];

    private static string $file;
    private static ?Engine $engine = null;

    public static function register(string $file): void
    {
        self::$file = $file;
        register_activation_hook($file, self::activate(...));
        register_deactivation_hook($file, static fn () => wp_clear_scheduled_hook(self::CRON));
        add_filter('cron_schedules', static fn (array $schedules): array => $schedules + [
            'game_offers' => ['interval' => 900, 'display' => 'Every 15 minutes (Game Offers)'],
        ]);
        add_action(self::CRON, static fn () => self::engine()->checker->checkDue(20));
        add_action('init', self::init(...));
        add_action('admin_menu', self::menu(...));
    }

    public static function engine(): Engine
    {
        if (self::$engine === null) {
            $db = new WpdbDatabase($GLOBALS['wpdb']);
            if ((int) get_option('game_offers_schema') < Schema::VERSION) {
                Schema::install($db);
                update_option('game_offers_schema', Schema::VERSION);
            }
            self::$engine = new Engine($db, new WpHttpClient());
        }

        return self::$engine;
    }

    private static function activate(): void
    {
        self::engine();
        self::schedule();
    }

    private static function schedule(): void
    {
        if (!wp_next_scheduled(self::CRON)) {
            wp_schedule_event(time() + 60, 'game_offers', self::CRON);
        }
    }

    private static function init(): void
    {
        // Sites added to a network later never ran the activation hook.
        self::schedule();
        wp_register_style('game-offers', self::asset('offers.css'), [], self::version());
        wp_register_script(
            'game-offers-block',
            plugins_url('block/editor.js', self::$file),
            ['wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-server-side-render'],
            self::version(),
            true,
        );
        register_block_type(dirname(self::$file) . '/block', ['render_callback' => self::render(...)]);
        add_shortcode('game_offers', static function (array|string $attributes): string {
            $attributes = shortcode_atts(self::DEFAULTS, (array) $attributes, 'game_offers');
            $attributes['filters'] = filter_var($attributes['filters'], FILTER_VALIDATE_BOOLEAN);

            return self::render($attributes);
        });
    }

    /** @param array<string, mixed> $attributes */
    private static function render(array $attributes): string
    {
        wp_enqueue_style('game-offers');

        return (new OffersView(self::engine(), wp_timezone()))->render($attributes + self::DEFAULTS, wp_unslash($_GET));
    }

    private static function menu(): void
    {
        $hook = add_menu_page('Game Offers', 'Game Offers', self::CAPABILITY, self::PAGE, self::page(...), 'dashicons-games', 58);
        add_action("load-$hook", self::submit(...));
        add_action('admin_enqueue_scripts', static function (string $current) use ($hook): void {
            if ($current === $hook) {
                wp_enqueue_style('game-offers-admin', self::asset('admin.css'), [], self::version());
            }
        });
    }

    /** Runs before any output, so it can redirect. WordPress has already checked the capability. */
    private static function submit(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            return;
        }
        check_admin_referer(self::PAGE, 'go_nonce');
        $host = new WpAdminHost();
        $response = (new AdminApp(self::engine(), $host))->submit(wp_unslash($_POST));
        if ($response->message !== '') {
            set_transient(self::noticeKey(), ['message' => $response->message, 'ok' => $response->ok], 60);
        }
        wp_safe_redirect($host->url($response->params), 303);
        exit;
    }

    private static function page(): void
    {
        echo '<div class="wrap"><h1>Game Offers</h1>';
        $notice = get_transient(self::noticeKey());
        if (is_array($notice)) {
            delete_transient(self::noticeKey());
            wp_admin_notice(esc_html($notice['message']), ['type' => $notice['ok'] ? 'success' : 'error', 'dismissible' => true]);
        }
        // AdminApp escapes everything it prints.
        echo (new AdminApp(self::engine(), new WpAdminHost()))->page(wp_unslash($_GET)), '</div>';
    }

    private static function noticeKey(): string
    {
        return 'game_offers_notice_' . get_current_user_id();
    }

    private static function asset(string $name): string
    {
        return plugins_url("engine/assets/$name", self::$file);
    }

    private static function version(): string
    {
        return get_file_data(self::$file, ['Version' => 'Version'])['Version'];
    }
}
