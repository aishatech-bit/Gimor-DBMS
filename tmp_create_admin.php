<?php
require __DIR__ . '/backend/config/config.php';
require __DIR__ . '/backend/includes/helpers.php';

$username = 'admin';
$email = 'admin@gilmornig.com';
$password = 'Gilmor@2025';
$full_name = 'System Administrator';
$role = 'super_admin';

$pdo = DB::conn();
$exists = $pdo->prepare('SELECT id FROM admin_users WHERE email = ? OR username = ?');
$exists->execute([$email, $username]);
if ($exists->fetch()) {
    echo "Admin account already exists.\n";
    exit(0);
}

$hash = password_hash($password, PASSWORD_DEFAULT);
$stmt = $pdo->prepare('INSERT INTO admin_users (username, email, password_hash, full_name, role, is_active, created_at) VALUES (?, ?, ?, ?, ?, 1, NOW())');
$stmt->execute([$username, $email, $hash, $full_name, $role]);
echo "Admin account created: {$username} / {$password}\n";
