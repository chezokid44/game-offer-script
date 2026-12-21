<?php

declare(strict_types=1);

namespace GameOffers\Engine;

/** Countries whose currency both stores can price in. */
final class Region
{
    private const COUNTRIES = [
        'GB' => ['United Kingdom', 'GBP'],
        'AU' => ['Australia', 'AUD'],
        'AT' => ['Austria', 'EUR'],
        'BE' => ['Belgium', 'EUR'],
        'BR' => ['Brazil', 'BRL'],
        'CA' => ['Canada', 'CAD'],
        'DK' => ['Denmark', 'EUR'],
        'FI' => ['Finland', 'EUR'],
        'FR' => ['France', 'EUR'],
        'DE' => ['Germany', 'EUR'],
        'IE' => ['Ireland', 'EUR'],
        'IT' => ['Italy', 'EUR'],
        'NL' => ['Netherlands', 'EUR'],
        'NZ' => ['New Zealand', 'NZD'],
        'NO' => ['Norway', 'NOK'],
        'PL' => ['Poland', 'PLN'],
        'PT' => ['Portugal', 'EUR'],
        'ES' => ['Spain', 'EUR'],
        'SE' => ['Sweden', 'EUR'],
        'CH' => ['Switzerland', 'CHF'],
        'US' => ['United States', 'USD'],
    ];

    /** @return array<string, string> country code => label */
    public static function options(): array
    {
        return array_map(static fn (array $c): string => "$c[0] ($c[1])", self::COUNTRIES);
    }

    public static function isValid(string $country): bool
    {
        return isset(self::COUNTRIES[$country]);
    }

    public static function currency(string $country): string
    {
        return self::COUNTRIES[$country][1];
    }
}
