<?php

namespace JutForm\Services;

class WebhookService
{
    public static function fire(string $url, array $payload, string $method = 'POST'): array
    {
        // TICKET-010: URL create'te validate edildi ama DB'ye yazıldıktan sonra
        // tekrar kontrol edilmiyor. Test endpoint'i veya doğrudan DB manipülasyonu
        // ile iç URL'ler tetiklenebilir. Her fire'da tekrar validate et.
        if (\isLocalRequest($url)) {
            return ['ok' => false, 'error' => 'local_urls_not_allowed'];
        }

        // Sadece HTTPS'e izin ver — HTTP üzerinden iç ağ sızıntısı riski var.
        if (!str_starts_with(strtolower($url), 'https://')) {
            return ['ok' => false, 'error' => 'https_required'];
        }

        $method = strtoupper($method);
        $httpOpts = [
            'method' => $method,
            'header' => "Accept: application/json\r\n",
            'timeout' => 20,
        ];
        if (!in_array($method, ['GET', 'HEAD', 'DELETE'], true)) {
            $httpOpts['content'] = json_encode($payload, JSON_UNESCAPED_UNICODE);
            $httpOpts['header'] = "Content-Type: application/json\r\nAccept: application/json\r\n";
        }
        $ctx = stream_context_create(['http' => $httpOpts]);
        $resp = @file_get_contents($url, false, $ctx);
        $code = 0;
        if (isset($http_response_header[0]) && preg_match('/HTTP\/\S+\s+(\d+)/', $http_response_header[0], $m)) {
            $code = (int) $m[1];
        }
        return ['status_code' => $code, 'body' => $resp !== false ? (string) $resp : ''];
    }
}
