<?php

require_once __DIR__ . '/../vendor/autoload.php';

// TICKET-001: Legacy schedule() wrote scheduled_at with date() (server TZ) while
// the worker treats values as UTC. Pending rows are shifted by the default TZ offset.

$pdo = \JutForm\Core\Database::getInstance();

$offsetSeconds = (int) (new \DateTimeZone(date_default_timezone_get()))
    ->getOffset(new \DateTime('now', new \DateTimeZone('UTC')));

if ($offsetSeconds !== 0) {
    $pdo->exec(
        'UPDATE scheduled_emails
         SET scheduled_at = DATE_SUB(scheduled_at, INTERVAL ' . abs($offsetSeconds) . ' SECOND)
         WHERE status = \'pending\''
    );
}
