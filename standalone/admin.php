<?php

declare(strict_types=1);

use GameOffers\Engine\Admin\AdminApp;

require __DIR__ . '/lib/bootstrap.php';

$app = App::boot();
App::startSession();
$posted = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
if ($posted) {
    App::requireToken();
}

$redirect = static function (string $url, string $message = '', bool $ok = true): never {
    $_SESSION['notice'] = [$message, $ok];
    header("Location: $url", true, 303);
    exit;
};
$input = static fn (string $name): string => is_string($_POST[$name] ?? null) ? $_POST[$name] : '';

$notice = static function (): string {
    [$message, $ok] = $_SESSION['notice'] ?? ['', true];
    unset($_SESSION['notice']);

    return App::notice($message, $ok);
};

if (!$app->isLoggedIn()) {
    $problem = $posted ? $app->logIn($input('user'), $input('password')) : '';
    if ($problem === null) {
        $redirect('admin.php');
    }
    App::layout('Log in', ($posted ? App::notice($problem, false) : $notice()) . '<form method="post" action="admin.php" class="site-form">' . App::tokenField()
        . '<label for="user">Username</label><input type="text" id="user" name="user" autocomplete="username" required autofocus>'
        . '<label for="password">Password</label><input type="password" id="password" name="password" autocomplete="current-password" required>'
        . '<button class="button button-primary">Log in</button></form>');
    exit;
}

$host = new StandaloneHost($app);
$admin = new AdminApp($app->engine, $host);

if ($posted && isset($_POST['logout'])) {
    $_SESSION = [];
    session_regenerate_id(true);
    header('Location: index.php', true, 303);
    exit;
}
if ($posted && isset($_POST['new_password'])) {
    $url = 'admin.php?go_view=password';
    if (!password_verify($input('password'), $app->engine->settings->get('admin_password'))) {
        $redirect($url, 'Your current password is not right.', false);
    }
    $problem = App::passwordProblem($input('new_password'));
    if ($problem !== null) {
        $redirect($url, $problem, false);
    }
    $app->setPassword($input('new_password'));
    $app->refreshLogin();
    $redirect('admin.php', 'Password changed.');
}
if ($posted) {
    $response = $admin->submit($_POST);
    $redirect($host->url($response->params), $response->message, $response->ok);
}

$body = ($_GET['go_view'] ?? '') === 'password'
    ? '<form method="post" action="admin.php" class="site-form">' . App::tokenField()
        . '<label for="password">Current password</label><input type="password" id="password" name="password" autocomplete="current-password" required>'
        . '<label for="new_password">New password</label><input type="password" id="new_password" name="new_password" autocomplete="new-password" minlength="10" required>'
        . '<button class="button button-primary">Change password</button> <a href="admin.php">Cancel</a></form>'
    : $admin->page($_GET);

App::layout('Game offers admin', $notice() . $body, '<nav><a href="index.php">View offers page</a>'
    . '<a href="admin.php?go_view=password">Change password</a><form method="post" action="admin.php">' . App::tokenField()
    . '<button class="site-link" name="logout" value="1">Log out</button></form></nav>');
