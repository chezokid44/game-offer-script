<?php

declare(strict_types=1);

namespace GameOffers\Engine;

final class Schema
{
    /** Raise this, and add a step to install(), whenever the tables change. */
    public const VERSION = 4;

    /** Table names without the site prefix. */
    public const TABLES = ['go_games', 'go_listings', 'go_prices', 'go_settings', 'go_suggestions', 'go_genres', 'go_genre_checks'];

    /** Create anything that is missing. Safe to run again. */
    public static function install(Database $db): void
    {
        $p = $db->prefix();
        $id = $db->isSqlite() ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $end = $db->isSqlite() ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $db->execute("CREATE TABLE IF NOT EXISTS {$p}go_games (
            id $id,
            title VARCHAR(255) NOT NULL,
            cover_url VARCHAR(1000) NOT NULL DEFAULT '',
            active SMALLINT NOT NULL DEFAULT 1,
            created_at BIGINT NOT NULL
        )$end");

        // Prices are in minor units and times are Unix timestamps.
        // attempted_at is the last try; checked_at is the last one that worked.
        $db->execute("CREATE TABLE IF NOT EXISTS {$p}go_listings (
            id $id,
            game_id INTEGER NOT NULL,
            store VARCHAR(20) NOT NULL,
            store_id VARCHAR(40) NOT NULL,
            title VARCHAR(255) NOT NULL,
            url VARCHAR(1000) NOT NULL,
            base_price INTEGER NULL,
            sale_price INTEGER NULL,
            discount INTEGER NOT NULL DEFAULT 0,
            currency VARCHAR(3) NOT NULL DEFAULT '',
            country VARCHAR(2) NOT NULL DEFAULT '',
            attempted_at BIGINT NOT NULL DEFAULT 0,
            checked_at BIGINT NOT NULL DEFAULT 0,
            error VARCHAR(255) NOT NULL DEFAULT '',
            UNIQUE (store, store_id),
            UNIQUE (game_id, store)
        )$end");

        // One row each time a price changes.
        $db->execute("CREATE TABLE IF NOT EXISTS {$p}go_prices (
            id $id,
            listing_id INTEGER NOT NULL,
            base_price INTEGER NOT NULL,
            sale_price INTEGER NOT NULL,
            discount INTEGER NOT NULL,
            currency VARCHAR(3) NOT NULL,
            country VARCHAR(2) NOT NULL,
            checked_at BIGINT NOT NULL,
            UNIQUE (listing_id, id)
        )$end");

        $db->execute("CREATE TABLE IF NOT EXISTS {$p}go_settings (
            name VARCHAR(100) NOT NULL PRIMARY KEY,
            value TEXT NOT NULL
        )$end");

        // Sent by visitors, waiting for the admin. visitor is a salted hash of the IP address.
        $db->execute("CREATE TABLE IF NOT EXISTS {$p}go_suggestions (
            id $id,
            text VARCHAR(255) NOT NULL,
            visitor VARCHAR(64) NOT NULL,
            created_at BIGINT NOT NULL
        )$end");

        // One row for each genre of a game.
        $db->execute("CREATE TABLE IF NOT EXISTS {$p}go_genres (
            id $id,
            game_id INTEGER NOT NULL,
            name VARCHAR(50) NOT NULL,
            UNIQUE (game_id, id)
        )$end");

        // Whether the admin chose a game's genres, and when they were last looked up at the stores.
        $db->execute("CREATE TABLE IF NOT EXISTS {$p}go_genre_checks (
            game_id INTEGER NOT NULL PRIMARY KEY,
            by_admin SMALLINT NOT NULL,
            checked_at BIGINT NOT NULL
        )$end");

        $settings = new Settings($db);
        if ($settings->get(Settings::LOCK) === '') {
            $settings->set(Settings::LOCK, '0');
        }
        $settings->set('schema_version', (string) self::VERSION);
    }

    public static function uninstall(Database $db): void
    {
        foreach (self::TABLES as $table) {
            $db->execute('DROP TABLE IF EXISTS ' . $db->prefix() . $table);
        }
    }
}
