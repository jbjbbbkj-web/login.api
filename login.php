<?php
ini_set('display_errors', '0');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'status'  => 'error',
        'stage'   => 'method',
        'message' => 'Method Not Allowed'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!file_exists(__DIR__ . '/db.php')) {
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'stage'   => 'database',
        'message' => 'ملف db.php غير موجود.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once __DIR__ . '/db.php';

$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput, true);
if (!is_array($data)) {
    $data = $_POST;
}

$accountNumber = trim(
    $data['account_number']
    ?? $data['identifier']
    ?? $data['username']
    ?? $data['user']
    ?? ''
);
$password  = (string) ($data['password'] ?? $data['pass'] ?? '');
$deviceId  = trim((string) ($data['device_id'] ?? $data['device'] ?? $_SERVER['HTTP_X_DEVICE_ID'] ?? ''));

// 1) التحقق من إدخال رقم الحساب وكلمة المرور المطلوبة
if ($accountNumber === '' || $password === '') {
    http_response_code(400);
    echo json_encode([
        'status'  => 'error',
        'stage'   => 'validation',
        'message' => 'رقم الحساب وكلمة المرور مطلوبان.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    // اكتشاف الأعمدة الفعلية في جدول users لتفادي أي خطأ مع الأعمدة الناقصة
    $colStmt = $pdo->query("
        SELECT column_name
        FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'users'
    ");
    $columns = $colStmt->fetchAll(PDO::FETCH_COLUMN);

    $nameColumn = in_array('username', $columns, true) ? 'username' : 'full_name';
    $passColumn = in_array('password_hash', $columns, true) ? 'password_hash' : 'password';

    $hasBanned     = in_array('is_banned', $columns, true);
    $hasBanReason  = in_array('ban_reason', $columns, true);
    $hasDeviceId   = in_array('device_id', $columns, true);

    $selectFields = [
        'id',
        'account_number',
        "{$nameColumn} AS username",
        "{$passColumn} AS stored_password",
        $hasBanned ? 'is_banned' : 'false AS is_banned',
        $hasBanReason ? 'ban_reason' : 'NULL AS ban_reason',
        $hasDeviceId ? 'device_id' : 'NULL AS device_id',
    ];

    $isAccountNumber = (bool) preg_match('/^\d{7}$/', $accountNumber);
    $whereSql = $isAccountNumber
        ? 'account_number = :identifier'
        : "LOWER({$nameColumn}) = LOWER(:identifier)";

    $stmt = $pdo->prepare(
        'SELECT ' . implode(', ', $selectFields) . " FROM users WHERE {$whereSql} LIMIT 1"
    );
    $stmt->execute([':identifier' => $accountNumber]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    // 2) التحقق من الحساب
    if (!$user) {
        http_response_code(404);
        echo json_encode([
            'status'  => 'error',
            'stage'   => 'account_check',
            'message' => 'فشل التحقق من الحساب: الحساب غير موجود.'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 3) التحقق من كلمة المرور
    $storedPass = (string) ($user['stored_password'] ?? '');
    $passwordOk = password_verify($password, $storedPass)
        || (hash_equals($storedPass, $password) && $storedPass !== '');

    if (!$passwordOk) {
        http_response_code(401);
        echo json_encode([
            'status'  => 'error',
            'stage'   => 'password_check',
            'message' => 'فشل التحقق من كلمة المرور: كلمة المرور غير صحيحة.'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ترقية التجزئة تلقائياً إذا لزم الأمر
    if (password_get_info($storedPass)['algo'] === null || password_needs_rehash($storedPass, PASSWORD_DEFAULT)) {
        $newHash = password_hash($password, PASSWORD_DEFAULT);
        $upd = $pdo->prepare("UPDATE users SET {$passColumn} = :hash WHERE id = :id");
        $upd->execute([':hash' => $newHash, ':id' => $user['id']]);
    }

    // 4) التحقق من حظر الحساب
    $isBanned = filter_var($user['is_banned'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if ($isBanned) {
        $reason = trim((string) ($user['ban_reason'] ?? ''));
        http_response_code(403);
        echo json_encode([
            'status'  => 'error',
            'stage'   => 'ban_check',
            'message' => $reason !== ''
                ? "فشل التحقق من حظر الحساب: الحساب محظور ({$reason})."
                : 'فشل التحقق من حظر الحساب: الحساب محظور.'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 5) التحقق من ارتباط الجهاز
    $boundDevice = trim((string) ($user['device_id'] ?? ''));
    if ($hasDeviceId) {
        if ($boundDevice !== '' && $deviceId !== '' && !hash_equals($boundDevice, $deviceId)) {
            http_response_code(403);
            echo json_encode([
                'status'  => 'error',
                'stage'   => 'device_check',
                'message' => 'فشل التحقق من ارتباط الجهاز: الحساب مرتبط بجهاز آخر.'
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // ربط الجهاز تلقائياً عند أول دخول ناجح إذا لم يكن مرتبطاً بعد
        if ($boundDevice === '' && $deviceId !== '') {
            $bindStmt = $pdo->prepare('UPDATE users SET device_id = :device_id WHERE id = :id');
            $bindStmt->execute([
                ':device_id' => $deviceId,
                ':id'        => $user['id'],
            ]);
            $boundDevice = $deviceId;
        }
    }

    $token = bin2hex(random_bytes(24));

    http_response_code(200);
    echo json_encode([
        'status'  => 'success',
        'message' => 'تم التحقق من الحساب، كلمة المرور، حظر الحساب، وارتباط الجهاز بنجاح.',
        'checks'  => [
            'account' => 'passed',
            'password'=> 'passed',
            'ban'     => 'passed',
            'device'  => $hasDeviceId ? 'passed' : 'skipped_no_column',
        ],
        'token'   => $token,
        'user'    => [
            'id'             => (int) $user['id'],
            'account_number' => (string) $user['account_number'],
            'username'       => (string) $user['username'],
            'device_id'      => $boundDevice !== '' ? $boundDevice : null,
        ]
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    error_log('login.php error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'stage'   => 'server',
        'message' => 'حدث خطأ أثناء تسجيل الدخول.',
        'debug'   => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
}
