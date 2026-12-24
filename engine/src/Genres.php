<?php

declare(strict_types=1);

namespace GameOffers\Engine;

use GameOffers\Engine\Store\Store;

/** The genres of each game: chosen by the admin, or filled in from the stores. */
final class Genres
{
    /** Always offered in the admin, spelled as Steam does. */
    public const COMMON = [
        'Action', 'Adventure', 'Casual', 'Fighting', 'Horror', 'Indie', 'Massively Multiplayer', 'Platformer',
        'Puzzle', 'Racing', 'RPG', 'Shooter', 'Simulation', 'Sports', 'Strategy', 'Survival',
    ];
    public const MAX_LENGTH = 50;

    /** Stores' names that mean one of the above, or '' for labels that are not genres. */
    private const RENAMED = [
        'role-playing' => 'RPG', 'role-playing (rpg)' => 'RPG', 'sport' => 'Sports',
        'early access' => '', 'free to play' => '',
    ];
    private const MAX_PER_GAME = 20;

    /** @param array<string, Store> $stores by key */
    public function __construct(private readonly GameRepository $games, private readonly array $stores, private readonly int $pauseMs = 250)
    {
    }

    /**
     * Save the admin's choice, matching the spelling of genres that are already in use.
     *
     * @param list<string> $names
     */
    public function save(int $gameId, array $names): void
    {
        $games = $this->games->all();
        unset($games[$gameId]);
        $known = [];
        foreach ([...self::inUse($games), ...self::COMMON] as $name) {
            $known[mb_strtolower($name)] = $name;
        }
        $genres = [];
        foreach ($names as $name) {
            $name = mb_substr(trim(preg_replace('/[\s\p{C}]+/u', ' ', mb_scrub($name, 'UTF-8')) ?? ''), 0, self::MAX_LENGTH);
            $key = mb_strtolower($name);
            if ($name !== '') {
                $genres[$key] ??= $known[$key] ?? $name;
            }
        }
        $this->games->setGenres($gameId, array_slice(array_values($genres), 0, self::MAX_PER_GAME));
    }

    /**
     * Use the genres of the first store that has any. Leaves the game alone when none does.
     *
     * @throws StoreException
     */
    public function fill(int $gameId): bool
    {
        $listings = $this->games->find($gameId)['listings'] ?? [];
        $problem = null;
        foreach ($this->stores as $key => $store) {
            if (!isset($listings[$key])) {
                continue;
            }
            try {
                $names = $store->genres($listings[$key]['store_id']);
            } catch (StoreException $e) {
                $problem ??= new StoreException("{$store->label()}: {$e->getMessage()}");
                continue;
            }
            $names = array_filter(array_map(static fn (string $name): string => self::RENAMED[mb_strtolower($name)] ?? $name, $names));
            if ($names !== []) {
                $this->save($gameId, array_values($names));

                return true;
            }
        }
        if ($problem !== null) {
            throw $problem;
        }

        return false;
    }

    /**
     * Fill in every game that has no genres, stopping after $budget seconds or at the first problem.
     *
     * @return array{filled: int, left: int, problem: string}
     */
    public function fillMissing(int $budget): array
    {
        $deadline = time() + $budget;
        $missing = array_keys(array_filter($this->games->all(), static fn (array $game): bool => $game['genres'] === []));
        // In random order, so games that no store has genres for cannot use up the time on every try.
        shuffle($missing);
        $result = ['filled' => 0, 'left' => count($missing), 'problem' => ''];
        foreach ($missing as $i => $id) {
            if (time() >= $deadline) {
                break;
            }
            if ($i > 0) {
                usleep($this->pauseMs * 1000);
            }
            try {
                if ($this->fill($id)) {
                    $result['filled']++;
                    $result['left']--;
                }
            } catch (StoreException $e) {
                $result['problem'] = $e->getMessage();
                break;
            }
        }

        return $result;
    }

    /**
     * @param iterable<array<string, mixed>> $games
     * @return list<string> in name order
     */
    public static function inUse(iterable $games): array
    {
        $names = [];
        foreach ($games as $game) {
            foreach ($game['genres'] as $name) {
                $names[mb_strtolower($name)] ??= $name;
            }
        }
        ksort($names, SORT_STRING);

        return array_values($names);
    }
}
