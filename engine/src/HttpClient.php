<?php

declare(strict_types=1);

namespace GameOffers\Engine;

interface HttpClient
{
    /**
     * Fetch a URL and return the body of a 200 response.
     *
     * @throws StoreException when the request fails or returns another status
     */
    public function get(string $url): string;
}
