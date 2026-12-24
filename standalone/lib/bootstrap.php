<?php

declare(strict_types=1);

if (PHP_VERSION_ID < 80300) {
    exit('Game Offers needs PHP 8.3 or newer. This server runs PHP ' . PHP_VERSION . '.');
}

const GO_ROOT = __DIR__ . '/..';

// The engine sits inside the folder in a release, and beside it in the repository.
require is_dir(GO_ROOT . '/engine') ? GO_ROOT . '/engine/autoload.php' : GO_ROOT . '/../engine/autoload.php';
require __DIR__ . '/App.php';
require __DIR__ . '/StandaloneMailer.php';
require __DIR__ . '/Updater.php';
require __DIR__ . '/StandaloneHost.php';
