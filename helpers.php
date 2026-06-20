<?php
/**
 * GILMOR ENGINEERING — Shared Helpers
 * includes/helpers.php
 */

require_once __DIR__ . '/../config/config.php';

// ── INPUT ────────────────────────────────────────────────────
function h(mixed $v): string
{
    return htmlspecialchars(trim((string)$v), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function client_ip(): string
{
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $k) {
        if (!empty($_SERVER[$k])) {
            return trim(explode(',', $_SERVER[$k])[0]);
        }
    }
    return '0.0.0.0';
}

// ── VALIDATION ────────────────────────────────────────────────
function is_valid_email(string $e): bool
{
    return (bool) filter_var($e, FILTER_VALIDATE_EMAIL);
}

function is_valid_nigerian_phone(string $p): bool
{
    $p = preg_replace('/[\s\-().+]/', '', $p);
    // Accepts: 08012345678 / 2348012345678 / +2348012345678
    return (bool) preg_match('/^(234|0)[789][01]\d{8}$/', $p);
}

function require_fields(array $data, array $fields): array
{
    $errors = [];
    foreach ($fields as $f) {
        if (empty(trim((string)($data[$f] ?? '')))) {
            $errors[$f] = ucwords(str_replace('_', ' ', $f)) . ' is required.';
        }
    }
    return $errors;
}

// ── RATE LIMITING ─────────────────────────────────────────────
function check_rate_limit(string $action, string $ip, int $max): bool
{
    $n = (int) DB::val(
        "SELECT COUNT(*) FROM audit_log
         WHERE action = ? AND ip_address = ?
           AND created_at > NOW() - INTERVAL 1 HOUR",
        [$action, $ip]
    );
    return $n < $max;
}

// ── CONTACT PASSWORD SUPPORT ─────────────────────────────────
function ensure_contact_password_column(): void
{
    DB::run("ALTER TABLE contacts ADD COLUMN IF NOT EXISTS password_hash VARCHAR(255) NULL AFTER phone");
}

function contact_by_email(string $email): ?array
{
    return DB::one("SELECT * FROM contacts WHERE LOWER(email) = ?", [strtolower(trim($email))]);
}

function authenticate_contact(string $email, string $password): ?array
{
    ensure_contact_password_column();
    $contact = contact_by_email($email);
    if ($contact && !empty($contact['password_hash']) && password_verify($password, $contact['password_hash'])) {
        return $contact;
    }
    return null;
}

function find_admin_user(string $identity): ?array
{
    return DB::one(
        "SELECT id, username, email, password_hash, full_name, role FROM admin_users
         WHERE (username = ? OR email = ?) AND is_active = 1",
        [$identity, $identity]
    );
}

// ── CONTACT UPSERT ───────────────────────────────────────────
function upsert_contact(
    string $name, string $email, string $phone = '',
    string $source = 'inquiry', string $ip = '', ?string $password_hash = null
): int {
    ensure_contact_password_column();
    $email = strtolower(trim($email));
    $row   = DB::one("SELECT id FROM contacts WHERE email = ?", [$email]);

    if ($row) {
        if ($password_hash !== null) {
            DB::run(
                "UPDATE contacts SET full_name = ?, phone = ?, password_hash = ?, updated_at = NOW() WHERE id = ?",
                [h($name), h($phone), $password_hash, $row['id']]
            );
        } else {
            DB::run(
                "UPDATE contacts SET full_name = ?, phone = ?, updated_at = NOW() WHERE id = ?",
                [h($name), h($phone), $row['id']]
            );
        }
        return (int) $row['id'];
    }

    return DB::insert(
        "INSERT INTO contacts (full_name, email, phone, password_hash, source, ip_address, user_agent)
         VALUES (?, ?, ?, ?, ?, ?, ?)",
        [h($name), $email, h($phone), $password_hash, $source, $ip,
         substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 300)]
    );
}

// ── AUDIT LOGGING ────────────────────────────────────────────
function audit(string $action, ?int $admin_id = null,
               string $entity = '', int $entity_id = 0, array $detail = []): void
{
    DB::run(
        "INSERT INTO audit_log (admin_id, action, entity, entity_id, detail, ip_address)
         VALUES (?, ?, ?, ?, ?, ?)",
        [
            $admin_id,
            $action,
            $entity ?: null,
            $entity_id ?: null,
            $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE) : null,
            client_ip(),
        ]
    );
}

// ── EMAIL ─────────────────────────────────────────────────────
function send_mail(string $to, string $subject, string $html): bool
{
    $headers  = 'MIME-Version: 1.0' . "\r\n";
    $headers .= 'Content-Type: text/html; charset=utf-8' . "\r\n";
    $headers .= 'From: ' . MAIL_FROM_NAME . ' <' . MAIL_FROM . '>' . "\r\n";
    $headers .= 'Reply-To: ' . MAIL_ADMIN . "\r\n";
    return @mail($to, $subject, $html, $headers);
}

function mail_template(string $heading, string $body_html): string
{
    return <<<HTML
<!DOCTYPE html><html><head><meta charset="utf-8">
<style>
  body{margin:0;padding:0;background:#f0f2f5;font-family:Arial,sans-serif;}
  .wrap{max-width:600px;margin:32px auto;background:#fff;border-top:4px solid #C8102E;}
  .hd{background:#1a1a1a;padding:22px 32px;}
  .hd-brand{font-size:22px;font-weight:900;color:#fff;}
  .hd-brand span{color:#C8102E;}
  .hd-sub{font-size:11px;color:rgba(255,255,255,.45);margin-top:3px;letter-spacing:1px;}
  .bd{padding:32px;} .bd h2{margin-top:0;color:#1a1a1a;}
  .bd p{color:#555;line-height:1.7;} table{width:100%;border-collapse:collapse;margin:16px 0;}
  td{padding:10px 14px;font-size:13px;border-bottom:1px solid #f0f0f0;}
  td:first-child{font-weight:700;color:#333;width:38%;background:#fafafa;}
  .btn{display:inline-block;background:#C8102E;color:#fff;padding:12px 28px;
       text-decoration:none;font-weight:700;margin-top:16px;font-size:13px;}
  .ft{background:#f4f4f4;padding:14px 32px;font-size:11px;color:#aaa;text-align:center;}
</style></head><body>
<div class="wrap">
  <div class="hd">
    <div class="hd-brand">G<span>ilmor</span></div>
    <div class="hd-sub">ENGINEERING (NIGERIA) LIMITED</div>
  </div>
  <div class="bd"><h2>{$heading}</h2>{$body_html}</div>
  <div class="ft">© 2025 Gilmor Engineering (Nigeria) Limited &nbsp;·&nbsp;
    69 Usuma Street, Maitama, Abuja &nbsp;·&nbsp; www.gilmornig.com</div>
</div></body></html>
HTML;
}

// ── JSON RESPONSE ─────────────────────────────────────────────
function respond(bool $ok, string $msg, array $data = [], int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode(['success' => $ok, 'message' => $msg, 'data' => $data]);
    exit;
}

// ── SESSION (admin) ───────────────────────────────────────────
function session_safe(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'lifetime' => 0, 'path' => '/',
            'secure'   => !empty($_SERVER['HTTPS']),
            'httponly' => true, 'samesite' => 'Strict',
        ]);
        session_name('gilmor_admin');
        session_start();
    }
}

function require_login(): void
{
    session_safe();
    if (empty($_SESSION['admin_id'])) {
        header('Location: login.php'); exit;
    }
    if ((time() - ($_SESSION['last_active'] ?? 0)) > 7200) {
        session_destroy();
        header('Location: login.php?expired=1'); exit;
    }
    $_SESSION['last_active'] = time();
}

function admin(): ?array { return $_SESSION['admin'] ?? null; }

function can(string $perm): bool
{
    $a = admin();
    if (!$a) return false;
    if ($a['role'] === 'super_admin') return true;
    $map = [
        'admin' => ['bookings','contacts','estimates','inquiries','reports'],
        'staff' => ['bookings'],
    ];
    return in_array($perm, $map[$a['role']] ?? [], true);
}
