<?php

ini_set('display_errors', '0');
error_reporting(E_ALL);

ob_start();
session_start();

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

function send_json(array $payload, int $code = 200): void
{
    if (ob_get_length()) {
        ob_clean();
    }
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    send_json(['status' => 'ok'], 200);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    send_json(['status' => 'error', 'success' => false, 'message' => 'Method Not Allowed'], 405);
}

if (!file_exists(__DIR__ . '/db.php')) {
    send_json(['status' => 'error', 'success' => false, 'message' => 'db.php غير موجود'], 500);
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

function isAgentOrSupervisorRow(array $user): bool
{
    $roleVal = strtolower(trim((string)($user['role'] ?? '')));
    if (in_array($roleVal, ['agent', 'supervisor'], true)) return true;
    $acc = (string)($user['account_number'] ?? '');
    return str_starts_with($acc, '5') || str_starts_with($acc, '6');
}

function getFreeMode(PDO $pdo): bool
{
    $exists = $pdo->query("SELECT to_regclass('public.app_settings')")->fetchColumn();
    if (!$exists) return false;
    $val = $pdo->query("SELECT free_mode FROM app_settings ORDER BY id ASC LIMIT 1")->fetchColumn();
    return (int)$val === 1;
}

function setFreeMode(PDO $pdo, int $mode): void
{
    $exists = $pdo->query("SELECT to_regclass('public.app_settings')")->fetchColumn();
    if (!$exists) return;
    $row = $pdo->query("SELECT id FROM app_settings ORDER BY id ASC LIMIT 1")->fetch();
    if ($row) {
        $stmt = $pdo->prepare("UPDATE app_settings SET free_mode = :m WHERE id = :id");
        $stmt->execute([':m' => $mode ? 1 : 0, ':id' => $row['id']]);
    } else {
        $stmt = $pdo->prepare("INSERT INTO app_settings (free_mode) VALUES (:m)");
        $stmt->execute([':m' => $mode ? 1 : 0]);
    }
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
    send_json(['status' => 'error', 'success' => false, 'message' => 'كلمة مرور لوحة التحكم غير صحيحة.'], 401);
}

function verifyAgentSession(PDO $pdo, array $columns, string $nameColumn, ?string $balanceCol, array $data): ?array
{
    $agentAcc = trim((string)($data['agent_account'] ?? $_SESSION['meka_agent_account'] ?? ''));
    if ($agentAcc === '') return null;
    $agent = findUserByQuery($pdo, $columns, $agentAcc, $nameColumn, $balanceCol);
    if (!$agent) return null;
    if (isset($agent['status']) && in_array(strtolower((string)$agent['status']), ['blocked', 'banned'], true)) {
        return null;
    }
    return isAgentOrSupervisorRow($agent) ? $agent : null;
}

function requireAdminOrAgentAuth(PDO $pdo, array $columns, string $nameColumn, ?string $balanceCol, array $data): array
{
    if (isAdminAuthenticated($data)) {
        return ['mode' => 'admin', 'agent' => null];
    }
    $agent = verifyAgentSession($pdo, $columns, $nameColumn, $balanceCol, $data);
    if ($agent !== null) {
        return ['mode' => 'agent', 'agent' => $agent];
    }
    send_json(['status' => 'error', 'success' => false, 'message' => 'غير مصرح لك بتنفيذ هذه العملية.'], 401);
}

$rawInput = file_get_contents('php://input');
$data = json_decode((string)$rawInput, true);
if (!is_array($data)) $data = $_POST;

$allowedActions = [
    'register','admin_create_user','send_otp','admin_login','admin_logout',
    'admin_stats','list_users','delete_user','update_user','deposit','withdraw','search',
    'ban','unban','unbind_device','assign_supervisor','list_supervisors',
    'agent_login',
    'bulk_deposit','bulk_ban','bulk_unban','bulk_reset_balance','bulk_unbind_device','bulk_delete_users',
    'get_free_mode','toggle_free_mode'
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
            send_json(['status' => 'error', 'success' => false, 'message' => 'كلمة مرور لوحة التحكم غير صحيحة.'], 401);
        }
        $_SESSION['meka_admin_auth'] = true;
        send_json(['status' => 'success', 'success' => true, 'message' => 'تم تسجيل الدخول.']);
    }

    if ($action === 'admin_logout') {
        unset($_SESSION['meka_admin_auth'], $_SESSION['meka_agent_account']);
        send_json(['status' => 'success', 'success' => true]);
    }

    if ($action === 'agent_login') {
        $account = trim((string)($data['account'] ?? ''));
        $deviceId = trim((string)($data['device_id'] ?? ''));
        if ($account === '') {
            send_json(['status' => 'error', 'success' => false, 'message' => 'أدخل رقم الحساب'], 400);
        }
        $user = findUserByQuery($pdo, $columns, $account, $nameColumn, $balanceCol);
        if (!$user) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'الحساب غير موجود'], 404);
        }
        if (!isAgentOrSupervisorRow($user)) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'هذا الحساب ليس وكيلاً أو مشرفاً بعد، يرجى التواصل مع المطور.'], 403);
        }
        if (isset($user['status']) && in_array(strtolower((string)$user['status']), ['blocked', 'banned'], true)) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'هذا الحساب محظور، يرجى التواصل مع المطور ماكس لإلغاء الحظر.'], 403);
        }

        $primaryDevCol = $deviceCols[0] ?? null;
        if ($primaryDevCol !== null && $deviceId !== '') {
            $boundDevice = trim((string)($user[$primaryDevCol] ?? ''));
            if ($boundDevice === '') {
                $updDev = $pdo->prepare("UPDATE users SET {$primaryDevCol} = :dev WHERE id = :id");
                $updDev->execute([':dev' => $deviceId, ':id' => $user['id']]);
            } elseif (!hash_equals($boundDevice, $deviceId)) {
                send_json(['status' => 'error', 'success' => false, 'message' => 'هذا الحساب مرتبط بجهاز آخر.'], 403);
            }
        }

        $_SESSION['meka_agent_account'] = (string)$user['account_number'];
        send_json([
            'status'         => 'success',
            'success'        => true,
            'account_number' => (string)$user['account_number'],
            'username'       => (string)$user['username'],
            'status_user'    => (string)($user['status'] ?? 'active'),
            'role'           => 'agent',
            'balance'        => $balanceCol !== null ? (float)($user['balance'] ?? 0) : 0,
            'free_mode'      => getFreeMode($pdo),
        ]);
    }

    if ($action === 'get_free_mode') {
        requireAdminAuth($data);
        send_json(['status' => 'success', 'success' => true, 'free_mode' => getFreeMode($pdo)]);
    }

    if ($action === 'toggle_free_mode') {
        requireAdminAuth($data);
        $current = getFreeMode($pdo);
        $next = $current ? 0 : 1;
        setFreeMode($pdo, $next);
        send_json([
            'status'    => 'success',
            'success'   => true,
            'free_mode' => (bool)$next,
            'message'   => $next ? 'تم تفعيل الوضع المجاني (تحويل بدون خصم من الرصيد).' : 'تم إلغاء الوضع المجاني (العودة إلى خصم الرصيد).',
        ]);
    }

    if ($action === 'search') {
        $q = trim((string)($data['query'] ?? $data['account_number'] ?? $data['username'] ?? ''));
        if ($q === '') {
            send_json(['status' => 'error', 'success' => false, 'message' => 'أدخل رقم الحساب أو اسم المستخدم.'], 400);
        }
        $user = findUserByQuery($pdo, $columns, $q, $nameColumn, $balanceCol);
        if (!$user) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'المستخدم غير موجود.'], 404);
        }
        send_json([
            'status'         => 'success',
            'success'        => true,
            'account_number' => (string)$user['account_number'],
            'username'       => (string)$user['username'],
            'plain_password' => (string)($user['plain_password'] ?? ''),
            'user_status'    => (string)($user['status'] ?? 'active'),
            'balance'        => $balanceCol !== null ? (float)($user['balance'] ?? 0) : 0,
            'free_mode'      => getFreeMode($pdo),
        ]);
    }

    if ($action === 'update_user') {
        $auth = requireAdminOrAgentAuth($pdo, $columns, $nameColumn, $balanceCol, $data);
        $accountNumber = trim((string)($data['account_number'] ?? ''));
        $newUsername = trim((string)($data['username'] ?? ''));
        $newPassword = (string)($data['password'] ?? '');

        if ($accountNumber === '') {
            send_json(['status' => 'error', 'success' => false, 'message' => 'رقم الحساب مطلوب.'], 400);
        }
        $user = findUserByQuery($pdo, $columns, $accountNumber, $nameColumn, $balanceCol);
        if (!$user) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'الحساب غير موجود.'], 404);
        }
        if ($auth['mode'] === 'agent' && isAgentOrSupervisorRow($user)) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'لا يمكن تعديل بيانات وكيل أو مشرف.'], 403);
        }

        $sets = [];
        $params = [':id' => $user['id']];

        if ($newUsername !== '') {
            $sets[] = "{$nameColumn} = :username";
            $params[':username'] = $newUsername;
            if (in_array('full_name', $columns, true) && $nameColumn !== 'full_name') {
                $sets[] = "full_name = :full_name";
                $params[':full_name'] = $newUsername;
            }
        }
        if ($newPassword !== '') {
            if (mb_strlen($newPassword) < 4) {
                send_json(['status' => 'error', 'success' => false, 'message' => 'كلمة المرور يجب أن تكون 4 أحرف على الأقل.'], 400);
            }
            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
            $sets[] = "{$passColumn} = :pass_hash";
            $params[':pass_hash'] = $hash;
            if (in_array('password', $columns, true) && $passColumn !== 'password') {
                $sets[] = "password = :password_col";
                $params[':password_col'] = $hash;
            }
            if (in_array('plain_password', $columns, true)) {
                $sets[] = "plain_password = :plain_password";
                $params[':plain_password'] = $newPassword;
            }
        }

        if (empty($sets)) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'أدخل اسم مستخدم أو كلمة مرور جديدة للتعديل.'], 400);
        }

        $sql = "UPDATE users SET " . implode(', ', $sets) . " WHERE id = :id";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        send_json([
            'status'         => 'success',
            'success'        => true,
            'message'        => 'تم تحديث بيانات الحساب بنجاح ✅',
            'account_number' => (string)$user['account_number'],
            'username'       => $newUsername !== '' ? $newUsername : (string)$user['username'],
            'plain_password' => $newPassword !== '' ? $newPassword : (string)($user['plain_password'] ?? ''),
        ]);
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
        send_json([
            'status'        => 'success',
            'success'       => true,
            'active_users'  => $activeUsers,
            'total_balance' => $totalBalance,
            'free_mode'     => getFreeMode($pdo),
        ]);
    }

    if ($action === 'list_users') {
        requireAdminAuth($data);
        $search = trim((string)($data['search'] ?? ''));
        $selectCols = ['id', 'account_number', "{$nameColumn} AS username"];
        if (in_array('plain_password', $columns, true)) $selectCols[] = 'plain_password';
        if (in_array('status', $columns, true)) $selectCols[] = 'status'; else $selectCols[] = "'active' AS status";
        if (in_array('role', $columns, true)) $selectCols[] = 'role'; else $selectCols[] = "'client' AS role";
        if ($balanceCol !== null) $selectCols[] = "{$balanceCol} AS balance"; else $selectCols[] = "0 AS balance";

        if ($search !== '') {
            $stmt = $pdo->prepare("SELECT " . implode(', ', $selectCols) . " FROM users WHERE account_number ILIKE :s OR {$nameColumn} ILIKE :s ORDER BY id DESC LIMIT 500");
            $stmt->execute([':s' => '%' . $search . '%']);
        } else {
            $stmt = $pdo->query("SELECT " . implode(', ', $selectCols) . " FROM users ORDER BY id DESC LIMIT 500");
        }
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($users as &$u) {
            $u['balance'] = (float)($u['balance'] ?? 0);
            $u['status'] = (string)($u['status'] ?? 'active');
            $u['plain_password'] = (string)($u['plain_password'] ?? '');
        }
        unset($u);
        send_json(['status' => 'success', 'success' => true, 'users' => $users]);
    }

    if ($action === 'delete_user') {
        requireAdminAuth($data);
        $query = trim((string)($data['account_number'] ?? $data['query'] ?? $data['username'] ?? ''));
        if ($query === '') {
            send_json(['status' => 'error', 'success' => false, 'message' => 'أدخل رقم الحساب أو اسم المستخدم للحذف.'], 400);
        }
        $user = findUserByQuery($pdo, $columns, $query, $nameColumn, $balanceCol);
        if (!$user) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'المستخدم غير موجود.'], 404);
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
        send_json([
            'status'         => 'success',
            'success'        => true,
            'message'        => 'تم حذف الحساب بنجاح.',
            'account_number' => (string)$user['account_number'],
            'username'       => (string)$user['username'],
        ]);
    }

    if ($action === 'ban' || $action === 'unban') {
        $auth = requireAdminOrAgentAuth($pdo, $columns, $nameColumn, $balanceCol, $data);
        if (!in_array('status', $columns, true)) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'عمود status غير موجود في جدول users.'], 400);
        }
        $query = trim((string)($data['account_number'] ?? $data['query'] ?? $data['username'] ?? ''));
        $user = findUserByQuery($pdo, $columns, $query, $nameColumn, $balanceCol);
        if (!$user) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'المستخدم غير موجود.'], 404);
        }
        if ($auth['mode'] === 'agent' && isAgentOrSupervisorRow($user)) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'لا يمكن تعديل بيانات الوكيل.'], 403);
        }
        $newStatus = $action === 'ban' ? 'banned' : 'active';
        $upd = $pdo->prepare("UPDATE users SET status = :status WHERE id = :id");
        $upd->execute([':status' => $newStatus, ':id' => $user['id']]);
        send_json([
            'status'      => 'success',
            'success'     => true,
            'message'     => $action === 'ban' ? 'تم حظر الحساب بنجاح.' : 'تم فك الحظر عن الحساب بنجاح.',
            'user_status' => $newStatus,
        ]);
    }

    if ($action === 'unbind_device') {
        requireAdminAuth($data);
        $query = trim((string)($data['account_number'] ?? $data['query'] ?? $data['username'] ?? ''));
        $user = findUserByQuery($pdo, $columns, $query, $nameColumn, $balanceCol);
        if (!$user) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'المستخدم غير موجود.'], 404);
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
        send_json([
            'status'          => 'success',
            'success'         => true,
            'message'         => 'تم فك ارتباط الجهاز بنجاح.',
            'cleared_records' => $cleared,
        ]);
    }

    if ($action === 'deposit' || $action === 'withdraw') {
        $auth = requireAdminOrAgentAuth($pdo, $columns, $nameColumn, $balanceCol, $data);
        $accountNumber = trim((string)($data['account_number'] ?? ''));
        $amountRaw = $data['amount'] ?? null;
        $note = trim((string)($data['note'] ?? ''));
        if ($accountNumber === '' || !is_numeric($amountRaw) || (float)$amountRaw <= 0) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'أدخل رقم الحساب ومبلغاً صحيحاً أكبر من صفر.'], 400);
        }
        if ($balanceCol === null) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'عمود الرصيد غير موجود في جدول users.'], 500);
        }
        $amount = round((float)$amountRaw, 2);
        $freeMode = getFreeMode($pdo);
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT id, account_number, {$balanceCol} AS balance" . (in_array('status', $columns, true) ? ", status" : "") . (in_array('role', $columns, true) ? ", role" : "") . " FROM users WHERE account_number = :acc FOR UPDATE");
        $stmt->execute([':acc' => $accountNumber]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            $pdo->rollBack();
            send_json(['status' => 'error', 'success' => false, 'message' => 'رقم الحساب غير موجود.'], 404);
        }
        if ($auth['mode'] === 'agent' && isAgentOrSupervisorRow($user)) {
            $pdo->rollBack();
            send_json(['status' => 'error', 'success' => false, 'message' => 'لا يمكن تعديل بيانات الوكيل.'], 403);
        }
        if (isset($user['status']) && in_array(strtolower((string)$user['status']), ['blocked', 'banned'], true)) {
            $pdo->rollBack();
            send_json(['status' => 'error', 'success' => false, 'message' => 'هذا الحساب محظور ولا يمكن تنفيذ عمليات عليه.'], 403);
        }

        $agentBalanceAfter = null;
        if ($auth['mode'] === 'agent') {
            $agentId = (int)$auth['agent']['id'];
            $aStmt = $pdo->prepare("SELECT id, account_number, {$balanceCol} AS balance FROM users WHERE id = :id FOR UPDATE");
            $aStmt->execute([':id' => $agentId]);
            $agentRow = $aStmt->fetch(PDO::FETCH_ASSOC);
            if (!$agentRow) {
                $pdo->rollBack();
                send_json(['status' => 'error', 'success' => false, 'message' => 'حساب الوكيل غير موجود.'], 404);
            }
            $agentBal = (float)$agentRow['balance'];
            if ($action === 'deposit') {
                if ($freeMode) {
                    $agentBalanceAfter = $agentBal;
                    recordTransaction($pdo, (string)$agentRow['account_number'], $amount, 'deposit', 'شحن مجاني (بدون خصم) لحساب ' . $accountNumber);
                } else {
                    if ($agentBal < $amount) {
                        $pdo->rollBack();
                        send_json(['status' => 'error', 'success' => false, 'message' => 'رصيدك غير كافٍ لإتمام الشحن.'], 400);
                    }
                    $agentBalanceAfter = round($agentBal - $amount, 2);
                    $updAgent = $pdo->prepare("UPDATE users SET {$balanceCol} = :bal WHERE id = :id");
                    $updAgent->execute([':bal' => $agentBalanceAfter, ':id' => $agentId]);
                    recordTransaction($pdo, (string)$agentRow['account_number'], $amount, 'withdraw', 'خصم شحن لحساب ' . $accountNumber);
                }
            } else {
                $agentBalanceAfter = $agentBal;
            }
        }

        $currentBalance = (float)$user['balance'];
        if ($action === 'withdraw' && !$freeMode && $currentBalance < $amount) {
            $pdo->rollBack();
            send_json(['status' => 'error', 'success' => false, 'message' => 'الرصيد غير كافٍ لإتمام السحب.'], 400);
        }
        $newBalance = $freeMode
            ? $currentBalance
            : ($action === 'deposit' ? round($currentBalance + $amount, 2) : round($currentBalance - $amount, 2));

        if (!$freeMode) {
            $update = $pdo->prepare("UPDATE users SET {$balanceCol} = :balance WHERE id = :id");
            $update->execute([':balance' => $newBalance, ':id' => $user['id']]);
        }
        $txType = $action === 'deposit' ? 'deposit' : 'withdraw';
        $defaultDesc = ($freeMode ? 'تحويل في الوضع المجاني بدون خصم: ' : '') . ($action === 'deposit' ? 'شحن رصيد' : 'سحب رصيد');
        recordTransaction($pdo, (string)$user['account_number'], $amount, $txType, $note !== '' ? $note : $defaultDesc);
        $pdo->commit();

        $resp = [
            'status'         => 'success',
            'success'        => true,
            'message'        => $freeMode
                ? 'تمت العملية بنجاح (الوضع المجاني مفعل بدون خصم من الرصيد).'
                : ($action === 'deposit' ? 'تم شحن الرصيد بنجاح.' : 'تم سحب الرصيد بنجاح.'),
            'account_number' => (string)$user['account_number'],
            'amount'         => $amount,
            'balance'        => $newBalance,
            'free_mode'      => $freeMode,
        ];
        if ($agentBalanceAfter !== null) {
            $resp['agent_balance'] = $agentBalanceAfter;
        }
        send_json($resp);
    }

    if ($action === 'bulk_deposit') {
        requireAdminAuth($data);
        $amountRaw = $data['amount'] ?? null;
        if (!is_numeric($amountRaw) || (float)$amountRaw <= 0) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'أدخل مبلغاً صحيحاً أكبر من صفر للشحن الجماعي.'], 400);
        }
        if ($balanceCol === null) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'عمود الرصيد غير موجود.'], 500);
        }
        $amount = round((float)$amountRaw, 2);
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("UPDATE users SET {$balanceCol} = COALESCE({$balanceCol}, 0) + :amt");
        $stmt->execute([':amt' => $amount]);
        $count = $stmt->rowCount();
        $pdo->commit();
        send_json([
            'status'  => 'success',
            'success' => true,
            'message' => "تم شحن جميع المستخدمين ({$count}) بمبلغ {$amount} بنجاح.",
            'count'   => $count,
        ]);
    }

    if ($action === 'bulk_ban' || $action === 'bulk_unban') {
        requireAdminAuth($data);
        if (!in_array('status', $columns, true)) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'عمود status غير موجود.'], 400);
        }
        $newStatus = $action === 'bulk_ban' ? 'banned' : 'active';
        $hasRole = in_array('role', $columns, true);
        $sql = $hasRole
            ? "UPDATE users SET status = :st WHERE COALESCE(LOWER(role), 'client') NOT IN ('agent', 'supervisor')"
            : "UPDATE users SET status = :st";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':st' => $newStatus]);
        $count = $stmt->rowCount();
        send_json([
            'status'  => 'success',
            'success' => true,
            'message' => $action === 'bulk_ban'
                ? "تم حظر جميع المستخدمين ({$count}) دفعة واحدة."
                : "تم فك حظر جميع المستخدمين ({$count}) دفعة واحدة.",
            'count'   => $count,
        ]);
    }

    if ($action === 'bulk_reset_balance') {
        requireAdminAuth($data);
        if ($balanceCol === null) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'عمود الرصيد غير موجود.'], 500);
        }
        $stmt = $pdo->query("UPDATE users SET {$balanceCol} = 0");
        $count = $stmt->rowCount();
        send_json([
            'status'  => 'success',
            'success' => true,
            'message' => "تم تصفير أرصدة جميع المستخدمين ({$count}) إلى 0.",
            'count'   => $count,
        ]);
    }

    if ($action === 'bulk_unbind_device') {
        requireAdminAuth($data);
        $pdo->beginTransaction();
        $count = 0;
        if (!empty($deviceCols)) {
            $sets = array_map(fn($c) => "{$c} = NULL", $deviceCols);
            $count = $pdo->exec("UPDATE users SET " . implode(', ', $sets));
        }
        foreach (['user_devices', 'devices'] as $tbl) {
            $exists = $pdo->prepare("SELECT to_regclass(:t)");
            $exists->execute([':t' => 'public.' . $tbl]);
            if ($exists->fetchColumn()) {
                $pdo->exec("DELETE FROM {$tbl}");
            }
        }
        $pdo->commit();
        send_json([
            'status'  => 'success',
            'success' => true,
            'message' => "تم فك ارتباط الأجهزة عن جميع المستخدمين ({$count}).",
            'count'   => $count,
        ]);
    }

    if ($action === 'bulk_delete_users') {
        requireAdminAuth($data);
        $hasRole = in_array('role', $columns, true);
        $pdo->beginTransaction();
        if ($hasRole) {
            if ($pdo->query("SELECT to_regclass('public.transactions')")->fetchColumn()) {
                $pdo->exec("DELETE FROM transactions WHERE account_number IN (SELECT account_number FROM users WHERE COALESCE(LOWER(role), 'client') NOT IN ('agent', 'supervisor'))");
            }
            $count = $pdo->exec("DELETE FROM users WHERE COALESCE(LOWER(role), 'client') NOT IN ('agent', 'supervisor')");
        } else {
            if ($pdo->query("SELECT to_regclass('public.transactions')")->fetchColumn()) {
                $pdo->exec("DELETE FROM transactions");
            }
            $count = $pdo->exec("DELETE FROM users");
        }
        $pdo->commit();
        send_json([
            'status'  => 'success',
            'success' => true,
            'message' => "تم حذف المستخدمين ({$count}) جماعياً.",
            'count'   => $count,
        ]);
    }

    if ($action === 'assign_supervisor') {
        requireAdminAuth($data);
        $account = trim((string)($data['account_number'] ?? ''));
        if ($account === '') {
            send_json(['status' => 'error', 'success' => false, 'message' => 'أدخل رقم الحساب.'], 400);
        }
        $user = findUserByQuery($pdo, $columns, $account, $nameColumn, $balanceCol);
        if (!$user) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'المستخدم غير موجود.'], 404);
        }
        if (!in_array('role', $columns, true)) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'عمود role غير موجود في جدول users.'], 400);
        }
        $upd = $pdo->prepare("UPDATE users SET role = 'supervisor' WHERE id = :id");
        $upd->execute([':id' => $user['id']]);
        send_json([
            'status'         => 'success',
            'success'        => true,
            'message'        => 'تم تعيين المشرف بنجاح ✅',
            'account_number' => (string)$user['account_number'],
            'username'       => (string)$user['username'],
            'balance'        => $balanceCol !== null ? (float)($user['balance'] ?? 0) : 0,
        ]);
    }

    if ($action === 'list_supervisors') {
        requireAdminAuth($data);
        if (!in_array('role', $columns, true)) {
            send_json(['status' => 'success', 'success' => true, 'supervisors' => []]);
        }
        $balExpr = $balanceCol !== null ? "{$balanceCol} AS balance" : "0 AS balance";
        $stmt = $pdo->query("SELECT id, account_number, {$nameColumn} AS username, {$balExpr} FROM users WHERE role IN ('supervisor', 'agent') ORDER BY id DESC");
        $supervisors = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($supervisors as &$s) {
            $s['balance'] = (float)($s['balance'] ?? 0);
        }
        unset($s);
        send_json(['status' => 'success', 'success' => true, 'supervisors' => $supervisors]);
    }

    if ($action === 'register' || $action === 'send_otp' || $action === 'admin_create_user') {
        $username = trim((string)($data['username'] ?? ''));
        $password = (string)($data['password'] ?? '');

        if ($username === '' || $password === '') {
            send_json(['status' => 'error', 'success' => false, 'message' => 'الرجاء إدخال اسم المستخدم وكلمة المرور.'], 400);
        }
        if (mb_strlen($password) < 4) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'كلمة المرور يجب أن تكون 4 أحرف على الأقل.'], 400);
        }
        $check = $pdo->prepare("SELECT id FROM users WHERE LOWER({$nameColumn}) = LOWER(:username) LIMIT 1");
        $check->execute([':username' => $username]);
        if ($check->fetch()) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'اسم المستخدم مسجل مسبقاً، اختر اسماً آخر.'], 409);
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

        send_json([
            'status'         => 'success',
            'success'        => true,
            'message'        => 'تم إنشاء الحساب بنجاح',
            'account_number' => $user['account_number'],
            'username'       => $user['username'],
            'password'       => $password,
            'balance'        => $initialBalance,
        ], 201);
    }

    send_json(['status' => 'error', 'success' => false, 'message' => 'إجراء غير مدعوم.'], 400);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log("register.php error: " . $e->getMessage());
    send_json([
        'status'  => 'error',
        'success' => false,
        'message' => 'حدث خطأ أثناء تنفيذ العملية.',
        'debug'   => $e->getMessage(),
    ], 500);
}
