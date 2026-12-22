<?php

/** Command line tools. Run "php cli.php" for the list. */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use GameOffers\Engine\Format;
use GameOffers\Engine\StoreException;
use GameOffers\Engine\UserError;

require __DIR__ . '/lib/bootstrap.php';

$app = App::boot();
$engine = $app->engine;
$argument = trim(implode(' ', array_slice($argv, 2)));

try {
    switch ($argv[1] ?? '') {
        case 'search':
            foreach ($engine->stores as $store) {
                echo $store->label(), "\n";
                foreach ($store->search($argument, $engine->settings->country()) as $product) {
                    echo "  $product->title\n    $product->url\n";
                }
            }
            break;
        case 'add':
            $products = [];
            foreach (array_slice($argv, 2) as $link) {
                foreach ($engine->stores as $store) {
                    if ($store->ownsLink($link)) {
                        $products[] = $store->find($link, $engine->settings->country())
                            ?? throw new UserError("No game was found at $link");
                    }
                }
            }
            $id = $engine->games->add('', $products);
            echo 'Added. ', $engine->checker->checkGame($id)->summary(), "\n";
            break;
        case 'check':
            echo $engine->checker->checkAll(240)->summary(), "\n";
            break;
        case 'offers':
            foreach ($engine->offers->current() as $game) {
                echo $game['title'], "\n";
                foreach ($game['offers'] as $offer) {
                    printf(
                        "  %s: %s, was %s (-%d%%)\n",
                        $engine->stores[$offer['store']]->label(),
                        Format::price($offer['sale_price'], $offer['currency']),
                        Format::price($offer['base_price'], $offer['currency']),
                        $offer['discount'],
                    );
                }
            }
            break;
        case 'update':
            $engine->updates->refresh();
            $release = $engine->updates->available();
            if ($release === null) {
                echo "You have the latest version.\n";
                break;
            }
            (new Updater($app))->install($release);
            echo "Updated to version $release->version.\n";
            break;
        case 'reset-password':
            $password = bin2hex(random_bytes(8));
            $app->setPassword($password);
            echo 'Username: ', $engine->settings->get('admin_user'), "\nNew password: $password\n";
            break;
        default:
            echo <<<'TEXT'
                php cli.php search <name>        Find a game on Steam and GOG
                php cli.php add <link> [<link>]  Track a game by its Steam link, GOG link or both
                php cli.php check                Check every price now
                php cli.php offers               List current offers
                php cli.php update               Install the newest version
                php cli.php reset-password       Set a new random admin password

                TEXT;
    }
} catch (StoreException | UserError $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
