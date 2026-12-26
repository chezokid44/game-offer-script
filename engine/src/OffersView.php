<?php

declare(strict_types=1);

namespace GameOffers\Engine;

/** Draws the public list of offers. */
final class OffersView
{
    public function __construct(private readonly Engine $engine, private readonly \DateTimeZone $zone)
    {
    }

    /**
     * @param array<string, mixed> $options store, sort, limit, layout, per_page and filters (whether visitors can filter and sort)
     * @param array<string, mixed> $query the page's query string, unslashed
     */
    public function render(array $options, array $query): string
    {
        $store = (string) ($options['store'] ?? '');
        $sort = (string) ($options['sort'] ?? '');
        $limit = max(0, (int) ($options['limit'] ?? 0));
        $layout = (string) ($options['layout'] ?? '');
        if (!isset(Settings::LAYOUTS[$layout])) {
            $layout = $this->engine->settings->layout();
        }
        $perPage = $options['per_page'] ?? '';
        $perPage = is_numeric($perPage) ? max(0, (int) $perPage) : $this->engine->settings->perPage();
        $filters = (bool) ($options['filters'] ?? true);

        if (!isset($this->engine->stores[$store])) {
            $store = '';
        }
        $fixedStore = $store !== '';
        if ($filters) {
            $chosen = $query['go_store'] ?? null;
            if (!$fixedStore && is_string($chosen) && isset($this->engine->stores[$chosen])) {
                $store = $chosen;
            }
            $chosen = $query['go_sort'] ?? null;
            if (is_string($chosen) && isset(Settings::SORTS[$chosen])) {
                $sort = $chosen;
            }
        }
        if (!isset(Settings::SORTS[$sort])) {
            $sort = $this->engine->settings->sort();
        }

        $genre = '';
        if ($filters && is_string($query['go_genre'] ?? null)) {
            foreach (Genres::inUse($this->engine->games->all()) as $name) {
                if (mb_strtolower($name) === mb_strtolower($query['go_genre'])) {
                    $genre = $name;
                }
            }
        }

        // Shown once, so do not carry it into the filter links.
        unset($query['go_suggested']);
        $page = is_string($query['go_page'] ?? null) ? (int) $query['go_page'] : 1;
        // Another filter starts again at the first page.
        unset($query['go_page']);

        $games = $this->engine->offers->current($store, $sort);
        // Offer only genres that have something to show, and the chosen one so that it stays visible.
        $genres = Genres::inUse([...$games, ['genres' => $genre === '' ? [] : [$genre]]]);
        if ($genre !== '') {
            $games = array_values(array_filter($games, static fn (array $game): bool => in_array($genre, $game['genres'], true)));
        }
        if ($limit > 0) {
            $games = array_slice($games, 0, $limit);
        }
        $pages = $layout === 'cards' && $perPage > 0 ? max(1, (int) ceil(count($games) / $perPage)) : 1;
        $page = max(1, min($page, $pages));
        if ($pages > 1) {
            $games = array_slice($games, ($page - 1) * $perPage, $perPage);
        }

        $html = '<div class="go-offers">';
        if ($filters) {
            $html .= $this->filters($store, $sort, $fixedStore, $genres, $genre, $query);
        }
        if ($games === []) {
            $what = $genre === '' ? 'games' : Format::html($genre) . ' games';
            $where = $store === '' ? '' : ' at ' . Format::html($this->engine->stores[$store]->label());
            $html .= "<p class=\"go-empty\">None of our tracked $what are on offer$where right now. Please check back soon.</p>";
        } else {
            $html .= "<ul class=\"go-games go-$layout\">" . implode('', array_map($this->game(...), $games)) . '</ul>';
        }

        return $html . $this->pages($page, $pages, $query) . $this->checkedAt($games) . $this->disclosure($games) . '</div>';
    }

    /**
     * The button in the corner of the screen, and the form it opens. Print it once per page, with the offers.
     *
     * It works without JavaScript. The form posts to the page it is on; each platform passes that to
     * Suggestions::submit() and redirects back, which opens the form again to show the answer.
     *
     * @param array<string, mixed> $query the page's query string, unslashed
     */
    public function suggestForm(array $query): string
    {
        if (!$this->engine->suggestions->isOpen()) {
            return '';
        }
        $outcome = $query['go_suggested'] ?? '';
        $message = is_string($outcome) ? Suggestions::MESSAGES[$outcome] ?? '' : '';

        return '<details class="go-suggest"' . ($message === '' ? '' : ' open') . '><summary>'
            . '<svg viewBox="0 0 24 24" width="22" height="22" fill="currentColor" aria-hidden="true"><path d="M4 3h16a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2h-8l-5 4v-4H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/></svg>'
            . '<span class="go-when-closed">Suggest a game</span><span class="go-when-open">Close</span></summary>'
            . '<form method="post">'
            . ($message === '' ? '' : '<p class="go-suggest-message" role="status">' . Format::html($message) . '</p>')
            . '<label><span>Which game should we track?</span>'
            . '<input type="text" name="go_suggest" maxlength="255" required placeholder="Game name, or a Steam or GOG link"></label>'
            . '<label hidden>Leave this empty <input type="text" name="go_note" tabindex="-1" autocomplete="off"></label>'
            . '<button>Send suggestion</button></form></details>';
    }

    /**
     * Tells visitors about affiliate links, whenever one is on the page.
     *
     * @param list<array<string, mixed>> $games
     */
    private function disclosure(array $games): string
    {
        $labels = [];
        foreach ($games as $game) {
            foreach ($game['offers'] as $offer) {
                $store = $this->engine->stores[$offer['store']];
                if ($this->engine->affiliates->forGame($store, $offer['url']) !== null) {
                    $labels[$offer['store']] = $store->label();
                }
            }
        }

        return $labels === [] ? '' : '<p class="go-affiliate">Links to ' . Format::html(implode(' and ', $labels))
            . ' are affiliate links. We may earn a commission if you buy through them, at no extra cost to you.</p>';
    }

    /**
     * @param list<string> $genres
     * @param array<string, mixed> $query
     */
    private function filters(string $store, string $sort, bool $fixedStore, array $genres, string $genre, array $query): string
    {
        $html = '<nav class="go-filters" aria-label="Filter and sort offers">';
        if (!$fixedStore) {
            $stores = ['' => 'All stores'];
            foreach ($this->engine->stores as $key => $item) {
                $stores[$key] = $item->label();
            }
            $html .= $this->choices('Store', 'go_store', $stores, $store, ['go_sort' => $sort] + $query);
        }

        if ($genres !== []) {
            $html .= $this->choices('Genre', 'go_genre', ['' => 'All genres'] + array_combine($genres, $genres), $genre, $query);
        }

        return $html . $this->choices('Sort by', 'go_sort', Settings::SORTS, $sort, $query) . '</nav>';
    }

    /**
     * One filter: a list that drops down on phones and tablets, and that offers.css lays out in full on larger
     * screens. Links rather than a select, because a select needs JavaScript or another button to take effect.
     *
     * @param array<array-key, string> $choices
     * @param array<string, mixed> $query
     */
    private function choices(string $label, string $name, array $choices, string $current, array $query): string
    {
        // The shared name closes one list when another is opened.
        $html = '<details class="go-choices" name="go-filters"><summary><span class="go-label">' . $label . '</span> '
            . '<span class="go-chosen">' . Format::html($choices[$current] ?? '') . '</span></summary>'
            . '<div class="go-options"><span>' . $label . '</span>';
        foreach ($choices as $value => $text) {
            $href = '?' . http_build_query([$name => $value] + $query);
            $html .= sprintf(
                '<a href="%s"%s rel="nofollow">%s</a>',
                Format::html($href),
                (string) $value === $current ? ' aria-current="true"' : '',
                Format::html($text),
            );
        }

        return $html . '</div></details>';
    }

    /**
     * Links to the other pages. Long runs of page numbers are cut short with an ellipsis.
     *
     * @param array<string, mixed> $query
     */
    private function pages(int $page, int $pages, array $query): string
    {
        if ($pages === 1) {
            return '';
        }
        $link = static fn (int $to, string $text, string $attributes): string => sprintf(
            '<a href="%s" %s>%s</a>',
            Format::html('?' . http_build_query(['go_page' => $to] + $query)),
            $attributes,
            $text,
        );
        $html = '<nav class="go-pages" aria-label="Pages of offers">';
        if ($page > 1) {
            $html .= $link($page - 1, 'Previous', 'rel="prev nofollow"');
        }
        $last = 0;
        foreach (array_unique([1, ...range(max(1, $page - 2), min($pages, $page + 2)), $pages]) as $number) {
            if ($number > $last + 1) {
                $html .= '<span>…</span>';
            }
            $html .= $link($number, (string) $number, "aria-label=\"Page $number\" rel=\"nofollow\"" . ($number === $page ? ' aria-current="page"' : ''));
            $last = $number;
        }
        if ($page < $pages) {
            $html .= $link($page + 1, 'Next', 'rel="next nofollow"');
        }

        return $html . '</nav>';
    }

    /** @param array<string, mixed> $game */
    private function game(array $game): string
    {
        $title = Format::html($game['title']);
        $cover = Format::link($game['cover_url']);
        $offers = $game['offers'];
        $cheapest = count($offers) > 1 && $offers[0]['sale_price'] < $offers[1]['sale_price'];

        $html = '<li class="go-game"><div class="go-cover">';
        if ($cover !== '') {
            $html .= "<img src=\"$cover\" alt=\"\" loading=\"lazy\" referrerpolicy=\"no-referrer\">";
        }
        $html .= "</div><div class=\"go-body\"><div><h3 class=\"go-title\">$title</h3>"
            . ($game['genres'] === [] ? '' : '<p class="go-genre">' . Format::html(implode(', ', $game['genres'])) . '</p>')
            . "</div><ul class=\"go-prices\">";
        foreach ($offers as $i => $offer) {
            $store = $this->engine->stores[$offer['store']];
            $label = Format::html($store->label());
            $affiliate = $this->engine->affiliates->forGame($store, $offer['url']);
            $html .= sprintf(
                '<li><a class="go-offer" href="%s" rel="noopener nofollow%s" aria-label="%s">'
                . '<span class="go-store">%s%s</span><span class="go-discount">-%d%%</span>'
                . '<span class="go-amounts"><s>%s</s> <strong>%s</strong></span></a></li>',
                Format::link($affiliate ?? $offer['url']),
                $affiliate === null ? '' : ' sponsored',
                Format::html(sprintf(
                    '%s at %s: %s, was %s, %d%% off%s',
                    $game['title'],
                    $store->label(),
                    Format::price($offer['sale_price'], $offer['currency']),
                    Format::price($offer['base_price'], $offer['currency']),
                    $offer['discount'],
                    $cheapest && $i === 0 ? ', cheapest' : '',
                )),
                $label,
                $cheapest && $i === 0 ? ' <span class="go-cheapest">Cheapest</span>' : '',
                $offer['discount'],
                Format::html(Format::price($offer['base_price'], $offer['currency'])),
                Format::html(Format::price($offer['sale_price'], $offer['currency'])),
            );
        }

        return $html . '</ul></div></li>';
    }

    /**
     * The oldest check behind the offers shown, so the time is true of every price on the page.
     *
     * @param list<array<string, mixed>> $games
     */
    private function checkedAt(array $games): string
    {
        $times = [];
        foreach ($games as $game) {
            array_push($times, ...array_column($game['offers'], 'checked_at'));
        }
        if ($times === []) {
            return '';
        }

        return sprintf(
            '<p class="go-checked">Prices checked <time datetime="%s">%s</time></p>',
            gmdate('c', min($times)),
            Format::html(Format::time(min($times), $this->zone)),
        );
    }
}
