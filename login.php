<?php
/**
 * GILMOR ENGINEERING — Admin Login
 * admin/login.php
 */
require_once __DIR__ . '/../includes/helpers.php';
session_safe();

if (!empty($_SESSION['admin_id'])) { header('Location: index.php'); exit; }

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $ip       = client_ip();

    // Brute-force check: max 8 fails per 15 min per IP
    $fails = (int) DB::val(
        "SELECT COUNT(*) FROM audit_log
         WHERE action='login_fail' AND ip_address=?
           AND created_at > NOW() - INTERVAL 15 MINUTE",
        [$ip]
    );

    if ($fails >= 8) {
        $error = 'Too many failed attempts. Please wait 15 minutes before trying again.';
    } else {
        $admin = DB::one(
            "SELECT id, username, email, password_hash, full_name, role
             FROM admin_users WHERE (username=? OR email=?) AND is_active=1",
            [$username, $username]
        );

        if ($admin && password_verify($password, $admin['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['admin_id']    = $admin['id'];
            $_SESSION['admin']       = $admin;
            $_SESSION['last_active'] = time();
            DB::run("UPDATE admin_users SET last_login=NOW() WHERE id=?", [$admin['id']]);
            audit('login_success', $admin['id']);
            header('Location: index.php'); exit;
        } else {
            audit('login_fail', null, '', 0, ['username' => $username]);
            $error = 'Invalid username or password.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Admin Login — Gilmor Engineering MIS</title>
<style>
*, *::before, *::after { margin:0; padding:0; box-sizing:border-box; }
body { font-family:'Segoe UI',Arial,sans-serif; background:#f0f2f5;
       display:flex; align-items:center; justify-content:center; min-height:100vh; }
.card { background:#fff; width:400px; border-top:4px solid #C8102E;
        box-shadow:0 4px 28px rgba(0,0,0,0.1); padding:40px; }
.brand { text-align:center; margin-bottom:32px; }
.brand-g { display:inline-block; background:#C8102E; color:#fff;
           width:48px; height:48px; line-height:48px; font-size:28px;
           font-weight:900; vertical-align:middle; }
.brand-name { font-size:26px; font-weight:700; vertical-align:middle; margin-left:6px; }
.brand-sub { font-size:11px; color:#aaa; display:block; margin-top:6px; letter-spacing:1.5px; }
h2 { font-size:16px; color:#333; margin-bottom:22px; }
.field { margin-bottom:18px; }
label { display:block; font-size:11px; font-weight:700; letter-spacing:1.5px;
        text-transform:uppercase; color:#666; margin-bottom:7px; }
input { width:100%; border:1px solid #ddd; padding:12px 14px; font-size:14px;
        font-family:inherit; outline:none; transition:border-color .2s; }
input:focus { border-color:#C8102E; }
.btn { width:100%; background:#C8102E; color:#fff; padding:13px;
       font-size:14px; font-weight:700; border:none; cursor:pointer;
       letter-spacing:1px; text-transform:uppercase; transition:background .2s; }
.btn:hover { background:#a30e26; }
.error { background:#fef2f2; border:1px solid #fca5a5; color:#b91c1c;
         padding:12px 16px; font-size:13px; margin-bottom:18px; line-height:1.5; }
.expired { background:#fffbeb; border:1px solid #fcd34d; color:#92400e;
           padding:12px 16px; font-size:13px; margin-bottom:18px; }
</style>
</head>
<body>
<div class="card">
  <div class="brand">
    <span class="brand-g">G</span><span class="brand-name">ilmor</span>
    <span class="brand-sub">ENGINEERING MIS — ADMIN PANEL</span>
  </div>
  <h2>Sign In to Continue</h2>

  <?php if (!empty($_GET['expired'])): ?>
    <div class="expired">Your session expired due to inactivity. Please sign in again.</div>
  <?php endif; ?>

  <?php if ($error): ?>
    <div class="error"><?= h($error) ?></div>
  <?php endif; ?>

  <form method="POST" autocomplete="on">
    <div class="field">
      <label>Username or Email</label>
      <input type="text" name="username" autocomplete="username"
             value="<?= h($_POST['username'] ?? '') ?>" required>
    </div>
    <div class="field">
      <label>Password</label>
      <input type="password" name="password" autocomplete="current-password" required>
    </div>
    <button type="submit" class="btn">Sign In</button>
  </form>
</div>
</body>
</html>
