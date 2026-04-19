<?php

require_once __DIR__ . '/../vendor/autoload.php';

// TICKET-008: Eski AdminController::revenue() ödeme verilerini
// app_config tablosuna payment_N formatında yazıyordu.
// Bu kayıtlar yanlış kaynaktı; payments tablosu doğru yer.
// Artık kullanılmayan bu config satırlarını temizliyoruz.

$pdo = \JutForm\Core\Database::getInstance();
$pdo->exec("DELETE FROM app_config WHERE config_key REGEXP '^payment_[0-9]+$'");
