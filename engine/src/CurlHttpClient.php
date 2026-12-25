<?php

declare(strict_types=1);

namespace GameOffers\Engine;

final class CurlHttpClient implements HttpClient
{
    public function get(string $url): string
    {
        [$status, $body] = self::request($url, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => 15,
        ]);
        if ($status !== 200) {
            throw StoreException::forStatus($status);
        }

        return $body;
    }

    public function postJson(string $url, string $json): array
    {
        return self::request($url, [
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT => 10,
        ]);
    }

    /**
     * @param array<int, mixed> $options
     * @return array{int, string} status and body
     */
    private static function request(string $url, array $options): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, $options + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            // Steam sends gzip even when it was not asked for; '' accepts and decodes it.
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'GameOffersScript/1.0',
        ]);
        // Only https, including after a redirect. Hosts with libcurl older than 7.85 lack the newer options.
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            curl_setopt_array($curl, [CURLOPT_PROTOCOLS_STR => 'https', CURLOPT_REDIR_PROTOCOLS_STR => 'https']);
        } else {
            curl_setopt_array($curl, [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS]);
        }
        $body = curl_exec($curl);
        if (!is_string($body)) {
            throw new StoreException('Could not connect: ' . curl_error($curl));
        }

        return [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $body];
    }
}
