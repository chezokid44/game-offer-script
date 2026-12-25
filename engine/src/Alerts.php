<?php

declare(strict_types=1);

namespace GameOffers\Engine;

/** Passes news on to every way of telling the admin. Each of them has its own switches, so any mix can be on. */
final class Alerts
{
    public function __construct(
        private readonly GameRepository $games,
        private readonly EmailAlerts $email,
        private readonly DiscordAlerts $discord,
    ) {
    }

    public function suggestion(string $text): void
    {
        $this->email->suggestion($text);
        $this->discord->suggestion($text);
    }

    /** @param list<PriceChange> $changes from one check */
    public function prices(array $changes): void
    {
        if ($changes === []) {
            return;
        }
        $byGame = [];
        foreach ($changes as $change) {
            $byGame[$change->gameId][] = $change;
        }
        $games = [];
        foreach (array_intersect_key($this->games->all(), $byGame) as $id => $game) {
            $games[] = ['title' => $game['title'], 'changes' => $byGame[$id]];
        }
        if ($games !== []) {
            $this->email->prices($games);
            $this->discord->prices($games);
        }
    }
}
