<?php

declare(strict_types=1);

namespace GameOffers\Engine;

final class Settings
{
    public const INTERVALS = [1 => 'Every hour', 3 => 'Every 3 hours', 6 => 'Every 6 hours', 12 => 'Every 12 hours'];
    public const SORTS = ['discount' => 'Biggest discount', 'price' => 'Lowest price', 'name' => 'Name'];
    public const LAYOUTS = ['cards' => 'Cards', 'list' => 'List'];

    public const MAX_PER_PAGE = 200;

    /** Row holding the check lock. Schema creates it. */
    public const LOCK = 'check_lock';

    private const DEFAULTS = [
        'country' => 'GB',
        'interval_hours' => '6',
        'min_discount' => '1',
        'sort' => 'discount',
        'layout' => 'cards',
        'per_page' => '12',
        'suggestions' => '1',
    ];

    /** @var array<string, string>|null */
    private ?array $values = null;

    public function __construct(private readonly Database $db)
    {
    }

    public function get(string $name): string
    {
        if ($this->values === null) {
            $rows = $this->db->select('SELECT name, value FROM ' . $this->table());
            $this->values = array_column($rows, 'value', 'name');
        }

        return (string) ($this->values[$name] ?? self::DEFAULTS[$name] ?? '');
    }

    public function set(string $name, string $value): void
    {
        $this->db->execute('REPLACE INTO ' . $this->table() . ' (name, value) VALUES (?, ?)', [$name, $value]);
        $this->values = null;
    }

    public function delete(string $name): void
    {
        $this->db->execute('DELETE FROM ' . $this->table() . ' WHERE name = ?', [$name]);
        $this->values = null;
    }

    public function country(): string
    {
        return $this->get('country');
    }

    public function intervalHours(): int
    {
        return (int) $this->get('interval_hours');
    }

    /** Never below 1, so a full-price game is never an offer. */
    public function minDiscount(): int
    {
        return max(1, (int) $this->get('min_discount'));
    }

    public function sort(): string
    {
        return $this->get('sort');
    }

    public function layout(): string
    {
        return $this->get('layout');
    }

    /** Cards on each page, or 0 for all of them on one. */
    public function perPage(): int
    {
        return (int) $this->get('per_page');
    }

    /** Save the full address of the admin section. Scheduled checks do not know it, and a visitor's request could name the wrong site. */
    public function setAdminUrl(string $url): void
    {
        // Named when only emails used it.
        $this->set('email_admin_url', $url);
    }

    /** Full address of an admin page, for links in alerts. */
    public function adminLink(string $view = ''): string
    {
        $url = $this->get('email_admin_url');

        return $view === '' ? $url : $url . (str_contains($url, '?') ? '&' : '?') . "go_view=$view";
    }

    /** Take the check lock for $seconds. Returns a token for unlock(), or null when it is held. */
    public function lock(int $seconds): ?string
    {
        $table = $this->table();
        $now = time();
        $token = sprintf('%d:%s', $now + $seconds, bin2hex(random_bytes(8)));
        $won = $this->db->execute("UPDATE $table SET value = ? WHERE name = ? AND value < ?", [$token, self::LOCK, (string) $now]);

        return $won === 1 ? $token : null;
    }

    public function unlock(string $token): void
    {
        $this->db->execute('UPDATE ' . $this->table() . ' SET value = ? WHERE name = ? AND value = ?', ['0', self::LOCK, $token]);
    }

    private function table(): string
    {
        return $this->db->prefix() . 'go_settings';
    }
}
