<?php

namespace JutForm\Services;

class ExternalApiService
{
    // TICKET-009: Timeout yoktu — upstream 3-8 sn gecikince FPM worker
    // bloklanıyor, 4 eşzamanlı istek tüm pool'u dolduruyordu.
    private const TIMEOUT_SECONDS = 5;

    public static function fetchAnalyticsAggregate(): array
    {
        $base = getenv('EXTERNAL_API_URL') ?: 'http://mock-api:8888';
        $url = rtrim($base, '/') . '/analytics';
        $ctx = stream_context_create([
            'http' => [
                'method'  => 'GET',
                'header'  => "Accept: application/json\r\n",
                'timeout' => self::TIMEOUT_SECONDS,
            ],
        ]);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false) {
            return ['error' => 'upstream_unavailable'];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : ['error' => 'invalid_json'];
    }
}