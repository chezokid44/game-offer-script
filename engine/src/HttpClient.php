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

    /**
     * Send JSON to a URL, without following redirects.
     *
     * @return array{int, string} the status, whatever it is, and the body
     * @throws StoreException when there was no reply
     */
    public function postJson(string $url, string $json): array;
}
