<?php
/**
 * GILMOR ENGINEERING — Central Configuration
 * config/config.php
 *
 * Set values here OR use environment variables (recommended for production).
 * Environment variables always take precedence.
 */

// ── Environment ───────────────────────────────────────────────
define('APP_ENV',     getenv('APP_ENV')     ?: 'production');  // 'development' | 'production'
define('APP_VERSION', '2.0.0');

// ── Database ──────────────────────────────────────────────────
define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_PORT', getenv('DB_PORT') ?: '3306');
define('DB_NAME', getenv('DB_NAME') ?: 'gilmor_mis');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') ?: '');

// ── Email ─────────────────────────────────────────────────────
define('MAIL_FROM',      'noreply@gilmornig.com');
define('MAIL_FROM_NAME', 'Gilmor Engineering Nigeria');
define('MAIL_ADMIN',     getenv('MAIL_ADMIN') ?: 'admin@gilmornig.com');

// ── Rate limiting (per IP per hour) ──────────────────────────
define('RATE_BOOKING',  5);
define('RATE_ESTIMATE', 30);
define('RATE_INQUIRY',  10);

// ── Paths ─────────────────────────────────────────────────────
define('ROOT_PATH',   dirname(__DIR__));
define('LOG_PATH',    ROOT_PATH . '/logs');
define('UPLOAD_PATH', ROOT_PATH . '/uploads/documents');

// ── PHP error handling ────────────────────────────────────────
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
//  DATABASE — PDO Singleton with prepared-statement helpers
// ================================================================
class DB
{
    private static ?PDO $pdo = null;

    public static function conn(): PDO
    {
        if (self::$pdo === null) {
            $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT
                 . ';dbname=' . DB_NAME . ';charset=utf8mb4';
            try {
                self::$pdo = new PDO($dsn, DB_USER, DB_PASS, [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                    PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4",
                ]);
            } catch (PDOException $e) {
                error_log('DB connection failed: ' . $e->getMessage());
                self::respond(503, false, 'Service temporarily unavailable. Please try again later.');
            }
        }
        return self::$pdo;
    }

    public static function run(string $sql, array $p = []): PDOStatement
    {
        $s = self::conn()->prepare($sql);
        $s->execute($p);
        return $s;
    }

    public static function all(string $sql, array $p = []): array
    {
        return self::run($sql, $p)->fetchAll();
    }

    public static function one(string $sql, array $p = []): ?array
    {
        $r = self::run($sql, $p)->fetch();
        return $r ?: null;
    }

    public static function val(string $sql, array $p = []): mixed
    {
        return self::run($sql, $p)->fetchColumn();
    }

    public static function insert(string $sql, array $p = []): int
    {
        self::run($sql, $p);
        return (int) self::conn()->lastInsertId();
    }

    public static function begin(): void   { self::conn()->beginTransaction(); }
    public static function commit(): void  { self::conn()->commit(); }
    public static function rollback(): void{ self::conn()->rollBack(); }

    /** Send JSON and exit */
    public static function respond(int $code, bool $ok, string $msg, array $data = []): never
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => $ok, 'message' => $msg, 'data' => $data]);
        exit;
    }
}
