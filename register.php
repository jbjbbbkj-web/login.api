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

function getUsersColumns(PDO $pdo): array
{
    $colStmt = $pdo->query("
        SELECT column_name
        FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'users'
    ");
    return $colStmt->fetchAll(PDO::FETCH_COLUMN);
}

function detectBalanceColumn(array $columns): ?string
{
    if (in_array('balance', $columns, true)) {
        return 'balance';
    }
    if (in_array('account_balance', $columns, true)) {
        return 'account_balance';
    }
    return null;
}

function recordTransaction(PDO $pdo, string $accountNumber, float $amount, string $type, string $description): void
{
    if ($pdo->query("SELECT to_regclass('public.transactions')")->fetchColumn()) {
        $tx = $pdo->prepare("
            INSERT INTO transactions (account_number, amount, type, description)
            VALUES (:acc, :amount, :type, :desc)
        ");
        $tx->execute([
            ':acc'    => $accountNumber,
            ':amount' => $amount,
            ':type'   => $type,
            ':desc'   => $description,
        ]);
    }
}

$rawInput = file_get_contents('php://input');
$data = json_decode((string)$rawInput, true);
if (!is_array($data)) {
    $data = $_POST;
}

$action = strtolower(trim((string)($data['action'] ?? 'register')));
if (!in_array($action, ['register', 'deposit', 'withdraw'], true)) {
    $action = 'register';
}

try {
    $columns = getUsersColumns($pdo);
    $balanceCol = detectBalanceColumn($columns);

    if ($action === 'deposit' || $action === 'withdraw') {
        $accountNumber = trim((string)($data['account_number'] ?? ''));
        $amountRaw = $data['amount'] ?? null;
        $note = trim((string)($data['note'] ?? ''));

        if ($accountNumber === '' || !is_numeric($amountRaw) || (float)$amountRaw <= 0) {
            http_response_code(400);
            echo json_encode([
                'status'  => 'error',
                'success' => false,
                'message' => 'أدخل رقم الحساب ومبلغاً صحيحاً أكبر من صفر.'
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($balanceCol === null) {
            http_response_code(500);
            echo json_encode([
                'status'  => 'error',
                'success' => false,
                'message' => 'عمود الرصيد غير موجود في جدول users.'
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $amount = round((float)$amountRaw, 2);

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT id, account_number, {$balanceCol} AS balance" .
            (in_array('status', $columns, true) ? ", status" : "") . "
            FROM users
            WHERE account_number = :acc
            FOR UPDATE
        ");
        $stmt->execute([':acc' => $accountNumber]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            $pdo->rollBack();
            http_response_code(404);
            echo json_encode([
                'status'  => 'error',
                'success' => false,
                'message' => 'رقم الحساب غير موجود.'
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (isset($user['status']) && in_array((string)$user['status'], ['blocked', 'banned'], true)) {
            $pdo->rollBack();
            http_response_code(403);
            echo json_encode([
                'status'  => 'error',
                'success' => false,
                'message' => 'هذا الحساب محظور ولا يمكن تنفيذ عمليات عليه.'
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $currentBalance = (float)$user['balance'];

        if ($action === 'withdraw' && $currentBalance < $amount) {
            $pdo->rollBack();
            http_response_code(400);
            echo json_encode([
                'status'  => 'error',
                'success' => false,
                'message' => 'الرصيد غير كافٍ لإتمام السحب.'
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $newBalance = $action === 'deposit'
            ? round($currentBalance + $amount, 2)
            : round($currentBalance - $amount, 2);

        $update = $pdo->prepare("
            UPDATE users
            SET {$balanceCol} = :balance
            WHERE id = :id
        ");
        $update->execute([
            ':balance' => $newBalance,
            ':id'      => $user['id'],
        ]);

        $txType = $action === 'deposit' ? 'deposit' : 'withdraw';
        $defaultDesc = $action === 'deposit' ? 'شحن رصيد من الواجهة' : 'سحب رصيد من الواجهة';
        recordTransaction($pdo, (string)$user['account_number'], $amount, $txType, $note !== '' ? $note : $defaultDesc);

        $pdo->commit();

        echo json_encode([
            'status'         => 'success',
            'success'        => true,
            'action'         => $action,
            'message'        => $action === 'deposit' ? 'تم شحن الرصيد بنجاح.' : 'تم سحب الرصيد بنجاح.',
            'account_number' => (string)$user['account_number'],
            'amount'         => $amount,
            'balance'        => $newBalance,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // --- إنشاء حساب جديد (register) ---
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

    $pdo->beginTransaction();

    $sql = sprintf(
        "INSERT INTO users (%s) VALUES (%s) RETURNING id, account_number, %s AS username",
        implode(', ', $insertCols),
        implode(', ', $placeholders),
        $nameColumn
    );

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    recordTransaction($pdo, (string)$user['account_number'], $initialBalance, 'deposit', 'رصيد افتتاحي عند إنشاء الحساب');

    $pdo->commit();

    http_response_code(201);
    echo json_encode([
        'status'         => 'success',
        'success'        => true,
        'action'         => 'register',
        'message'        => 'تم إنشاء الحساب بنجاح.',
        'account_number' => $user['account_number'],
        'username'       => $user['username'],
        'balance'        => $initialBalance,
        'account_type'   => $accountType,
        'status_user'    => $newStatus,
        'user'           => $user
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("register.php error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'success' => false,
        'message' => 'حدث خطأ أثناء تنفيذ العملية.',
        'debug'   => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
