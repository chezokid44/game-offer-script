<?php

declare(strict_types=1);

namespace GameOffers\Engine\Store;

use GameOffers\Engine\StoreException;

final class Json
{
    /** @return array<array-key, mixed> */
    public static function decode(string $body): array
    {
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new StoreException('The store sent a reply that could not be read.');
        }

        return $data;
    }
}
