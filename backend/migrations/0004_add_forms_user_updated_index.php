<?php

require_once __DIR__ . '/../vendor/autoload.php';

// TICKET-007: Form listesi user_id + ORDER BY updated_at DESC ile çekiliyor.
// Sadece idx_user_id varken MySQL filesort yapıyor — form sayısı arttıkça
// doğrusal yavaşlama. Composite index ile sort disk'e düşmeden index'ten gelir.

$pdo = \JutForm\Core\Database::getInstance();

$pdo->exec(
    'ALTER TABLE forms
     ADD INDEX idx_user_updated (user_id, updated_at DESC)'
);
