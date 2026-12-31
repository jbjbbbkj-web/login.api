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

// استقبال اسم المستخدم بأي اسم حقل محتمل من صفحة HTML أو التطبيق
$username = trim($data['username'] ?? $data['user'] ?? $data['name'] ?? $data['full_name'] ?? '');
$password = $data['password'] ?? $data['pass'] ?? '';

if ($username === '' || $password === '') {
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'message' => 'الرجاء إدخال اسم المستخدم وكلمة المرور.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (strlen($password) < 4) {
    http_response_code(400);
    echo json_encode([
        'status' => 'error',
        'message' => 'كلمة المرور يجب أن تكون 4 أحرف على الأقل.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// توليد معرف فريد تلقائياً لحقل email حتى لا يحدث تعارض مع بنية الجدول
$email = strtolower(preg_replace('/[^a-zA-Z0-9._-]/', '', $username)) . '@app.local';

try {
    // التأكد من عدم تكرار اسم المستخدم
    $check = $pdo->prepare("SELECT id FROM users WHERE LOWER(full_name) = LOWER(:username) OR email = :email LIMIT 1");
    $check->execute([':username' => $username, ':email' => $email]);

    if ($check->fetch()) {
        http_response_code(409);
        echo json_encode([
            'status' => 'error',
            'message' => 'اسم المستخدم مسجل مسبقاً، اختر اسماً آخر.'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // توليد رقم حساب فريد من 7 أرقام
    do {
        $accountNumber = (string) random_int(1000000, 9999999);
        $checkAcc = $pdo->prepare("SELECT id FROM users WHERE account_number = :acc LIMIT 1");
        $checkAcc->execute([':acc' => $accountNumber]);
    } while ($checkAcc->fetch());

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);

    $stmt = $pdo->prepare("
        INSERT INTO users (account_number, full_name, email, password_hash)
        VALUES (:account_number, :full_name, :email, :password_hash)
        RETURNING id, account_number, full_name, created_at
    ");

    $stmt->execute([
        ':account_number' => $accountNumber,
        ':full_name'      => $username,
        ':email'          => $email,
        ':password_hash'  => $passwordHash,
    ]);

    $user = $stmt->fetch();

    http_response_code(201);
    echo json_encode([
        'status'         => 'success',
        'message'        => 'تم إنشاء الحساب بنجاح.',
        'account_number' => $user['account_number'],
        'username'       => $user['full_name'],
        'user'           => $user
    ], JSON_UNESCAPED_UNICODE);

} catch (PDOException $e) {
    error_log("register.php error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'حدث خطأ أثناء إنشاء الحساب.'
    ], JSON_UNESCAPED_UNICODE);
}
