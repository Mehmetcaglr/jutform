<?php

declare(strict_types=1);

namespace JutForm\Tests;

use JutForm\Core\Database;
use JutForm\Core\RedisClient;
use JutForm\Core\Request;
use JutForm\Models\Submission;
use JutForm\Tests\Support\IntegrationTestCase;

final class SubmissionTest extends IntegrationTestCase
{
    public function testCreatePublicSubmission(): void
    {
        $body = json_encode(['data' => ['test_key' => 'test_value']], JSON_THROW_ON_ERROR);
        $req = Request::create('POST', '/api/forms/1/submissions', [], $body, [
            'Content-Type' => 'application/json',
        ]);
        $res = $this->dispatch($req);
        $this->assertSame(201, $res['status']);
        $payload = $this->jsonBody($res);
        $this->assertArrayHasKey('id', $payload);
    }

    public function testRateLimitAllows10RequestsThenBlocks(): void
    {
        $ip = '1.2.3.4';
        $body = json_encode(['data' => ['test_key' => 'val']], JSON_THROW_ON_ERROR);

        RedisClient::getInstance()->del('rl_submission_' . md5($ip));

        for ($i = 1; $i <= 10; $i++) {
            $req = Request::create('POST', '/api/forms/1/submissions', [], $body, [
                'Content-Type' => 'application/json',
            ], ['REMOTE_ADDR' => $ip]);
            $res = $this->dispatch($req);
            $this->assertSame(201, $res['status'], "İstek $i 201 dönmeli");
        }

        $req = Request::create('POST', '/api/forms/1/submissions', [], $body, [
            'Content-Type' => 'application/json',
        ], ['REMOTE_ADDR' => $ip]);
        $res = $this->dispatch($req);
        $this->assertSame(429, $res['status']);

        $retryAfter = (int) (($res['headers']['Retry-After'] ?? 0));
        $this->assertGreaterThan(0, $retryAfter);
    }

    public function testRateLimitDoesNotAffectOtherEndpoints(): void
    {
        $this->loginAs('poweruser');
        for ($i = 0; $i < 15; $i++) {
            $res = $this->get('/api/forms');
            $this->assertSame(200, $res['status']);
        }
    }

    public function testIndexRequiresOwnerOrSharedUser(): void
    {
        $this->loginAs('poweruser');
        $res = $this->get('/api/forms/1/submissions', ['page' => 1, 'limit' => 5]);
        $this->assertSame(200, $res['status']);
        $body = $this->jsonBody($res);
        $this->assertArrayHasKey('submissions', $body);
        $this->assertArrayHasKey('page', $body);
        $this->assertArrayHasKey('limit', $body);
        $this->assertArrayHasKey('related_forms', $body);
    }

    public function testIndexForbiddenForNonCollaborator(): void
    {
        $this->loginAs('bob');
        $res = $this->get('/api/forms/1/submissions');
        $this->assertSame(403, $res['status']);
    }

    /**
     * @requires extension redis
     */
    public function testPaginationNoDuplicatesWithTiedTimestamps(): void
    {
        // TICKET-014: Aynı submitted_at değerinde birden fazla submission
        // varken sayfalama duplicate döndürmemeli.
        $pdo = Database::getInstance();
        $fixedTime = '2030-01-01 12:00:00';

        for ($i = 0; $i < 4; $i++) {
            $pdo->prepare(
                'INSERT INTO submissions (form_id, data_json, ip_address, submitted_at)
                 VALUES (?, ?, ?, ?)'
            )->execute([1, '{}', '127.0.0.1', $fixedTime]);
        }

        $this->loginAs('poweruser');

        $page1 = $this->jsonBody($this->get('/api/forms/1/submissions', ['page' => 1, 'limit' => 2]));
        $page2 = $this->jsonBody($this->get('/api/forms/1/submissions', ['page' => 2, 'limit' => 2]));

        $ids1 = array_column($page1['submissions'], 'id');
        $ids2 = array_column($page2['submissions'], 'id');

        $overlap = array_intersect($ids1, $ids2);
        $this->assertEmpty($overlap, 'Sayfa 1 ve Sayfa 2 arasında duplicate submission olmamalı');
    }

    /** TICKET-014: Router/Redis olmadan findByForm sıralamasını doğrular. */
    public function testFindByFormNoOverlappingIdsAcrossOffsetPagesWithTiedTimestamps(): void
    {
        $pdo = Database::getInstance();
        $fixedTime = '2030-01-02 12:00:00';

        for ($i = 0; $i < 4; $i++) {
            $pdo->prepare(
                'INSERT INTO submissions (form_id, data_json, ip_address, submitted_at)
                 VALUES (?, ?, ?, ?)'
            )->execute([1, '{}', '127.0.0.1', $fixedTime]);
        }

        $slice1 = Submission::findByForm(1, 2, 0);
        $slice2 = Submission::findByForm(1, 2, 2);

        $ids1 = array_column($slice1, 'id');
        $ids2 = array_column($slice2, 'id');

        $overlap = array_intersect($ids1, $ids2);
        $this->assertEmpty($overlap, 'OFFSET sayfaları arasında duplicate id olmamalı');
    }

    public function testExportCsvRequiresAuth(): void
    {
        $res = $this->get('/api/forms/1/submissions/export');
        $this->assertSame(401, $res['status']);
    }

    public function testExportCsvOwnerReturnsAttachment(): void
    {
        $this->loginAs('poweruser');
        $res = $this->get('/api/forms/1/submissions/export');
        $this->assertSame('csv', $res['type']);
        $csv = (string) ($res['body'] ?? '');
        $this->assertStringContainsString('id', $csv);
        $this->assertStringContainsString('data_json', $csv);
    }
}
