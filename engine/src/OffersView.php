<?php

declare(strict_types=1);

namespace GameOffers\Engine;

/** Draws the public list of offers. */
final class OffersView
{
    public const LAYOUTS = ['cards' => 'Cards', 'list' => 'List'];

    public function __construct(private readonly Engine $engine, private readonly \DateTimeZone $zone)
    {
    }

    /**
     * @param array<string, mixed> $options store, sort, limit, layout and filters (whether visitors can filter and sort)
     * @param array<string, mixed> $query the page's query string, unslashed
     */
    public function render(array $options, array $query): string
    {
        $store = (string) ($options['store'] ?? '');
        $sort = (string) ($options['sort'] ?? '');
        $limit = max(0, (int) ($options['limit'] ?? 0));
        $layout = ($options['layout'] ?? '') === 'list' ? 'list' : 'cards';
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

        $games = $this->engine->offers->current($store, $sort);
        if ($limit > 0) {
            $games = array_slice($games, 0, $limit);
        }

        $html = '<div class="go-offers">';
        if ($filters) {
            $html .= $this->filters($store, $sort, $fixedStore, $query);
        }
        if ($games === []) {
            $where = $store === '' ? '' : ' at ' . Format::html($this->engine->stores[$store]->label());
            $html .= "<p class=\"go-empty\">None of our tracked games are on offer$where right now. Please check back soon.</p>";
        } else {
            $html .= "<ul class=\"go-games go-$layout\">" . implode('', array_map($this->game(...), $games)) . '</ul>';
        }

        return $html . $this->checkedAt($games) . $this->disclosure($games) . '</div>';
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

    /** @param array<string, mixed> $query */
    private function filters(string $store, string $sort, bool $fixedStore, array $query): string
    {
        $html = '<nav class="go-filters" aria-label="Filter and sort offers">';
        if (!$fixedStore) {
            $stores = ['' => 'All stores'];
            foreach ($this->engine->stores as $key => $item) {
                $stores[$key] = $item->label();
            }
            $html .= $this->choices('Store', 'go_store', $stores, $store, ['go_sort' => $sort] + $query);
        }

        return $html . $this->choices('Sort by', 'go_sort', Settings::SORTS, $sort, $query) . '</nav>';
    }

    /**
     * @param array<string, string> $choices
     * @param array<string, mixed> $query
     */
    private function choices(string $label, string $name, array $choices, string $current, array $query): string
    {
        $html = '<div class="go-choices"><span>' . $label . '</span>';
        foreach ($choices as $value => $text) {
            $href = '?' . http_build_query([$name => $value] + $query);
            $html .= sprintf(
                '<a href="%s"%s rel="nofollow">%s</a>',
                Format::html($href),
                $value === $current ? ' aria-current="true"' : '',
                Format::html($text),
            );
        }

        return $html . '</div>';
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
        $html .= "</div><div class=\"go-body\"><h3 class=\"go-title\">$title</h3><ul class=\"go-prices\">";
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
