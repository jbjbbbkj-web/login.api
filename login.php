<?php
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
    echo json_encode(['status' => 'error', 'message' => 'Method Not Allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once __DIR__ . '/db.php';

$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput, true);
if (!is_array($data)) {
    $data = $_POST;
}

$loginId  = trim($data['username'] ?? $data['account_number'] ?? $data['email'] ?? $data['login'] ?? '');
$password = $data['password'] ?? $data['pass'] ?? '';

if ($loginId === '' || $password === '') {
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'message' => 'الرجاء إدخال اسم المستخدم (أو رقم الحساب) وكلمة المرور.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT id, account_number, full_name, email, password_hash, created_at
        FROM users
        WHERE LOWER(full_name) = LOWER(:login_id)
           OR account_number = :login_id
           OR LOWER(email) = LOWER(:login_id)
        LIMIT 1
    ");
    $stmt->execute([':login_id' => $loginId]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        http_response_code(401);
        echo json_encode([
            'status' => 'error',
            'message' => 'بيانات الدخول غير صحيحة.'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    unset($user['password_hash']);

    echo json_encode([
        'status'         => 'success',
        'message'        => 'تم تسجيل الدخول بنجاح.',
        'account_number' => $user['account_number'],
        'username'       => $user['full_name'],
        'user'           => $user
    ], JSON_UNESCAPED_UNICODE);

} catch (PDOException $e) {
    error_log("login.php error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'حدث خطأ أثناء تسجيل الدخول.'
    ], JSON_UNESCAPED_UNICODE);
}
