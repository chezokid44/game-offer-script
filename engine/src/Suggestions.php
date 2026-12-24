<?php

declare(strict_types=1);

namespace GameOffers\Engine;

/**
 * Games suggested by visitors. They are kept apart from the tracked games, so
 * nothing is checked or shown until the admin approves it.
 *
 * The public form needs no token: it does nothing that a visitor could not do
 * directly, and a token would stop working on sites that cache their pages.
 */
final class Suggestions
{
    /** What the visitor is told, by outcome. */
    public const MESSAGES = [
        'thanks' => 'Thank you. We will look at your suggestion before adding it.',
        'tracked' => 'We already track that game. It appears here whenever it is on offer.',
        'empty' => 'Type the name of a game, or paste its Steam or GOG link.',
        'busy' => 'We cannot take more suggestions right now. Please try again later.',
    ];

    /** Most suggestions one visitor can send in an hour. */
    private const PER_HOUR = 5;
    /** Most suggestions that can wait for the admin. */
    private const MAX_WAITING = 200;

    private readonly string $table;

    public function __construct(
        private readonly Database $db,
        private readonly Settings $settings,
        private readonly GameRepository $games,
        private readonly EmailAlerts $alerts,
    ) {
        $this->table = $db->prefix() . 'go_suggestions';
    }

    public function isOpen(): bool
    {
        return $this->settings->get('suggestions') === '1';
    }

    /**
     * Handle a form sent from the public page.
     *
     * @param array<string, mixed> $post unslashed
     * @param string $address the visitor's IP address
     * @return string|null a key of MESSAGES to show after a redirect, or null when this was not a suggestion
     */
    public function submit(array $post, string $address): ?string
    {
        $text = $post['go_suggest'] ?? null;
        if (!is_string($text) || !$this->isOpen()) {
            return null;
        }
        // People cannot see this field, so only a bot fills it in. Do not tell it that it failed.
        if (($post['go_note'] ?? '') !== '') {
            return 'thanks';
        }
        $text = mb_substr(trim(preg_replace('/[\s\p{C}]+/u', ' ', mb_scrub($text, 'UTF-8')) ?? ''), 0, 255);
        $key = Format::searchTerm($text);
        if ($key === '') {
            return 'empty';
        }
        foreach ($this->games->all() as $game) {
            if ($game['active'] && Format::searchTerm($game['title']) === $key) {
                return 'tracked';
            }
        }
        $waiting = $this->all();
        foreach ($waiting as $suggestion) {
            if (Format::searchTerm($suggestion['text']) === $key) {
                return 'thanks';
            }
        }
        $visitor = $this->visitor($address);
        $recent = array_filter(
            $waiting,
            static fn (array $s): bool => $s['visitor'] === $visitor && $s['created_at'] > time() - 3600,
        );
        if (count($waiting) >= self::MAX_WAITING || count($recent) >= self::PER_HOUR) {
            return 'busy';
        }
        $this->db->execute("INSERT INTO {$this->table} (text, visitor, created_at) VALUES (?, ?, ?)", [$text, $visitor, time()]);
        $this->alerts->suggestion($text);

        return 'thanks';
    }

    /** @return list<array<string, mixed>> oldest first */
    public function all(): array
    {
        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'created_at' => (int) $row['created_at']] + $row,
            $this->db->select("SELECT * FROM {$this->table} ORDER BY id"),
        );
    }

    public function count(): int
    {
        return (int) $this->db->select("SELECT COUNT(*) AS total FROM {$this->table}")[0]['total'];
    }

    public function delete(int $id): void
    {
        $this->db->execute("DELETE FROM {$this->table} WHERE id = ?", [$id]);
    }

    /**
     * The visitors are left out, because each site tells them apart in its own way.
     *
     * @param list<array{text: string, created_at: int}> $suggestions
     */
    public function replaceAll(array $suggestions): void
    {
        $this->db->execute("DELETE FROM {$this->table}");
        foreach ($suggestions as $suggestion) {
            $this->db->execute(
                "INSERT INTO {$this->table} (text, visitor, created_at) VALUES (?, '', ?)",
                [$suggestion['text'], $suggestion['created_at']],
            );
        }
    }

    /** Tells visitors apart without saving their IP address. */
    private function visitor(string $address): string
    {
        $salt = $this->settings->get('suggestion_salt');
        if ($salt === '') {
            $salt = bin2hex(random_bytes(16));
            $this->settings->set('suggestion_salt', $salt);
        }

        return hash_hmac('sha256', $address, $salt);
    }
}
