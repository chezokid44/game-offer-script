<?php

declare(strict_types=1);

namespace GameOffers\Engine\Admin;

use GameOffers\Engine\DiscordAlerts;
use GameOffers\Engine\EmailAlerts;
use GameOffers\Engine\Engine;
use GameOffers\Engine\Format;
use GameOffers\Engine\Genres;
use GameOffers\Engine\Offers;
use GameOffers\Engine\Product;
use GameOffers\Engine\Region;
use GameOffers\Engine\Settings;
use GameOffers\Engine\Store\Store;
use GameOffers\Engine\StoreException;
use GameOffers\Engine\UserError;

/**
 * The admin section, shared by every version.
 *
 * The caller must check that the user may manage offers before calling either
 * method, and check the form token before calling submit().
 */
final class AdminApp
{
    /** Seconds a page load may spend checking prices. */
    private const BUDGET = 15;

    public function __construct(private readonly Engine $engine, private readonly AdminHost $host)
    {
    }

    /**
     * @param array<string, mixed> $post unslashed
     * @param array<string, mixed> $files PHP's own $_FILES
     */
    public function submit(array $post, array $files = []): AdminResponse
    {
        $id = (int) self::text($post, 'go_id');
        $back = [];
        try {
            switch (self::text($post, 'go_action')) {
                case 'search':
                    $query = self::text($post, 'go_q');
                    if ($query === '') {
                        throw new UserError('Type a game name, or paste a Steam or GOG link.');
                    }

                    return new AdminResponse('', true, ['go_view' => 'add', 'go_q' => $query] + self::suggestion($post));
                case 'add':
                    $back = ['go_view' => 'add', 'go_q' => self::text($post, 'go_q')] + self::suggestion($post);

                    return $this->add($post);
                case 'reject':
                    $this->engine->suggestions->delete($id);

                    return new AdminResponse('Suggestion rejected.', true, ['go_view' => 'suggestions']);
                case 'save':
                    $back = ['go_view' => 'edit', 'go_id' => $id];

                    return $this->save($id, $post);
                case 'settings':
                    $back = ['go_view' => 'settings'];

                    return $this->saveSettings($post);
                case 'affiliates':
                    $back = ['go_view' => 'settings'];

                    return $this->saveAffiliates($post);
                case 'email':
                case 'email_test':
                    $back = ['go_view' => 'email'];

                    return $this->saveEmail($post, self::text($post, 'go_action') === 'email_test');
                case 'discord':
                case 'discord_test':
                    $back = ['go_view' => 'discord'];

                    return $this->saveDiscord($post, self::text($post, 'go_action') === 'discord_test');
                case 'check_updates':
                    $back = ['go_view' => 'settings'];
                    $this->engine->updates->refresh();
                    $release = $this->engine->updates->available();

                    return new AdminResponse(
                        $release === null ? 'You have the latest version.' : "Version $release->version is available.",
                        true,
                        $back,
                    );
                case 'check':
                    $result = $this->engine->checker->checkGame($id);

                    return new AdminResponse($result->summary(), !$result->busy && $result->errors === []);
                case 'check_all':
                    $result = $this->engine->checker->checkAll(self::BUDGET);

                    return new AdminResponse($result->summary(), !$result->busy && $result->errors === []);
                case 'update_genres':
                    return $this->updateGenres();
                case 'genre_add':
                    $back = ['go_view' => 'genres'];
                    $name = $this->engine->genres->add(self::text($post, 'go_name'));

                    return new AdminResponse("\"$name\" added. Choose the games in it below.", true, ['go_view' => 'genre', 'go_genre' => $name]);
                case 'genre_save':
                    $back = ['go_view' => 'genre', 'go_genre' => self::text($post, 'go_genre')];

                    return $this->saveGenre($post);
                case 'genre_delete':
                    $back = ['go_view' => 'genres'];
                    $this->engine->genres->remove($this->genre($post));

                    return new AdminResponse('Genre deleted.', true, $back);
                case 'backup':
                    $now = new \DateTimeImmutable('now', $this->host->timezone());

                    return AdminResponse::file('game-offers-backup-' . $now->format('Y-m-d-Hi') . '.json', $this->engine->backup->create());
                case 'restore':
                    $back = ['go_view' => 'backup'];

                    return $this->restore($post, $files['go_backup'] ?? null);
                case 'pause':
                    $this->engine->games->setActive($id, false);

                    return new AdminResponse('Game paused. It is no longer checked or shown.');
                case 'resume':
                    $this->engine->games->setActive($id, true);

                    return new AdminResponse('Game resumed.');
                case 'delete':
                    $this->engine->games->delete($id);

                    return new AdminResponse('Game deleted.');
                default:
                    throw new UserError('That action is not known.');
            }
        } catch (UserError | StoreException $e) {
            return new AdminResponse($e->getMessage(), false, $back);
        }
    }

    /** @param array<string, mixed> $query unslashed */
    public function page(array $query): string
    {
        $this->engine->updates->refreshIfDue();
        $view = self::text($query, 'go_view');
        $id = (int) self::text($query, 'go_id');
        $body = match ($view) {
            'add' => $this->addPage(self::text($query, 'go_q'), self::suggestion($query)),
            'suggestions' => $this->suggestionsPage(),
            'genres' => $this->genresPage(),
            'genre' => $this->genrePage($this->engine->genres->match(self::text($query, 'go_genre'))),
            'genre_delete' => $this->genreDeletePage($this->engine->genres->match(self::text($query, 'go_genre'))),
            'edit' => $this->editPage($id),
            'delete' => $this->deletePage($id),
            'email' => $this->emailPage(),
            'discord' => $this->discordPage(),
            'settings' => $this->settingsPage(),
            'backup' => $this->backupPage(),
            default => $this->gamesPage(),
        };
        $tabs = '';
        $waiting = $this->engine->suggestions->count();
        $labels = [
            '' => 'Games',
            'genres' => 'Genres',
            'suggestions' => 'Suggestions' . ($waiting === 0 ? '' : " ($waiting)"),
            'email' => 'Email settings',
            'discord' => 'Discord settings',
            'settings' => 'Settings',
            'backup' => 'Backup',
        ];
        $tab = match (true) {
            $view === 'add' && self::suggestion($query) !== [] => 'suggestions',
            str_starts_with($view, 'genre') => 'genres',
            isset($labels[$view]) => $view,
            default => '',
        };
        foreach ($labels as $key => $label) {
            $tabs .= sprintf(
                '<a href="%s"%s>%s</a>',
                $this->url($key === '' ? [] : ['go_view' => $key]),
                $key === $tab ? ' aria-current="page"' : '',
                $label,
            );
        }

        return "<div class=\"go-admin\"><nav class=\"go-tabs\" aria-label=\"Game offers\">$tabs</nav>{$this->updateNotice()}{$this->emailWarning()}{$this->discordWarning()}$body</div>";
    }

    /** @param array<string, mixed> $post */
    private function add(array $post): AdminResponse
    {
        $products = [];
        foreach ($this->engine->stores as $key => $store) {
            $storeId = self::text($post, "go_$key");
            if ($storeId === '') {
                continue;
            }
            // Look the game up again rather than trusting details sent by the browser.
            $products[] = $store->find($storeId, $this->engine->settings->country())
                ?? throw new UserError("That game could not be found at {$store->label()}.");
        }
        $id = $this->engine->games->add(self::text($post, 'go_title'), $products);
        $genres = self::genres($post);
        if (trim(implode('', $genres)) !== '') {
            $this->engine->genres->save($id, $genres);
        } else {
            try {
                $this->engine->genres->fill($id);
            } catch (StoreException) {
                // The game is added all the same, and the list offers to fill in what is missing.
            }
        }
        $suggestion = self::suggestion($post);
        if ($suggestion !== []) {
            $this->engine->suggestions->delete($suggestion['go_suggestion']);
        }
        $game = $this->engine->games->find($id);
        $result = $this->engine->checker->checkGame($id);

        return new AdminResponse(
            "\"{$game['title']}\" added. " . $result->summary(),
            !$result->busy && $result->errors === [],
            $suggestion !== [] && $this->engine->suggestions->count() > 0 ? ['go_view' => 'suggestions'] : [],
        );
    }

    /** @param array<string, mixed> $post */
    private function save(int $id, array $post): AdminResponse
    {
        $game = $this->engine->games->find($id) ?? throw new UserError('That game no longer exists.');
        $title = self::text($post, 'go_title');
        if ($title === '') {
            throw new UserError('The title cannot be empty.');
        }
        $cover = self::text($post, 'go_cover');
        if ($cover !== '' && (!str_starts_with($cover, 'https://') || strlen($cover) > 1000)) {
            throw new UserError('The cover image must be a link starting with https://');
        }
        $products = [];
        foreach ($this->engine->stores as $key => $store) {
            $value = self::text($post, "go_$key");
            if ($value === ($game['listings'][$key]['store_id'] ?? '')) {
                continue;
            }
            $products[$key] = $value === '' ? null : ($store->find($value, $this->engine->settings->country())
                ?? throw new UserError("That game could not be found at {$store->label()}."));
        }
        $this->engine->games->update($id, $title, $cover, $products);
        $this->engine->genres->save($id, self::genres($post));
        if (array_filter($products) === []) {
            return new AdminResponse('Game saved.');
        }
        $result = $this->engine->checker->checkGame($id);

        return new AdminResponse('Game saved. ' . $result->summary(), !$result->busy && $result->errors === []);
    }

    /** @param array<string, mixed> $post */
    private function saveGenre(array $post): AdminResponse
    {
        $old = $this->genre($post);
        if (self::text($post, 'go_name') === '') {
            throw new UserError('The name cannot be empty.');
        }
        $ticked = $post['go_games'] ?? [];
        $ids = array_map(intval(...), array_filter(is_array($ticked) ? $ticked : [], is_string(...)));
        // Before renaming, so that a merge keeps the games that are only in the other genre.
        $this->engine->genres->assign($old, array_values($ids));
        $name = $this->engine->genres->rename($old, self::text($post, 'go_name'));

        return new AdminResponse("\"$name\" saved.", true, ['go_view' => 'genres']);
    }

    /** @param array<string, mixed> $post */
    private function genre(array $post): string
    {
        return $this->engine->genres->match(self::text($post, 'go_genre')) ?? throw new UserError('That genre no longer exists.');
    }

    private function updateGenres(): AdminResponse
    {
        ['changed' => $changed, 'kept' => $kept, 'left' => $left, 'problem' => $problem] = $this->engine->genres->update(self::BUDGET);
        $games = static fn (int $count): string => $count . ($count === 1 ? ' game' : ' games');
        $message = $changed === 0 ? 'No new genres were found.' : 'New genres were added to ' . $games($changed) . '.';
        if ($problem !== '') {
            $message = ($changed === 0 ? '' : "$message ") . 'The update stopped early. ' . rtrim($problem, '.') . '.';
        }
        if ($left > 0) {
            $message .= ' ' . $games($left) . ' still to do. Choose Update genres again to carry on.';
        }
        if ($kept > 0) {
            $message .= ' ' . $games($kept) . ' kept the genres you chose.';
        }

        return new AdminResponse($message, $problem === '');
    }

    /** @param array<string, mixed> $post */
    private function saveSettings(array $post): AdminResponse
    {
        $country = self::text($post, 'go_country');
        $interval = self::text($post, 'go_interval');
        $minimum = self::text($post, 'go_minimum');
        $sort = self::text($post, 'go_sort');
        $layout = self::text($post, 'go_layout');
        $perPage = self::text($post, 'go_per_page');
        if (!Region::isValid($country) || !isset(Settings::INTERVALS[$interval], Settings::SORTS[$sort], Settings::LAYOUTS[$layout])) {
            throw new UserError('Choose one of the options listed.');
        }
        if (!ctype_digit($minimum) || (int) $minimum < 1 || (int) $minimum > 100) {
            throw new UserError('The minimum discount must be a whole number from 1 to 100.');
        }
        if (!ctype_digit($perPage) || (int) $perPage > Settings::MAX_PER_PAGE) {
            throw new UserError('Cards on each page must be a whole number from 0 to ' . Settings::MAX_PER_PAGE . '.');
        }
        $settings = $this->engine->settings;
        $moved = $country !== $settings->country();
        $settings->set('country', $country);
        $settings->set('interval_hours', $interval);
        $settings->set('min_discount', (string) (int) $minimum);
        $settings->set('sort', $sort);
        $settings->set('layout', $layout);
        $settings->set('per_page', (string) (int) $perPage);
        $settings->set('suggestions', self::text($post, 'go_suggestions') === '1' ? '1' : '0');
        if (!$moved) {
            return new AdminResponse('Settings saved.', true, ['go_view' => 'settings']);
        }
        // Prices saved for the old country no longer count, so fetch new ones now.
        $this->engine->games->expireAll();
        $result = $this->engine->checker->checkAll(self::BUDGET);

        return new AdminResponse('Settings saved. ' . $result->summary(), !$result->busy && $result->errors === []);
    }

    /** @param array<string, mixed> $post */
    private function saveAffiliates(array $post): AdminResponse
    {
        foreach ($this->affiliateStores() as $key => $store) {
            $this->engine->affiliates->save(
                $store,
                self::text($post, "go_affiliate_on_$key") === '1',
                self::text($post, "go_affiliate_link_$key"),
            );
        }

        return new AdminResponse('Affiliate links saved.', true, ['go_view' => 'settings']);
    }

    /** @param array<string, mixed> $post */
    private function saveEmail(array $post, bool $test): AdminResponse
    {
        $alerts = $this->engine->alerts;
        $suggestions = self::text($post, 'go_email_suggestions') === '1';
        $prices = self::text($post, 'go_email_prices') === '1';
        $needed = $suggestions || $prices || $test;
        $to = self::text($post, 'go_email_to');
        if ($to === '' ? $needed && $alerts->defaultRecipient() === '' : filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new UserError('Enter the email address to send to, such as you@example.com.');
        }
        $this->host->saveMailFields($post, $needed);
        $alerts->save($suggestions, $prices, $to, $this->host->fullUrl());
        $message = 'Email settings saved.';
        if ($test) {
            $alerts->test();
            $message .= ' A test email was sent to ' . ($to ?: $alerts->defaultRecipient()) . '. If it does not arrive, check the spam folder.';
        }

        return new AdminResponse($message, true, ['go_view' => 'email']);
    }

    /** @param array<string, mixed> $post */
    private function saveDiscord(array $post, bool $test): AdminResponse
    {
        $webhooks = [];
        foreach ([DiscordAlerts::WEBHOOK, DiscordAlerts::PRICES_WEBHOOK] as $name) {
            $address = self::text($post, "go_$name");
            if ($address !== '' || self::text($post, "go_remove_$name") === '1') {
                $webhooks[$name] = $address;
            }
        }
        $discord = $this->engine->discord;
        $discord->save(
            self::text($post, 'go_discord_suggestions') === '1',
            self::text($post, 'go_discord_prices') === '1',
            $webhooks,
            $this->host->fullUrl(),
            $test,
        );
        $message = 'Discord settings saved.';
        if ($test) {
            $message .= $discord->test() === 1
                ? ' A test message was sent. Look for it in the webhook\'s channel.'
                : ' A test message was sent to each webhook. Look for them in both channels.';
        }

        return new AdminResponse($message, true, ['go_view' => 'discord']);
    }

    /** @param array<string, mixed> $post */
    private function restore(array $post, mixed $upload): AdminResponse
    {
        $error = is_array($upload) ? $upload['error'] : UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_NO_FILE) {
            throw new UserError('Choose a backup file first.');
        }
        if ($error === UPLOAD_ERR_INI_SIZE) {
            throw new UserError('That file is larger than this server accepts, which is ' . self::uploadLimit() . '. Ask your host to raise the limit.');
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new UserError('The file did not arrive in one piece. Try again.');
        }
        if (self::text($post, 'go_replace') !== '1') {
            throw new UserError('Tick the box to confirm that the backup may replace what is on this site. Nothing was changed.');
        }
        $restored = $this->engine->backup->restore((string) file_get_contents($upload['tmp_name']));
        $alerts = $this->engine->alerts;
        $suggestions = $alerts->isOn(EmailAlerts::SUGGESTIONS);
        $prices = $alerts->isOn(EmailAlerts::PRICES);
        // Links in emails must lead to this site, not the one the backup came from.
        $alerts->save($suggestions, $prices, $alerts->savedRecipient(), $this->host->fullUrl());

        return new AdminResponse(
            'Backup from ' . Format::time($restored['created_at'], $this->host->timezone()) . ' restored, with '
            . $restored['games'] . ($restored['games'] === 1 ? ' game.' : ' games.')
            . ($restored['games'] === 0 ? '' : ' Choose Check all prices now to bring the prices up to date.')
            . ($suggestions || $prices ? ' Email alerts are on, so send a test from Email settings to see that they work from this site.' : '')
            . ($this->engine->discord->needsWebhook() ? ' Discord alerts are on, but webhooks are not in backups, so add yours in Discord settings.' : ''),
        );
    }

    /** The largest file this server takes, such as "2M". */
    private static function uploadLimit(): string
    {
        $limits = array_filter([ini_get('upload_max_filesize'), ini_get('post_max_size')], static fn (string|false $limit): bool => (int) $limit > 0);
        usort($limits, static fn (string $a, string $b): int => ini_parse_quantity($a) <=> ini_parse_quantity($b));

        return ($limits[0] ?? 'unlimited') . (ctype_alpha(substr($limits[0] ?? 'B', -1)) ? 'B' : ' bytes');
    }

    /** @return array<string, Store> */
    private function affiliateStores(): array
    {
        return array_filter($this->engine->stores, static fn (Store $store): bool => $store->affiliateExample() !== '');
    }

    private function gamesPage(): string
    {
        $games = $this->engine->games->all();
        $html = $this->scheduleWarning($games !== [])
            . '<form method="post" action="' . $this->url() . '" class="go-search">' . $this->host->tokenField()
            . '<label for="go-q">Add a game</label>'
            . '<input type="text" id="go-q" name="go_q" maxlength="300" required placeholder="Game name, or a Steam or GOG link">'
            . '<button class="button button-primary btn btn-primary" name="go_action" value="search">Search</button></form>';
        if ($games === []) {
            return $html . '<p>You are not tracking any games yet. Search for one above to start.</p>';
        }

        $rows = '';
        foreach ($games as $game) {
            $rows .= $this->gameRow($game);
        }
        $count = count($games);

        return $html . '<div class="go-bar"><h2>' . $count . ($count === 1 ? ' game' : ' games') . '</h2>'
            . '<form method="post" action="' . $this->url() . '">' . $this->host->tokenField()
            . '<button class="button btn btn-secondary" name="go_action" value="check_all">Check all prices now</button>'
            . '<button class="button btn btn-secondary" name="go_action" value="update_genres">Update genres from the stores</button></form></div>'
            . '<table class="go-table"><thead><tr><th scope="col">Game</th><th scope="col">Prices</th><th scope="col">Actions</th></tr></thead>'
            . "<tbody>$rows</tbody></table>";
    }

    /** @param array<string, mixed> $game */
    private function gameRow(array $game): string
    {
        $cover = Format::link($game['cover_url']);
        $listings = '';
        foreach ($this->engine->stores as $key => $store) {
            if (isset($game['listings'][$key])) {
                $listings .= '<li>' . $this->listing($store, $game['listings'][$key]) . '</li>';
            }
        }
        $title = Format::html($game['title']);
        $toggle = $game['active'] ? ['pause', 'Pause'] : ['resume', 'Resume'];

        return '<tr' . ($game['active'] ? '' : ' class="go-paused"') . '><td class="go-name">'
            . ($cover === '' ? '' : "<img src=\"$cover\" alt=\"\" loading=\"lazy\" referrerpolicy=\"no-referrer\">")
            . "<strong>$title</strong>" . ($game['active'] ? '' : ' <span class="go-tag">Paused</span>')
            . '<small>' . Format::html($game['genres'] === [] ? 'No genres' : implode(', ', $game['genres'])) . '</small>'
            . "</td><td><ul class=\"go-listings\">$listings</ul></td><td>"
            . '<form method="post" action="' . $this->url() . '" class="go-actions">' . $this->host->tokenField()
            . '<input type="hidden" name="go_id" value="' . $game['id'] . '">'
            . '<button class="button button-small btn btn-sm btn-secondary" name="go_action" value="check" aria-label="Check ' . $title . ' now">Check now</button>'
            . "<button class=\"button button-small btn btn-sm btn-secondary\" name=\"go_action\" value=\"$toggle[0]\" aria-label=\"$toggle[1] $title\">$toggle[1]</button>"
            . '<a href="' . $this->url(['go_view' => 'edit', 'go_id' => $game['id']]) . "\" aria-label=\"Edit $title\">Edit</a>"
            . '<a class="go-delete" href="' . $this->url(['go_view' => 'delete', 'go_id' => $game['id']]) . "\" aria-label=\"Delete $title\">Delete</a>"
            . '</form></td></tr>';
    }

    /** @param array<string, mixed> $listing */
    private function listing(Store $store, array $listing): string
    {
        $html = '<a href="' . Format::link($listing['url']) . '" title="' . Format::html($listing['title']) . '">'
            . Format::html($store->label()) . '</a> ';
        if ($listing['checked_at'] === 0) {
            $html .= 'Not checked yet';
        } elseif ($listing['sale_price'] === null) {
            $html .= 'No price: free, not released or no longer sold';
        } else {
            $html .= '<strong>' . Format::html(Format::price($listing['sale_price'], $listing['currency'])) . '</strong>';
            if ($listing['sale_price'] < $listing['base_price']) {
                $html .= ' <s>' . Format::html(Format::price($listing['base_price'], $listing['currency'])) . "</s> -{$listing['discount']}%";
            }
            if ($this->engine->offers->isOffer($listing)) {
                $html .= ' <span class="go-tag go-on">On offer</span>';
            }
        }
        if ($listing['checked_at'] > 0) {
            $html .= '<small>Checked ' . Format::html(Format::time($listing['checked_at'], $this->host->timezone()))
                . ($listing['checked_at'] <= time() - Offers::MAX_AGE ? ', too old to show as an offer' : '') . '</small>';
        }
        if ($listing['error'] !== '') {
            $html .= '<small class="go-error">Last check failed: ' . Format::html($listing['error']) . '</small>';
        }

        return $html;
    }

    private function genresPage(): string
    {
        $games = $this->engine->games->all();
        $rows = '';
        foreach ($this->engine->genres->names() as $name) {
            $count = count(array_filter($games, static fn (array $game): bool => in_array($name, $game['genres'], true)));
            $text = Format::html($name);
            $rows .= "<tr><td><strong>$text</strong></td><td>" . ($count === 0 ? 'No games' : $count . ($count === 1 ? ' game' : ' games'))
                . '</td><td><div class="go-actions"><a href="' . $this->url(['go_view' => 'genre', 'go_genre' => $name]) . "\" aria-label=\"Edit $text\">Edit</a>"
                . '<a class="go-delete" href="' . $this->url(['go_view' => 'genre_delete', 'go_genre' => $name]) . "\" aria-label=\"Delete $text\">Delete</a></div></td></tr>";
        }

        return '<form method="post" action="' . $this->url() . '" class="go-search">' . $this->host->tokenField()
            . '<label for="go-name">Add a genre</label><input type="text" id="go-name" name="go_name" maxlength="' . Genres::MAX_LENGTH . '" required>'
            . '<button class="button button-primary btn btn-primary" name="go_action" value="genre_add">Add genre</button></form>'
            . '<p>Choose Edit to rename a genre or pick the games in it. Visitors only see genres that have a game on offer.</p>'
            . '<table class="go-table"><thead><tr><th scope="col">Genre</th><th scope="col">Games</th><th scope="col">Actions</th></tr></thead>'
            . "<tbody>$rows</tbody></table>";
    }

    private function genrePage(?string $name): string
    {
        if ($name === null) {
            return '<p>That genre no longer exists.</p>';
        }
        $boxes = '';
        foreach ($this->engine->games->all() as $id => $game) {
            $boxes .= "<label><input type=\"checkbox\" name=\"go_games[]\" value=\"$id\"" . (in_array($name, $game['genres'], true) ? ' checked' : '')
                . '> ' . Format::html($game['title']) . '</label>';
        }

        return '<h2>Edit ' . Format::html($name) . '</h2><form method="post" action="' . $this->url() . '">' . $this->host->tokenField()
            . '<input type="hidden" name="go_genre" value="' . Format::html($name) . '">'
            . self::field('Name', 'go_name', $name, 'required maxlength="' . Genres::MAX_LENGTH . '"', 'Updates from the stores use your name too. Entering the name of another genre merges the two.')
            . ($boxes === '' ? '' : "<fieldset class=\"go-genres\"><legend>Games in this genre</legend>$boxes"
                . '<small>Update genres leaves a game alone once you change its genres here, unless you leave it with none.</small></fieldset>')
            . '<p><button class="button button-primary btn btn-primary" name="go_action" value="genre_save">Save genre</button> '
            . '<a href="' . $this->url(['go_view' => 'genres']) . '">Cancel</a></p></form>';
    }

    private function genreDeletePage(?string $name): string
    {
        if ($name === null) {
            return '<p>That genre no longer exists.</p>';
        }

        return '<h2>Delete ' . Format::html($name) . '?</h2>'
            . '<p>This takes it off every game. The games stay in your list, and updates from the stores will not bring the genre back.</p>'
            . '<form method="post" action="' . $this->url() . '">' . $this->host->tokenField()
            . '<input type="hidden" name="go_genre" value="' . Format::html($name) . '">'
            . '<button class="button btn btn-danger go-danger" name="go_action" value="genre_delete">Delete genre</button> '
            . '<a href="' . $this->url(['go_view' => 'genres']) . '">Cancel</a></form>';
    }

    private function suggestionsPage(): string
    {
        $html = '<h2>Suggestions from visitors</h2>';
        if (!$this->engine->suggestions->isOpen()) {
            $html .= '<p>Visitors cannot suggest games at the moment. You can turn this on in <a href="'
                . $this->url(['go_view' => 'settings']) . '">Settings</a>.</p>';
        }
        $rows = '';
        foreach ($this->engine->suggestions->all() as $suggestion) {
            $text = Format::html($suggestion['text']);
            $review = $this->url(['go_view' => 'add', 'go_q' => $suggestion['text'], 'go_suggestion' => $suggestion['id']]);
            $rows .= "<tr><td><strong class=\"go-suggested\">$text</strong><small>Suggested "
                . Format::html(Format::time($suggestion['created_at'], $this->host->timezone())) . '</small></td><td>'
                . '<form method="post" action="' . $this->url() . '" class="go-actions">' . $this->host->tokenField()
                . '<input type="hidden" name="go_id" value="' . $suggestion['id'] . '">'
                . "<a class=\"button button-small button-primary btn btn-sm btn-primary\" href=\"$review\" aria-label=\"Review $text\">Review</a>"
                . "<button class=\"button button-small btn btn-sm btn-secondary\" name=\"go_action\" value=\"reject\" aria-label=\"Reject $text\">Reject</button>"
                . '</form></td></tr>';
        }
        if ($rows === '') {
            return $html . '<p>No suggestions are waiting.</p>';
        }

        return $html . '<p>Nothing here is shown to visitors. Choose Review to find the game at each store and approve it.</p>'
            . '<table class="go-table"><thead><tr><th scope="col">Suggestion</th><th scope="col">Actions</th></tr></thead>'
            . "<tbody>$rows</tbody></table>";
    }

    /** @param array<string, int> $suggestion the visitor's suggestion being reviewed, as a form field, if any */
    private function addPage(string $query, array $suggestion): string
    {
        $hidden = $suggestion === [] ? '' : '<input type="hidden" name="go_suggestion" value="' . $suggestion['go_suggestion'] . '">';
        $country = $this->engine->settings->country();
        $linked = null;
        $error = '';
        $term = $query;
        foreach ($this->engine->stores as $store) {
            if (!$store->ownsLink($query)) {
                continue;
            }
            try {
                $linked = $store->find($query, $country);
                $error = $linked === null ? 'No game was found at that link.' : '';
            } catch (StoreException $e) {
                $error = $store->label() . ': ' . $e->getMessage();
            }
            $term = $linked === null ? '' : Format::searchTerm($linked->title);
        }

        $html = ($suggestion === [] ? '<h2>Add a game</h2>' : '<h2>Review a suggestion</h2>')
            . '<form method="post" action="' . $this->url() . '" class="go-search">' . $this->host->tokenField() . $hidden
            . '<label for="go-q">Search</label><input type="text" id="go-q" name="go_q" maxlength="300" required value="' . Format::html($query) . '">'
            . '<button class="button btn btn-secondary" name="go_action" value="search">Search again</button></form>';
        if ($error !== '') {
            return $html . '<p class="go-error" role="alert">' . Format::html($error) . '</p>';
        }
        if ($term === '') {
            return $html;
        }

        $columns = '';
        $found = false;
        foreach ($this->engine->stores as $key => $store) {
            $products = $linked?->store === $key ? [$linked] : [];
            $problem = '';
            if ($products === []) {
                try {
                    $products = $store->search($term, $country);
                } catch (StoreException $e) {
                    $problem = $e->getMessage();
                }
            }
            $found = $found || $products !== [];
            $columns .= $this->matches($store, $products, $linked->title ?? $term, $problem);
        }

        return $html . '<form method="post" action="' . $this->url() . '">' . $this->host->tokenField() . $hidden
            . '<input type="hidden" name="go_q" value="' . Format::html($query) . '">'
            . '<p>Pick the right match at each store. Titles can differ, so check the edition.</p>'
            . "<div class=\"go-matches\">$columns</div>"
            . ($found ? '<p class="go-field"><label for="go-title">Title to show (optional)</label>'
                . '<input type="text" id="go-title" name="go_title" maxlength="255" placeholder="Uses the store\'s title if left empty"></p>'
                . $this->genreFields([], 'Leave these empty to use the store\'s genres.')
                . '<p><button class="button button-primary btn btn-primary" name="go_action" value="add">'
                . ($suggestion === [] ? 'Add game' : 'Approve and add') . '</button></p>' : '')
            . '</form>';
    }

    /** @param list<Product> $products */
    private function matches(Store $store, array $products, string $title, string $problem): string
    {
        $key = $store->key();
        $label = Format::html($store->label());
        $html = "<fieldset><legend>$label</legend>";
        if ($problem !== '') {
            $html .= '<p class="go-error" role="alert">' . Format::html($problem) . '</p>';
        }
        // Preselect only an exact title match; anything else is for the admin to decide.
        $selected = '';
        foreach ($products as $product) {
            if (Format::searchTerm($product->title) === Format::searchTerm($title)) {
                $selected = $product->id;
                break;
            }
        }
        foreach ($products as $product) {
            $image = Format::link($product->image);
            $html .= sprintf(
                '<div class="go-match"><label><input type="radio" name="go_%s" value="%s"%s>%s<span>%s%s</span></label> <a href="%s" target="_blank" rel="noopener">View</a></div>',
                $key,
                Format::html($product->id),
                $product->id === $selected ? ' checked' : '',
                $image === '' ? '' : "<img src=\"$image\" alt=\"\" loading=\"lazy\" referrerpolicy=\"no-referrer\">",
                Format::html($product->title),
                $product->note === '' ? '' : ' <span class="go-tag">' . Format::html($product->note) . '</span>',
                Format::link($product->url),
            );
        }
        if ($products === [] && $problem === '') {
            $html .= "<p>Nothing found at $label.</p>";
        }

        return $html . '<div class="go-match"><label><input type="radio" name="go_' . $key . '" value=""'
            . ($selected === '' ? ' checked' : '') . "><span>Do not track at $label</span></label></div></fieldset>";
    }

    private function editPage(int $id): string
    {
        $game = $this->engine->games->find($id);
        if ($game === null) {
            return '<p>That game no longer exists.</p>';
        }
        $html = '<h2>Edit ' . Format::html($game['title']) . '</h2><form method="post" action="' . $this->url() . '">' . $this->host->tokenField()
            . '<input type="hidden" name="go_id" value="' . $id . '">'
            . self::field('Title', 'go_title', $game['title'], 'required maxlength="255"')
            . self::field('Cover image link', 'go_cover', $game['cover_url'], 'maxlength="1000"');
        foreach ($this->engine->stores as $key => $store) {
            $html .= self::field(
                $store->label() . ' ID or link',
                "go_$key",
                $game['listings'][$key]['store_id'] ?? '',
                'maxlength="300"',
                "Leave empty to stop tracking this game at {$store->label()}.",
            );
        }

        return $html . $this->genreFields($game['genres'], 'Once you change these, Update genres leaves this game alone. Untick them all to use the stores\' genres again.')
            . '<p><button class="button button-primary btn btn-primary" name="go_action" value="save">Save game</button> '
            . '<a href="' . $this->url() . '">Cancel</a></p></form>';
    }

    /**
     * Tick boxes for the genres in the list, and a box to type others in.
     *
     * @param list<string> $chosen
     */
    private function genreFields(array $chosen, string $help): string
    {
        $html = '<fieldset class="go-genres"><legend>Genres</legend>';
        foreach ($this->engine->genres->names() as $name) {
            $html .= '<label><input type="checkbox" name="go_genres[]" value="' . Format::html($name) . '"'
                . (in_array($name, $chosen, true) ? ' checked' : '') . '> ' . Format::html($name) . '</label>';
        }

        return "$html<small>$help</small></fieldset>"
            . self::field('Other genres', 'go_genres_other', '', 'maxlength="300"', 'Separate them with commas. Each one becomes a tick box here once you save.');
    }

    private function deletePage(int $id): string
    {
        $game = $this->engine->games->find($id);
        if ($game === null) {
            return '<p>That game no longer exists.</p>';
        }

        return '<h2>Delete ' . Format::html($game['title']) . '?</h2>'
            . '<p>This also deletes its saved prices and cannot be undone. To hide it for now, pause it instead.</p>'
            . '<form method="post" action="' . $this->url() . '">' . $this->host->tokenField()
            . '<input type="hidden" name="go_id" value="' . $id . '">'
            . '<button class="button btn btn-danger go-danger" name="go_action" value="delete">Delete game</button> '
            . '<a href="' . $this->url() . '">Cancel</a></form>';
    }

    private function settingsPage(): string
    {
        $settings = $this->engine->settings;
        $lastRun = (int) $settings->get('last_run');

        return '<h2>Settings</h2><form method="post" action="' . $this->url() . '">' . $this->host->tokenField()
            . self::select('Country and currency', 'go_country', Region::options(), $settings->country(), 'Changing this checks every price again.')
            . self::select('Check prices', 'go_interval', Settings::INTERVALS, $settings->intervalHours())
            . self::field('Minimum discount (%)', 'go_minimum', (string) $settings->minDiscount(), 'required inputmode="numeric" maxlength="3"', 'Smaller discounts are not shown as offers.')
            . self::select('Sort offers by', 'go_sort', Settings::SORTS, $settings->sort())
            . self::select('Show offers as', 'go_layout', Settings::LAYOUTS, $settings->layout())
            . self::field(
                'Cards on each page',
                'go_per_page',
                (string) $settings->perPage(),
                'required inputmode="numeric" maxlength="3"',
                'Visitors get page links when there are more. Enter 0 to put every card on one page. A list always shows everything.',
            )
            . '<p><label><input type="checkbox" name="go_suggestions" value="1"' . ($this->engine->suggestions->isOpen() ? ' checked' : '')
            . '> Let visitors suggest games</label><small>Suggestions wait for your approval before anything is shown.</small></p>'
            . '<p><button class="button button-primary btn btn-primary" name="go_action" value="settings">Save settings</button></p></form>'
            . $this->affiliateForm()
            . '<h2>Automatic checks</h2><p>Last run: '
            . ($lastRun === 0 ? 'never' : Format::html(Format::time($lastRun, $this->host->timezone()))) . '.</p>'
            . $this->host->scheduleHelp()
            . $this->updateSection();
    }

    private function backupPage(): string
    {
        $games = count($this->engine->games->all());
        $waiting = $this->engine->suggestions->count();
        $now = $games . ($games === 1 ? ' game' : ' games') . ' and ' . $waiting . ($waiting === 1 ? ' suggestion' : ' suggestions');

        return '<h2>Download a backup</h2>'
            . '<p>One file with your games, price history, genres, waiting suggestions and settings. It can be restored on the standalone, WordPress and Joomla versions.</p>'
            . '<p>Logins, passwords, Discord webhooks and the mail server are not in the file. Your affiliate link and the address for email alerts are, so keep it private.</p>'
            . '<form method="post" action="' . $this->url() . '">' . $this->host->tokenField()
            . '<p><button class="button button-primary btn btn-primary" name="go_action" value="backup">Download backup</button></p></form>'
            . '<h2>Restore a backup</h2>'
            . "<p class=\"go-warning\">This replaces everything on this site, which now has <strong>$now</strong>. It cannot be undone, so download a backup of this site first if you may want it back.</p>"
            . '<form method="post" action="' . $this->url() . '" enctype="multipart/form-data">' . $this->host->tokenField()
            . '<p class="go-field"><label for="go-backup">Backup file</label><input type="file" id="go-backup" name="go_backup" accept=".json" required>'
            . '<small>This server takes files of up to ' . self::uploadLimit() . '.</small></p>'
            . '<p><label><input type="checkbox" name="go_replace" value="1" required> Replace the games, prices, suggestions and settings on this site</label></p>'
            . '<p><button class="button btn btn-danger go-danger" name="go_action" value="restore">Restore backup</button></p></form>';
    }

    private function emailPage(): string
    {
        $alerts = $this->engine->alerts;
        $default = $alerts->defaultRecipient();
        $checkbox = static fn (string $kind, string $label, string $help): string => "<p><label><input type=\"checkbox\" name=\"go_$kind\" value=\"1\""
            . ($alerts->isOn($kind) ? ' checked' : '') . "> $label</label><small>$help</small></p>";

        return '<h2>Email settings</h2><form method="post" action="' . $this->url() . '">' . $this->host->tokenField()
            . $checkbox(EmailAlerts::SUGGESTIONS, 'Email me when a visitor suggests a game', 'One email for each new suggestion.')
            . $checkbox(EmailAlerts::PRICES, 'Email me when prices change', 'One email after each check that finds a price that went up or down, listing every change.')
            . self::field(
                'Send emails to',
                'go_email_to',
                $alerts->savedRecipient(),
                'maxlength="254" autocomplete="email"',
                $default === '' ? '' : 'Leave empty to use this site\'s admin address, ' . Format::html($default) . '.',
                'email',
            )
            . $this->host->mailFields()
            . '<p><button class="button button-primary btn btn-primary" name="go_action" value="email">Save email settings</button> '
            . '<button class="button btn btn-secondary" name="go_action" value="email_test">Save and send a test</button></p></form>';
    }

    private function emailWarning(): string
    {
        $alerts = $this->engine->alerts;
        if ($alerts->lastError() === '' || !$alerts->isOn(EmailAlerts::SUGGESTIONS) && !$alerts->isOn(EmailAlerts::PRICES)) {
            return '';
        }

        return '<p class="go-warning">The last email could not be sent: ' . Format::html($alerts->lastError())
            . ' <a href="' . $this->url(['go_view' => 'email']) . '">Email settings</a></p>';
    }

    private function discordPage(): string
    {
        $discord = $this->engine->discord;
        $checkbox = static fn (string $kind, string $label, string $help): string => "<p><label><input type=\"checkbox\" name=\"go_$kind\" value=\"1\""
            . ($discord->isOn($kind) ? ' checked' : '') . "> $label</label><small>$help</small></p>";
        // The saved address is not shown, because anyone who has it can post to the channel.
        $webhook = static fn (string $name, string $label, string $help): string => self::field(
            $label,
            "go_$name",
            '',
            'maxlength="500" autocomplete="off" placeholder="https://discord.com/api/webhooks/..."',
            $discord->hasWebhook($name) ? 'A webhook is saved. Leave this empty to keep it, or paste another to replace it.' : $help,
        ) . ($discord->hasWebhook($name) ? "<p><label><input type=\"checkbox\" name=\"go_remove_$name\" value=\"1\"> Remove the saved webhook</label></p>" : '');

        return '<h2>Discord settings</h2>'
            . '<p>Get alerts in a Discord channel, with or without emails. To make a webhook, open your server in Discord and go to '
            . '<strong>Server Settings, Integrations, Webhooks</strong>. Create one, choose its channel, then choose <strong>Copy Webhook URL</strong>.</p>'
            . '<form method="post" action="' . $this->url() . '">' . $this->host->tokenField()
            . $checkbox(DiscordAlerts::SUGGESTIONS, 'Post to Discord when a visitor suggests a game', 'One message for each new suggestion.')
            . $checkbox(DiscordAlerts::PRICES, 'Post to Discord when prices change', 'After each check that finds a price that went up or down. A long list is split over a few messages.')
            . $webhook(DiscordAlerts::WEBHOOK, 'Webhook', 'Keep this address private. Anyone who has it can post to your channel.')
            . $webhook(DiscordAlerts::PRICES_WEBHOOK, 'Separate webhook for price changes (optional)', 'Leave empty to post price changes with the webhook above.')
            . '<p><button class="button button-primary btn btn-primary" name="go_action" value="discord">Save Discord settings</button> '
            . '<button class="button btn btn-secondary" name="go_action" value="discord_test">Save and send a test</button></p></form>';
    }

    private function discordWarning(): string
    {
        $discord = $this->engine->discord;
        $problem = match (true) {
            !$discord->isOn(DiscordAlerts::SUGGESTIONS) && !$discord->isOn(DiscordAlerts::PRICES) => '',
            $discord->needsWebhook() => 'Discord alerts are on, but there is no webhook to send them to.',
            default => $discord->lastError(),
        };

        return $problem === '' ? '' : '<p class="go-warning">' . Format::html($problem)
            . ' <a href="' . $this->url(['go_view' => 'discord']) . '">Discord settings</a></p>';
    }

    private function updateNotice(): string
    {
        $release = $this->engine->updates->available();
        if ($release === null) {
            return '';
        }

        return '<div class="go-update"><p><strong>Game Offers ' . Format::html($release->version) . ' is available.</strong> You have '
            . Format::html($this->engine->updates->installed)
            . '. <a href="' . Format::link($release->notesUrl()) . '" target="_blank" rel="noopener">See what changed</a></p>'
            . ($release->runsHere()
                ? $this->host->updateButton($release)
                : '<p>It needs PHP ' . Format::html($release->php) . ' or newer, and this server runs PHP ' . PHP_VERSION . '. Ask your host to change it first.</p>')
            . '</div>';
    }

    private function updateSection(): string
    {
        $updates = $this->engine->updates;
        if (!$updates->isSupported()) {
            return '';
        }

        return '<h2>Updates</h2><p>You have version ' . Format::html($updates->installed) . '. Last checked for a newer one: '
            . ($updates->checkedAt() === 0 ? 'never' : Format::html(Format::time($updates->checkedAt(), $this->host->timezone()))) . '.</p>'
            . '<form method="post" action="' . $this->url() . '">' . $this->host->tokenField()
            . '<p><button class="button btn btn-secondary" name="go_action" value="check_updates">Check for updates now</button></p></form>'
            . $this->host->updateHelp();
    }

    private function affiliateForm(): string
    {
        $html = '<h2>Affiliate links</h2><form method="post" action="' . $this->url() . '">' . $this->host->tokenField()
            . '<p>Visitors who choose an offer go through your affiliate link to that game\'s page. A short note under the offers tells them so. Steam has no affiliate programme, so its links always go straight to the store.</p>';
        foreach ($this->affiliateStores() as $key => $store) {
            $label = Format::html($store->label());
            $on = $this->engine->affiliates->isEnabled($store) ? ' checked' : '';
            $html .= "<p><label><input type=\"checkbox\" name=\"go_affiliate_on_$key\" value=\"1\"$on> Use my affiliate link for $label</label></p>"
                . self::field(
                    "$label affiliate link",
                    "go_affiliate_link_$key",
                    $this->engine->affiliates->saved($store),
                    'maxlength="1000"',
                    'Paste your general link, such as ' . Format::html($store->affiliateExample())
                    . '. The address of each game is added for you. If your link works differently, put <code>{url}</code> where the address of the game belongs.',
                );
            $link = $this->engine->affiliates->forGame($store, 'https://www.gog.com/en/game/the_witcher_2');
            if ($link !== null) {
                $html .= '<p>Example: <a href="' . Format::link($link) . '" target="_blank" rel="noopener">' . Format::html($link) . '</a></p>';
            }
        }

        return $html . '<p><button class="button button-primary btn btn-primary" name="go_action" value="affiliates">Save affiliate links</button></p></form>';
    }

    private function scheduleWarning(bool $hasGames): string
    {
        if (!$hasGames || (int) $this->engine->settings->get('last_run') > time() - Offers::MAX_AGE) {
            return '';
        }

        return '<p class="go-warning">Automatic price checks have not run in the last 24 hours, so offers will disappear once their prices are a day old. '
            . '<a href="' . $this->url(['go_view' => 'settings']) . '">See how to turn them on</a>.</p>';
    }

    /** @param array<string, string|int> $params */
    private function url(array $params = []): string
    {
        return Format::html($this->host->url($params));
    }

    /** Every argument but $value is trusted HTML. */
    public static function field(string $label, string $name, string $value, string $attributes, string $help = '', string $type = 'text'): string
    {
        return "<p class=\"go-field\"><label for=\"$name\">$label</label>"
            . "<input type=\"$type\" id=\"$name\" name=\"$name\" value=\"" . Format::html($value) . "\" $attributes>"
            . ($help === '' ? '' : "<small>$help</small>") . '</p>';
    }

    /** @param array<array-key, string> $options */
    public static function select(string $label, string $name, array $options, string|int $current, string $help = ''): string
    {
        $html = "<p class=\"go-field\"><label for=\"$name\">$label</label><select id=\"$name\" name=\"$name\">";
        foreach ($options as $value => $text) {
            $html .= "<option value=\"$value\"" . ((string) $value === (string) $current ? ' selected' : '') . '>' . Format::html($text) . '</option>';
        }

        return $html . '</select>' . ($help === '' ? '' : "<small>$help</small>") . '</p>';
    }

    /**
     * The visitor's suggestion that an add form or page is for, ready to pass on in a link.
     *
     * @param array<string, mixed> $input
     * @return array<string, int>
     */
    private static function suggestion(array $input): array
    {
        $id = (int) self::text($input, 'go_suggestion');

        return $id > 0 ? ['go_suggestion' => $id] : [];
    }

    /**
     * @param array<string, mixed> $post
     * @return list<string>
     */
    private static function genres(array $post): array
    {
        $ticked = $post['go_genres'] ?? [];

        return [...array_values(array_filter(is_array($ticked) ? $ticked : [], is_string(...))), ...explode(',', self::text($post, 'go_genres_other'))];
    }

    /** @param array<string, mixed> $input */
    public static function text(array $input, string $name): string
    {
        $value = $input[$name] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
