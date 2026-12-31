<?php
declare(strict_types=1);

if (defined('MEKA_PANEL_DB_LOADED')) {
    return;
}
define('MEKA_PANEL_DB_LOADED', true);

if (file_exists(__DIR__ . '/db.php')) {
    require_once __DIR__ . '/db.php';
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    $envUrl = getenv('DATABASE_URL') ?: ($_ENV['DATABASE_URL'] ?? ($_SERVER['DATABASE_URL'] ?? ''));
    $databaseUrl = $envUrl !== ''
        ? (string)$envUrl
        : 'postgresql://maxpro_g8b4_user:ummP8XFFU2rDq2dI6GKg8wasssHJSAGv@dpg-dcqvceg8v5cc73ahjfeg-a/maxpro_g8b4';

    $parts = parse_url($databaseUrl);
    if (!$parts || empty($parts['host']) || empty($parts['path'])) {
        throw new RuntimeException('رابط قاعدة البيانات غير صالح.');
    }

    $host = $parts['host'];
    $port = (string)($parts['port'] ?? 5432);
    $db   = ltrim((string)$parts['path'], '/');
    $user = isset($parts['user']) ? urldecode((string)$parts['user']) : '';
    $pass = isset($parts['pass']) ? urldecode((string)$parts['pass']) : '';

    $sslMode = 'require';
    if (!empty($parts['query'])) {
        parse_str($parts['query'], $q);
        if (!empty($q['sslmode'])) {
            $sslMode = (string)$q['sslmode'];
        }
    }

    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=%s', $host, $port, $db, $sslMode);
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
}
