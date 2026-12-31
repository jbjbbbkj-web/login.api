<?php
// قراءة رابط قاعدة البيانات من Environment Variables في Render
$databaseUrl = getenv('DATABASE_URL');

// رابط احتياطي مباشر في حال لم يتم قراءة المتغير من البيئة
if (!$databaseUrl) {
    $databaseUrl = 'postgresql://maxpro_g8b4_user:ummP8XFFU2rDq2dI6GKg8wasssHJSAGv@dpg-dcqvceg8v5cc73ahjfeg-a/maxpro_g8b4';
}

$parts = parse_url($databaseUrl);

if (!$parts || empty($parts['host']) || empty($parts['user']) || empty($parts['path'])) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'status' => 'error',
        'message' => 'رابط قاعدة البيانات غير صالح.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$host = $parts['host'];
$port = $parts['port'] ?? 5432;
$db   = ltrim($parts['path'], '/');
$user = $parts['user'];
$pass = $parts['pass'] ?? '';

$dsn = "pgsql:host=$host;port=$port;dbname=$db;sslmode=require";

try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    // إنشاء جدول المستخدمين تلقائياً إذا لم يكن موجوداً
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id SERIAL PRIMARY KEY,
            account_number VARCHAR(7) UNIQUE NOT NULL,
            full_name VARCHAR(150) NOT NULL,
            email VARCHAR(150) UNIQUE NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
} catch (PDOException $e) {
    error_log("DB Connection Error: " . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'status' => 'error',
        'message' => 'فشل الاتصال بقاعدة البيانات.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
