<?php

require_once __DIR__ . '/../vendor/autoload.php';

// TICKET-014: submitted_at DESC, id DESC sort için composite index.
// Tek submitted_at index'i tie-breaking'i kapsamıyor;
// yeni index her iki kolonu da içeriyor.

$pdo = \JutForm\Core\Database::getInstance();
$pdo->exec(
    'ALTER TABLE submissions
     ADD INDEX idx_form_submitted_id (form_id, submitted_at DESC, id DESC)'
);
