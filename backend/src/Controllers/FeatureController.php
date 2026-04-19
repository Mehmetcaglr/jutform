<?php

namespace JutForm\Controllers;

use JutForm\Core\Database;
use JutForm\Core\Request;
use JutForm\Core\RequestContext;
use JutForm\Core\Response;

class FeatureController
{
    // TICKET-009: Salt + charge = 2 istek; toplam blok süresini sınırlamak için tek istek timeout'u.
    private const GATEWAY_TIMEOUT = 8;

    public function exportPdf(Request $request, string $id): void
    {
        Response::error('Not implemented', 501);
    }

    public function createPayment(Request $request): void
    {
        $uid = RequestContext::$currentUserId;
        if ($uid === null) {
            Response::error('Unauthorized', 401);
        }

        $body = $request->jsonBody();
        $amount = $body['amount'] ?? null;
        if ($amount === null || !is_numeric($amount) || (float) $amount <= 0) {
            Response::error('Invalid amount', 400);
        }
        $amount = round((float) $amount, 2);

        // app_config'den API key'i al
        $pdo = Database::getInstance();
        $stmt = $pdo->prepare('SELECT value FROM app_config WHERE config_key = ? LIMIT 1');
        $stmt->execute(['payment_api_key']);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            Response::error('Payment gateway not configured', 503);
        }
        $apiKey = (string) $row['value'];

        // Step 1: Salt al
        $saltResponse = self::gatewayGet('http://payment-gateway/salt', $apiKey);
        if ($saltResponse === null) {
            Response::error('Payment gateway unreachable', 503);
        }
        $salt = $saltResponse['salt'] ?? null;
        if (!$salt) {
            Response::error('Payment gateway error: no salt', 503);
        }

        // Step 2: Hash oluştur ve ödeme gönder
        // hash_input = user_id | amount | datetime_utc
        $datetimeUtc = gmdate('Y-m-d H:i:s');
        $hashInput = $uid . '|' . $amount . '|' . $datetimeUtc;
        $hash = hash('sha256', $hashInput . $salt);

        $chargePayload = [
            'hash'     => $hash,
            'user_id'  => $uid,
            'amount'   => $amount,
            'datetime' => $datetimeUtc,
        ];
        $chargeResponse = self::gatewayPost('http://payment-gateway/charge', $apiKey, $chargePayload);
        if ($chargeResponse === null) {
            // Gateway'e ulaşıldı ama cevap alınamadı — error olarak kaydet
            self::persistPayment($uid, $amount, null, 'error', $hash);
            Response::error('Payment gateway unreachable', 503);
        }

        $status = $chargeResponse['status'] ?? 'error';
        $transactionId = $chargeResponse['transaction_id'] ?? null;

        // Her iki sonucu da kaydet (approved veya declined)
        self::persistPayment($uid, $amount, $transactionId, $status, $hash);

        if ($status === 'approved') {
            Response::json([
                'transaction_id' => $transactionId,
                'status'         => 'approved',
            ]);
        }

        // declined
        Response::json([
            'status' => 'declined',
            'reason' => $chargeResponse['reason'] ?? 'unknown',
        ], 402);
    }

    public function analyticsSummary(Request $request): void
    {
        Response::error('Not implemented', 501);
    }

    // --- Gateway helpers ---

    private static function gatewayGet(string $url, string $apiKey): ?array
    {
        $ctx = stream_context_create([
            'http' => [
                'method'  => 'GET',
                'header'  => 'Authorization: Bearer ' . $apiKey . "\r\n",
                'timeout' => self::GATEWAY_TIMEOUT,
            ],
        ]);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp === false) {
            return null;
        }
        $decoded = json_decode($resp, true);
        return is_array($decoded) ? $decoded : null;
    }

    private static function gatewayPost(string $url, string $apiKey, array $payload): ?array
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $ctx = stream_context_create([
            'http' => [
                'method'  => 'POST',
                'header'  => "Authorization: Bearer " . $apiKey . "\r\n" .
                             "Content-Type: application/json\r\n",
                'content' => $body,
                'timeout' => self::GATEWAY_TIMEOUT,
            ],
        ]);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp === false) {
            return null;
        }
        $decoded = json_decode($resp, true);
        return is_array($decoded) ? $decoded : null;
    }

    private static function persistPayment(
        int $uid,
        float $amount,
        ?string $transactionId,
        string $status,
        string $hash
    ): void {
        // Enum sadece 'approved', 'declined', 'error' kabul ediyor
        if (!in_array($status, ['approved', 'declined', 'error'], true)) {
            $status = 'error';
        }
        $pdo = Database::getInstance();
        $stmt = $pdo->prepare(
            'INSERT INTO payments (user_id, amount, transaction_id, status, gateway_hash, paid_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $uid,
            $amount,
            $transactionId,
            $status,
            $hash,
            gmdate('Y-m-d H:i:s'),
        ]);
    }
}