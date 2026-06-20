<?php
require __DIR__ . '/backend/config/config.php';
require __DIR__ . '/backend/includes/helpers.php';
try {
    $pdo = DB::conn();
    $row = $pdo->query('SELECT COUNT(*) FROM admin_users')->fetchColumn();
    echo 'ADMIN_USERS=' . $row;
} catch (Throwable $e) {
    echo 'ERROR: ' . $e->getMessage();
}
