<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'Method not allowed. Use POST.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function connectPostgres(): PDO
{
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    $databaseUrl = getenv('DATABASE_URL') ?: ($_ENV['DATABASE_URL'] ?? '');
    if ($databaseUrl !== '') {
        $parts = parse_url($databaseUrl);
        if ($parts !== false && !empty($parts['host'])) {
            $host = $parts['host'];
            $port = $parts['port'] ?? 5432;
            $dbName = ltrim($parts['path'] ?? 'maxpro_g8b4', '/');
            $user = $parts['user'] ?? '';
            $pass = $parts['pass'] ?? '';
            $sslmode = 'require';

            if (!empty($parts['query'])) {
                parse_str($parts['query'], $queryParams);
                if (!empty($queryParams['sslmode'])) {
                    $sslmode = (string)$queryParams['sslmode'];
                }
            }

            $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=%s', $host, $port, $dbName, $sslmode);
            return new PDO($dsn, $user, $pass, $options);
        }
    }

    $host = getenv('DB_HOST') ?: ($_ENV['DB_HOST'] ?? '');
    $port = getenv('DB_PORT') ?: ($_ENV['DB_PORT'] ?? '5432');
    $dbName = getenv('DB_NAME') ?: ($_ENV['DB_NAME'] ?? 'maxpro_g8b4');
    $user = getenv('DB_USER') ?: ($_ENV['DB_USER'] ?? '');
    $pass = getenv('DB_PASS') ?: ($_ENV['DB_PASS'] ?? '');
    $sslmode = getenv('DB_SSLMODE') ?: ($_ENV['DB_SSLMODE'] ?? 'require');

    if ($host === '' || $user === '') {
        throw new RuntimeException('Database environment variables are missing.');
    }

    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=%s', $host, $port, $dbName, $sslmode);
    return new PDO($dsn, $user, $pass, $options);
}

function ensureUsersTable(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS users (
            id SERIAL PRIMARY KEY,
            username VARCHAR(50) UNIQUE NOT NULL,
            password_hash TEXT NOT NULL,
            account_number VARCHAR(7) UNIQUE NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )'
    );
}

$rawBody = file_get_contents('php://input') ?: '';
$input = json_decode($rawBody, true);
if (!is_array($input)) {
    $input = $_POST;
}

$username = trim((string)($input['username'] ?? ''));
$password = (string)($input['password'] ?? '');

if ($username === '' || $password === '') {
    respond(400, [
        'success' => false,
        'error' => 'اسم المستخدم وكلمة المرور مطلوبان.'
    ]);
}

if (mb_strlen($username) < 3 || mb_strlen($username) > 50) {
    respond(400, [
        'success' => false,
        'error' => 'اسم المستخدم يجب أن يكون بين 3 و50 حرفاً.'
    ]);
}

if (mb_strlen($password) < 4) {
    respond(400, [
        'success' => false,
        'error' => 'كلمة المرور يجب أن تكون 4 أحرف على الأقل.'
    ]);
}

try {
    $pdo = connectPostgres();
    ensureUsersTable($pdo);

    $checkUser = $pdo->prepare('SELECT id FROM users WHERE username = :username LIMIT 1');
    $checkUser->execute([':username' => $username]);
    if ($checkUser->fetch()) {
        respond(409, [
            'success' => false,
            'error' => 'اسم المستخدم مستخدم مسبقاً.'
        ]);
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    $accountNumber = '';
    $created = false;

    $checkAcc = $pdo->prepare('SELECT id FROM users WHERE account_number = :acc LIMIT 1');
    $insertStmt = $pdo->prepare(
        'INSERT INTO users (username, password_hash, account_number)
         VALUES (:username, :password_hash, :account_number)
         RETURNING id, username, account_number'
    );

    for ($attempt = 0; $attempt < 15; $attempt++) {
        $candidate = (string)random_int(1000000, 9999999);
        $checkAcc->execute([':acc' => $candidate]);
        if ($checkAcc->fetch()) {
            continue;
        }

        try {
            $insertStmt->execute([
                ':username' => $username,
                ':password_hash' => $passwordHash,
                ':account_number' => $candidate,
            ]);
            $row = $insertStmt->fetch();
            if ($row) {
                $accountNumber = (string)$row['account_number'];
                $created = true;
                break;
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23505') {
                continue;
            }
            throw $e;
        }
    }

    if (!$created) {
        respond(500, [
            'success' => false,
            'error' => 'تعذر توليد رقم حساب فريد، حاول مرة أخرى.'
        ]);
    }

    respond(201, [
        'success' => true,
        'message' => 'تم إنشاء الحساب بنجاح.',
        'username' => $username,
        'account_number' => $accountNumber
    ]);
} catch (Throwable $e) {
    error_log('register.php error: ' . $e->getMessage());
    respond(500, [
        'success' => false,
        'error' => 'حدث خطأ في الخادم أثناء إنشاء الحساب.'
    ]);
}
