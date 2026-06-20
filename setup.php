#!/usr/bin/env php
<?php
/**
 * GILMOR ENGINEERING — First-Time Setup Script
 *
 * Run once from the command line:
 *   php setup.php
 *
 * This script will:
 *   1. Create the MySQL database (if it doesn't exist)
 *   2. Import the full schema (tables, views, triggers)
 *   3. Create the default admin user
 *   4. Create required directories with correct permissions
 *   5. Write a .env template file
 */

define('SETUP_VERSION', '2.0');

// ── Collect credentials interactively ────────────────────────
function prompt(string $label, string $default = '', bool $secret = false): string
{
    echo $secret ? "\033[0m" : '';
    echo "  {$label}" . ($default ? " [{$default}]" : '') . ': ';
    if ($secret && function_exists('readline')) {
        system('stty -echo');
        $val = trim(fgets(STDIN));
        system('stty echo');
        echo "\n";
    } else {
        $val = trim(fgets(STDIN));
    }
    return $val === '' ? $default : $val;
}

function say(string $msg, string $type = 'info'): void
{
    $colors = ['info'=>"\033[36m", 'ok'=>"\033[32m", 'warn'=>"\033[33m", 'err'=>"\033[31m", 'head'=>"\033[1;37m"];
    echo ($colors[$type] ?? '') . $msg . "\033[0m\n";
}

// ── Header ───────────────────────────────────────────────────
say("\n╔══════════════════════════════════════════════════════╗", 'head');
say("║   GILMOR ENGINEERING — MIS Backend Setup v" . SETUP_VERSION . "       ║", 'head');
say("╚══════════════════════════════════════════════════════╝\n", 'head');

say("Enter your MySQL connection details:", 'info');
$db_host = prompt('DB Host',     'localhost');
$db_port = prompt('DB Port',     '3306');
$db_name = prompt('DB Name',     'gilmor_mis');
$db_user = prompt('DB Username', 'root');
$db_pass = prompt('DB Password', '', true);

say("\nEnter admin account details:", 'info');
$admin_user  = prompt('Admin Username', 'admin');
$admin_email = prompt('Admin Email',    'admin@gilmornig.com');
$admin_name  = prompt('Admin Full Name','System Administrator');
$admin_pass  = prompt('Admin Password (min 8 chars)', '', true);

if (strlen($admin_pass) < 8) {
    say("ERROR: Admin password must be at least 8 characters.", 'err'); exit(1);
}

say("\nAdmin email for notifications:", 'info');
$mail_admin = prompt('Notification Email', $admin_email);

// ── Connect to MySQL (no DB selected yet) ────────────────────
say("\n→ Connecting to MySQL…", 'info');
try {
    $pdo = new PDO(
        "mysql:host={$db_host};port={$db_port};charset=utf8mb4",
        $db_user, $db_pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    say("  ✓ Connected to MySQL successfully", 'ok');
} catch (PDOException $e) {
    say("  ✗ MySQL connection failed: " . $e->getMessage(), 'err');
    exit(1);
}

// ── Create database ───────────────────────────────────────────
say("→ Creating database '{$db_name}'…", 'info');
$pdo->exec("CREATE DATABASE IF NOT EXISTS `{$db_name}`
            CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `{$db_name}`");
say("  ✓ Database ready", 'ok');

// ── Import schema ─────────────────────────────────────────────
say("→ Importing schema…", 'info');
$schema_file = __DIR__ . '/config/schema.sql';
if (!file_exists($schema_file)) {
    say("  ✗ schema.sql not found at: {$schema_file}", 'err'); exit(1);
}

$sql = file_get_contents($schema_file);
// Remove the CREATE DATABASE / USE statements (already done above)
$sql = preg_replace('/CREATE DATABASE.*?;\s*/is', '', $sql);
$sql = preg_replace('/USE\s+\w+\s*;\s*/is', '', $sql);

// Split on delimiter boundaries for DELIMITER $$ blocks
$parts = preg_split('/DELIMITER\s*(\$\$|;)/i', $sql, -1, PREG_SPLIT_DELIM_CAPTURE);
$statements = [];
$buffer = '';
$delim  = ';';
foreach ($parts as $part) {
    $part = trim($part);
    if ($part === '$$') { $delim = '$$'; continue; }
    if ($part === ';')  { $delim = ';';  continue; }
    $stmts = explode($delim, $part);
    foreach ($stmts as $s) {
        $s = trim($s);
        if ($s) $statements[] = $s;
    }
}

$imported = 0;
foreach ($statements as $stmt) {
    if (empty(trim($stmt))) continue;
    try {
        $pdo->exec($stmt);
        $imported++;
    } catch (PDOException $e) {
        // Ignore "already exists" errors on re-run
        if (strpos($e->getMessage(), 'already exists') === false &&
            strpos($e->getMessage(), 'Duplicate') === false) {
            say("  ⚠ Statement warning: " . substr($e->getMessage(), 0, 80), 'warn');
        }
    }
}
say("  ✓ Schema imported ({$imported} statements)", 'ok');

// ── Create admin user ─────────────────────────────────────────
say("→ Creating admin user '{$admin_user}'…", 'info');
$hash = password_hash($admin_pass, PASSWORD_BCRYPT, ['cost' => 12]);
$stmt = $pdo->prepare(
    "INSERT INTO admin_users (username, email, password_hash, full_name, role)
     VALUES (?, ?, ?, ?, 'super_admin')
     ON DUPLICATE KEY UPDATE
       password_hash = VALUES(password_hash),
       email         = VALUES(email),
       full_name     = VALUES(full_name)"
);
$stmt->execute([$admin_user, $admin_email, $hash, $admin_name]);
say("  ✓ Admin user created / updated", 'ok');

// ── Create directories ────────────────────────────────────────
say("→ Creating directories…", 'info');
$dirs = [
    __DIR__ . '/logs',
    __DIR__ . '/uploads',
    __DIR__ . '/uploads/documents',
];
foreach ($dirs as $dir) {
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
        say("  ✓ Created: {$dir}", 'ok');
    } else {
        say("  → Exists:  {$dir}", 'info');
    }
}

// Protect logs and uploads
file_put_contents(__DIR__ . '/logs/.htaccess',    "Require all denied\n");
file_put_contents(__DIR__ . '/uploads/.htaccess', "Require all denied\n");

// ── Write config file ─────────────────────────────────────────
say("→ Writing config/config.php…", 'info');
$config_content = <<<PHP
<?php
/**
 * GILMOR ENGINEERING — Configuration
 * Generated by setup.php on {date('Y-m-d H:i:s')}
 *
 * TO CHANGE SETTINGS: edit the values below or use environment variables.
 * Environment variables always take precedence.
 */

define('APP_ENV',     getenv('APP_ENV')     ?: 'production');
define('APP_VERSION', '2.0.0');

// Database
define('DB_HOST', getenv('DB_HOST') ?: '{$db_host}');
define('DB_PORT', getenv('DB_PORT') ?: '{$db_port}');
define('DB_NAME', getenv('DB_NAME') ?: '{$db_name}');
define('DB_USER', getenv('DB_USER') ?: '{$db_user}');
define('DB_PASS', getenv('DB_PASS') ?: '{$db_pass}');

// Email
define('MAIL_FROM',      'noreply@gilmornig.com');
define('MAIL_FROM_NAME', 'Gilmor Engineering Nigeria');
define('MAIL_ADMIN',     getenv('MAIL_ADMIN') ?: '{$mail_admin}');

// Rate limits (requests per IP per hour)
define('RATE_BOOKING',  5);
define('RATE_ESTIMATE', 30);
define('RATE_INQUIRY',  10);

// Paths
define('ROOT_PATH',   dirname(__DIR__));
define('LOG_PATH',    ROOT_PATH . '/logs');
define('UPLOAD_PATH', ROOT_PATH . '/uploads/documents');

// Error handling
if (APP_ENV === 'development') {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
} else {
    error_reporting(0);
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    ini_set('error_log', LOG_PATH . '/errors.log');
}

// ================================================================
//  DATABASE — PDO Singleton
// ================================================================
class DB {
    private static ?\PDO \$pdo = null;

    public static function conn(): \PDO {
        if (self::\$pdo === null) {
            \$dsn = 'mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4';
            try {
                self::\$pdo = new \PDO(\$dsn, DB_USER, DB_PASS, [
                    \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                    \PDO::ATTR_EMULATE_PREPARES   => false,
                    \PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4',
                ]);
            } catch (\PDOException \$e) {
                error_log('DB Error: ' . \$e->getMessage());
                http_response_code(503);
                header('Content-Type: application/json');
                echo json_encode(['success'=>false,'message'=>'Service temporarily unavailable.']);
                exit;
            }
        }
        return self::\$pdo;
    }

    public static function run(string \$sql, array \$p = []): \PDOStatement {
        \$s = self::conn()->prepare(\$sql); \$s->execute(\$p); return \$s;
    }
    public static function all(string \$sql, array \$p = []): array {
        return self::run(\$sql, \$p)->fetchAll();
    }
    public static function one(string \$sql, array \$p = []): ?array {
        \$r = self::run(\$sql, \$p)->fetch(); return \$r ?: null;
    }
    public static function val(string \$sql, array \$p = []): mixed {
        return self::run(\$sql, \$p)->fetchColumn();
    }
    public static function insert(string \$sql, array \$p = []): int {
        self::run(\$sql, \$p); return (int)self::conn()->lastInsertId();
    }
    public static function begin(): void    { self::conn()->beginTransaction(); }
    public static function commit(): void   { self::conn()->commit(); }
    public static function rollback(): void { self::conn()->rollBack(); }
}
PHP;

// Replace the date placeholder
$config_content = str_replace('{date(\'Y-m-d H:i:s\')}', date('Y-m-d H:i:s'), $config_content);
file_put_contents(__DIR__ . '/config/config.php', $config_content);
say("  ✓ config.php written", 'ok');

// ── Done ──────────────────────────────────────────────────────
say("\n╔══════════════════════════════════════════════════════╗", 'ok');
say("║  ✓  Setup Complete!                                  ║", 'ok');
say("╠══════════════════════════════════════════════════════╣", 'ok');
say("║                                                      ║", 'ok');
say("║  Admin URL:  https://yourdomain.com/admin/           ║", 'ok');
say("║  Username:   {$admin_user}                           ║", 'ok');
say("║  Password:   (the password you just entered)         ║", 'ok');
say("║                                                      ║", 'ok');
say("║  Next steps:                                         ║", 'ok');
say("║  1. Upload all files to your server                  ║", 'ok');
say("║  2. Update MAIL_ADMIN in config/config.php           ║", 'ok');
say("║  3. Configure SMTP if using PHPMailer                ║", 'ok');
say("║  4. Set API_BASE in gilmor-engineering.html          ║", 'ok');
say("║  5. Delete this setup.php file from the server!      ║", 'ok');
say("║                                                      ║", 'ok');
say("╚══════════════════════════════════════════════════════╝\n", 'ok');
