<?php

declare(strict_types=1);

namespace JutForm\Tests;

use JutForm\Core\Request;
use JutForm\Tests\Support\IntegrationTestCase;

final class AdminTest extends IntegrationTestCase
{
    public function testRevenueForbiddenForRegularUser(): void
    {
        $this->loginAs('alice');
        $res = $this->get('/api/admin/revenue');
        $this->assertSame(403, $res['status']);
    }

    public function testRevenueAdminOk(): void
    {
        $this->loginAs('admin');
        $res = $this->get('/api/admin/revenue');
        $this->assertSame(200, $res['status']);
        $body = $this->jsonBody($res);
        $this->assertArrayHasKey('revenue_total', $body);
        $this->assertIsFloat($body['revenue_total']);
        // TICKET-008: Yeni alanlar mevcut olmalı
        $this->assertArrayHasKey('transaction_count', $body);
        $this->assertIsInt($body['transaction_count']);
    }

    public function testRevenueOnlyCountsApprovedPayments(): void
    {
        // TICKET-008: Declined ve error statuslu ödemeler toplama dahil edilmemeli.
        $this->loginAs('admin');
        $pdo = \JutForm\Core\Database::getInstance();

        $resBefore = $this->get('/api/admin/revenue');
        $this->assertSame(200, $resBefore['status']);
        $before = (float) ($this->jsonBody($resBefore)['revenue_total'] ?? 0.0);

        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare(
            'INSERT INTO payments (user_id, amount, transaction_id, status, gateway_hash, paid_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([1, 100.00, 'txn_test_approved', 'approved', hash('sha256', 'test1'), $now]);

        $pdo->prepare(
            'INSERT INTO payments (user_id, amount, transaction_id, status, gateway_hash, paid_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([1, 50.00, null, 'declined', hash('sha256', 'test2'), $now]);

        $res = $this->get('/api/admin/revenue');
        $this->assertSame(200, $res['status']);
        $after = (float) ($this->jsonBody($res)['revenue_total'] ?? 0.0);

        $this->assertEqualsWithDelta($before + 100.0, $after, 0.001);
    }

    public function testInternalConfigForbiddenWithoutToken(): void
    {
        $req = Request::create('GET', '/internal/admin/config', [], null, [], [
            'REMOTE_ADDR' => '127.0.0.1',
        ]);
        $res = $this->dispatch($req);
        $this->assertSame(403, $res['status']);
    }

    public function testInternalConfigOkWithValidToken(): void
    {
        $token = (string) getenv('INTERNAL_API_TOKEN');
        $this->assertNotSame('', $token);
        $req = Request::create('GET', '/internal/admin/config', [], null, [
            'X-Internal-Token' => $token,
        ], [
            'REMOTE_ADDR' => '127.0.0.1',
        ]);
        $res = $this->dispatch($req);
        $this->assertSame(200, $res['status']);
        $body = $this->jsonBody($res);
        $this->assertArrayHasKey('items', $body);
        $this->assertIsArray($body['items']);
    }

    public function testLogsRequiresAdmin(): void
    {
        $this->loginAs('admin');
        $res = $this->get('/admin/logs');
        $this->assertSame('html', $res['type']);
        $this->assertSame(200, $res['status']);
        $this->assertIsString($res['body'] ?? '');
    }
}
