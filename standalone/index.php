<?php

declare(strict_types=1);

use GameOffers\Engine\OffersView;

require __DIR__ . '/lib/bootstrap.php';

$app = App::boot();
$outcome = $app->engine->suggestions->submit($_POST, (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
if ($outcome !== null) {
    header('Location: index.php?' . http_build_query(['go_suggested' => $outcome] + $_GET), true, 303);
    exit;
}
$view = new OffersView($app->engine, $app->timezone());

App::layout('Games on offer', $view->render([], $_GET) . $view->suggestForm($_GET), public: true);
