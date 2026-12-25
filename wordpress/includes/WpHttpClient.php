<?php

declare(strict_types=1);

namespace GameOffers\WordPress;

use GameOffers\Engine\HttpClient;
use GameOffers\Engine\StoreException;

/** Uses WordPress's own requests, so the site's proxy settings apply. */
final class WpHttpClient implements HttpClient
{
    public function get(string $url): string
    {
        $response = wp_remote_get($url, ['timeout' => 15, 'redirection' => 3, 'user-agent' => 'GameOffersScript/1.0']);
        if (is_wp_error($response)) {
            throw new StoreException('Could not connect: ' . $response->get_error_message());
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status !== 200) {
            throw StoreException::forStatus($status);
        }

        return wp_remote_retrieve_body($response);
    }

    public function postJson(string $url, string $json): array
    {
        $response = wp_remote_post($url, [
            'timeout' => 10,
            'redirection' => 0,
            'user-agent' => 'GameOffersScript/1.0',
            'headers' => ['Content-Type' => 'application/json'],
            'body' => $json,
        ]);
        if (is_wp_error($response)) {
            throw new StoreException('Could not connect: ' . $response->get_error_message());
        }

        return [(int) wp_remote_retrieve_response_code($response), wp_remote_retrieve_body($response)];
    }
}
