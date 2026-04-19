<?php

namespace JutForm\Controllers;

use DateTimeZone;
use JutForm\Core\Database;
use JutForm\Core\Request;
use JutForm\Core\RequestContext;
use JutForm\Core\Response;
use JutForm\Models\Form;

class EmailController
{
    public function schedule(Request $request, string $id): void
    {
        $uid = RequestContext::$currentUserId;
        if ($uid === null) {
            Response::error('Unauthorized', 401);
        }
        $form = Form::find((int) $id);
        if (!$form || (int) $form['user_id'] !== $uid) {
            Response::error('Not found', 404);
        }
        $body = $request->jsonBody();
        $to = (string) ($body['recipient_email'] ?? '');
        $subject = (string) ($body['subject'] ?? 'Notification');
        $text = (string) ($body['body'] ?? '');
        $when = (string) ($body['scheduled_at'] ?? '');
        if ($to === '') {
            Response::error('recipient_email required', 400);
        }

        // TICKET-001: Worker compares scheduled_at as UTC; naive date() used server TZ.
        if ($when !== '') {
            $parsed = date_create($when, new DateTimeZone('UTC'));
            $scheduledAt = $parsed !== false
                ? $parsed->format('Y-m-d H:i:s')
                : gmdate('Y-m-d H:i:s');
        } else {
            $scheduledAt = gmdate('Y-m-d H:i:s');
        }

        $pdo = Database::getInstance();
        $stmt = $pdo->prepare(
            'INSERT INTO scheduled_emails (form_id, recipient_email, subject, body, scheduled_at, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $now = gmdate('Y-m-d H:i:s');
        $stmt->execute([(int) $id, $to, $subject, $text, $scheduledAt, 'pending', $now]);
        Response::json(['id' => (int) $pdo->lastInsertId()], 201);
    }
}
