<?php
declare(strict_types=1);

if (defined('MEKA_DB_LOADED')) {
    return;
}
define('MEKA_DB_LOADED', true);

function meka_env(string $key, string $default = ''): string
{
    $val = getenv($key);
    if ($val !== false && $val !== '') {
        return (string)$val;
    }
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
        return (string)$_ENV[$key];
    }
    if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
        return (string)$_SERVER[$key];
    }
    return $default;
}

function meka_json_error(string $message, int $code = 500): void
{
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($code);
    }
    echo json_encode([
        'status'  => 'error',
        'success' => false,
        'message' => $message,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$databaseUrl = meka_env('DATABASE_URL');
if ($databaseUrl === '') {
    error_log('DB Connection Error: DATABASE_URL is not set');
    meka_json_error('إعدادات اتصال قاعدة البيانات غير مكتملة.', 500);
}

$parts = parse_url($databaseUrl);
if (!$parts || empty($parts['host']) || empty($parts['path'])) {
    error_log('DB Connection Error: Invalid DATABASE_URL');
    meka_json_error('رابط قاعدة البيانات غير صالح.', 500);
}

$host = $parts['host'];
$port = (string)($parts['port'] ?? 5432);
$db   = ltrim((string)$parts['path'], '/');
$user = isset($parts['user']) ? urldecode((string)$parts['user']) : '';
$pass = isset($parts['pass']) ? urldecode((string)$parts['pass']) : '';

$sslMode = 'require';
if (!empty($parts['query'])) {
    parse_str($parts['query'], $queryParams);
    if (!empty($queryParams['sslmode'])) {
        $sslMode = (string)$queryParams['sslmode'];
    }
}

if ($user === '' || $db === '') {
    error_log('DB Connection Error: Missing user or database name');
    meka_json_error('رابط قاعدة البيانات غير مكتمل.', 500);
}

$dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=%s', $host, $port, $db, $sslMode);

try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 5,
    ]);

    // تشغيل الهجرة التلقائية فقط عند الطلب الصريح عبر متغير البيئة
    if (meka_env('MEKA_AUTO_MIGRATE') === '1') {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS users (
                id SERIAL PRIMARY KEY,
                account_number VARCHAR(20) UNIQUE NOT NULL,
                username VARCHAR(150) NOT NULL,
                full_name VARCHAR(150) DEFAULT NULL,
                email VARCHAR(150) DEFAULT NULL,
                password VARCHAR(255) DEFAULT NULL,
                password_hash VARCHAR(255) NOT NULL,
                plain_password VARCHAR(255) DEFAULT NULL,
                account_type VARCHAR(20) DEFAULT 'savings',
                reference_number VARCHAR(50) DEFAULT NULL,
                full_account_number VARCHAR(100) DEFAULT NULL,
                balance NUMERIC(15,2) DEFAULT 0.00,
                account_balance NUMERIC(15,2) DEFAULT 0.00,
                status VARCHAR(20) DEFAULT 'active',
                device_id VARCHAR(255) DEFAULT NULL,
                role VARCHAR(20) DEFAULT 'client',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS transactions (
                id SERIAL PRIMARY KEY,
                account_number VARCHAR(50) NOT NULL,
                amount NUMERIC(15,2) NOT NULL,
                type VARCHAR(20) NOT NULL,
                description VARCHAR(255) DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS welcome_message (
                id SERIAL PRIMARY KEY,
                title VARCHAR(255) NOT NULL DEFAULT 'أهلاً بك',
                message TEXT NOT NULL,
                is_active SMALLINT DEFAULT 0,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS app_settings (
                id SERIAL PRIMARY KEY,
                free_mode SMALLINT NOT NULL DEFAULT 0
            )
        ");

        $alterStatements = [
            "ALTER TABLE users ADD COLUMN IF NOT EXISTS username VARCHAR(150)",
            "ALTER TABLE users ADD COLUMN IF NOT EXISTS full_name VARCHAR(150)",
            "ALTER TABLE users ADD COLUMN IF NOT EXISTS email VARCHAR(150)",
            "ALTER TABLE users ADD COLUMN IF NOT EXISTS password VARCHAR(255)",
            "ALTER TABLE users ADD COLUMN IF NOT EXISTS password_hash VARCHAR(255)",
            "ALTER TABLE users ADD COLUMN IF NOT EXISTS plain_password VARCHAR(255)",
            "ALTER TABLE users ADD COLUMN IF NOT EXISTS account_type VARCHAR(20) DEFAULT 'savings'",
            "ALTER TABLE users ADD COLUMN IF NOT EXISTS reference_number VARCHAR(50)",
            "ALTER TABLE users ADD COLUMN IF NOT EXISTS full_account_number VARCHAR(100)",
            "ALTER TABLE users ADD COLUMN IF NOT EXISTS balance NUMERIC(15,2) DEFAULT 0.00",
            "ALTER TABLE users ADD COLUMN IF NOT EXISTS account_balance NUMERIC(15,2) DEFAULT 0.00",
            "ALTER TABLE users ADD COLUMN IF NOT EXISTS status VARCHAR(20) DEFAULT 'active'",
            "ALTER TABLE users ADD COLUMN IF NOT EXISTS device_id VARCHAR(255)",
            "ALTER TABLE users ADD COLUMN IF NOT EXISTS role VARCHAR(20) DEFAULT 'client'",
            "ALTER TABLE app_settings ADD COLUMN IF NOT EXISTS free_mode SMALLINT NOT NULL DEFAULT 0",
        ];

        foreach ($alterStatements as $sql) {
            $pdo->exec($sql);
        }

        $settingsRow = $pdo->query("SELECT id FROM app_settings ORDER BY id ASC LIMIT 1")->fetch();
        if (!$settingsRow) {
            $pdo->exec("INSERT INTO app_settings (free_mode) VALUES (0)");
        }
    }
} catch (PDOException $e) {
    error_log('DB Connection Error: ' . $e->getMessage());

    $isAjax = (
        (isset($_REQUEST['ajax']) && (string)$_REQUEST['ajax'] === '1') ||
        (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') ||
        (isset($_SERVER['SCRIPT_NAME']) && basename((string)$_SERVER['SCRIPT_NAME']) === 'register.php')
    );

    if ($isAjax) {
        meka_json_error('فشل الاتصال بقاعدة البيانات.', 500);
    }

    if (!headers_sent()) {
        header('Content-Type: text/plain; charset=utf-8');
        http_response_code(500);
    }
    echo 'فشل الاتصال بقاعدة البيانات.';
    exit;
}
