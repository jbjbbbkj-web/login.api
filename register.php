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
    echo json_encode(['status' => 'error', 'message' => 'Method Not Allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!file_exists(__DIR__ . '/db.php')) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'db.php غير موجود'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once __DIR__ . '/db.php';

$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput, true);
if (!is_array($data)) {
    $data = $_POST;
}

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

try {
    // اكتشاف اسم عمود اسم المستخدم الموجود فعلياً في جدول users
    $colStmt = $pdo->query("
        SELECT column_name
        FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'users'
    ");
    $columns = $colStmt->fetchAll(PDO::FETCH_COLUMN);

    $nameColumn = in_array('username', $columns, true) ? 'username' : 'full_name';
    $passColumn = in_array('password_hash', $columns, true) ? 'password_hash' : 'password';

    // التأكد من عدم تكرار اسم المستخدم
    $check = $pdo->prepare("SELECT id FROM users WHERE LOWER({$nameColumn}) = LOWER(:username) LIMIT 1");
    $check->execute([':username' => $username]);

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
        INSERT INTO users (account_number, {$nameColumn}, {$passColumn})
        VALUES (:account_number, :username, :password_hash)
        RETURNING id, account_number, {$nameColumn} AS username
    ");

    $stmt->execute([
        ':account_number' => $accountNumber,
        ':username'       => $username,
        ':password_hash'  => $passwordHash,
    ]);

    $user = $stmt->fetch();

    http_response_code(201);
    echo json_encode([
        'status'         => 'success',
        'message'        => 'تم إنشاء الحساب بنجاح.',
        'account_number' => $user['account_number'],
        'username'       => $user['username'],
        'user'           => $user
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    error_log("register.php error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'message' => 'حدث خطأ أثناء إنشاء الحساب.',
        'debug'   => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
}
