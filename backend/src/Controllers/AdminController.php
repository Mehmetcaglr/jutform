<?php

namespace JutForm\Controllers;

use JutForm\Core\Database;
use JutForm\Core\Request;
use JutForm\Core\RequestContext;
use JutForm\Core\Response;

class AdminController
{
    public function revenue(Request $request): void
    {
        $uid = RequestContext::$currentUserId;
        if ($uid === null) {
            Response::error('Unauthorized', 401);
        }
        $user = \JutForm\Models\User::find($uid);
        if (!$user || ($user['role'] ?? '') !== 'admin') {
            Response::error('Forbidden', 403);
        }
        $pdo = Database::getInstance();

        // TICKET-008: Önceki sorgu app_config tablosundan JSON string'i
        // SUBSTRING+LOCATE ile parse ediyordu. Bu yöntem virgülden önce
        // kestiği için 49.99 → 49 gibi yanlış tutarlar üretiyordu.
        // Doğru kaynak payments tablosu; sadece onaylı ödemeler toplanır.
        $sql = 'SELECT
                COALESCE(SUM(amount), 0.00)      AS revenue_total,
                COUNT(*)                          AS transaction_count,
                MIN(paid_at)                      AS first_payment_at,
                MAX(paid_at)                      AS last_payment_at
            FROM payments
            WHERE status = \'approved\'';

        $row = $pdo->query($sql)->fetch(\PDO::FETCH_ASSOC);

        Response::json([
            'revenue_total'       => round((float) ($row['revenue_total'] ?? 0), 2),
            'transaction_count'   => (int) ($row['transaction_count'] ?? 0),
            'first_payment_at'    => $row['first_payment_at'] ?? null,
            'last_payment_at'     => $row['last_payment_at'] ?? null,
        ]);
    }

    public function internalConfig(Request $request): void
    {
        // TICKET-010: X-Forwarded-For kullanıcı tarafından set edilebilir,
        // isInternalRequest() kandırılabilir. Shared secret ile koruyoruz.
        $fromEnv = getenv('INTERNAL_API_TOKEN');
        $expectedToken = $fromEnv !== false ? (string) $fromEnv : (string) ($_ENV['INTERNAL_API_TOKEN'] ?? '');
        $providedToken = $request->header('X-Internal-Token') ?? '';

        if ($expectedToken === '' || !hash_equals($expectedToken, $providedToken)) {
            Response::error('Forbidden', 403);
        }

        $pdo = Database::getInstance();
        $rows = $pdo->query('SELECT config_key, value FROM app_config ORDER BY id DESC LIMIT 50')
            ->fetchAll(\PDO::FETCH_ASSOC);
        Response::json(['items' => $rows]);
    }

    public function logs(Request $request): void
    {
        $uid = RequestContext::$currentUserId;
        if ($uid === null) {
            Response::error('Unauthorized', 401);
        }
        $user = \JutForm\Models\User::find($uid);
        if (!$user || ($user['role'] ?? '') !== 'admin') {
            Response::error('Forbidden', 403);
        }
        $path = '/var/log/php/error.log';
        $lines = [];
        if (is_readable($path)) {
            $content = file_get_contents($path);
            if ($content !== false) {
                $lines = array_slice(array_filter(explode("\n", $content)), -100);
            }
        }
        Response::html('<pre>' . htmlspecialchars(implode("\n", $lines)) . '</pre>');
    }
}
