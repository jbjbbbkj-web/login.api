<?php
declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

session_start();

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

const INITIAL_ACCOUNT_BALANCE = 5000000000.00;
const ADMIN_PANEL_PASSWORD = 'Meka#Pro@2026!Admin';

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

function detectDeviceColumns(array $columns): array
{
    $candidates = [
        'device_id',
        'device_token',
        'device_uuid',
        'device_hash',
        'bound_device',
        'device_name',
        'fcm_token',
    ];
    return array_values(array_intersect($candidates, $columns));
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

function ensureWelcomeMessageTable(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS welcome_message (
            id SERIAL PRIMARY KEY,
            title VARCHAR(255) NOT NULL DEFAULT 'أهلاً بك',
            message TEXT NOT NULL DEFAULT '',
            is_active SMALLINT NOT NULL DEFAULT 0,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        )
    ");
}

function ensurePendingRegistrationsTable(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS pending_registrations (
            id SERIAL PRIMARY KEY,
            username VARCHAR(100) UNIQUE NOT NULL,
            email VARCHAR(255) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            plain_password VARCHAR(255) NOT NULL,
            otp_code VARCHAR(6) NOT NULL,
            expires_at TIMESTAMP NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        )
    ");
}

function generateOtpCode(): string
{
    return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

function sendViaResend(string $toEmail, string $username, string $otp, string $apiKey, string $fromEmail): bool
{
    $payload = json_encode([
        'from'    => "دولة ماكس <{$fromEmail}>",
        'to'      => [$toEmail],
        'subject' => 'دولة ماكس انشاء حساب جديد',
        'text'    => "مرحباً {$username}\n\nرمز التحقق لتأكيد إنشاء الحساب هو: {$otp}\nصالح لمدة 10 دقائق.",
    ], JSON_UNESCAPED_UNICODE);

    $ch = curl_init('https://api.resend.com/emails');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_TIMEOUT        => 15,
    ]);

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($curlErr !== '' || $response === false) {
        error_log("Resend cURL error: " . $curlErr);
        return false;
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        error_log("Resend HTTP {$httpCode}: " . $response);
        return false;
    }
    return true;
}

function sendViaBrevo(string $toEmail, string $username, string $otp, string $apiKey, string $fromEmail): bool
{
    $payload = json_encode([
        'sender'      => ['name' => 'دولة ماكس', 'email' => $fromEmail],
        'to'          => [['email' => $toEmail, 'name' => $username]],
        'subject'     => 'دولة ماكس انشاء حساب جديد',
        'textContent' => "مرحباً {$username}\n\nرمز التحقق لتأكيد إنشاء الحساب هو: {$otp}\nصالح لمدة 10 دقائق.",
    ], JSON_UNESCAPED_UNICODE);

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'api-key: ' . $apiKey,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_TIMEOUT        => 15,
    ]);

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($curlErr !== '' || $response === false) {
        error_log("Brevo cURL error: " . $curlErr);
        return false;
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        error_log("Brevo HTTP {$httpCode}: " . $response);
        return false;
    }
    return true;
}

function sendOtpEmail(string $toEmail, string $username, string $otp): bool
{
    $resendKey = trim((string)(getenv('RESEND_API_KEY') ?: ''));
    $brevoKey  = trim((string)(getenv('BREVO_API_KEY') ?: ''));
    $fromEmail = trim((string)(getenv('MAIL_FROM') ?: ''));

    if ($resendKey !== '') {
        $sender = $fromEmail !== '' ? $fromEmail : 'onboarding@resend.dev';
        return sendViaResend($toEmail, $username, $otp, $resendKey, $sender);
    }

    if ($brevoKey !== '') {
        $sender = $fromEmail !== '' ? $fromEmail : 'no-reply@mekapro.local';
        return sendViaBrevo($toEmail, $username, $otp, $brevoKey, $sender);
    }

    $sender = $fromEmail !== '' ? $fromEmail : 'no-reply@mekapro.local';
    $subject = 'دولة ماكس انشاء حساب جديد';
    $body = "مرحباً {$username}\n\nرمز التحقق لتأكيد إنشاء الحساب هو: {$otp}\nصالح لمدة 10 دقائق.";
    $headers = "From: {$sender}\r\nContent-Type: text/plain; charset=UTF-8\r\n";
    return @mail($toEmail, $subject, $body, $headers);
}

function findUserByQuery(PDO $pdo, array $columns, string $query, string $nameColumn, ?string $balanceCol): ?array
{
    $deviceCols = detectDeviceColumns($columns);
    $selectCols = ['id', 'account_number', "{$nameColumn} AS username"];
    if ($balanceCol !== null) {
        $selectCols[] = "{$balanceCol} AS balance";
    }
    if (in_array('status', $columns, true)) {
        $selectCols[] = 'status';
    }
    if (in_array('plain_password', $columns, true)) {
        $selectCols[] = 'plain_password';
    }
    foreach ($deviceCols as $dc) {
        $selectCols[] = $dc;
    }

    $sql = "SELECT " . implode(', ', $selectCols) . "
            FROM users
            WHERE account_number = :exact OR LOWER({$nameColumn}) LIKE LOWER(:like)
            ORDER BY CASE WHEN account_number = :exact THEN 0 ELSE 1 END, id ASC
            LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':exact' => $query,
        ':like'  => '%' . $query . '%',
    ]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function requireAdminAuth(array $data): void
{
    if (!empty($_SESSION['meka_admin_auth']) && $_SESSION['meka_admin_auth'] === true) {
        return;
    }
    $pass = trim((string)($data['admin_password'] ?? ''));
    if ($pass !== '' && hash_equals(ADMIN_PANEL_PASSWORD, $pass)) {
        $_SESSION['meka_admin_auth'] = true;
        return;
    }
    http_response_code(401);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'كلمة مرور لوحة التحكم غير صحيحة.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawInput = file_get_contents('php://input');
$data = json_decode((string)$rawInput, true);
if (!is_array($data)) {
    $data = $_POST;
}

$allowedActions = [
    'register',
    'admin_create_user',
    'send_otp',
    'resend_otp',
    'verify_otp',
    'admin_login',
    'admin_logout',
    'admin_stats',
    'list_users',
    'delete_user',
    'deposit',
    'withdraw',
    'search',
    'ban',
    'unban',
    'unbind_device',
    'load_welcome_message',
    'update_welcome_message',
    'get_welcome_message',
];
$action = strtolower(trim((string)($data['action'] ?? 'send_otp')));
if (!in_array($action, $allowedActions, true)) {
    $action = 'send_otp';
}

try {
    ensurePendingRegistrationsTable($pdo);

    $columns = getUsersColumns($pdo);
    $balanceCol = detectBalanceColumn($columns);
    $nameColumn = in_array('username', $columns, true) ? 'username' : 'full_name';
    $passColumn = in_array('password_hash', $columns, true) ? 'password_hash' : 'password';
    $deviceCols = detectDeviceColumns($columns);

    if ($action === 'admin_login') {
        $pass = trim((string)($data['password'] ?? $data['admin_password'] ?? ''));
        if ($pass === '' || !hash_equals(ADMIN_PANEL_PASSWORD, $pass)) {
            http_response_code(401);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'كلمة مرور لوحة التحكم غير صحيحة.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $_SESSION['meka_admin_auth'] = true;
        echo json_encode(['status' => 'success', 'success' => true, 'message' => 'تم تسجيل الدخول.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'admin_logout') {
        unset($_SESSION['meka_admin_auth']);
        echo json_encode(['status' => 'success', 'success' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'admin_stats') {
        requireAdminAuth($data);
        $hasStatus = in_array('status', $columns, true);

        $activeCountSql = $hasStatus
            ? "SELECT COUNT(*) FROM users WHERE COALESCE(status, 'active') NOT IN ('blocked', 'banned')"
            : "SELECT COUNT(*) FROM users";
        $activeUsers = (int)$pdo->query($activeCountSql)->fetchColumn();

        $totalUsers = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();

        $totalBalance = 0.0;
        if ($balanceCol !== null) {
            $totalBalance = (float)$pdo->query("SELECT COALESCE(SUM({$balanceCol}), 0) FROM users")->fetchColumn();
        }

        echo json_encode([
            'status'        => 'success',
            'success'       => true,
            'active_users'  => $activeUsers,
            'total_users'   => $totalUsers,
            'total_balance' => $totalBalance,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'list_users') {
        requireAdminAuth($data);
        $search = trim((string)($data['search'] ?? ''));

        $selectCols = ['id', 'account_number', "{$nameColumn} AS username"];
        if (in_array('plain_password', $columns, true)) {
            $selectCols[] = 'plain_password';
        }
        if (in_array('status', $columns, true)) {
            $selectCols[] = 'status';
        } else {
            $selectCols[] = "'active' AS status";
        }
        if ($balanceCol !== null) {
            $selectCols[] = "{$balanceCol} AS balance";
        } else {
            $selectCols[] = "0 AS balance";
        }

        if ($search !== '') {
            $stmt = $pdo->prepare("
                SELECT " . implode(', ', $selectCols) . "
                FROM users
                WHERE account_number ILIKE :s OR {$nameColumn} ILIKE :s
                ORDER BY id DESC
                LIMIT 300
            ");
            $stmt->execute([':s' => '%' . $search . '%']);
        } else {
            $stmt = $pdo->query("
                SELECT " . implode(', ', $selectCols) . "
                FROM users
                ORDER BY id DESC
                LIMIT 300
            ");
        }

        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($users as &$u) {
            if (!array_key_exists('plain_password', $u) || $u['plain_password'] === null || $u['plain_password'] === '') {
                $u['plain_password'] = 'غير محفوظ';
            }
            $u['balance'] = (float)($u['balance'] ?? 0);
            $u['status'] = (string)($u['status'] ?? 'active');
        }
        unset($u);

        echo json_encode([
            'status'  => 'success',
            'success' => true,
            'users'   => $users,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'delete_user') {
        requireAdminAuth($data);
        $query = trim((string)($data['account_number'] ?? $data['query'] ?? $data['username'] ?? ''));
        if ($query === '') {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'أدخل رقم الحساب أو اسم المستخدم للحذف.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $user = findUserByQuery($pdo, $columns, $query, $nameColumn, $balanceCol);
        if (!$user) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'المستخدم غير موجود.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $pdo->beginTransaction();

        if ($pdo->query("SELECT to_regclass('public.transactions')")->fetchColumn()) {
            $delTx = $pdo->prepare("DELETE FROM transactions WHERE account_number = :acc");
            $delTx->execute([':acc' => $user['account_number']]);
        }

        foreach (['user_devices', 'devices'] as $tbl) {
            $exists = $pdo->prepare("SELECT to_regclass(:t)");
            $exists->execute([':t' => 'public.' . $tbl]);
            if ($exists->fetchColumn()) {
                $delDev = $pdo->prepare("DELETE FROM {$tbl} WHERE user_id = :uid OR account_number = :acc");
                $delDev->execute([':uid' => $user['id'], ':acc' => $user['account_number']]);
            }
        }

        $del = $pdo->prepare("DELETE FROM users WHERE id = :id");
        $del->execute([':id' => $user['id']]);

        $pdo->commit();

        echo json_encode([
            'status'         => 'success',
            'success'        => true,
            'action'         => 'delete_user',
            'message'        => 'تم حذف الحساب بنجاح.',
            'account_number' => (string)$user['account_number'],
            'username'       => (string)$user['username'],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'load_welcome_message') {
        ensureWelcomeMessageTable($pdo);
        $stmt = $pdo->query("SELECT id, title, message, is_active FROM welcome_message ORDER BY id ASC LIMIT 1");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            $pdo->exec("
                INSERT INTO welcome_message (title, message, is_active)
                VALUES ('أهلاً بك', 'مرحباً بك في دولة ماكس!', 0)
            ");
            $stmt = $pdo->query("SELECT id, title, message, is_active FROM welcome_message ORDER BY id ASC LIMIT 1");
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        echo json_encode([
            'status'    => 'success',
            'success'   => true,
            'title'     => (string)$row['title'],
            'message'   => (string)$row['message'],
            'is_active' => (int)$row['is_active'],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'update_welcome_message') {
        requireAdminAuth($data);
        ensureWelcomeMessageTable($pdo);
        $title = trim((string)($data['title'] ?? 'أهلاً بك'));
        $message = trim((string)($data['message'] ?? ''));
        $isActive = (int)($data['is_active'] ?? 0) === 1 ? 1 : 0;

        if ($title === '' || $message === '') {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'أدخل العنوان والنص.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $existingId = $pdo->query("SELECT id FROM welcome_message ORDER BY id ASC LIMIT 1")->fetchColumn();
        if ($existingId !== false) {
            $upd = $pdo->prepare("
                UPDATE welcome_message
                SET title = :title, message = :message, is_active = :is_active, updated_at = CURRENT_TIMESTAMP
                WHERE id = :id
            ");
            $upd->execute([
                ':title'     => $title,
                ':message'   => $message,
                ':is_active' => $isActive,
                ':id'        => (int)$existingId,
            ]);
        } else {
            $ins = $pdo->prepare("
                INSERT INTO welcome_message (title, message, is_active)
                VALUES (:title, :message, :is_active)
            ");
            $ins->execute([
                ':title'     => $title,
                ':message'   => $message,
                ':is_active' => $isActive,
            ]);
        }

        echo json_encode([
            'status'    => 'success',
            'success'   => true,
            'is_active' => $isActive,
            'message'   => $isActive === 1 ? 'تم الحفظ والتفعيل' : 'تم الحفظ (غير مفعلة)',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'get_welcome_message') {
        ensureWelcomeMessageTable($pdo);
        $stmt = $pdo->query("SELECT title, message, is_active FROM welcome_message ORDER BY id ASC LIMIT 1");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            echo json_encode([
                'status'  => 'success',
                'success' => true,
                'show'    => ((int)$row['is_active'] === 1),
                'title'   => (string)$row['title'],
                'message' => (string)$row['message'],
            ], JSON_UNESCAPED_UNICODE);
        } else {
            echo json_encode([
                'status'  => 'success',
                'success' => true,
                'show'    => false,
                'title'   => 'أهلاً بك',
                'message' => '',
            ], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    if ($action === 'search') {
        requireAdminAuth($data);
        $query = trim((string)($data['query'] ?? $data['account_number'] ?? $data['username'] ?? ''));
        if ($query === '') {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'أدخل رقم الحساب أو اسم المستخدم للبحث.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $user = findUserByQuery($pdo, $columns, $query, $nameColumn, $balanceCol);
        if (!$user) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'لم يتم العثور على مستخدم مطابق.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $deviceInfo = null;
        foreach ($deviceCols as $dc) {
            if (!empty($user[$dc])) {
                $deviceInfo = (string)$user[$dc];
                break;
            }
        }

        echo json_encode([
            'status'         => 'success',
            'success'        => true,
            'action'         => 'search',
            'message'        => 'تم العثور على المستخدم.',
            'account_number' => (string)$user['account_number'],
            'username'       => (string)$user['username'],
            'plain_password' => (string)($user['plain_password'] ?? 'غير محفوظ'),
            'balance'        => $balanceCol !== null ? (float)($user['balance'] ?? 0) : null,
            'user_status'    => (string)($user['status'] ?? 'active'),
            'device'         => $deviceInfo,
            'user'           => $user,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'ban' || $action === 'unban') {
        requireAdminAuth($data);
        if (!in_array('status', $columns, true)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'عمود status غير موجود في جدول users.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $query = trim((string)($data['account_number'] ?? $data['query'] ?? $data['username'] ?? ''));
        if ($query === '') {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'أدخل رقم الحساب أو اسم المستخدم.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $user = findUserByQuery($pdo, $columns, $query, $nameColumn, $balanceCol);
        if (!$user) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'المستخدم غير موجود.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $newStatus = $action === 'ban' ? 'banned' : 'active';
        $upd = $pdo->prepare("UPDATE users SET status = :status WHERE id = :id");
        $upd->execute([':status' => $newStatus, ':id' => $user['id']]);

        echo json_encode([
            'status'         => 'success',
            'success'        => true,
            'action'         => $action,
            'message'        => $action === 'ban' ? 'تم حظر الحساب بنجاح.' : 'تم فك الحظر عن الحساب بنجاح.',
            'account_number' => (string)$user['account_number'],
            'username'       => (string)$user['username'],
            'user_status'    => $newStatus,
            'balance'        => $balanceCol !== null ? (float)($user['balance'] ?? 0) : null,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'unbind_device') {
        requireAdminAuth($data);
        $query = trim((string)($data['account_number'] ?? $data['query'] ?? $data['username'] ?? ''));
        if ($query === '') {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'أدخل رقم الحساب أو اسم المستخدم.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $user = findUserByQuery($pdo, $columns, $query, $nameColumn, $balanceCol);
        if (!$user) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'المستخدم غير موجود.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $pdo->beginTransaction();
        $cleared = 0;

        if (!empty($deviceCols)) {
            $sets = array_map(fn($c) => "{$c} = NULL", $deviceCols);
            $upd = $pdo->prepare("UPDATE users SET " . implode(', ', $sets) . " WHERE id = :id");
            $upd->execute([':id' => $user['id']]);
            $cleared += $upd->rowCount();
        }

        foreach (['user_devices', 'devices'] as $tbl) {
            $exists = $pdo->prepare("SELECT to_regclass(:t)");
            $exists->execute([':t' => 'public.' . $tbl]);
            if ($exists->fetchColumn()) {
                $del = $pdo->prepare("DELETE FROM {$tbl} WHERE user_id = :uid OR account_number = :acc");
                $del->execute([':uid' => $user['id'], ':acc' => $user['account_number']]);
                $cleared += $del->rowCount();
            }
        }

        $pdo->commit();

        echo json_encode([
            'status'          => 'success',
            'success'         => true,
            'action'          => 'unbind_device',
            'message'         => 'تم فك ارتباط الجهاز بنجاح.',
            'account_number'  => (string)$user['account_number'],
            'username'        => (string)$user['username'],
            'cleared_records' => $cleared,
            'balance'         => $balanceCol !== null ? (float)($user['balance'] ?? 0) : null,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'deposit' || $action === 'withdraw') {
        requireAdminAuth($data);
        $accountNumber = trim((string)($data['account_number'] ?? ''));
        $amountRaw = $data['amount'] ?? null;
        $note = trim((string)($data['note'] ?? ''));

        if ($accountNumber === '' || !is_numeric($amountRaw) || (float)$amountRaw <= 0) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'أدخل رقم الحساب ومبلغاً صحيحاً أكبر من صفر.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($balanceCol === null) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'عمود الرصيد غير موجود في جدول users.'], JSON_UNESCAPED_UNICODE);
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
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'رقم الحساب غير موجود.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (isset($user['status']) && in_array((string)$user['status'], ['blocked', 'banned'], true)) {
            $pdo->rollBack();
            http_response_code(403);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'هذا الحساب محظور ولا يمكن تنفيذ عمليات عليه.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $currentBalance = (float)$user['balance'];
        if ($action === 'withdraw' && $currentBalance < $amount) {
            $pdo->rollBack();
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'الرصيد غير كافٍ لإتمام السحب.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $newBalance = $action === 'deposit'
            ? round($currentBalance + $amount, 2)
            : round($currentBalance - $amount, 2);

        $update = $pdo->prepare("UPDATE users SET {$balanceCol} = :balance WHERE id = :id");
        $update->execute([':balance' => $newBalance, ':id' => $user['id']]);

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

    if ($action === 'admin_create_user') {
        requireAdminAuth($data);
        $username = trim((string)($data['username'] ?? ''));
        $password = (string)($data['password'] ?? '');

        if ($username === '' || $password === '') {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'الرجاء إدخال اسم المستخدم وكلمة المرور.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (mb_strlen($password) < 4) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'كلمة المرور يجب أن تكون 4 أحرف على الأقل.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $check = $pdo->prepare("SELECT id FROM users WHERE LOWER({$nameColumn}) = LOWER(:username) LIMIT 1");
        $check->execute([':username' => $username]);
        if ($check->fetch()) {
            http_response_code(409);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'اسم المستخدم مسجل مسبقاً، اختر اسماً آخر.'], JSON_UNESCAPED_UNICODE);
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
        $initialBalance = INITIAL_ACCOUNT_BALANCE;
        $welcomeMessage = 'أهلاً بك في دولة ماكس! تم تفعيل حسابك بنجاح برصيد 5 مليار.';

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
            'account_type'        => [':account_type', 'savings'],
            'reference_number'    => [':reference_number', $referenceNumber],
            'full_account_number' => [':full_account_number', $fullAccountNumber],
            'balance'             => [':balance', $initialBalance],
            'account_balance'     => [':account_balance', $initialBalance],
            'status'              => [':status', 'active'],
            'role'                => [':role', 'client'],
            'welcome_message'     => [':welcome_message', $welcomeMessage],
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

        recordTransaction($pdo, (string)$user['account_number'], $initialBalance, 'deposit', 'رصيد افتتاحي من لوحة التحكم (5 مليار)');

        $pdo->commit();

        http_response_code(201);
        echo json_encode([
            'status'         => 'success',
            'success'        => true,
            'action'         => 'admin_create_user',
            'message'        => 'تم إنشاء الحساب بنجاح',
            'account_number' => $user['account_number'],
            'username'       => $user['username'],
            'password'       => $password,
            'balance'        => $initialBalance,
            'user'           => $user,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'send_otp' || $action === 'resend_otp') {
        $username = trim((string)($data['username'] ?? ''));
        $password = (string)($data['password'] ?? '');
        $email = trim((string)($data['email'] ?? ''));

        if ($action === 'resend_otp' && ($username === '' || $password === '') && $email !== '') {
            $pStmt = $pdo->prepare("SELECT username, plain_password FROM pending_registrations WHERE LOWER(email) = LOWER(:email) ORDER BY id DESC LIMIT 1");
            $pStmt->execute([':email' => $email]);
            $pRow = $pStmt->fetch(PDO::FETCH_ASSOC);
            if ($pRow) {
                $username = (string)$pRow['username'];
                $password = (string)$pRow['plain_password'];
            }
        }

        if ($username === '' || $password === '' || $email === '') {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'الرجاء إدخال اسم المستخدم وكلمة المرور والبريد الإلكتروني.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'البريد الإلكتروني غير صالح.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (mb_strlen($password) < 4) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'كلمة المرور يجب أن تكون 4 أحرف على الأقل.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $check = $pdo->prepare("SELECT id FROM users WHERE LOWER({$nameColumn}) = LOWER(:username) LIMIT 1");
        $check->execute([':username' => $username]);
        if ($check->fetch()) {
            http_response_code(409);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'اسم المستخدم مسجل مسبقاً، اختر اسماً آخر.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $otpCode = generateOtpCode();
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        $upsert = $pdo->prepare("
            INSERT INTO pending_registrations (username, email, password_hash, plain_password, otp_code, expires_at)
            VALUES (:username, :email, :password_hash, :plain_password, :otp_code, CURRENT_TIMESTAMP + INTERVAL '10 minutes')
            ON CONFLICT (username)
            DO UPDATE SET
                email = EXCLUDED.email,
                password_hash = EXCLUDED.password_hash,
                plain_password = EXCLUDED.plain_password,
                otp_code = EXCLUDED.otp_code,
                expires_at = CURRENT_TIMESTAMP + INTERVAL '10 minutes',
                created_at = CURRENT_TIMESTAMP
        ");
        $upsert->execute([
            ':username'       => $username,
            ':email'          => $email,
            ':password_hash'  => $passwordHash,
            ':plain_password' => $password,
            ':otp_code'       => $otpCode,
        ]);

        $sent = sendOtpEmail($email, $username, $otpCode);
        if (!$sent) {
            http_response_code(500);
            echo json_encode([
                'status'  => 'error',
                'success' => false,
                'message' => 'تعذر إرسال رمز التحقق إلى البريد الإلكتروني. تحقق من إعدادات البريد في الاستضافة.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        echo json_encode([
            'status'  => 'success',
            'success' => true,
            'action'  => $action,
            'email'   => $email,
            'message' => 'تم ارسال رمز مكون من ستة ارقام الى بريدك الالكتروني، يرجى ادخاله لتاكيد انشاء الحساب',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'verify_otp') {
        $email = trim((string)($data['email'] ?? ''));
        $otp = trim((string)($data['otp'] ?? ''));

        if ($email === '' || $otp === '') {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'رمز التحقق من انشاء الحساب غير صحيح'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $pStmt = $pdo->prepare("
            SELECT id, username, email, password_hash, plain_password, otp_code, expires_at
            FROM pending_registrations
            WHERE LOWER(email) = LOWER(:email)
            ORDER BY id DESC
            LIMIT 1
        ");
        $pStmt->execute([':email' => $email]);
        $pending = $pStmt->fetch(PDO::FETCH_ASSOC);

        if (!$pending || !hash_equals((string)$pending['otp_code'], $otp) || strtotime((string)$pending['expires_at']) < time()) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'رمز التحقق من انشاء الحساب غير صحيح'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $username = (string)$pending['username'];
        $password = (string)$pending['plain_password'];
        $passwordHash = (string)$pending['password_hash'];
        $welcomeMessage = 'أهلاً بك في دولة ماكس! تم تفعيل حسابك بنجاح برصيد 5 مليار.';
        $accountType = 'savings';

        $check = $pdo->prepare("SELECT id FROM users WHERE LOWER({$nameColumn}) = LOWER(:username) LIMIT 1");
        $check->execute([':username' => $username]);
        if ($check->fetch()) {
            http_response_code(409);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'اسم المستخدم مسجل مسبقاً، اختر اسماً آخر.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        do {
            $accountNumber = (string) random_int(1000000, 9999999);
            $checkAcc = $pdo->prepare("SELECT id FROM users WHERE account_number = :acc LIMIT 1");
            $checkAcc->execute([':acc' => $accountNumber]);
        } while ($checkAcc->fetch());

        $referenceNumber = generateReferenceNumber($accountNumber);
        $fullAccountNumber = $accountNumber . '0001';
        $initialBalance = INITIAL_ACCOUNT_BALANCE;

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
            'welcome_message'     => [':welcome_message', $welcomeMessage],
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

        recordTransaction($pdo, (string)$user['account_number'], $initialBalance, 'deposit', 'رصيد افتتاحي عند إنشاء الحساب (5 مليار)');

        $delPending = $pdo->prepare("DELETE FROM pending_registrations WHERE id = :id");
        $delPending->execute([':id' => (int)$pending['id']]);

        $pdo->commit();

        http_response_code(201);
        echo json_encode([
            'status'         => 'success',
            'success'        => true,
            'action'         => 'verify_otp',
            'message'        => 'تم انشاء الحساب بنجاح',
            'account_number' => $user['account_number'],
            'username'       => $user['username'],
            'password'       => $password,
            'balance'        => $initialBalance,
            'user'           => $user,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(400);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'إجراء غير مدعوم.'], JSON_UNESCAPED_UNICODE);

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
