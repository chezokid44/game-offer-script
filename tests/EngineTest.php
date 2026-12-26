<?php

declare(strict_types=1);

use GameOffers\Engine\Admin\AdminApp;
use GameOffers\Engine\Admin\AdminHost;
use GameOffers\Engine\Admin\AdminResponse;
use GameOffers\Engine\AffiliateLinks;
use GameOffers\Engine\Engine;
use GameOffers\Engine\OffersView;
use GameOffers\Engine\PdoDatabase;
use GameOffers\Engine\Product;
use GameOffers\Engine\Release;
use GameOffers\Engine\Schema;
use GameOffers\Engine\Updates;
use GameOffers\Engine\UserError;
use PHPUnit\Framework\TestCase;

/** Runs on SQLite, or on MySQL when GO_TEST_DSN, GO_TEST_USER and GO_TEST_PASSWORD are set. */
final class EngineTest extends TestCase
{
    private PdoDatabase $db;
    private FakeHttp $http;
    private FakeMailer $mailer;
    private Engine $engine;

    protected function setUp(): void
    {
        $dsn = getenv('GO_TEST_DSN') ?: 'sqlite::memory:';
        $this->db = new PdoDatabase($dsn, getenv('GO_TEST_USER') ?: null, getenv('GO_TEST_PASSWORD') ?: null, 'test_');
        Schema::uninstall($this->db);
        Schema::install($this->db);
        $this->http = new FakeHttp();
        $this->mailer = new FakeMailer();
        $this->engine = new Engine($this->db, $this->mailer, $this->http, pauseMs: 0);
    }

    public function testOnlyDiscountedGamesAreOffersAndCheapestStoreComesFirst(): void
    {
        $this->http->steam = ['1' => [2000, 1500], '2' => [1000, 1000]];
        $this->http->gog = ['5' => [2000, 1000]];
        $this->add(['steam' => '1', 'gog' => '5'], 'Both');
        $this->add(['steam' => '2'], 'Full price');
        $this->add(['steam' => '3'], 'Free');
        $this->engine->checker->checkAll(10);

        $offers = $this->engine->offers->current();
        self::assertSame(['Both'], array_column($offers, 'title'));
        self::assertSame(['gog', 'steam'], array_column($offers[0]['offers'], 'store'));
        self::assertSame(50, $offers[0]['offers'][0]['discount']);
        self::assertCount(1, $this->engine->offers->current('steam')[0]['offers']);
    }

    public function testNewReleaseIsOfferedOnlyWhenItIsNewer(): void
    {
        $this->http->feed = self::feed('0.2.0', 'zip');
        $offered = fn (string $version): ?string => (new Engine($this->db, $this->mailer, $this->http, 0, $version))->updates->available()?->version;
        self::assertNull($offered('0.1.9'));

        $this->engine = new Engine($this->db, $this->mailer, $this->http, 0, '0.1.9');
        self::assertStringContainsString('[install 0.2.0]', $this->admin()->page([]));
        self::assertSame('0.2.0', $offered('0.2.0-dev.pr7.1'));
        self::assertNull($offered('0.2.0'));
        self::assertNull($offered('0.10.0'));
        self::assertNull($offered('dev'));

        // The answer is kept, so another page does not ask GitHub again.
        $requests = count($this->http->requests);
        $this->admin()->page([]);
        self::assertCount($requests, $this->http->requests);
    }

    public function testUpdateCheckRefusesOtherDownloadsAndDamagedZips(): void
    {
        $updates = (new Engine($this->db, $this->mailer, $this->http, 0, '0.1.0'))->updates;
        $this->http->feed = str_replace('chezokid44', 'someone-else', self::feed('0.2.0', 'zip'));
        try {
            $updates->refresh();
            self::fail('A download from elsewhere was accepted.');
        } catch (UserError) {
            self::assertNull($updates->available());
        }

        $this->http->feed = self::feed('0.2.0', 'zip');
        $updates->refresh();
        $this->http->zip = 'zip';
        self::assertSame('zip', $updates->download($updates->available(), 'standalone'));
        $this->http->zip = 'zi';
        $this->expectException(UserError::class);
        $updates->download($updates->available(), 'standalone');
    }

    private static function feed(string $version, string $zip): string
    {
        return json_encode(['version' => $version, 'php' => '8.3', 'zips' => ['standalone' => [
            'url' => Updates::REPOSITORY . "/releases/download/v$version/game-offers-standalone-$version.zip",
            'sha256' => hash('sha256', $zip),
        ]]], JSON_THROW_ON_ERROR);
    }

    public function testSorting(): void
    {
        $this->http->steam = ['1' => [6000, 3000], '2' => [1000, 900], '3' => [2000, 1600]];
        $this->add(['steam' => '1'], 'b');
        $this->add(['steam' => '2'], 'C');
        $this->add(['steam' => '3'], 'a');
        $this->engine->checker->checkAll(10);

        $titles = fn (string $sort): array => array_column($this->engine->offers->current('', $sort), 'title');
        self::assertSame(['b', 'a', 'C'], $titles('discount'));
        self::assertSame(['C', 'a', 'b'], $titles('price'));
        self::assertSame(['a', 'b', 'C'], $titles('name'));
    }

    public function testMinimumDiscountPausedAndStalePricesHideOffers(): void
    {
        $this->http->steam = ['1' => [1000, 800]];
        $id = $this->add(['steam' => '1']);
        $this->engine->checker->checkAll(10);
        self::assertCount(1, $this->engine->offers->current());

        $this->engine->settings->set('min_discount', '21');
        self::assertSame([], $this->engine->offers->current());
        $this->engine->settings->set('min_discount', '20');
        self::assertCount(1, $this->engine->offers->current());

        $this->engine->games->setActive($id, false);
        self::assertSame([], $this->engine->offers->current());
        $this->engine->games->setActive($id, true);

        $this->age(86401);
        self::assertSame([], $this->engine->offers->current());
    }

    public function testStoreFailureKeepsTheLastPriceAndLeavesTheOtherStoreAlone(): void
    {
        $this->http->steam = ['1' => [1000, 500]];
        $this->http->gog = ['5' => [1000, 500]];
        $id = $this->add(['steam' => '1', 'gog' => '5']);
        $this->engine->checker->checkAll(10);
        $this->age(7200);

        $this->http->failing = 'store.steampowered.com';
        $result = $this->engine->checker->checkAll(10);
        self::assertSame([1, 1], [$result->checked, $result->failed]);
        $listings = $this->engine->games->find($id)['listings'];
        self::assertSame(500, $listings['steam']['sale_price']);
        self::assertStringContainsString('429', $listings['steam']['error']);
        self::assertGreaterThan($listings['steam']['checked_at'], $listings['gog']['checked_at']);

        // Failed prices are tried again after 30 minutes, not after the full interval.
        self::assertSame(0, $this->engine->checker->checkDue(10)->checked);
        $this->age(1801);
        $this->http->failing = '';
        self::assertSame(1, $this->engine->checker->checkDue(10)->checked);
        self::assertSame('', $this->engine->games->find($id)['listings']['steam']['error']);
    }

    public function testChecksAreBatchedAndAFailingStoreIsNotCalledAgain(): void
    {
        for ($i = 1; $i <= 45; $i++) {
            $this->http->steam[(string) $i] = [1000, 900];
            $this->add(['steam' => (string) $i]);
        }
        self::assertSame(45, $this->engine->checker->checkDue(10)->checked);
        self::assertCount(3, $this->http->requests);

        $this->http->requests = [];
        $this->http->failing = 'store.steampowered.com';
        $result = $this->engine->checker->checkAll(10);
        self::assertSame([20, 25], [$result->failed, $result->remaining]);
        self::assertCount(1, $this->http->requests);
    }

    public function testRunsOutOfTimeAndResumes(): void
    {
        $this->http->steam = ['1' => [1000, 900]];
        $this->add(['steam' => '1']);
        self::assertSame(1, $this->engine->checker->checkDue(0)->remaining);
        self::assertSame(1, $this->engine->checker->checkDue(10)->checked);
    }

    public function testTwoChecksCannotOverlap(): void
    {
        $token = $this->engine->settings->lock(60);
        self::assertNotNull($token);
        self::assertTrue($this->engine->checker->checkDue(10)->busy);
        $this->engine->settings->unlock('someone else');
        self::assertTrue($this->engine->checker->checkDue(10)->busy);
        $this->engine->settings->unlock($token);
        self::assertFalse($this->engine->checker->checkDue(10)->busy);
        // A crashed check gives way once its lock runs out.
        self::assertNotNull($this->engine->settings->lock(-1));
        self::assertNotNull($this->engine->settings->lock(60));
    }

    public function testPriceHistoryGrowsOnlyWhenThePriceChanges(): void
    {
        $this->http->steam = ['1' => [1000, 1000]];
        $id = $this->add(['steam' => '1']);
        $count = fn (): int => (int) $this->db->select('SELECT COUNT(*) AS n FROM test_go_prices')[0]['n'];
        $this->engine->checker->checkGame($id);
        $this->engine->checker->checkGame($id);
        self::assertSame(1, $count());
        $this->http->steam = ['1' => [1000, 700]];
        $this->engine->checker->checkGame($id);
        self::assertSame(2, $count());
        $this->engine->games->delete($id);
        self::assertSame(0, $count());
    }

    public function testChangingCountryHidesOldPricesAndFetchesNewOnes(): void
    {
        $this->http->steam = ['1' => [1000, 500]];
        $this->add(['steam' => '1']);
        $this->engine->checker->checkAll(10);
        $this->engine->settings->set('country', 'DE');
        self::assertSame([], $this->engine->offers->current());

        $this->engine->settings->set('country', 'GB');
        $response = $this->admin()->submit([
            'go_action' => 'settings', 'go_country' => 'DE', 'go_interval' => '6', 'go_minimum' => '1', 'go_sort' => 'name', 'go_layout' => 'list', 'go_per_page' => '12',
        ]);
        self::assertTrue($response->ok);
        self::assertSame('EUR', $this->engine->offers->current()[0]['offers'][0]['currency']);
    }

    public function testStoreLinks(): void
    {
        $this->http->steam = ['20920' => [1, 1]];
        $this->http->catalog = ['the_witcher_2' => '77'];
        $steam = $this->engine->stores['steam'];
        $gog = $this->engine->stores['gog'];

        self::assertSame('20920', $steam->find('https://store.steampowered.com/app/20920/The_Witcher_2/?l=en', 'GB')?->id);
        self::assertNull($steam->find('https://store.steampowered.com/sub/123/', 'GB'));
        self::assertNull($steam->find('404', 'GB'));
        self::assertSame('77', $gog->find('https://www.gog.com/en/game/the_witcher_2?pp=1', 'GB')?->id);
        self::assertSame('77', $gog->find('gog.com/game/the_witcher_2', 'GB')?->id);
        self::assertNull($gog->find('https://www.gog.com/en/game/not_there', 'GB'));
        self::assertFalse($gog->ownsLink('https://evil.example/?gog.com/'));
        self::assertSame(['10'], array_column($steam->search('game', 'GB'), 'id'));
    }

    public function testAffiliateLinkFormats(): void
    {
        $game = 'https://www.gog.com/en/game/the_witcher_2';
        $encoded = 'https%3A%2F%2Fwww.gog.com%2Fen%2Fgame%2Fthe_witcher_2';
        $expected = [
            'https://af.gog.com/?as=12' => 'https://af.gog.com/en/game/the_witcher_2?as=12',
            'https://af.gog.com?as=12' => 'https://af.gog.com/en/game/the_witcher_2?as=12',
            'https://af.gog.com/game/diablo?as=12' => 'https://af.gog.com/en/game/the_witcher_2?as=12',
            'https://track.adtraction.com/t/t?a=1&as=12&t=2&tk=1' => "https://track.adtraction.com/t/t?a=1&as=12&t=2&tk=1&url=$encoded",
            'https://track.adtraction.com/t/t?a=1&as=12&t=2&tk=1&url=http://www.gog.com' => "https://track.adtraction.com/t/t?a=1&as=12&t=2&tk=1&url=$encoded",
            'https://go.adt256.com/t/t?a=1&as=12&t=2&tk=1' => "https://go.adt256.com/t/t?a=1&as=12&t=2&tk=1&url=$encoded",
            'https://go.adt256.com/t/t?a=1&as=12&t=2&tk=1&url=https://www.gog.com&epi=me' => "https://go.adt256.com/t/t?a=1&as=12&t=2&tk=1&epi=me&url=$encoded",
            'https://go.adt256.com/other?a=1&as=12' => null,
            'https://net.example/go/{url}/me' => "https://net.example/go/$encoded/me",
            'https://af.gog.com/' => null,
            'https://net.example/?id=1' => null,
            'https://evilgog.com/?as=1' => null,
            'http://af.gog.com/?as=12' => null,
            'javascript:alert({url})' => null,
            'not a link' => null,
        ];
        foreach ($expected as $link => $result) {
            self::assertSame($result, AffiliateLinks::apply($link, $game), $link);
        }
    }

    public function testAffiliateLinksAreUsedOnlyWhenEnabledAndEntered(): void
    {
        $this->http->steam = ['1' => [1000, 500]];
        $this->http->gog = ['5' => [1000, 500]];
        $this->engine->games->add('Game', [
            new Product('steam', '1', 'Game', 'https://store.steampowered.com/app/1/'),
            new Product('gog', '5', 'Game', 'https://www.gog.com/en/game/five'),
        ]);
        $this->engine->checker->checkAll(10);
        $page = fn (): string => (new OffersView($this->engine, new DateTimeZone('UTC')))->render([], []);
        $save = ['go_action' => 'affiliates', 'go_affiliate_on_gog' => '1', 'go_affiliate_link_gog' => 'https://af.gog.com/?as=12'];
        $admin = $this->admin();

        self::assertTrue($admin->submit($save)->ok);
        self::assertStringContainsString('href="https://af.gog.com/en/game/five?as=12" rel="noopener nofollow sponsored"', $page());
        self::assertStringContainsString('href="https://store.steampowered.com/app/1/" rel="noopener nofollow"', $page());
        self::assertStringContainsString('Links to GOG are affiliate links', $page());

        self::assertFalse($admin->submit(['go_affiliate_link_gog' => 'https://net.example/'] + $save)->ok);
        self::assertStringContainsString('af.gog.com', $page(), 'a refused link leaves the old one in place');

        self::assertTrue($admin->submit(['go_affiliate_on_gog' => ''] + $save)->ok);
        self::assertStringContainsString('href="https://www.gog.com/en/game/five"', $page());
        self::assertStringNotContainsString('affiliate', $page());
        self::assertStringContainsString('as=12', $admin->page(['go_view' => 'settings']), 'the link is kept while turned off');

        self::assertTrue($admin->submit(['go_affiliate_link_gog' => ''] + $save)->ok);
        self::assertStringContainsString('href="https://www.gog.com/en/game/five"', $page());
    }

    public function testAGameCannotBeTrackedTwice(): void
    {
        $this->http->steam = ['1' => [1, 1]];
        $this->add(['steam' => '1']);
        $this->expectException(UserError::class);
        $this->add(['steam' => '1']);
    }

    public function testAdminAddsEditsAndDeletes(): void
    {
        $this->http->steam = ['1' => [1000, 500], '2' => [1000, 400]];
        $this->http->gog = ['5' => [1000, 600]];
        $admin = $this->admin();
        self::assertTrue($admin->submit(['go_action' => 'add', 'go_steam' => '1', 'go_gog' => '5'])->ok);
        $id = (int) array_key_first($this->engine->games->all());
        self::assertStringContainsString('Steam 1', $admin->page([]));

        $save = ['go_action' => 'save', 'go_id' => (string) $id, 'go_title' => 'New', 'go_cover' => '', 'go_steam' => '2', 'go_gog' => ''];
        self::assertTrue($admin->submit($save)->ok);
        $game = $this->engine->games->find($id);
        self::assertSame(['steam'], array_keys($game['listings']));
        self::assertSame(400, $game['listings']['steam']['sale_price']);

        self::assertFalse($admin->submit(['go_steam' => ''] + $save)->ok, 'a game needs a store');
        self::assertFalse($admin->submit(['go_cover' => 'javascript:alert(1)'] + $save)->ok);
        self::assertFalse($admin->submit(['go_action' => 'add', 'go_steam' => ['x']])->ok);
        self::assertTrue($admin->submit(['go_action' => 'delete', 'go_id' => (string) $id])->ok);
        self::assertSame([], $this->engine->games->all());
    }

    public function testPagesEscapeStoreAndVisitorText(): void
    {
        $this->http->steam = ['1' => [1000, 500]];
        $this->engine->games->add('<script>x</script>', [
            new Product('steam', '1', '"><img src=x>', 'https://store.steampowered.com/app/1/', 'javascript:alert(1)'),
        ]);
        $this->engine->checker->checkAll(10);
        $public = (new OffersView($this->engine, new DateTimeZone('UTC')))->render([], ['x' => '"><script>', 'go_sort' => ['a']]);
        $html = $public . $this->admin()->page([]) . $this->admin()->page(['go_view' => 'add', 'go_q' => '"><script>']);

        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringContainsString('&lt;script&gt;x', $public);
    }

    public function testSuggestionsWaitForTheAdminBeforeTheyAreTracked(): void
    {
        $this->http->steam = ['10' => [1000, 500], '12' => [1000, 500]];
        $page = fn (array $query = []): string => $this->publicPage($query);
        $suggest = fn (mixed $text, string $from = '1.1.1.1'): ?string => $this->engine->suggestions->submit(['go_suggest' => $text], $from);
        $admin = $this->admin();
        self::assertStringContainsString('name="go_suggest"', $page());
        self::assertStringNotContainsString(' open>', $page());
        self::assertStringContainsString(' open>', $page(['go_suggested' => 'thanks']));
        self::assertStringContainsString('look at your suggestion', $page(['go_suggested' => 'thanks']));
        self::assertStringNotContainsString('go_suggested', $page(['go_suggested' => 'thanks']));

        self::assertNull($this->engine->suggestions->submit([], '1.1.1.1'));
        self::assertNull($suggest(['x']));
        self::assertSame('empty', $suggest(' !! '));
        self::assertSame('thanks', $suggest("Game  One\n"));
        self::assertSame('thanks', $suggest('game™ one'), 'the same game is only listed once');
        self::assertSame('thanks', $suggest("<script>\xff"));
        self::assertSame('thanks', $this->engine->suggestions->submit(['go_suggest' => 'Spam', 'go_note' => 'x'], '1.1.1.1'));
        self::assertSame(['Game One', '<script>?'], array_column($this->engine->suggestions->all(), 'text'));
        self::assertSame([], $this->engine->games->all());
        self::assertSame([], $this->http->requests, 'visitors cannot make the site call the stores');
        self::assertStringNotContainsString('Game One', $page());

        $list = $admin->page(['go_view' => 'suggestions']);
        self::assertStringContainsString('Suggestions (2)', $list);
        self::assertStringNotContainsString('<script', $list);
        [$first, $second] = array_column($this->engine->suggestions->all(), 'id');

        $form = ['go_q' => 'Game One', 'go_suggestion' => (string) $first];
        self::assertStringContainsString("name=\"go_suggestion\" value=\"$first\"", $admin->page(['go_view' => 'add'] + $form));
        self::assertSame($first, $admin->submit(['go_action' => 'search'] + $form)->params['go_suggestion']);
        $failed = $admin->submit(['go_action' => 'add'] + $form);
        self::assertSame([false, $first], [$failed->ok, $failed->params['go_suggestion']]);
        self::assertSame(2, $this->engine->suggestions->count(), 'a failed approval keeps the suggestion');

        self::assertTrue($admin->submit(['go_action' => 'add', 'go_steam' => '10', 'go_title' => 'Game One'] + $form)->ok);
        self::assertStringContainsString('Game One', $page());
        self::assertSame('tracked', $suggest('Game One'));
        self::assertTrue($admin->submit(['go_action' => 'reject', 'go_id' => (string) $second])->ok);
        self::assertSame(0, $this->engine->suggestions->count());
        self::assertCount(1, $this->engine->games->all());
    }

    public function testSuggestionsAreLimitedAndCanBeTurnedOff(): void
    {
        $suggest = fn (string $text, string $from): ?string => $this->engine->suggestions->submit(['go_suggest' => $text], $from);
        for ($i = 1; $i <= 5; $i++) {
            self::assertSame('thanks', $suggest("Game $i", '1.1.1.1'));
        }
        self::assertSame('busy', $suggest('Game 6', '1.1.1.1'));
        self::assertSame('thanks', $suggest('Game 6', '2.2.2.2'));
        $this->db->execute('UPDATE test_go_suggestions SET created_at = created_at - 3601');
        self::assertSame('thanks', $suggest('Game 7', '1.1.1.1'));
        for ($i = 8; $i <= 200; $i++) {
            $suggest("Game $i", "3.3.3.$i");
        }
        self::assertSame('busy', $suggest('Game 201', '4.4.4.4'));

        $save = ['go_action' => 'settings', 'go_country' => 'GB', 'go_interval' => '6', 'go_minimum' => '1', 'go_sort' => 'name', 'go_layout' => 'list', 'go_per_page' => '12'];
        self::assertTrue($this->admin()->submit($save)->ok);
        self::assertNull($suggest('Other', '5.5.5.5'));
        self::assertStringNotContainsString('go_suggest', $this->publicPage());
        self::assertTrue($this->admin()->submit(['go_suggestions' => '1'] + $save)->ok);
        self::assertTrue($this->engine->suggestions->isOpen());
    }

    public function testLayoutSettingAppliesUnlessThePlacementHasItsOwn(): void
    {
        $this->http->steam = ['1' => [1000, 500]];
        $this->add(['steam' => '1']);
        $this->engine->checker->checkAll(10);
        $page = fn (array $options = []): string => (new OffersView($this->engine, new DateTimeZone('UTC')))->render($options, []);
        self::assertStringContainsString('go-games go-cards', $page());
        $save = ['go_action' => 'settings', 'go_country' => 'GB', 'go_interval' => '6', 'go_minimum' => '1', 'go_sort' => 'name', 'go_per_page' => '12'];
        self::assertFalse($this->admin()->submit(['go_layout' => 'x'] + $save)->ok);
        self::assertTrue($this->admin()->submit(['go_layout' => 'list'] + $save)->ok);
        self::assertStringContainsString('go-games go-list', $page(['layout' => '']));
        self::assertStringContainsString('go-games go-cards', $page(['layout' => 'cards']));
    }

    public function testGenresComeFromTheStoresUnlessTheAdminChoosesThem(): void
    {
        $this->http->steam = ['1' => [1000, 500], '2' => [1000, 500], '3' => [1000, 500]];
        $this->http->gog = ['5' => [1000, 500]];
        $this->http->genres = ['1' => ['RPG', 'Early Access'], '3' => ['Indie'], '5' => ['Role-playing', 'Fantasy']];
        $admin = $this->admin();
        $genres = fn (): array => array_column($this->engine->games->all(), 'genres', 'title');
        $admin->submit(['go_action' => 'add', 'go_steam' => '1', 'go_title' => 'a']);
        $admin->submit(['go_action' => 'add', 'go_steam' => '2', 'go_gog' => '5', 'go_title' => 'b']);
        $admin->submit(['go_action' => 'add', 'go_steam' => '3', 'go_title' => 'c', 'go_genres' => ['Puzzle', ['x']], 'go_genres_other' => ' rpg, Cosy  farm,,puzzle']);
        self::assertSame(['a' => ['RPG'], 'b' => ['Fantasy', 'RPG'], 'c' => ['Cosy farm', 'Puzzle', 'RPG']], $genres());

        $id = array_key_last($this->engine->games->all());
        self::assertStringContainsString('value="Cosy farm" checked', $admin->page(['go_view' => 'edit', 'go_id' => (string) $id]));
        $save = ['go_action' => 'save', 'go_id' => (string) $id, 'go_title' => 'c', 'go_steam' => '3'];
        $update = fn (): AdminResponse => $admin->submit(['go_action' => 'update_genres']);
        self::assertStringContainsString('update_genres', $admin->page([]));

        // The stores add to what they filled in before, and leave the admin's choice alone.
        $this->http->genres['1'] = ['Action'];
        self::assertSame('New genres were added to 1 game. 1 game kept the genres you chose.', $update()->message);
        self::assertSame(['a' => ['Action', 'RPG'], 'b' => ['Fantasy', 'RPG'], 'c' => ['Cosy farm', 'Puzzle', 'RPG']], $genres());

        // Saving without changing the genres is not a choice; changing them is.
        $first = ['go_id' => (string) array_key_first($this->engine->games->all()), 'go_title' => 'a', 'go_steam' => '1'] + $save;
        $admin->submit(['go_genres' => ['RPG', 'Action']] + $first);
        self::assertStringContainsString('1 game kept', $update()->message);
        $admin->submit(['go_genres' => ['RPG']] + $first);
        self::assertStringContainsString('2 games kept', $update()->message);
        self::assertSame(['RPG'], $genres()['a']);

        // Choosing none hands the game back to the stores.
        self::assertTrue($admin->submit($save)->ok);
        self::assertSame([], $genres()['c']);
        $this->http->failing = 'store.steampowered.com';
        self::assertFalse($update()->ok);
        $this->http->failing = '';
        self::assertTrue($update()->ok);
        self::assertSame(['Indie'], $genres()['c']);

        $this->engine->games->delete($id);
        self::assertSame([], $this->db->select('SELECT * FROM test_go_genres WHERE game_id = ?', [$id]));
        self::assertArrayNotHasKey($id, $this->engine->games->genreChecks());
    }

    public function testGenreUpdateCarriesOnWhereItStopped(): void
    {
        $ids = [];
        foreach (['1', '2'] as $i) {
            $this->http->genres[$i] = ['Action'];
            $ids[] = $this->add(['steam' => $i]);
        }
        $this->engine->games->saveGenreCheck($ids[0], false, time() - 10);
        self::assertSame(['changed' => 0, 'kept' => 0, 'left' => 2, 'problem' => ''], $this->engine->genres->update(0));
        $this->http->failing = 'store.steampowered.com';
        self::assertSame(2, $this->engine->genres->update(10)['left']);
        $this->http->failing = '';
        $this->http->requests = [];
        self::assertSame(['changed' => 2, 'kept' => 0, 'left' => 0, 'problem' => ''], $this->engine->genres->update(10));
        self::assertStringContainsString('appids=1', $this->http->requests[0], 'the one that failed goes to the back');
    }

    public function testAdminManagesTheListOfGenres(): void
    {
        $this->http->genres = ['1' => ['RPG', 'Indie'], '2' => ['RPG', 'Action']];
        $one = $this->add(['steam' => '1'], 'One');
        $two = $this->add(['steam' => '2'], 'Two');
        $this->engine->genres->update(10);
        $admin = $this->admin();
        $genres = fn (): array => array_column($this->engine->games->all(), 'genres', 'title');
        $save = fn (string $genre, string $name, int ...$games): AdminResponse => $admin->submit([
            'go_action' => 'genre_save', 'go_genre' => $genre, 'go_name' => $name, 'go_games' => array_map(strval(...), $games),
        ]);

        self::assertTrue($admin->submit(['go_action' => 'genre_add', 'go_name' => ' Co-op, <b> '])->ok);
        self::assertFalse($admin->submit(['go_action' => 'genre_add', 'go_name' => 'co-op <B>'])->ok);
        self::assertFalse($admin->submit(['go_action' => 'genre_add', 'go_name' => ' , '])->ok);
        $pages = $admin->page(['go_view' => 'genres']) . $admin->page(['go_view' => 'genre', 'go_genre' => 'Co-op <b>'])
            . $admin->page(['go_view' => 'genre_delete', 'go_genre' => 'Co-op <b>']);
        self::assertStringContainsString('Co-op &lt;b&gt;', $pages);
        self::assertStringNotContainsString('<b>', $pages);

        // A new name reaches every game and is kept when the stores are asked again.
        self::assertTrue($save('RPG', 'Role-playing', $one, $two)->ok);
        self::assertStringContainsString('No new genres', $admin->submit(['go_action' => 'update_genres'])->message);
        self::assertSame(['One' => ['Indie', 'Role-playing'], 'Two' => ['Action', 'Role-playing']], $genres());
        self::assertNull($this->engine->genres->match('RPG'));
        self::assertTrue($save('Role-playing', 'role-playing', $one, $two)->ok);
        self::assertSame(['Action', 'role-playing'], $genres()['Two'], 'only the capitals changed');
        self::assertFalse($save('role-playing', ' ', $one, $two)->ok);
        self::assertFalse($save('Gone', 'x')->ok);

        // Merging keeps the games of both, and a deleted genre stays away.
        self::assertTrue($save('role-playing', 'indie', $one, $two)->ok);
        self::assertSame(['One' => ['Indie'], 'Two' => ['Action', 'Indie']], $genres());
        self::assertTrue($admin->submit(['go_action' => 'genre_delete', 'go_genre' => 'Action'])->ok);
        $admin->submit(['go_action' => 'update_genres']);
        self::assertSame(['One' => ['Indie'], 'Two' => ['Indie']], $genres());
        self::assertNull($this->engine->genres->match('Action'));

        // Choosing games counts as the admin's choice.
        self::assertTrue($save('Puzzle', 'Puzzle', $two)->ok);
        self::assertSame(['Indie', 'Puzzle'], $genres()['Two']);
        self::assertStringContainsString('1 game kept', $admin->submit(['go_action' => 'update_genres'])->message);
        self::assertTrue($admin->submit(['go_action' => 'genre_add', 'go_name' => 'Action'])->ok, 'a deleted genre can be added again');
        $admin->submit(['go_action' => 'update_genres']);
        self::assertSame(['Indie', 'Puzzle'], $genres()['Two']);
    }

    public function testVisitorsFilterByGenreAndMoveBetweenPages(): void
    {
        foreach (range(1, 7) as $i) {
            $this->http->steam[(string) $i] = [1000, $i === 7 ? 1000 : 500];
            $id = $this->add(['steam' => (string) $i], "Game $i");
            $this->engine->genres->save($id, match (true) {
                $i === 7 => ['Racing'],
                $i % 2 === 0 => ['RPG', '<b>'],
                default => ['Action'],
            });
        }
        $this->engine->checker->checkAll(10);
        $this->engine->settings->set('per_page', '2');
        $shown = function (array $query, array $options = []): array {
            preg_match_all('~go-title">Game (\d)<~', (new OffersView($this->engine, new DateTimeZone('UTC')))->render($options, $query), $m);

            return array_map(intval(...), $m[1]);
        };
        self::assertSame([1, 2], $shown([]));
        self::assertSame([5, 6], $shown(['go_page' => '3']));
        self::assertSame([5, 6], $shown(['go_page' => '99']));
        self::assertSame([1, 2], $shown(['go_page' => ['x']]));
        self::assertSame([2, 4], $shown(['go_genre' => 'rpg']));
        self::assertSame([6], $shown(['go_genre' => 'RPG', 'go_page' => '2']));
        self::assertSame([], $shown(['go_genre' => 'Racing']));
        self::assertSame([1, 2], $shown(['go_genre' => 'Unknown']));
        self::assertSame([1, 2], $shown(['go_genre' => 'RPG'], ['filters' => false]));
        self::assertSame([1, 2, 3, 4, 5, 6], $shown([], ['per_page' => '0']));
        self::assertSame([1, 2, 3, 4, 5, 6], $shown([], ['layout' => 'list']));
        self::assertSame([5], $shown(['go_page' => '2'], ['per_page' => '4', 'limit' => 5]));

        $html = $this->publicPage(['go_genre' => 'RPG', 'go_page' => '2', 'x' => '1']);
        self::assertStringNotContainsString('<b>', $html);
        self::assertStringNotContainsString('go_genre=Racing', $html, 'nothing in that genre is on offer');
        self::assertStringContainsString('?go_page=1&amp;go_genre=RPG&amp;x=1', $html);
        self::assertStringContainsString('?go_genre=Action&amp;x=1"', $html, 'another genre starts at its first page');
        self::assertStringContainsString('<span class="go-chosen">RPG</span>', $html, 'the closed list names the choice');
        self::assertStringContainsString('<span class="go-chosen">All genres</span>', $this->publicPage([]));
        self::assertStringContainsString('None of our tracked Racing games', $this->publicPage(['go_genre' => 'Racing']));
    }

    public function testEmailsAreOffUntilTurnedOnAndEachKindHasItsOwnSwitch(): void
    {
        $this->http->steam = ['1' => [1000, 1000]];
        $id = $this->add(['steam' => '1'], 'Game');
        $suggest = fn (string $text): ?string => $this->engine->suggestions->submit(['go_suggest' => $text], '1.1.1.1');
        $price = function (int $sale) use ($id): void {
            $this->http->steam['1'][1] = $sale;
            $this->engine->checker->checkGame($id);
        };
        $price(1000);
        $price(900);
        $suggest('One');
        self::assertSame([], $this->mailer->sent);

        $admin = $this->admin();
        self::assertTrue($admin->submit(['go_action' => 'email', 'go_email_suggestions' => '1'])->ok);
        $price(800);
        self::assertSame('thanks', $suggest('Two'));
        self::assertSame('thanks', $suggest('two'), 'a repeat is not a new suggestion');
        self::assertSame(['New game suggestion: Two'], array_column($this->mailer->sent, 1));
        self::assertSame('site@example.com', $this->mailer->sent[0][0]);
        self::assertStringContainsString('https://site.example/admin?page=x&go_view=suggestions', $this->mailer->sent[0][2]);

        $this->mailer->sent = [];
        self::assertTrue($admin->submit(['go_action' => 'email', 'go_email_prices' => '1', 'go_email_to' => 'me@example.com'])->ok);
        $suggest('Three');
        $price(500);
        $price(500);
        self::assertSame([['me@example.com', 'Price change: Game']], array_map(static fn (array $m): array => [$m[0], $m[1]], $this->mailer->sent));
        self::assertStringContainsString('Steam: down to £5.00, was £8.00 (50% off the full price of £10.00)', $this->mailer->sent[0][2]);
        $price(1000);
        self::assertStringContainsString("Steam: up to £10.00, was £5.00\n", $this->mailer->sent[1][2]);

        self::assertTrue($admin->submit(['go_action' => 'email'])->ok);
        $price(400);
        self::assertCount(2, $this->mailer->sent);
    }

    public function testPriceEmailsCoverOneCheckAndSkipPricesWithNothingToCompare(): void
    {
        $this->http->steam = ['1' => [1000, 1000], '2' => [1000, 1000]];
        $this->http->gog = ['5' => [1000, 1000]];
        $this->engine->alerts->save(false, true, '', 'https://site.example/');
        $this->add(['steam' => '1', 'gog' => '5'], 'Both');
        $this->add(['steam' => '2'], 'Other');
        $this->engine->checker->checkAll(10);
        self::assertSame([], $this->mailer->sent, 'the first price is not a change');

        $this->http->steam = ['1' => [1000, 500], '2' => [2000, 1000]];
        $this->http->gog = ['5' => [1000, 700]];
        $this->engine->checker->checkAll(10);
        self::assertSame(['Price change: Both'], array_column($this->mailer->sent, 1), 'only what buyers pay counts');
        self::assertStringContainsString('Steam: down to £5.00', $this->mailer->sent[0][2]);
        self::assertStringContainsString('GOG: down to £7.00', $this->mailer->sent[0][2]);

        // A price that goes away and comes back is compared with the last one seen.
        $this->http->steam = [];
        $this->engine->checker->checkAll(10);
        self::assertCount(1, $this->mailer->sent);
        $this->http->steam = ['1' => [1000, 500], '2' => [2000, 900]];
        $this->engine->checker->checkAll(10);
        self::assertSame('Price change: Other', $this->mailer->sent[1][1]);

        $this->engine->settings->set('country', 'DE');
        $this->http->steam = ['1' => [1500, 1500], '2' => [1500, 1500]];
        $this->engine->checker->checkAll(10);
        self::assertCount(2, $this->mailer->sent, 'another currency is not a price change');
        $this->http->steam = ['1' => [1500, 700], '2' => [1500, 700]];
        $this->engine->checker->checkAll(10);
        self::assertSame('Price changes: 2 games', $this->mailer->sent[2][1]);
    }

    public function testEmailProblemsAreShownToTheAdminAndStopNothing(): void
    {
        $admin = $this->admin();
        $save = ['go_action' => 'email', 'go_email_suggestions' => '1', 'go_email_prices' => '1'];
        self::assertFalse($admin->submit(['go_email_to' => "me@example.com\nBcc: x@example.com"] + $save)->ok);
        $this->mailer->default = '';
        self::assertFalse($admin->submit($save)->ok);
        self::assertFalse($this->engine->alerts->isOn('email_prices'));
        self::assertTrue($admin->submit(['go_email_to' => 'me@example.com'] + $save)->ok);

        $this->http->steam = ['1' => [1000, 1000]];
        $id = $this->add(['steam' => '1']);
        $this->engine->checker->checkGame($id);
        $this->mailer->broken = true;
        $this->http->steam = ['1' => [1000, 500]];
        self::assertSame(1, $this->engine->checker->checkGame($id)->checked);
        self::assertSame('thanks', $this->engine->suggestions->submit(['go_suggest' => 'One'], '1.1.1.1'));
        self::assertSame(1, $this->engine->suggestions->count());
        self::assertStringContainsString('could not be sent: No &lt;mail&gt; server.', $admin->page([]));

        $test = ['go_action' => 'email_test', 'go_email_to' => 'me@example.com'] + $save;
        self::assertFalse($admin->submit($test)->ok);
        $this->mailer->broken = false;
        self::assertTrue($admin->submit($test)->ok);
        self::assertSame('Test email from Game Offers', $this->mailer->sent[0][1]);
        self::assertStringNotContainsString('could not be sent', $admin->page([]));
        self::assertStringContainsString('[mail fields]', $admin->page(['go_view' => 'email']));
    }

    public function testDiscordAlertsWorkWithOrWithoutEmails(): void
    {
        $this->http->steam = ['1' => [1000, 1000]];
        $id = $this->add(['steam' => '1'], 'Game_One [x](https://evil.example)');
        $price = function (int $sale) use ($id): void {
            $this->http->steam['1'][1] = $sale;
            $this->engine->checker->checkGame($id);
        };
        $suggest = fn (string $text): ?string => $this->engine->suggestions->submit(['go_suggest' => $text], '1.1.1.1');
        $price(1000);
        $price(900);
        $suggest('One');
        self::assertSame([], $this->http->posts);

        $admin = $this->admin();
        $token = str_repeat('aB-_', 17);
        $save = ['go_action' => 'discord', 'go_discord_suggestions' => '1', 'go_discord_prices' => '1'];
        self::assertFalse($admin->submit($save)->ok, 'a webhook is needed');
        self::assertFalse($this->engine->discord->isOn('discord_prices'));
        self::assertTrue($admin->submit($save + ['go_discord_webhook' => "https://discordapp.com/api/webhooks/123456/$token"])->ok);
        $suggest('**Two** @everyone');
        $suggest('https://store.steampowered.com/app/20920/The_Witcher_2/');
        $price(500);
        self::assertSame([], $this->mailer->sent);
        self::assertSame(array_fill(0, 3, "https://discord.com/api/webhooks/123456/$token?wait=true"), array_column($this->http->posts, 0));
        $texts = array_map(static fn (array $post): string => $post[1]['embeds'][0]['description'], $this->http->posts);
        self::assertStringStartsWith("\\*\\*Two\\*\\* @everyone\n", $texts[0]);
        self::assertStringContainsString('(https://site.example/admin?page=x&go_view=suggestions)', $texts[0]);
        self::assertStringStartsWith("https://store.steampowered.com/app/20920/The_Witcher_2/\n", $texts[1]);
        self::assertStringStartsWith("**Game\\_One \\[x\\]\\(https://evil.example\\)**\n[Steam](https://example.com/1): down to £5.00, was £9.00 (50% off", $texts[2]);
        self::assertSame(['parse' => []], $this->http->posts[0][1]['allowed_mentions']);

        // The saved address is never shown, and stays when the box is left empty.
        self::assertStringNotContainsString($token, $admin->page(['go_view' => 'discord']));
        $other = 'https://discord.com/api/webhooks/777777/' . strrev($token) . '?thread_id=55';
        self::assertTrue($admin->submit(['go_action' => 'discord_test', 'go_discord_webhook_prices' => $other] + $save)->ok);
        self::assertTrue($admin->submit(['go_action' => 'email', 'go_email_prices' => '1'])->ok);
        $this->http->posts = [];
        $price(400);
        self::assertSame(["$other&wait=true"], array_column($this->http->posts, 0));
        self::assertCount(1, $this->mailer->sent, 'both can be on');

        self::assertFalse($admin->submit($save + ['go_remove_discord_webhook' => '1'])->ok, 'suggestions still need it');
        self::assertTrue($admin->submit(['go_action' => 'discord', 'go_remove_discord_webhook' => '1', 'go_remove_discord_webhook_prices' => '1'])->ok);
        self::assertFalse($this->engine->discord->hasWebhook('discord_webhook'));
        $price(300);
        self::assertCount(1, $this->http->posts);
    }

    public function testOnlyDiscordWebhooksAreAccepted(): void
    {
        $code = str_repeat('a', 68);
        foreach ([
            "http://discord.com/api/webhooks/123456/$code", "https://discord.com.evil.example/api/webhooks/123456/$code",
            "https://evil.example/https://discord.com/api/webhooks/123456/$code", "https://x@discord.com/api/webhooks/123456/$code",
            "https://discord.com/api/webhooks/123456/$code/../../x", 'https://discord.com/channels/1/2', 'https://discord.com/api/webhooks/123456/',
        ] as $address) {
            self::assertFalse($this->admin()->submit(['go_action' => 'discord_test', 'go_discord_webhook' => $address])->ok, $address);
        }
        self::assertSame([], $this->http->posts);
        self::assertFalse($this->engine->discord->hasWebhook('discord_webhook'));
    }

    public function testDiscordProblemsAreShownToTheAdminAndStopNothing(): void
    {
        $admin = $this->admin();
        $save = ['go_action' => 'discord', 'go_discord_suggestions' => '1', 'go_discord_webhook' => 'https://discord.com/api/webhooks/123456/' . str_repeat('a', 68)];
        $admin->submit($save);
        $this->http->replies = [[404, '{}']];
        self::assertSame('thanks', $this->engine->suggestions->submit(['go_suggest' => 'One'], '1.1.1.1'));
        self::assertSame(1, $this->engine->suggestions->count());
        self::assertStringContainsString('does not know that webhook', $admin->page([]));
        self::assertStringNotContainsString('123456', $admin->page([]));

        $this->http->replies = [[429, '{"retry_after": 60}']];
        self::assertStringContainsString('slow down', $admin->submit(['go_action' => 'discord_test'] + $save)->message);
        $this->http->posts = [];
        $this->http->replies = [[429, '{"retry_after": 0.01}']];
        self::assertTrue($admin->submit(['go_action' => 'discord_test'] + $save)->ok, 'a short wait is tried again');
        self::assertCount(2, $this->http->posts);
        self::assertStringNotContainsString('could not be sent', $admin->page([]));
    }

    public function testLongPriceListsAreSplitToFitDiscord(): void
    {
        for ($i = 1; $i <= 200; $i++) {
            $this->http->steam[(string) $i] = [1000, 1000];
            $this->add(['steam' => (string) $i], "Game $i " . str_repeat('é_', 60));
        }
        $this->engine->checker->checkAll(10);
        $this->engine->discord->save(false, true, ['discord_webhook' => 'https://discord.com/api/webhooks/123456/' . str_repeat('a', 68)], 'https://site.example/');
        $this->http->steam = array_map(static fn (): array => [1000, 500], $this->http->steam);
        $this->engine->checker->checkAll(10);
        self::assertCount(5, $this->http->posts);
        $all = '';
        foreach ($this->http->posts as [, $message]) {
            self::assertLessThan(4096, mb_strlen($message['embeds'][0]['description']));
            self::assertSame('Price changes: 200 games', $message['embeds'][0]['title']);
            $all .= $message['embeds'][0]['description'];
        }
        self::assertStringContainsString('And ' . (200 - substr_count($all, '[Steam]')) . ' more.', $all);
    }

    public function testBackupMovesEverythingToAnotherSite(): void
    {
        $this->fillSite();
        $file = $this->engine->backup->create();
        foreach (['secret', '1.1.1.1', 'mail.example', 'old-site.example', '123456'] as $private) {
            self::assertStringNotContainsString($private, $file);
        }
        $games = $this->engine->games->all();
        $history = $this->engine->games->priceHistory();
        sort($history);

        // Another site, with data of its own.
        Schema::uninstall($this->db);
        Schema::install($this->db);
        $this->engine = new Engine($this->db, $this->mailer, $this->http, pauseMs: 0);
        $this->http->steam['99'] = [1000, 900];
        $this->add(['steam' => '99'], 'Already here');
        $this->engine->settings->set('admin_password', 'theirs');
        $this->engine->settings->set('genres', '["Old"]');
        $this->engine->checker->checkAll(10);

        $response = $this->restore($file);
        self::assertTrue($response->ok, $response->message);
        self::assertStringContainsString('with 2 games.', $response->message);
        self::assertStringContainsString('Email settings', $response->message);
        self::assertStringContainsString('add yours in Discord settings', $response->message);
        self::assertTrue($this->engine->discord->isOn('discord_prices'));
        self::assertStringContainsString('there is no webhook', $this->admin()->page([]));
        $comparable = static fn (array $games): array => array_map(static function (array $game): array {
            foreach ($game['listings'] as &$listing) {
                unset($listing['id'], $listing['game_id']);
            }
            unset($game['id'], $listing);
            $game['created_at'] = (int) $game['created_at'];

            return $game;
        }, array_values($games));
        self::assertSame($comparable($games), $comparable($this->engine->games->all()));
        $restored = $this->engine->games->priceHistory();
        sort($restored);
        self::assertSame($history, $restored);
        self::assertSame([true, false], array_column($this->engine->games->genreChecks(), 'by_admin'));
        self::assertSame(['Half-Life 3 – 100% "real"?'], array_column($this->engine->suggestions->all(), 'text'));
        $settings = $this->engine->settings;
        self::assertSame(['DE', 'price', '5', 'me@example.com'], [$settings->country(), $settings->sort(), $settings->get('per_page'), $settings->get('email_to')]);
        self::assertSame('https://site.example/admin?page=x', $settings->get('email_admin_url'));
        self::assertSame('theirs', $settings->get('admin_password'));
        self::assertNotContains('Old', $this->engine->genres->names());
        self::assertNotContains('Racing', $this->engine->genres->names());
        self::assertTrue($this->engine->affiliates->isEnabled($this->engine->stores['gog']));
        self::assertSame(['Both'], array_column($this->engine->offers->current(), 'title'));
        self::assertSame(2, $this->engine->checker->checkAll(10)->checked, 'the lock was given back');
    }

    public function testRestoreChangesNothingUnlessTheFileIsGoodAndTheAdminConfirms(): void
    {
        $this->fillSite();
        $good = $this->engine->backup->create();
        $damage = static function (callable $change) use ($good): string {
            $data = json_decode($good, true);
            $change($data);

            return json_encode($data, JSON_THROW_ON_ERROR);
        };
        $refused = [
            '', 'null', '{}', substr($good, 0, -20),
            $damage(static function (array &$d): void { $d['version'] = 2; }),
            $damage(static function (array &$d): void { unset($d['games']); }),
            $damage(static function (array &$d): void { $d['games'][] = $d['games'][0]; }),
            $damage(static function (array &$d): void { $d['games'][0]['title'] = ' '; }),
            $damage(static function (array &$d): void { $d['games'][0]['listings'] = []; }),
            $damage(static function (array &$d): void { $d['games'][0]['listings']['epic'] = $d['games'][0]['listings']['steam']; }),
            $damage(static function (array &$d): void { $d['games'][0]['listings']['steam']['url'] = 'https://evil.example/'; }),
            $damage(static function (array &$d): void { $d['games'][0]['listings']['steam']['sale_price'] = '5'; }),
            $damage(static function (array &$d): void { $d['games'][0]['listings']['steam']['history'][0][3] = '<b>'; }),
            $damage(static function (array &$d): void { $d['settings']['country'] = 'XX'; }),
            $damage(static function (array &$d): void { $d['settings']['genres'] = '{'; }),
            $damage(static function (array &$d): void { $d['settings']['genres_replaced'] = '{"a":["b"]}'; }),
            $damage(static function (array &$d): void { $d['settings']['affiliate_link_gog'] = 'javascript:alert(1)'; }),
        ];
        $this->engine->settings->set('sort', 'name');
        $before = $this->engine->games->all();
        foreach ($refused as $i => $file) {
            $response = $this->restore($file);
            self::assertFalse($response->ok, "file $i was accepted");
            self::assertStringContainsString('Nothing was changed.', $response->message);
        }
        self::assertFalse($this->restore($good, confirm: false)->ok);
        self::assertFalse($this->admin()->submit(['go_action' => 'restore', 'go_replace' => '1'])->ok);
        $lock = $this->engine->settings->lock(60);
        self::assertStringContainsString('being checked', $this->restore($good)->message);
        $this->engine->settings->unlock($lock);

        // A failure halfway puts back what was already deleted.
        try {
            $this->db->transaction(function (): void {
                $this->engine->games->replaceAll([]);
                throw new RuntimeException('stop');
            });
        } catch (RuntimeException) {
        }
        self::assertSame($before, $this->engine->games->all());
        self::assertSame('name', $this->engine->settings->sort());

        // Settings that this version does not know, and times from a fast clock, do no harm.
        self::assertTrue($this->restore($damage(static function (array &$d): void {
            $d['settings']['admin_password'] = 'stolen';
            $d['games'][0]['listings']['steam']['checked_at'] = time() + 99999;
        }))->ok);
        self::assertSame('secret', $this->engine->settings->get('admin_password'));
        self::assertLessThanOrEqual(time(), array_values($this->engine->games->all())[0]['listings']['steam']['attempted_at']);
    }

    private function fillSite(): void
    {
        $this->http->steam = ['1' => [2000, 1500], '2' => [1000, 1000]];
        $this->http->gog = ['5' => [2000, 1000]];
        $settings = $this->engine->settings;
        foreach (['country' => 'DE', 'sort' => 'price', 'per_page' => '5', 'admin_password' => 'secret', 'smtp_password' => 'secret', 'smtp_host' => 'mail.example'] as $name => $value) {
            $settings->set($name, $value);
        }
        $this->engine->alerts->save(true, true, 'me@example.com', 'https://old-site.example/');
        $this->engine->discord->save(false, true, ['discord_webhook' => 'https://discord.com/api/webhooks/123456/' . str_repeat('a', 68)], 'https://old-site.example/');
        $this->engine->affiliates->save($this->engine->stores['gog'], true, 'https://af.gog.com/?as=123');
        $both = $this->engine->games->add('Both', [
            new Product('steam', '1', 'Steam™ 1', 'https://store.steampowered.com/app/1/', 'https://img.example/1.jpg?a=1&b=%20'),
            new Product('gog', '5', 'GOG 5', 'https://www.gog.com/en/game/gog_5'),
        ]);
        $paused = $this->engine->games->add('Zz paused', [new Product('steam', '2', 'Steam 2', 'https://store.steampowered.com/app/2/')]);
        $this->engine->genres->remove('Racing');
        $this->engine->genres->save($both, ['RPG', 'Köln']);
        $this->engine->checker->checkAll(10);
        $this->http->steam['1'] = [2000, 1200];
        $this->engine->checker->checkAll(10);
        $this->engine->games->setActive($paused, false);
        $this->engine->suggestions->submit(['go_suggest' => 'Half-Life 3 – 100% "real"?'], '1.1.1.1');
    }

    private function restore(string $file, bool $confirm = true): AdminResponse
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'go');
        file_put_contents($path, $file);
        try {
            return $this->admin()->submit(
                ['go_action' => 'restore'] + ($confirm ? ['go_replace' => '1'] : []),
                ['go_backup' => ['error' => UPLOAD_ERR_OK, 'tmp_name' => $path]],
            );
        } finally {
            unlink($path);
        }
    }

    /** @param array<string, mixed> $query */
    private function publicPage(array $query = []): string
    {
        $view = new OffersView($this->engine, new DateTimeZone('UTC'));

        return $view->render([], $query) . $view->suggestForm($query);
    }

    /** @param array<string, string> $ids by store */
    private function add(array $ids, string $title = ''): int
    {
        $products = [];
        foreach ($ids as $store => $id) {
            $products[] = new Product($store, $id, "$store $id", "https://example.com/$id");
        }

        return $this->engine->games->add($title, $products);
    }

    private function age(int $seconds): void
    {
        $this->db->execute('UPDATE test_go_listings SET checked_at = checked_at - ?, attempted_at = attempted_at - ?', [$seconds, $seconds]);
    }

    private function admin(): AdminApp
    {
        return new AdminApp($this->engine, new class () implements AdminHost {
            public function url(array $params = []): string
            {
                return '/admin?' . http_build_query($params);
            }

            public function tokenField(): string
            {
                return '';
            }

            public function timezone(): DateTimeZone
            {
                return new DateTimeZone('UTC');
            }

            public function scheduleHelp(): string
            {
                return '';
            }

            public function fullUrl(): string
            {
                return 'https://site.example/admin?page=x';
            }

            public function mailFields(): string
            {
                return '[mail fields]';
            }

            public function saveMailFields(array $post, bool $needed): void
            {
            }

            public function updateButton(Release $release): string
            {
                return "[install $release->version]";
            }

            public function updateHelp(): string
            {
                return '';
            }
        });
    }
}
