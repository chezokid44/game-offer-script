<?php

declare(strict_types=1);

namespace GameOffers\Engine;

use GameOffers\Engine\Store\Store;

/** The genres of each game: chosen by the admin, or filled in from the stores. */
final class Genres
{
    /** The admin's list to start with, spelled as Steam does. */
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
    public function __construct(
        private readonly GameRepository $games,
        private readonly Settings $settings,
        private readonly array $stores,
        private readonly int $pauseMs = 250,
    ) {
    }

    /** @return list<string> the admin's list and every genre in use, in name order */
    public function names(): array
    {
        return self::inUse([['genres' => $this->saved()], ...$this->games->all()]);
    }

    /** The spelling in the list of a genre, or null when it is not there. */
    public function match(string $name): ?string
    {
        foreach ($this->names() as $known) {
            if (mb_strtolower($known) === mb_strtolower($name)) {
                return $known;
            }
        }

        return null;
    }

    /** Add a genre to the list. */
    public function add(string $name): string
    {
        $name = self::tidy($name);
        if ($name === '') {
            throw new UserError('Type a name for the genre.');
        }
        $known = $this->match($name);
        if ($known !== null) {
            throw new UserError("\"$known\" is already in the list.");
        }
        $this->allow([$name]);
        $this->saveList([...$this->saved(), $name]);

        return $name;
    }

    /** Rename a genre in every game, and from now on when a store uses the old name. A name already in the list merges the two. */
    public function rename(string $from, string $to): string
    {
        $to = self::tidy($to);
        if ($to === '') {
            throw new UserError('The name cannot be empty.');
        }
        if (mb_strtolower($from) !== mb_strtolower($to)) {
            $to = $this->match($to) ?? $to;
        }
        if ($from !== $to) {
            $this->replace($from, $to);
        }

        return $to;
    }

    /** Remove a genre from the list and every game. Updates from the stores then skip it. */
    public function remove(string $name): void
    {
        $this->replace($name, '');
    }

    /**
     * Choose which games are in a genre. Each game that this changes counts as edited by the admin.
     *
     * @param list<int> $gameIds
     */
    public function assign(string $name, array $gameIds): void
    {
        foreach ($this->games->all() as $id => $game) {
            $has = in_array($name, $game['genres'], true);
            if ($has !== in_array($id, $gameIds, true)) {
                $this->save($id, $has ? array_values(array_diff($game['genres'], [$name])) : [...$game['genres'], $name]);
            }
        }
    }

    /**
     * Save the admin's choice, which updates from the stores then leave alone. Choosing none hands the game back to them.
     *
     * @param list<string> $names
     */
    public function save(int $gameId, array $names): void
    {
        $before = $this->games->find($gameId)['genres'] ?? [];
        $genres = $this->clean($gameId, $names);
        // Saving the game for another reason is not a choice of genres.
        if (array_diff($before, $genres) === [] && array_diff($genres, $before) === []) {
            return;
        }
        $this->allow($genres);
        $this->games->setGenres($gameId, $genres);
        $this->games->saveGenreCheck($gameId, $genres !== [], 0);
    }

    /**
     * Add the genres of the first store that has any. Never removes one, in case the admin typed it.
     *
     * @return bool whether the game's genres changed
     * @throws StoreException
     */
    public function fill(int $gameId): bool
    {
        $game = $this->games->find($gameId);
        if ($game === null) {
            return false;
        }
        // Noted first, so that a game with a problem goes to the back of the queue.
        $this->games->saveGenreCheck($gameId, false, time());
        $problem = null;
        foreach ($this->stores as $key => $store) {
            if (!isset($game['listings'][$key])) {
                continue;
            }
            try {
                $names = $store->genres($game['listings'][$key]['store_id']);
            } catch (StoreException $e) {
                $problem ??= new StoreException("{$store->label()}: {$e->getMessage()}");
                continue;
            }
            $replaced = $this->replaced();
            $names = array_filter(array_map(static function (string $name) use ($replaced): string {
                $name = self::RENAMED[mb_strtolower($name)] ?? $name;

                return $replaced[mb_strtolower($name)] ?? $name;
            }, $names));
            if ($names !== []) {
                $genres = $this->clean($gameId, [...$game['genres'], ...array_values($names)]);
                if (array_diff($genres, $game['genres']) === []) {
                    return false;
                }
                $this->games->setGenres($gameId, $genres);

                return true;
            }
        }
        if ($problem !== null) {
            throw $problem;
        }

        return false;
    }

    /**
     * Update every game whose genres the admin has not chosen, longest ago first,
     * stopping after $budget seconds or at the first problem.
     *
     * @return array{changed: int, kept: int, left: int, problem: string} kept counts the admin's choices, left the games not reached
     */
    public function update(int $budget): array
    {
        $start = time();
        $checks = $this->games->genreChecks();
        $queue = [];
        $result = ['changed' => 0, 'kept' => 0, 'left' => 0, 'problem' => ''];
        foreach ($this->games->all() as $id => $game) {
            if ($game['genres'] !== [] && ($checks[$id]['by_admin'] ?? false)) {
                $result['kept']++;
            } else {
                // Of games never looked up, those without genres go first.
                $queue[$id] = [$checks[$id]['checked_at'] ?? 0, $game['genres'] !== []];
            }
        }
        asort($queue);
        $result['left'] = count($queue);
        $first = true;
        foreach (array_keys($queue) as $id) {
            if (time() >= $start + $budget) {
                break;
            }
            if (!$first) {
                usleep($this->pauseMs * 1000);
            }
            $first = false;
            try {
                $result['changed'] += $this->fill($id) ? 1 : 0;
                $result['left']--;
            } catch (StoreException $e) {
                $result['problem'] = $e->getMessage();
                break;
            }
        }

        return $result;
    }

    /**
     * Tidy names up, matching the spelling of genres that are already in use.
     *
     * @param list<string> $names
     * @return list<string>
     */
    private function clean(int $gameId, array $names): array
    {
        $games = $this->games->all();
        unset($games[$gameId]);
        $known = [];
        foreach ([...self::inUse($games), ...$this->saved()] as $name) {
            $known[mb_strtolower($name)] = $name;
        }
        $genres = [];
        foreach ($names as $name) {
            $name = self::tidy($name);
            $key = mb_strtolower($name);
            if ($name !== '') {
                $genres[$key] ??= $known[$key] ?? $name;
            }
        }

        return array_slice(array_values($genres), 0, self::MAX_PER_GAME);
    }

    private static function tidy(string $name): string
    {
        // Commas separate genres in the forms.
        return trim(mb_substr(trim(preg_replace('/[\s\p{C},]+/u', ' ', mb_scrub($name, 'UTF-8')) ?? ''), 0, self::MAX_LENGTH));
    }

    private function replace(string $from, string $to): void
    {
        $same = static fn (string $name): bool => mb_strtolower($name) === mb_strtolower($from);
        foreach ($this->games->all() as $id => $game) {
            if (array_filter($game['genres'], $same) !== []) {
                $names = array_map(static fn (string $name): string => $same($name) ? $to : $name, $game['genres']);
                $this->games->setGenres($id, array_values(array_unique(array_filter($names, strlen(...)))));
            }
        }
        $list = array_filter($this->saved(), static fn (string $name): bool => !$same($name) && mb_strtolower($name) !== mb_strtolower($to));
        $this->saveList($to === '' ? $list : [...$list, $to]);

        // Anything that already led to the old name now leads to the new one.
        $replaced = array_map(static fn (string $name): string => $same($name) ? $to : $name, $this->replaced());
        $replaced[mb_strtolower($from)] = $to;
        unset($replaced[mb_strtolower($to)]);
        $this->settings->set('genres_replaced', json_encode($replaced, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT));
    }

    /**
     * Forget that these names were renamed or removed, because the admin uses them again.
     *
     * @param list<string> $names
     */
    private function allow(array $names): void
    {
        $replaced = $this->replaced();
        $kept = array_diff_key($replaced, array_flip(array_map(mb_strtolower(...), $names)));
        if ($kept !== $replaced) {
            $this->settings->set('genres_replaced', json_encode($kept, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT));
        }
    }

    /** @return array<array-key, string> old name in lower case => the name to use, or '' for none */
    private function replaced(): array
    {
        return json_decode($this->settings->get('genres_replaced') ?: '{}', true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private function saved(): array
    {
        $saved = $this->settings->get('genres');

        return $saved === '' ? self::COMMON : json_decode($saved, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string> $names */
    private function saveList(array $names): void
    {
        $this->settings->set('genres', json_encode(array_values($names), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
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
