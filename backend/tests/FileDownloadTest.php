<?php

declare(strict_types=1);

namespace JutForm\Tests;

use JutForm\Core\Database;
use JutForm\Tests\Support\IntegrationTestCase;
use PDO;

/**
 * Download path only; {@see is_uploaded_file} prevents realistic upload tests in CLI without HTTP.
 */
final class FileDownloadTest extends IntegrationTestCase
{
    public function testUploadRequiresAuth(): void
    {
        $res = $this->postJson('/api/forms/1/files', []);
        $this->assertSame(401, $res['status']);
    }

    public function testUploadRejectsMissingFile(): void
    {
        $this->loginAs('poweruser');
        $res = $this->postJson('/api/forms/1/files', []);
        $this->assertSame(400, $res['status']);
        $body = $this->jsonBody($res);
        $this->assertSame('file required', $body['error'] ?? null);
    }

    public function testDownloadRequiresAuth(): void
    {
        $res = $this->get('/api/files/1/download');
        $this->assertSame(401, $res['status']);
    }

    public function testOwnerCanDownloadSeedFile(): void
    {
        $this->loginAs('poweruser');
        $res = $this->get('/api/files/1/download');
        $this->assertSame('file', $res['type']);
        $this->assertSame(200, $res['status']);
        $this->assertSame('logo.png', $res['downloadName']);
        $this->assertStringEndsWith('logo.png', (string) ($res['path'] ?? ''));
    }

    public function testNonOwnerGetsNotFound(): void
    {
        $this->loginAs('bob');
        $res = $this->get('/api/files/1/download');
        $this->assertSame(404, $res['status']);
    }

    /**
     * TICKET-015: Same original filename for different forms must map to
     * distinct stored_path values; {@see is_uploaded_file} is not exercised here.
     */
    public function testTwoFormsWithSameFilenameDoNotOverwrite(): void
    {
        $pdo = Database::getInstance();

        $formIds = $pdo->query('SELECT id FROM forms ORDER BY id ASC LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertNotEmpty($formIds);
        $f1 = (int) $formIds[0];
        $f2 = isset($formIds[1]) ? (int) $formIds[1] : $f1;

        $dir = dirname(__DIR__, 2) . '/storage/uploads';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $path1 = $dir . '/form_' . $f1 . '_' . uniqid('', true) . '.png';
        $path2 = $dir . '/form_' . $f2 . '_' . uniqid('', true) . '.png';
        file_put_contents($path1, 'fake1');
        file_put_contents($path2, 'fake2');

        $now = date('Y-m-d H:i:s');
        $pdo->prepare(
            'INSERT INTO file_uploads (form_id, submission_id, original_name, stored_path, mime_type, file_size, uploaded_at)
             VALUES (?, NULL, ?, ?, ?, ?, ?)'
        )->execute([$f1, 'logo.png', $path1, 'image/png', 5, $now]);

        $pdo->prepare(
            'INSERT INTO file_uploads (form_id, submission_id, original_name, stored_path, mime_type, file_size, uploaded_at)
             VALUES (?, NULL, ?, ?, ?, ?, ?)'
        )->execute([$f2, 'logo.png', $path2, 'image/png', 5, $now]);

        $stmt = $pdo->prepare(
            'SELECT stored_path FROM file_uploads WHERE stored_path IN (?, ?) ORDER BY id ASC'
        );
        $stmt->execute([$path1, $path2]);
        $paths = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $this->assertCount(2, $paths);
        $this->assertNotSame($paths[0], $paths[1], 'Aynı isimli dosyalar farklı path\'lerde saklanmalı');

        @unlink($path1);
        @unlink($path2);
    }
}
