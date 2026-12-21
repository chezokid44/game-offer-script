<?php

declare(strict_types=1);

use GameOffers\Engine\OffersView;

require __DIR__ . '/lib/bootstrap.php';

$app = App::boot();
$view = new OffersView($app->engine, $app->timezone());

App::layout('Games on offer', $view->render([], $_GET), public: true);
