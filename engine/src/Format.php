<?php

declare(strict_types=1);

namespace GameOffers\Engine;

final class Format
{
    private const BEFORE = [
        'GBP' => '£', 'EUR' => '€', 'USD' => '$', 'AUD' => 'A$', 'CAD' => 'CA$',
        'NZD' => 'NZ$', 'BRL' => 'R$', 'CHF' => 'CHF ', 'NOK' => 'kr ',
    ];

    public static function price(int $minor, string $currency): string
    {
        $amount = number_format($minor / 100, 2);

        return match (true) {
            isset(self::BEFORE[$currency]) => self::BEFORE[$currency] . $amount,
            $currency === 'PLN' => "$amount zł",
            default => "$amount $currency",
        };
    }

    public static function time(int $timestamp, \DateTimeZone $zone): string
    {
        return (new \DateTimeImmutable("@$timestamp"))->setTimezone($zone)->format('j M Y, H:i');
    }

    public static function html(string|int $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Lower case, without trademark signs, dashes and other punctuation that differ between stores. */
    public static function searchTerm(string $title): string
    {
        $title = preg_replace(['/[™®©\'’]/u', '/[^\p{L}\p{N}]+/u'], ['', ' '], $title) ?? $title;

        return mb_strtolower(trim($title));
    }

    /** Escape a link, dropping anything that is not https. */
    public static function link(string $url): string
    {
        return str_starts_with($url, 'https://') ? self::html($url) : '';
    }
}
