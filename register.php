here<?php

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
const SUPERVISOR_PASSWORD = 'Meka#Pro@2026!Supervisor';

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
    if (in_array('balance', $columns, true)) return 'balance';
    if (in_array('account_balance', $columns, true)) return 'account_balance';
    return null;
}

function detectDeviceColumns(array $columns): array
{
    $candidates = ['device_id','device_token','device_uuid','device_hash','bound_device','device_name','fcm_token'];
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

function findUserByQuery(PDO $pdo, array $columns, string $query, string $nameColumn, ?string $balanceCol): ?array
{
    $deviceCols = detectDeviceColumns($columns);
    $selectCols = ['id', 'account_number', "{$nameColumn} AS username"];
    if ($balanceCol !== null) $selectCols[] = "{$balanceCol} AS balance";
    if (in_array('status', $columns, true)) $selectCols[] = 'status';
    if (in_array('role', $columns, true)) $selectCols[] = 'role';
    if (in_array('plain_password', $columns, true)) $selectCols[] = 'plain_password';
    foreach ($deviceCols as $dc) $selectCols[] = $dc;

    $sql = "SELECT " . implode(', ', $selectCols) . "
            FROM users
            WHERE account_number = :exact OR LOWER({$nameColumn}) LIKE LOWER(:like)
            ORDER BY CASE WHEN account_number = :exact THEN 0 ELSE 1 END, id ASC
            LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':exact' => $query, ':like' => '%' . $query . '%']);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function isAdminAuthenticated(array $data): bool
{
    if (!empty($_SESSION['meka_admin_auth']) && $_SESSION['meka_admin_auth'] === true) return true;
    $pass = trim((string)($data['admin_password'] ?? ''));
    if ($pass !== '' && hash_equals(ADMIN_PANEL_PASSWORD, $pass)) {
        $_SESSION['meka_admin_auth'] = true;
        return true;
    }
    return false;
}

function requireAdminAuth(array $data): void
{
    if (isAdminAuthenticated($data)) return;
    http_response_code(401);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'كلمة مرور لوحة التحكم غير صحيحة.'], JSON_UNESCAPED_UNICODE);
    exit;
}

function verifyAgentSession(PDO $pdo, array $columns, ?string $balanceCol, array $data): ?array
{
    $agentAcc = trim((string)($data['agent_account'] ?? $_SESSION['meka_agent_account'] ?? ''));
    if ($agentAcc === '') return null;
    $agent = findUserByQuery($pdo, $columns, $agentAcc, in_array('username', $columns, true) ? 'username' : 'full_name', $balanceCol);
    if (!$agent) return null;
    if (isset($agent['status']) && in_array((string)$agent['status'], ['blocked', 'banned'], true)) return null;
    $roleVal = (string)($agent['role'] ?? '');
    $isAgent = in_array($roleVal, ['agent', 'supervisor'], true) || str_starts_with($agentAcc, '5') || str_starts_with($agentAcc, '6');
    return $isAgent ? $agent : null;
}

function requireAdminOrAgentAuth(PDO $pdo, array $columns, ?string $balanceCol, array $data): array
{
    if (isAdminAuthenticated($data)) {
        return ['mode' => 'admin', 'agent' => null];
    }
    $agent = verifyAgentSession($pdo, $columns, $balanceCol, $data);
    if ($agent !== null) {
        return ['mode' => 'agent', 'agent' => $agent];
    }
    http_response_code(401);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'غير مصرح لك بتنفيذ هذه العملية.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawInput = file_get_contents('php://input');
$data = json_decode((string)$rawInput, true);
if (!is_array($data)) $data = $_POST;

$allowedActions = [
    'register','admin_create_user','send_otp','admin_login','admin_logout',
    'admin_stats','list_users','delete_user','deposit','withdraw','search',
    'ban','unban','unbind_device','assign_supervisor','list_supervisors',
    'agent_login'
];
$action = strtolower(trim((string)($data['action'] ?? 'register')));
if (!in_array($action, $allowedActions, true)) $action = 'register';

try {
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
        unset($_SESSION['meka_admin_auth'], $_SESSION['meka_agent_account']);
        echo json_encode(['status' => 'success', 'success' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'agent_login') {
        $account = trim((string)($data['account'] ?? ''));
        $deviceId = trim((string)($data['device_id'] ?? ''));
        if ($account === '') {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'أدخل رقم الحساب'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $user = findUserByQuery($pdo, $columns, $account, $nameColumn, $balanceCol);
        if (!$user) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'الحساب غير موجود'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $roleVal = (string)($user['role'] ?? '');
        $isAllowedRole = in_array($roleVal, ['agent', 'supervisor'], true);
        if (!$isAllowedRole && !str_starts_with($account, '5') && !str_starts_with($account, '6')) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'هذا الحساب ليس وكيلاً أو مشرفاً بعد، يرجى التواصل مع المطور.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // ربط الجهاز عند أول دخول للوكيل/المشرف
        $primaryDevCol = $deviceCols[0] ?? null;
        if ($primaryDevCol !== null && $deviceId !== '') {
            $boundDevice = trim((string)($user[$primaryDevCol] ?? ''));
            if ($boundDevice === '') {
                $updDev = $pdo->prepare("UPDATE users SET {$primaryDevCol} = :dev WHERE id = :id");
                $updDev->execute([':dev' => $deviceId, ':id' => $user['id']]);
            } elseif (!hash_equals($boundDevice, $deviceId)) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'success' => false, 'message' => 'هذا الحساب مرتبط بجهاز آخر.'], JSON_UNESCAPED_UNICODE);
                exit;
            }
        }

        $_SESSION['meka_agent_account'] = (string)$user['account_number'];
        echo json_encode([
            'status'         => 'success',
            'success'        => true,
            'account_number' => (string)$user['account_number'],
            'username'       => (string)$user['username'],
            'status_user'    => (string)($user['status'] ?? 'active'),
            'role'           => 'agent',
            'balance'        => $balanceCol !== null ? (float)($user['balance'] ?? 0) : 0,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'search') {
        $q = trim((string)($data['query'] ?? $data['account_number'] ?? $data['username'] ?? ''));
        if ($q === '') {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'أدخل رقم الحساب أو اسم المستخدم.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $user = findUserByQuery($pdo, $columns, $q, $nameColumn, $balanceCol);
        if (!$user) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'المستخدم غير موجود.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        echo json_encode([
            'status'         => 'success',
            'success'        => true,
            'account_number' => (string)$user['account_number'],
            'username'       => (string)$user['username'],
            'user_status'    => (string)($user['status'] ?? 'active'),
            'balance'        => $balanceCol !== null ? (float)($user['balance'] ?? 0) : 0,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'admin_stats') {
        requireAdminAuth($data);
        $hasStatus = in_array('status', $columns, true);
        $activeUsers = (int)$pdo->query(
            $hasStatus
                ? "SELECT COUNT(*) FROM users WHERE COALESCE(status, 'active') NOT IN ('blocked', 'banned')"
                : "SELECT COUNT(*) FROM users"
        )->fetchColumn();
        $totalBalance = 0.0;
        if ($balanceCol !== null) {
            $totalBalance = (float)$pdo->query("SELECT COALESCE(SUM({$balanceCol}), 0) FROM users")->fetchColumn();
        }
        echo json_encode([
            'status'        => 'success',
            'success'       => true,
            'active_users'  => $activeUsers,
            'total_balance' => $totalBalance,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'list_users') {
        requireAdminAuth($data);
        $search = trim((string)($data['search'] ?? ''));
        $selectCols = ['id', 'account_number', "{$nameColumn} AS username"];
        if (in_array('plain_password', $columns, true)) $selectCols[] = 'plain_password';
        if (in_array('status', $columns, true)) $selectCols[] = 'status'; else $selectCols[] = "'active' AS status";
        if ($balanceCol !== null) $selectCols[] = "{$balanceCol} AS balance"; else $selectCols[] = "0 AS balance";

        if ($search !== '') {
            $stmt = $pdo->prepare("SELECT " . implode(', ', $selectCols) . " FROM users WHERE account_number ILIKE :s OR {$nameColumn} ILIKE :s ORDER BY id DESC LIMIT 300");
            $stmt->execute([':s' => '%' . $search . '%']);
        } else {
            $stmt = $pdo->query("SELECT " . implode(', ', $selectCols) . " FROM users ORDER BY id DESC LIMIT 300");
        }
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($users as &$u) {
            $u['balance'] = (float)($u['balance'] ?? 0);
            $u['status'] = (string)($u['status'] ?? 'active');
        }
        unset($u);
        echo json_encode(['status' => 'success', 'success' => true, 'users' => $users], JSON_UNESCAPED_UNICODE);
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
            'message'        => 'تم حذف الحساب بنجاح.',
            'account_number' => (string)$user['account_number'],
            'username'       => (string)$user['username'],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'ban' || $action === 'unban') {
        requireAdminOrAgentAuth($pdo, $columns, $balanceCol, $data);
        if (!in_array('status', $columns, true)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'عمود status غير موجود في جدول users.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $query = trim((string)($data['account_number'] ?? $data['query'] ?? $data['username'] ?? ''));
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
            'status'      => 'success',
            'success'     => true,
            'message'     => $action === 'ban' ? 'تم حظر الحساب بنجاح.' : 'تم فك الحظر عن الحساب بنجاح.',
            'user_status' => $newStatus,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'unbind_device') {
        requireAdminAuth($data);
        $query = trim((string)($data['account_number'] ?? $data['query'] ?? $data['username'] ?? ''));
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
            'message'         => 'تم فك ارتباط الجهاز بنجاح.',
            'cleared_records' => $cleared,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'deposit' || $action === 'withdraw') {
        $auth = requireAdminOrAgentAuth($pdo, $columns, $balanceCol, $data);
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

        $stmt = $pdo->prepare("SELECT id, account_number, {$balanceCol} AS balance" . (in_array('status', $columns, true) ? ", status" : "") . " FROM users WHERE account_number = :acc FOR UPDATE");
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

        $agentBalanceAfter = null;
        if ($auth['mode'] === 'agent') {
            $agentId = (int)$auth['agent']['id'];
            $aStmt = $pdo->prepare("SELECT id, account_number, {$balanceCol} AS balance FROM users WHERE id = :id FOR UPDATE");
            $aStmt->execute([':id' => $agentId]);
            $agentRow = $aStmt->fetch(PDO::FETCH_ASSOC);
            if (!$agentRow) {
                $pdo->rollBack();
                http_response_code(404);
                echo json_encode(['status' => 'error', 'success' => false, 'message' => 'حساب الوكيل غير موجود.'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $agentBal = (float)$agentRow['balance'];
            if ($action === 'deposit') {
                if ($agentBal < $amount) {
                    $pdo->rollBack();
                    http_response_code(400);
                    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'رصيدك غير كافٍ لإتمام الشحن.'], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                $agentBalanceAfter = round($agentBal - $amount, 2);
                $updAgent = $pdo->prepare("UPDATE users SET {$balanceCol} = :bal WHERE id = :id");
                $updAgent->execute([':bal' => $agentBalanceAfter, ':id' => $agentId]);
                recordTransaction($pdo, (string)$agentRow['account_number'], $amount, 'withdraw', 'خصم شحن لحساب ' . $accountNumber);
            } else {
                // سحب من المستخدم العادي ولا يرجع لرصيد الوكيل إطلاقاً
                $agentBalanceAfter = $agentBal;
            }
        }

        $currentBalance = (float)$user['balance'];
        if ($action === 'withdraw' && $currentBalance < $amount) {
            $pdo->rollBack();
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'الرصيد غير كافٍ لإتمام السحب.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $newBalance = $action === 'deposit' ? round($currentBalance + $amount, 2) : round($currentBalance - $amount, 2);
        $update = $pdo->prepare("UPDATE users SET {$balanceCol} = :balance WHERE id = :id");
        $update->execute([':balance' => $newBalance, ':id' => $user['id']]);
        $txType = $action === 'deposit' ? 'deposit' : 'withdraw';
        $defaultDesc = $action === 'deposit' ? 'شحن رصيد من الواجهة' : 'سحب رصيد من الواجهة';
        recordTransaction($pdo, (string)$user['account_number'], $amount, $txType, $note !== '' ? $note : $defaultDesc);
        $pdo->commit();

        $resp = [
            'status'         => 'success',
            'success'        => true,
            'message'        => $action === 'deposit' ? 'تم شحن الرصيد بنجاح.' : 'تم سحب الرصيد بنجاح.',
            'account_number' => (string)$user['account_number'],
            'amount'         => $amount,
            'balance'        => $newBalance,
        ];
        if ($agentBalanceAfter !== null) {
            $resp['agent_balance'] = $agentBalanceAfter;
        }
        echo json_encode($resp, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'assign_supervisor') {
        requireAdminAuth($data);
        $account = trim((string)($data['account_number'] ?? ''));
        if ($account === '') {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'أدخل رقم الحساب.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $user = findUserByQuery($pdo, $columns, $account, $nameColumn, $balanceCol);
        if (!$user) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'المستخدم غير موجود.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (!in_array('role', $columns, true)) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'عمود role غير موجود في جدول users.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $upd = $pdo->prepare("UPDATE users SET role = 'supervisor' WHERE id = :id");
        $upd->execute([':id' => $user['id']]);
        echo json_encode([
            'status'         => 'success',
            'success'        => true,
            'message'        => 'تم تعيين المشرف بنجاح ✅',
            'account_number' => (string)$user['account_number'],
            'username'       => (string)$user['username'],
            'balance'        => $balanceCol !== null ? (float)($user['balance'] ?? 0) : 0,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'list_supervisors') {
        requireAdminAuth($data);
        if (!in_array('role', $columns, true)) {
            echo json_encode(['status' => 'success', 'success' => true, 'supervisors' => []], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $balExpr = $balanceCol !== null ? "{$balanceCol} AS balance" : "0 AS balance";
        $stmt = $pdo->query("SELECT id, account_number, {$nameColumn} AS username, {$balExpr} FROM users WHERE role IN ('supervisor', 'agent') ORDER BY id DESC");
        $supervisors = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($supervisors as &$s) {
            $s['balance'] = (float)($s['balance'] ?? 0);
        }
        unset($s);
        echo json_encode(['status' => 'success', 'success' => true, 'supervisors' => $supervisors], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'register' || $action === 'send_otp' || $action === 'admin_create_user') {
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
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $welcomeMessage = 'أهلاً بك في دولة ماكس! تم تفعيل حسابك بنجاح برصيد 5 مليار.';
        $accountType = 'savings';
        do {
            $accountNumber = (string) random_int(1000000, 9999999);
            $checkAcc = $pdo->prepare("SELECT id FROM users WHERE account_number = :acc LIMIT 1");
            $checkAcc->execute([':acc' => $accountNumber]);
        } while ($checkAcc->fetch());
        $referenceNumber = generateReferenceNumber($accountNumber);
        $fullAccountNumber = $accountNumber . '0001';
        $initialBalance = INITIAL_ACCOUNT_BALANCE;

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
            'status'              => [':status', 'active'],
            'role'                => [':role', 'client'],
            'welcome_message'     => [':welcome_message', $welcomeMessage],
        ];
        foreach ($optionalMap as $col => [$placeholder, $val]) {
            if ($col === $nameColumn || $col === $passColumn) continue;
            if (in_array($col, $columns, true)) {
                $insertCols[] = $col;
                $params[$placeholder] = $val;
            }
        }
        $placeholders = array_map(fn($col) => $col === $nameColumn ? ':username' : ($col === $passColumn ? ':password_hash' : ':' . $col), $insertCols);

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
        $pdo->commit();

        http_response_code(201);
        echo json_encode([
            'status'         => 'success',
            'success'        => true,
            'message'        => 'تم إنشاء الحساب بنجاح',
            'account_number' => $user['account_number'],
            'username'       => $user['username'],
            'password'       => $password,
            'balance'        => $initialBalance,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(400);
    echo json_encode(['status' => 'error', 'success' => false, 'message' => 'إجراء غير مدعوم.'], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log("register.php error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'success' => false,
        'message' => 'حدث خطأ أثناء تنفيذ العملية.',
        'debug'   => $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
}
