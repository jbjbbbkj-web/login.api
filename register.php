<?php
declare(strict_types=1);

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
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Method Not Allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!file_exists(__DIR__ . '/db.php')) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'db.php غير موجود'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once __DIR__ . '/db.php';

function generateReferenceNumber(string $accountNumber): string
{
    $prefixes = ['04001', '04530', '00331', '01001'];
    return $prefixes[array_rand($prefixes)] . $accountNumber . '0001';
}

$rawInput = file_get_contents('php://input');
$data = json_decode((string)$rawInput, true);
if (!is_array($data)) {
    $data = $_POST;
}

$username = trim((string)($data['username'] ?? $data['user'] ?? $data['name'] ?? $data['full_name'] ?? ''));
$password = (string)($data['password'] ?? $data['pass'] ?? '');
$accountType = trim((string)($data['account_type'] ?? 'savings'));
if (!in_array($accountType, ['savings', 'current', 'premium'], true)) {
    $accountType = 'savings';
}

if ($username === '' || $password === '') {
    http_response_code(400);
    echo json_encode([
        'status'  => 'error',
        'success' => false,
        'message' => 'الرجاء إدخال اسم المستخدم وكلمة المرور.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (mb_strlen($password) < 4) {
    http_response_code(400);
    echo json_encode([
        'status'  => 'error',
        'success' => false,
        'message' => 'كلمة المرور يجب أن تكون 4 أحرف على الأقل.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $colStmt = $pdo->query("
        SELECT column_name
        FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'users'
    ");
    $columns = $colStmt->fetchAll(PDO::FETCH_COLUMN);

    $nameColumn = in_array('username', $columns, true) ? 'username' : 'full_name';
    $passColumn = in_array('password_hash', $columns, true) ? 'password_hash' : 'password';

    $check = $pdo->prepare("SELECT id FROM users WHERE LOWER({$nameColumn}) = LOWER(:username) LIMIT 1");
    $check->execute([':username' => $username]);

    if ($check->fetch()) {
        http_response_code(409);
        echo json_encode([
            'status'  => 'error',
            'success' => false,
            'message' => 'اسم المستخدم مسجل مسبقاً، اختر اسماً آخر.'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    do {
        $accountNumber = (string) random_int(1000000, 9999999);
        $checkAcc = $pdo->prepare("SELECT id FROM users WHERE account_number = :acc LIMIT 1");
        $checkAcc->execute([':acc' => $accountNumber]);
    } while ($checkAcc->fetch());

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    $referenceNumber = generateReferenceNumber($accountNumber);
    $fullAccountNumber = $accountNumber . '0001';
    $initialBalance = 1000000000.00; // مليار

    $totalUsers = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
    $blockedUsers = 0;
    if (in_array('status', $columns, true)) {
        $blockedUsers = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE status IN ('blocked', 'banned')")->fetchColumn();
    }
    $newStatus = ($totalUsers > 0 && $blockedUsers === $totalUsers) ? 'banned' : 'active';

    $insertCols = ['account_number', $nameColumn, $passColumn];
    $params = [
        ':account_number' => $accountNumber,
        ':username'       => $username,
        ':password_hash'  => $passwordHash,
    ];

    $optionalMap = [
        'full_name'           => [':full_name', $username],
        'password'            => [':password', $passwordHash],
        'plain_password'      => [':plain_password', $password],
        'account_type'        => [':account_type', $accountType],
        'reference_number'    => [':reference_number', $referenceNumber],
        'full_account_number' => [':full_account_number', $fullAccountNumber],
        'balance'             => [':balance', $initialBalance],
        'account_balance'     => [':account_balance', $initialBalance],
        'status'              => [':status', $newStatus],
        'role'                => [':role', 'client'],
    ];

    foreach ($optionalMap as $col => [$placeholder, $val]) {
        if ($col === $nameColumn || $col === $passColumn) {
            continue;
        }
        if (in_array($col, $columns, true)) {
            $insertCols[] = $col;
            $params[$placeholder] = $val;
        }
    }

    $placeholders = array_map(
        fn($col) => $col === $nameColumn ? ':username' : ($col === $passColumn ? ':password_hash' : ':' . $col),
        $insertCols
    );

    $sql = sprintf(
        "INSERT INTO users (%s) VALUES (%s) RETURNING id, account_number, %s AS username",
        implode(', ', $insertCols),
        implode(', ', $placeholders),
        $nameColumn
    );

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $user = $stmt->fetch();

    if ($pdo->query("SELECT to_regclass('public.transactions')")->fetchColumn()) {
        $tx = $pdo->prepare("
            INSERT INTO transactions (account_number, amount, type, description)
            VALUES (:acc, :amount, :type, :desc)
        ");
        $tx->execute([
            ':acc'    => $user['account_number'],
            ':amount' => $initialBalance,
            ':type'   => 'deposit',
            ':desc'   => 'رصيد افتتاحي عند إنشاء الحساب',
        ]);
    }

    http_response_code(201);
    echo json_encode([
        'status'         => 'success',
        'success'        => true,
        'message'        => 'تم إنشاء الحساب بنجاح.',
        'account_number' => $user['account_number'],
        'username'       => $user['username'],
        'balance'        => $initialBalance,
        'account_type'   => $accountType,
        'status_user'    => $newStatus,
        'user'           => $user
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    error_log("register.php error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'success' => false,
        'message' => 'حدث خطأ أثناء إنشاء الحساب.',
        'debug'   => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
