<?php

declare(strict_types=1);

namespace GameOffers\WordPress;

use GameOffers\Engine\Admin\AdminApp;
use GameOffers\Engine\Engine;
use GameOffers\Engine\OffersView;
use GameOffers\Engine\Schema;
use GameOffers\Engine\Updates;
use GameOffers\Engine\UserError;

final class Plugin
{
    public const PAGE = 'game-offers';
    private const CRON = 'game_offers_check';
    private const CAPABILITY = 'manage_options';
    private const DEFAULTS = ['store' => '', 'sort' => '', 'limit' => 0, 'layout' => '', 'per_page' => '', 'filters' => true];

    private static string $file;
    private static ?Engine $engine = null;
    private static bool $suggestForm = false;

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
        add_action('template_redirect', self::suggest(...));
        add_action('admin_menu', self::menu(...));
        // WordPress asks this, named after the host in the plugin's Update URI, whenever it checks for updates.
        add_filter('update_plugins_github.com', self::update(...), 10, 3);
        add_filter('plugins_api', self::details(...), 10, 3);
    }

    /** @param array<string, mixed>|false $update */
    private static function update(array|false $update, array $plugin, string $file): array|false
    {
        $updates = self::engine()->updates;
        if ($file !== plugin_basename(self::$file) || !$updates->isSupported()) {
            return $update;
        }
        try {
            $updates->refresh();
        } catch (UserError) {
            // Offer the newest version already known about.
        }
        $release = $updates->latest();

        return $release === null || !isset($release->zips['wordpress']) ? $update : [
            'slug' => self::PAGE,
            'version' => $release->version,
            'url' => $release->notesUrl(),
            'package' => $release->zips['wordpress']['url'],
            'requires' => $release->wordpress,
            'requires_php' => $release->php,
        ];
    }

    /** Fills the "View details" window, which would otherwise look for the plugin on wordpress.org. */
    private static function details(mixed $result, string $action, object $args): mixed
    {
        $release = $action === 'plugin_information' && ($args->slug ?? '') === self::PAGE ? self::engine()->updates->latest() : null;

        return $release === null ? $result : (object) [
            'name' => 'Game Offers',
            'slug' => self::PAGE,
            'version' => $release->version,
            'homepage' => Updates::REPOSITORY,
            'requires' => $release->wordpress,
            'requires_php' => $release->php,
            'sections' => ['changelog' => '<p><a href="' . esc_url($release->notesUrl()) . '" target="_blank">See what changed in '
                . esc_html($release->version) . '</a></p>'],
        ];
    }

    /** Hands over to WordPress, which installs the plugin and shows its progress. */
    private static function startUpdate(): never
    {
        if (!current_user_can('update_plugins')) {
            wp_die('You are not allowed to update plugins on this site.', 403);
        }
        // WordPress only installs an update that it has found itself.
        wp_clean_plugins_cache();
        wp_update_plugins();
        $plugin = plugin_basename(self::$file);
        wp_safe_redirect(add_query_arg([
            'action' => 'upgrade-plugin',
            'plugin' => rawurlencode($plugin),
            '_wpnonce' => wp_create_nonce("upgrade-plugin_$plugin"),
        ], network_admin_url('update.php')), 303);
        exit;
    }

    public static function engine(): Engine
    {
        if (self::$engine === null) {
            $db = new WpdbDatabase($GLOBALS['wpdb']);
            if ((int) get_option('game_offers_schema') < Schema::VERSION) {
                Schema::install($db);
                update_option('game_offers_schema', Schema::VERSION);
            }
            self::$engine = new Engine($db, new WpMailer(), new WpHttpClient());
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

        $view = new OffersView(self::engine(), wp_timezone());
        // In the footer, so a page with several blocks still gets one button.
        if (!self::$suggestForm) {
            self::$suggestForm = true;
            add_action('wp_footer', static function () use ($view): void {
                echo $view->suggestForm(wp_unslash($_GET));
            });
        }

        return $view->render($attributes + self::DEFAULTS, wp_unslash($_GET));
    }

    /** Takes a suggestion sent from any page that shows the offers. */
    private static function suggest(): void
    {
        if (!isset($_POST['go_suggest'])) {
            return;
        }
        $outcome = self::engine()->suggestions->submit(wp_unslash($_POST), (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($outcome !== null) {
            wp_safe_redirect(add_query_arg('go_suggested', $outcome), 303);
            exit;
        }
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
        if (($_POST['go_action'] ?? '') === 'update') {
            self::startUpdate();
        }
        $host = new WpAdminHost();
        $response = (new AdminApp(self::engine(), $host))->submit(wp_unslash($_POST), $_FILES);
        $response->sendFile();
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
