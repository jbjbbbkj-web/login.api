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

// قراءة البيانات سواء من JSON أو Form Data
$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput, true);
if (!is_array($data)) {
    $data = $_POST;
}

$loginId  = trim($data['email'] ?? $data['account_number'] ?? $data['login'] ?? '');
$password = $data['password'] ?? '';

if ($loginId === '' || $password === '') {
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'message' => 'الرجاء إدخال البريد الإلكتروني (أو رقم الحساب) وكلمة المرور.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    // السماح بتسجيل الدخول عبر البريد الإلكتروني أو رقم الحساب
    $stmt = $pdo->prepare("
        SELECT id, account_number, full_name, email, password_hash, created_at
        FROM users
        WHERE email = :email OR account_number = :account_number
        LIMIT 1
    ");
    $stmt->execute([
        ':email'          => strtolower($loginId),
        ':account_number' => $loginId,
    ]);

    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        http_response_code(401);
        echo json_encode([
            'status' => 'error',
            'message' => 'بيانات الدخول غير صحيحة.'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // إزالة هاش كلمة المرور من الرد
    unset($user['password_hash']);

    echo json_encode([
        'status'  => 'success',
        'message' => 'تم تسجيل الدخول بنجاح.',
        'user'    => $user
    ], JSON_UNESCAPED_UNICODE);

} catch (PDOException $e) {
    error_log("login.php error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'حدث خطأ أثناء تسجيل الدخول.'
    ], JSON_UNESCAPED_UNICODE);
}
