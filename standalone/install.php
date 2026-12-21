<?php

declare(strict_types=1);

use GameOffers\Engine\Engine;
use GameOffers\Engine\Format;
use GameOffers\Engine\Schema;

require __DIR__ . '/lib/bootstrap.php';

if (App::isInstalled()) {
    header('Location: admin.php');
    exit;
}

App::startSession();
$posted = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$input = static fn (string $name, string $default = ''): string => is_string($_POST[$name] ?? null) ? trim($_POST[$name]) : $default;
$problems = [];
foreach (['curl', 'mbstring', 'pdo'] as $extension) {
    if (!extension_loaded($extension)) {
        $problems[] = "The PHP extension \"$extension\" is missing. Ask your host to turn it on.";
    }
}
if (!is_writable(GO_ROOT . '/data')) {
    $problems[] = 'The "data" folder is not writable. Give the web server permission to write to it.';
}

if ($posted && $problems === []) {
    App::requireToken();
    $driver = $input('driver') === 'mysql' ? 'mysql' : 'sqlite';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $config = [
        'driver' => $driver,
        'timezone' => $input('timezone'),
        // The random name keeps the file private on servers that ignore .htaccess.
        'file' => 'offers-' . bin2hex(random_bytes(16)) . '.sqlite',
        'host' => $input('host'),
        'port' => $input('port'),
        'name' => $input('name'),
        'user' => $input('dbuser'),
        'password' => is_string($_POST['dbpassword'] ?? null) ? $_POST['dbpassword'] : '',
        'prefix' => $input('prefix'),
    ];
    if (!extension_loaded("pdo_$driver")) {
        $problems[] = "The PHP extension \"pdo_$driver\" is missing. Ask your host to turn it on, or choose the other database.";
    }
    if (!in_array($config['timezone'], DateTimeZone::listIdentifiers(), true)) {
        $problems[] = 'Choose a time zone from the list.';
    }
    if ($input('user') === '') {
        $problems[] = 'Choose a username.';
    }
    $problems[] = App::passwordProblem($password);
    if ($driver === 'mysql') {
        if (preg_match('/[;=]/', $config['host'] . $config['name']) || !preg_match('/^\d{0,5}$/', $config['port'])) {
            $problems[] = 'Check the database host, port and name.';
        }
        if (!preg_match('/^\w{0,20}$/', $config['prefix'])) {
            $problems[] = 'The table prefix can only use letters, numbers and underscores.';
        }
    }
    $problems = array_values(array_filter($problems));

    if ($problems === []) {
        try {
            $db = App::database($config);
            Schema::install($db);
            $settings = (new Engine($db))->settings;
            $settings->set('admin_user', $input('user'));
            $settings->set('admin_password', password_hash($password, PASSWORD_DEFAULT));
            $settings->set('cron_key', bin2hex(random_bytes(24)));
            $code = "<?php\n\nreturn " . var_export($config, true) . ";\n";
            // Mode x fails if another install finished first.
            $file = @fopen(App::configFile(), 'x');
            if ($file === false || fwrite($file, $code) === false) {
                throw new RuntimeException('The settings file could not be saved in the "data" folder.');
            }
            fclose($file);
            @chmod(App::configFile(), 0640);
            session_regenerate_id(true);
            $_SESSION['notice'] = ['Installed. Log in, then add your first game.', true];
            header('Location: admin.php', true, 303);
            exit;
        } catch (PDOException $e) {
            $problems[] = 'The database did not accept the connection: ' . $e->getMessage();
        } catch (RuntimeException $e) {
            $problems[] = $e->getMessage();
        }
    }
}

$text = static fn (string $label, string $name, string $default = '', string $attributes = ''): string => "<label for=\"$name\">$label</label>"
    . "<input type=\"text\" id=\"$name\" name=\"$name\" value=\"" . Format::html($input($name, $default)) . "\" $attributes>";
$zones = '';
foreach (DateTimeZone::listIdentifiers() as $zone) {
    $zones .= '<option' . ($zone === $input('timezone', 'Europe/London') ? ' selected' : '') . ">$zone</option>";
}
$mysql = $input('driver') === 'mysql';

$body = implode('', array_map(static fn (string $p): string => App::notice($p, false), $problems))
    . '<form method="post" action="install.php" class="site-form">' . App::tokenField()
    . '<h2>Your admin login</h2>' . $text('Username', 'user', '', 'autocomplete="username" required')
    . '<label for="password">Password (at least 10 characters)</label><input type="password" id="password" name="password" autocomplete="new-password" minlength="10" required>'
    . "<label for=\"timezone\">Time zone</label><select id=\"timezone\" name=\"timezone\">$zones</select>"
    . '<h2>Database</h2>'
    . '<label class="site-choice"><input type="radio" name="driver" value="sqlite"' . ($mysql ? '' : ' checked') . '> SQLite: a file in the data folder, nothing to set up</label>'
    . '<label class="site-choice"><input type="radio" name="driver" value="mysql"' . ($mysql ? ' checked' : '') . '> MySQL or MariaDB</label>'
    . '<details' . ($mysql ? ' open' : '') . '><summary>MySQL details</summary>'
    . $text('Host', 'host', 'localhost') . $text('Port (optional)', 'port') . $text('Database name', 'name') . $text('Database username', 'dbuser', '', 'autocomplete="off"')
    . '<label for="dbpassword">Database password</label><input type="password" id="dbpassword" name="dbpassword" autocomplete="off">'
    . $text('Table prefix', 'prefix', 'offers_') . '</details>'
    . '<button class="button button-primary">Install</button></form>';

App::layout('Install Game Offers', $body);
