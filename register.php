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

const INITIAL_ACCOUNT_BALANCE = 2000.00;
const ADMIN_PANEL_PASSWORD = 'Meka#Pro@2026!Admin';
const SUPERVISOR_PASSWORD = 'Meka#Pro@2026!Supervisor';

function getTableColumns(PDO $pdo, string $tableName): array
{
    $stmt = $pdo->prepare("
        SELECT column_name
        FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = :tbl
    ");
    $stmt->execute([':tbl' => $tableName]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

function ensureAuditTables(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS agent_logs (
            id SERIAL PRIMARY KEY,
            agent_account VARCHAR(64) NOT NULL,
            action_type VARCHAR(64) NOT NULL,
            target_account VARCHAR(64) DEFAULT '',
            target_name VARCHAR(255) DEFAULT '',
            target_password VARCHAR(255) DEFAULT '',
            amount NUMERIC(20,2) DEFAULT 0,
            details TEXT DEFAULT '',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS transactions (
            id SERIAL PRIMARY KEY,
            account_number VARCHAR(64) NOT NULL,
            sender_name VARCHAR(255) DEFAULT '',
            recipient_account VARCHAR(64) DEFAULT '',
            amount NUMERIC(20,2) NOT NULL DEFAULT 0,
            type VARCHAR(32) NOT NULL DEFAULT 'transfer',
            description TEXT DEFAULT '',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
}

function logAgentAction(
    PDO $pdo,
    ?array $auth,
    string $actionType,
    string $targetAccount = '',
    string $targetName = '',
    string $targetPassword = '',
    float $amount = 0,
    string $details = ''
): void {
    if (!$auth || ($auth['mode'] ?? '') !== 'agent' || empty($auth['agent'])) return;
    $agentAcc = (string)($auth['agent']['account_number'] ?? '');
    if ($agentAcc === '') return;
    try {
        ensureAuditTables($pdo);
        $stmt = $pdo->prepare("
            INSERT INTO agent_logs (agent_account, action_type, target_account, target_name, target_password, amount, details)
            VALUES (:agent, :type, :target, :tname, :tpass, :amt, :details)
        ");
        $stmt->execute([
            ':agent'   => $agentAcc,
            ':type'    => $actionType,
            ':target'  => $targetAccount,
            ':tname'   => $targetName,
            ':tpass'   => $targetPassword,
            ':amt'     => $amount,
            ':details' => $details,
        ]);
    } catch (Throwable $e) {
        error_log("logAgentAction error: " . $e->getMessage());
    }
}

function recordTransaction(
    PDO $pdo,
    string $accountNumber,
    float $amount,
    string $type,
    string $description,
    string $senderName = '',
    string $recipientAccount = ''
): void {
    try {
        ensureAuditTables($pdo);
        $txCols = getTableColumns($pdo, 'transactions');

        $accCol = in_array('account_number', $txCols, true)
            ? 'account_number'
            : (in_array('from_account', $txCols, true) ? 'from_account' : null);

        $recCol = in_array('recipient_account', $txCols, true)
            ? 'recipient_account'
            : (in_array('to_account', $txCols, true) ? 'to_account' : null);

        $insertCols = [];
        $params = [];

        if ($accCol !== null) {
            $insertCols[] = $accCol;
            $params[':acc'] = $accountNumber;
        }
        if (in_array('sender_name', $txCols, true)) {
            $insertCols[] = 'sender_name';
            $params[':sname'] = $senderName;
        }
        if ($recCol !== null) {
            $insertCols[] = $recCol;
            $params[':rec'] = $recipientAccount;
        }
        if (in_array('amount', $txCols, true)) {
            $insertCols[] = 'amount';
            $params[':amount'] = $amount;
        }
        if (in_array('type', $txCols, true)) {
            $insertCols[] = 'type';
            $params[':type'] = $type;
        }
        if (in_array('description', $txCols, true)) {
            $insertCols[] = 'description';
            $params[':desc'] = $description;
        }

        if (empty($insertCols)) return;

        $placeholders = array_map(function ($col) use ($accCol, $recCol) {
            if ($col === $accCol) return ':acc';
            if ($col === $recCol) return ':rec';
            return ':' . match ($col) {
                'sender_name' => 'sname',
                'amount'      => 'amount',
                'type'        => 'type',
                'description' => 'desc',
                default       => $col,
            };
        }, $insertCols);

        $sql = sprintf(
            "INSERT INTO transactions (%s) VALUES (%s)",
            implode(', ', $insertCols),
            implode(', ', $placeholders)
        );
        $tx = $pdo->prepare($sql);
        $tx->execute($params);
    } catch (Throwable $e) {
        error_log("recordTransaction error: " . $e->getMessage());
    }
}

function generateReferenceNumber(string $accountNumber): string
{
    $prefixes = ['04001', '04530', '00331', '01001'];
    return $prefixes[array_rand($prefixes)] . $accountNumber . '0001';
}

function getUsersColumns(PDO $pdo): array
{
    return getTableColumns($pdo, 'users');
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
    if (($data['client_mode'] ?? '') === 'agent') return false;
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
    if (($data['client_mode'] ?? '') === 'agent') {
        $agent = verifyAgentSession($pdo, $columns, $nameColumn, $balanceCol, $data);
        if ($agent !== null) {
            return ['mode' => 'agent', 'agent' => $agent];
        }
        send_json(['status' => 'error', 'success' => false, 'message' => 'جلسة الوكيل غير صالحة.'], 401);
    }
    if (isAdminAuthenticated($data)) {
        return ['mode' => 'admin', 'agent' => null];
    }
    $agent = verifyAgentSession($pdo, $columns, $nameColumn, $balanceCol, $data);
    if ($agent !== null) {
        return ['mode' => 'agent', 'agent' => $agent];
    }
    send_json(['status' => 'error', 'success' => false, 'message' => 'غير مصرح لك بتنفيذ هذه العملية.'], 401);
}

function enforceRegistrationGuard(array $data, bool $isPrivilegedCreator): void
{
    if (!empty($data['website'] ?? '')) {
        send_json(['status' => 'error', 'success' => false, 'message' => 'طلب غير صالح.'], 400);
    }
    if ($isPrivilegedCreator) {
        return;
    }
    $ip = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    $rlFile = sys_get_temp_dir() . '/meka_reg_' . md5($ip) . '.json';
    $now = time();
    $windowSeconds = 600;
    $maxHits = 3;

    $hits = [];
    if (file_exists($rlFile)) {
        $decoded = json_decode((string)file_get_contents($rlFile), true);
        if (is_array($decoded)) {
            $hits = array_values(array_filter($decoded, fn($t) => is_int($t) && ($now - $t) < $windowSeconds));
        }
    }
    if (count($hits) >= $maxHits) {
        send_json(['status' => 'error', 'success' => false, 'message' => 'تم تجاوز حد إنشاء الحسابات، حاول لاحقاً.'], 429);
    }
    $hits[] = $now;
    file_put_contents($rlFile, json_encode($hits), LOCK_EX);
}

$rawInput = file_get_contents('php://input');
$data = json_decode((string)$rawInput, true);
if (!is_array($data)) $data = $_POST;

$allowedActions = [
    'register','admin_create_user','create_vip_account','send_otp','admin_login','admin_logout',
    'admin_stats','list_users','delete_user','update_user','deposit','withdraw','search',
    'ban','unban','unbind_device','assign_supervisor','list_supervisors','agent_report',
    'list_transactions','user_transfers','agent_login',
    'bulk_deposit','bulk_ban','bulk_unban','bulk_reset_balance','bulk_unbind_device','bulk_delete_users',
    'get_free_mode','toggle_free_mode'
];
$action = strtolower(trim((string)($data['action'] ?? 'register')));
if (!in_array($action, $allowedActions, true)) $action = 'register';

try {
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        send_json(['status' => 'error', 'success' => false, 'message' => 'فشل الاتصال بقاعدة البيانات.'], 500);
    }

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
        if ($account === '') send_json(['status' => 'error', 'success' => false, 'message' => 'أدخل رقم الحساب'], 400);
        $user = findUserByQuery($pdo, $columns, $account, $nameColumn, $balanceCol);
        if (!$user) send_json(['status' => 'error', 'success' => false, 'message' => 'الحساب غير موجود'], 404);
        if (!isAgentOrSupervisorRow($user)) send_json(['status' => 'error', 'success' => false, 'message' => 'هذا الحساب ليس وكيلاً أو مشرفاً بعد.'], 403);
        if (isset($user['status']) && in_array(strtolower((string)$user['status']), ['blocked', 'banned'], true)) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'هذا الحساب محظور.'], 403);
        }
        $primaryDevCol = $deviceCols[0] ?? null;
        if ($primaryDevCol !== null && $deviceId !== '') {
            $boundDevice = trim((string)($user[$primaryDevCol] ?? ''));
            if ($boundDevice === '') {
                $pdo->prepare("UPDATE users SET {$primaryDevCol} = :dev WHERE id = :id")->execute([':dev' => $deviceId, ':id' => $user['id']]);
            } elseif (!hash_equals($boundDevice, $deviceId)) {
                send_json(['status' => 'error', 'success' => false, 'message' => 'هذا الحساب مرتبط بجهاز آخر.'], 403);
            }
        }
        $_SESSION['meka_agent_account'] = (string)$user['account_number'];
        send_json([
            'status' => 'success', 'success' => true,
            'account_number' => (string)$user['account_number'],
            'username' => (string)$user['username'],
            'status_user' => (string)($user['status'] ?? 'active'),
            'role' => 'agent',
            'balance' => $balanceCol !== null ? (float)($user['balance'] ?? 0) : 0,
            'free_mode' => getFreeMode($pdo),
        ]);
    }

    if ($action === 'get_free_mode') {
        requireAdminAuth($data);
        send_json(['status' => 'success', 'success' => true, 'free_mode' => getFreeMode($pdo)]);
    }

    if ($action === 'toggle_free_mode') {
        requireAdminAuth($data);
        $next = getFreeMode($pdo) ? 0 : 1;
        setFreeMode($pdo, $next);
        send_json([
            'status' => 'success', 'success' => true, 'free_mode' => (bool)$next,
            'message' => $next ? 'تم تفعيل الوضع المجاني (تحويل بدون خصم من الرصيد).' : 'تم إلغاء الوضع المجاني (العودة إلى خصم الرصيد).',
        ]);
    }

    if ($action === 'search') {
        $q = trim((string)($data['query'] ?? $data['account_number'] ?? $data['username'] ?? ''));
        if ($q === '') send_json(['status' => 'error', 'success' => false, 'message' => 'أدخل رقم الحساب أو اسم المستخدم.'], 400);
        $user = findUserByQuery($pdo, $columns, $q, $nameColumn, $balanceCol);
        if (!$user) send_json(['status' => 'error', 'success' => false, 'message' => 'المستخدم غير موجود.'], 404);
        $agentAuth = verifyAgentSession($pdo, $columns, $nameColumn, $balanceCol, $data);
        if ($agentAuth) {
            logAgentAction($pdo, ['mode' => 'agent', 'agent' => $agentAuth], 'search', (string)$user['account_number'], (string)$user['username'], '', 0, 'بحث عن حساب');
        }
        send_json([
            'status' => 'success', 'success' => true,
            'account_number' => (string)$user['account_number'],
            'username' => (string)$user['username'],
            'plain_password' => (string)($user['plain_password'] ?? ''),
            'user_status' => (string)($user['status'] ?? 'active'),
            'balance' => $balanceCol !== null ? (float)($user['balance'] ?? 0) : 0,
            'free_mode' => getFreeMode($pdo),
        ]);
    }

    if ($action === 'user_transfers') {
        requireAdminOrAgentAuth($pdo, $columns, $nameColumn, $balanceCol, $data);
        $acc = trim((string)($data['account_number'] ?? ''));
        if ($acc === '') send_json(['status' => 'error', 'success' => false, 'message' => 'رقم الحساب مطلوب.'], 400);

        $txCols = getTableColumns($pdo, 'transactions');
        if (empty($txCols)) {
            send_json(['status' => 'success', 'success' => true, 'transfers' => []]);
        }

        $accCol = in_array('account_number', $txCols, true)
            ? 'account_number'
            : (in_array('from_account', $txCols, true) ? 'from_account' : null);
        $recCol = in_array('recipient_account', $txCols, true)
            ? 'recipient_account'
            : (in_array('to_account', $txCols, true) ? 'to_account' : null);
        $amtExpr = in_array('amount', $txCols, true) ? 'amount' : '0';
        $timeExpr = in_array('created_at', $txCols, true)
            ? 'created_at'
            : (in_array('date', $txCols, true) ? 'date' : "''");
        $orderCol = in_array('id', $txCols, true) ? 'id DESC' : '1 DESC';

        $conds = [];
        $params = [];
        if ($accCol !== null) { $conds[] = "{$accCol} = :acc"; $params[':acc'] = $acc; }
        if ($recCol !== null) { $conds[] = "{$recCol} = :rec"; $params[':rec'] = $acc; }
        if (empty($conds)) {
            send_json(['status' => 'success', 'success' => true, 'transfers' => []]);
        }

        $sql = "SELECT {$amtExpr} AS amount, {$timeExpr} AS created_at
                FROM transactions
                WHERE " . implode(' OR ', $conds) . "
                ORDER BY {$orderCol}
                LIMIT 5";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        send_json(['status' => 'success', 'success' => true, 'transfers' => $rows]);
    }

    if ($action === 'update_user') {
        $auth = requireAdminOrAgentAuth($pdo, $columns, $nameColumn, $balanceCol, $data);
        $accountNumber = trim((string)($data['account_number'] ?? ''));
        $newUsername = trim((string)($data['username'] ?? ''));
        $newPassword = (string)($data['password'] ?? '');
        if ($accountNumber === '') send_json(['status' => 'error', 'success' => false, 'message' => 'رقم الحساب مطلوب.'], 400);
        $user = findUserByQuery($pdo, $columns, $accountNumber, $nameColumn, $balanceCol);
        if (!$user) send_json(['status' => 'error', 'success' => false, 'message' => 'الحساب غير موجود.'], 404);
        if ($auth['mode'] === 'agent' && isAgentOrSupervisorRow($user)) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'لا يمكن تعديل بيانات وكيل أو مشرف.'], 403);
        }
        $sets = []; $params = [':id' => $user['id']];
        if ($newUsername !== '') {
            $sets[] = "{$nameColumn} = :username"; $params[':username'] = $newUsername;
            if (in_array('full_name', $columns, true) && $nameColumn !== 'full_name') { $sets[] = "full_name = :full_name"; $params[':full_name'] = $newUsername; }
        }
        if ($newPassword !== '') {
            if (mb_strlen($newPassword) < 4) send_json(['status' => 'error', 'success' => false, 'message' => 'كلمة المرور يجب أن تكون 4 أحرف على الأقل.'], 400);
            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
            $sets[] = "{$passColumn} = :pass_hash"; $params[':pass_hash'] = $hash;
            if (in_array('password', $columns, true) && $passColumn !== 'password') { $sets[] = "password = :password_col"; $params[':password_col'] = $hash; }
            if (in_array('plain_password', $columns, true)) { $sets[] = "plain_password = :plain_password"; $params[':plain_password'] = $newPassword; }
        }
        if (empty($sets)) send_json(['status' => 'error', 'success' => false, 'message' => 'أدخل اسم مستخدم أو كلمة مرور جديدة للتعديل.'], 400);
        $pdo->prepare("UPDATE users SET " . implode(', ', $sets) . " WHERE id = :id")->execute($params);
        logAgentAction($pdo, $auth, 'update_user', (string)$user['account_number'], $newUsername !== '' ? $newUsername : (string)$user['username'], $newPassword, 0, 'تعديل بيانات الحساب');
        send_json(['status' => 'success', 'success' => true, 'message' => 'تم تحديث بيانات الحساب بنجاح ✅']);
    }

    if ($action === 'admin_stats') {
        requireAdminAuth($data);
        $hasStatus = in_array('status', $columns, true);
        $activeUsers = (int)$pdo->query($hasStatus ? "SELECT COUNT(*) FROM users WHERE COALESCE(status, 'active') NOT IN ('blocked', 'banned')" : "SELECT COUNT(*) FROM users")->fetchColumn();
        $totalBalance = $balanceCol !== null ? (float)$pdo->query("SELECT COALESCE(SUM({$balanceCol}), 0) FROM users")->fetchColumn() : 0.0;

        $totalTx = 0;
        $todayTx = 0;
        $txCols = getTableColumns($pdo, 'transactions');
        if (!empty($txCols)) {
            $totalTx = (int)$pdo->query("SELECT COUNT(*) FROM transactions")->fetchColumn();
            if (in_array('created_at', $txCols, true)) {
                $todayTx = (int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE created_at::date = CURRENT_DATE")->fetchColumn();
            }
        }
        send_json([
            'status' => 'success', 'success' => true,
            'active_users' => $activeUsers,
            'total_balance' => $totalBalance,
            'total_transactions' => $totalTx,
            'today_transactions' => $todayTx,
            'free_mode' => getFreeMode($pdo),
        ]);
    }

    if ($action === 'list_transactions') {
        requireAdminAuth($data);
        $txCols = getTableColumns($pdo, 'transactions');
        if (empty($txCols)) {
            ensureAuditTables($pdo);
            $txCols = getTableColumns($pdo, 'transactions');
        }

        $accExpr = in_array('account_number', $txCols, true)
            ? 't.account_number'
            : (in_array('from_account', $txCols, true) ? 't.from_account' : "''");

        $recExpr = in_array('recipient_account', $txCols, true)
            ? "COALESCE(NULLIF(t.recipient_account, ''), {$accExpr})"
            : (in_array('to_account', $txCols, true) ? "COALESCE(NULLIF(t.to_account, ''), {$accExpr})" : $accExpr);

        $senderExpr = in_array('sender_name', $txCols, true)
            ? "COALESCE(NULLIF(t.sender_name, ''), u.{$nameColumn}, '')"
            : "COALESCE(u.{$nameColumn}, '')";

        $amtExpr = in_array('amount', $txCols, true) ? 't.amount' : '0';
        $typeExpr = in_array('type', $txCols, true)
            ? "COALESCE(NULLIF(t.type, ''), 'transfer')"
            : "'transfer'";
        $descExpr = in_array('description', $txCols, true) ? 't.description' : "''";
        $timeExpr = in_array('created_at', $txCols, true)
            ? 't.created_at'
            : (in_array('date', $txCols, true) ? 't.date' : "''");

        $orderCol = in_array('id', $txCols, true) ? 't.id DESC' : '1 DESC';
        $joinClause = (in_array('account_number', $txCols, true) || in_array('from_account', $txCols, true))
            ? "LEFT JOIN users u ON u.account_number = {$accExpr}"
            : "";

        $sql = "
            SELECT
                {$accExpr} AS account_number,
                {$senderExpr} AS sender_name,
                {$recExpr} AS recipient_account,
                {$amtExpr} AS amount,
                {$typeExpr} AS type,
                {$descExpr} AS description,
                {$timeExpr} AS created_at
            FROM transactions t
            {$joinClause}
            ORDER BY {$orderCol}
            LIMIT 300
        ";
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        send_json(['status' => 'success', 'success' => true, 'transactions' => $rows]);
    }

    if ($action === 'agent_report') {
        requireAdminAuth($data);
        ensureAuditTables($pdo);
        $acc = trim((string)($data['account_number'] ?? ''));
        if ($acc === '') send_json(['status' => 'error', 'success' => false, 'message' => 'رقم الحساب مطلوب'], 400);
        $agent = findUserByQuery($pdo, $columns, $acc, $nameColumn, $balanceCol);
        if (!$agent) send_json(['status' => 'error', 'success' => false, 'message' => 'الوكيل غير موجود'], 404);

        $stmt = $pdo->prepare("
            SELECT id, action_type, target_account, target_name, target_password, amount, details, created_at
            FROM agent_logs
            WHERE agent_account = :acc AND created_at::date = CURRENT_DATE
            ORDER BY id DESC
        ");
        $stmt->execute([':acc' => $agent['account_number']]);
        $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $opened = []; $deposits = []; $bans = []; $unbans = []; $deletes = []; $unbinds = []; $others = [];
        $totalDepositsToday = 0.0;
        foreach ($logs as $l) {
            $t = $l['action_type'];
            if ($t === 'create_account') $opened[] = $l;
            elseif ($t === 'deposit') { $deposits[] = $l; $totalDepositsToday += (float)$l['amount']; }
            elseif ($t === 'ban') $bans[] = $l;
            elseif ($t === 'unban') $unbans[] = $l;
            elseif ($t === 'delete_user') $deletes[] = $l;
            elseif ($t === 'unbind_device') $unbinds[] = $l;
            else $others[] = $l;
        }
        send_json([
            'status' => 'success', 'success' => true,
            'agent' => [
                'account_number' => (string)$agent['account_number'],
                'username' => (string)$agent['username'],
                'status' => (string)($agent['status'] ?? 'active'),
                'balance' => $balanceCol !== null ? (float)($agent['balance'] ?? 0) : 0,
            ],
            'summary' => [
                'opened_count' => count($opened),
                'deposits_count' => count($deposits),
                'total_deposits_today' => $totalDepositsToday,
                'bans_count' => count($bans),
                'unbans_count' => count($unbans),
                'deletes_count' => count($deletes),
                'unbinds_count' => count($unbinds),
                'others_count' => count($others),
            ],
            'opened_accounts' => $opened,
            'deposits' => $deposits,
            'bans' => $bans,
            'unbans' => $unbans,
            'deletes' => $deletes,
            'unbinds' => $unbinds,
            'others' => $others,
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
        $sql = $search !== ''
            ? "SELECT " . implode(', ', $selectCols) . " FROM users WHERE account_number ILIKE :s OR {$nameColumn} ILIKE :s ORDER BY id DESC LIMIT 500"
            : "SELECT " . implode(', ', $selectCols) . " FROM users ORDER BY id DESC LIMIT 500";
        $stmt = $pdo->prepare($sql);
        if ($search !== '') $stmt->execute([':s' => '%' . $search . '%']); else $stmt->execute();
        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($users as &$u) { $u['balance'] = (float)($u['balance'] ?? 0); $u['status'] = (string)($u['status'] ?? 'active'); $u['plain_password'] = (string)($u['plain_password'] ?? ''); }
        unset($u);
        send_json(['status' => 'success', 'success' => true, 'users' => $users]);
    }

    if ($action === 'delete_user') {
        $auth = requireAdminOrAgentAuth($pdo, $columns, $nameColumn, $balanceCol, $data);
        $query = trim((string)($data['account_number'] ?? $data['query'] ?? $data['username'] ?? ''));
        $user = findUserByQuery($pdo, $columns, $query, $nameColumn, $balanceCol);
        if (!$user) send_json(['status' => 'error', 'success' => false, 'message' => 'المستخدم غير موجود.'], 404);
        if ($auth['mode'] === 'agent' && isAgentOrSupervisorRow($user)) send_json(['status' => 'error', 'success' => false, 'message' => 'لا يمكن حذف وكيل أو مشرف.'], 403);
        $pdo->beginTransaction();
        $pdo->prepare("DELETE FROM users WHERE id = :id")->execute([':id' => $user['id']]);
        $pdo->commit();
        logAgentAction($pdo, $auth, 'delete_user', (string)$user['account_number'], (string)$user['username'], '', 0, 'حذف حساب');
        send_json(['status' => 'success', 'success' => true, 'message' => 'تم حذف الحساب بنجاح.']);
    }

    if ($action === 'ban' || $action === 'unban') {
        $auth = requireAdminOrAgentAuth($pdo, $columns, $nameColumn, $balanceCol, $data);
        $query = trim((string)($data['account_number'] ?? $data['query'] ?? $data['username'] ?? ''));
        $user = findUserByQuery($pdo, $columns, $query, $nameColumn, $balanceCol);
        if (!$user) send_json(['status' => 'error', 'success' => false, 'message' => 'المستخدم غير موجود.'], 404);
        if ($auth['mode'] === 'agent' && isAgentOrSupervisorRow($user)) send_json(['status' => 'error', 'success' => false, 'message' => 'لا يمكن تعديل بيانات الوكيل.'], 403);
        $newStatus = $action === 'ban' ? 'banned' : 'active';
        $pdo->prepare("UPDATE users SET status = :status WHERE id = :id")->execute([':status' => $newStatus, ':id' => $user['id']]);
        logAgentAction($pdo, $auth, $action, (string)$user['account_number'], (string)$user['username'], '', 0, $action === 'ban' ? 'حظر حساب' : 'فك حظر حساب');
        send_json(['status' => 'success', 'success' => true, 'message' => $action === 'ban' ? 'تم حظر الحساب بنجاح.' : 'تم فك الحظر عن الحساب بنجاح.']);
    }

    if ($action === 'unbind_device') {
        $auth = requireAdminOrAgentAuth($pdo, $columns, $nameColumn, $balanceCol, $data);
        $query = trim((string)($data['account_number'] ?? $data['query'] ?? $data['username'] ?? ''));
        $user = findUserByQuery($pdo, $columns, $query, $nameColumn, $balanceCol);
        if (!$user) send_json(['status' => 'error', 'success' => false, 'message' => 'المستخدم غير موجود.'], 404);
        if (!empty($deviceCols)) {
            $sets = array_map(fn($c) => "{$c} = NULL", $deviceCols);
            $pdo->prepare("UPDATE users SET " . implode(', ', $sets) . " WHERE id = :id")->execute([':id' => $user['id']]);
        }
        logAgentAction($pdo, $auth, 'unbind_device', (string)$user['account_number'], (string)$user['username'], '', 0, 'فك ارتباط الجهاز');
        send_json(['status' => 'success', 'success' => true, 'message' => 'تم فك ارتباط الجهاز بنجاح.']);
    }

    if ($action === 'deposit' || $action === 'withdraw') {
        $auth = requireAdminOrAgentAuth($pdo, $columns, $nameColumn, $balanceCol, $data);
        $accountNumber = trim((string)($data['account_number'] ?? ''));
        $amountRaw = $data['amount'] ?? null;
        $note = trim((string)($data['note'] ?? ''));
        if ($accountNumber === '' || !is_numeric($amountRaw) || (float)$amountRaw <= 0) send_json(['status' => 'error', 'success' => false, 'message' => 'أدخل رقم الحساب ومبلغاً صحيحاً.'], 400);
        $amount = round((float)$amountRaw, 2);
        $freeMode = getFreeMode($pdo);
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT id, account_number, {$nameColumn} AS username, {$balanceCol} AS balance" . (in_array('status', $columns, true) ? ", status" : "") . (in_array('role', $columns, true) ? ", role" : "") . " FROM users WHERE account_number = :acc FOR UPDATE");
        $stmt->execute([':acc' => $accountNumber]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) { $pdo->rollBack(); send_json(['status' => 'error', 'success' => false, 'message' => 'رقم الحساب غير موجود.'], 404); }
        if ($auth['mode'] === 'agent' && isAgentOrSupervisorRow($user)) { $pdo->rollBack(); send_json(['status' => 'error', 'success' => false, 'message' => 'لا يمكن تعديل بيانات الوكيل.'], 403); }

        $agentBalanceAfter = null;
        $senderAcc = 'ADMIN';
        $senderName = 'المدير';
        if ($auth['mode'] === 'agent') {
            $agentId = (int)$auth['agent']['id'];
            $senderAcc = (string)$auth['agent']['account_number'];
            $senderName = (string)$auth['agent']['username'];
            $aStmt = $pdo->prepare("SELECT id, account_number, {$balanceCol} AS balance FROM users WHERE id = :id FOR UPDATE");
            $aStmt->execute([':id' => $agentId]);
            $agentRow = $aStmt->fetch(PDO::FETCH_ASSOC);
            $agentBal = (float)$agentRow['balance'];
            if ($action === 'deposit') {
                if ($agentBal < $amount) {
                    $pdo->rollBack();
                    send_json(['status' => 'error', 'success' => false, 'message' => 'رصيدك غير كافٍ.'], 400);
                }
                $agentBalanceAfter = round($agentBal - $amount, 2);
                $updAgent = $pdo->prepare("UPDATE users SET {$balanceCol} = :bal WHERE id = :id");
                $updAgent->execute([':bal' => $agentBalanceAfter, ':id' => $agentId]);
            } else {
                $agentBalanceAfter = $agentBal;
            }
        }

        $currentBalance = (float)$user['balance'];
        if ($action === 'withdraw' && !$freeMode && $currentBalance < $amount) { $pdo->rollBack(); send_json(['status' => 'error', 'success' => false, 'message' => 'الرصيد غير كافٍ.'], 400); }
        $newBalance = $action === 'deposit' ? round($currentBalance + $amount, 2) : ($freeMode ? $currentBalance : round($currentBalance - $amount, 2));
        $pdo->prepare("UPDATE users SET {$balanceCol} = :balance WHERE id = :id")->execute([':balance' => $newBalance, ':id' => $user['id']]);

        recordTransaction($pdo, $senderAcc, $amount, $action, $note !== '' ? $note : ($action === 'deposit' ? 'شحن رصيد' : 'سحب رصيد'), $senderName, (string)$user['account_number']);
        logAgentAction($pdo, $auth, $action, (string)$user['account_number'], (string)$user['username'], '', $amount, $note);
        $pdo->commit();

        $resp = ['status' => 'success', 'success' => true, 'message' => 'تمت العملية بنجاح.', 'balance' => $newBalance, 'free_mode' => $freeMode];
        if ($agentBalanceAfter !== null) $resp['agent_balance'] = $agentBalanceAfter;
        send_json($resp);
    }

    if ($action === 'bulk_deposit') {
        requireAdminAuth($data);
        $amt = round((float)($data['amount'] ?? 0), 2);
        if ($amt <= 0) send_json(['status' => 'error', 'success' => false, 'message' => 'أدخل مبلغاً صحيحاً.'], 400);
        $pdo->prepare("UPDATE users SET {$balanceCol} = COALESCE({$balanceCol}, 0) + :amt")->execute([':amt' => $amt]);
        send_json(['status' => 'success', 'success' => true, 'message' => "تم شحن جميع المستخدمين بمبلغ {$amt}."]);
    }
    if ($action === 'bulk_ban' || $action === 'bulk_unban') {
        requireAdminAuth($data);
        $st = $action === 'bulk_ban' ? 'banned' : 'active';
        $pdo->prepare("UPDATE users SET status = :st WHERE COALESCE(LOWER(role), 'client') NOT IN ('agent', 'supervisor')")->execute([':st' => $st]);
        send_json(['status' => 'success', 'success' => true, 'message' => $action === 'bulk_ban' ? 'تم حظر جميع المستخدمين.' : 'تم فك حظر جميع المستخدمين.']);
    }
    if ($action === 'bulk_reset_balance') {
        requireAdminAuth($data);
        $pdo->exec("UPDATE users SET {$balanceCol} = 0");
        send_json(['status' => 'success', 'success' => true, 'message' => 'تم تصفير جميع الأرصدة.']);
    }
    if ($action === 'bulk_unbind_device') {
        requireAdminAuth($data);
        if (!empty($deviceCols)) {
            $sets = array_map(fn($c) => "{$c} = NULL", $deviceCols);
            $pdo->exec("UPDATE users SET " . implode(', ', $sets));
        }
        send_json(['status' => 'success', 'success' => true, 'message' => 'تم فك ارتباط جميع الأجهزة.']);
    }
    if ($action === 'bulk_delete_users') {
        requireAdminAuth($data);
        $pdo->exec("DELETE FROM users WHERE COALESCE(LOWER(role), 'client') NOT IN ('agent', 'supervisor')");
        send_json(['status' => 'success', 'success' => true, 'message' => 'تم حذف المستخدمين العاديين جماعياً.']);
    }

    if ($action === 'assign_supervisor') {
        requireAdminAuth($data);
        $acc = trim((string)($data['account_number'] ?? ''));
        $user = findUserByQuery($pdo, $columns, $acc, $nameColumn, $balanceCol);
        if (!$user) send_json(['status' => 'error', 'success' => false, 'message' => 'المستخدم غير موجود.'], 404);
        $pdo->prepare("UPDATE users SET role = 'supervisor' WHERE id = :id")->execute([':id' => $user['id']]);
        send_json(['status' => 'success', 'success' => true, 'message' => 'تم تعيين المشرف بنجاح ✅']);
    }

    if ($action === 'list_supervisors') {
        requireAdminAuth($data);
        $stmt = $pdo->query("SELECT id, account_number, {$nameColumn} AS username, {$balanceCol} AS balance FROM users WHERE role IN ('supervisor', 'agent') ORDER BY id DESC");
        send_json(['status' => 'success', 'success' => true, 'supervisors' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    if ($action === 'create_vip_account') {
        requireAdminAuth($data);

        $username = trim((string)($data['username'] ?? ''));
        $accountNumber = preg_replace('/\s+/', '', trim((string)($data['account_number'] ?? '')));
        $password = (string)($data['password'] ?? '');

        if ($username === '' || $accountNumber === '' || $password === '') {
            send_json(['status' => 'error', 'success' => false, 'message' => 'يرجى إدخال اسم المستخدم ورقم الحساب وكلمة المرور.'], 400);
        }
        if (!preg_match('/^[A-Za-z0-9_-]{3,20}$/', $accountNumber)) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'رقم الحساب يجب أن يكون من 3 إلى 20 خانة (أرقام أو حروف إنجليزية).'], 400);
        }
        if (mb_strlen($password) < 4) {
            send_json(['status' => 'error', 'success' => false, 'message' => 'كلمة المرور يجب أن تكون 4 أحرف على الأقل.'], 400);
        }

        $checkStmt = $pdo->prepare("SELECT id, account_number, {$nameColumn} AS username FROM users WHERE account_number = :acc OR LOWER({$nameColumn}) = LOWER(:user) LIMIT 1");
        $checkStmt->execute([':acc' => $accountNumber, ':user' => $username]);
        $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            $msg = ($existing['account_number'] === $accountNumber)
                ? 'رقم الحساب مستخدم مسبقاً، اختر رقماً آخر.'
                : 'اسم المستخدم مستخدم مسبقاً.';
            send_json(['status' => 'duplicate', 'success' => false, 'message' => $msg], 409);
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $referenceNumber = generateReferenceNumber($accountNumber);
        $fullAccountNumber = $accountNumber . '0001';
        $initialBalance = isset($data['balance']) && is_numeric($data['balance']) ? round((float)$data['balance'], 2) : INITIAL_ACCOUNT_BALANCE;

        $insertCols = ['account_number', $nameColumn, $passColumn];
        $params = [':account_number' => $accountNumber, ':username' => $username, ':password_hash' => $passwordHash];
        $optionalMap = [
            'full_name' => [':full_name', $username],
            'password' => [':password', $passwordHash],
            'plain_password' => [':plain_password', $password],
            'account_type' => [':account_type', 'vip'],
            'reference_number' => [':reference_number', $referenceNumber],
            'full_account_number' => [':full_account_number', $fullAccountNumber],
            'balance' => [':balance', $initialBalance],
            'account_balance' => [':account_balance', $initialBalance],
            'status' => [':status', 'active'],
            'role' => [':role', 'vip'],
            'welcome_message' => [':welcome_message', 'أهلاً بك في حساب VIP المميز!'],
        ];
        foreach ($optionalMap as $col => [$ph, $val]) {
            if ($col === $nameColumn || $col === $passColumn) continue;
            if (in_array($col, $columns, true)) { $insertCols[] = $col; $params[$ph] = $val; }
        }
        $placeholders = array_map(fn($col) => $col === $nameColumn ? ':username' : ($col === $passColumn ? ':password_hash' : ':' . $col), $insertCols);

        $pdo->beginTransaction();
        $sql = sprintf("INSERT INTO users (%s) VALUES (%s) RETURNING id, account_number, %s AS username", implode(', ', $insertCols), implode(', ', $placeholders), $nameColumn);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        $pdo->commit();

        send_json([
            'status' => 'success',
            'success' => true,
            'message' => 'تم إنشاء حساب مميز بنجاح',
            'account_number' => $user['account_number'],
            'username' => $user['username'],
            'account_type' => 'vip',
            'role' => 'vip',
            'balance' => $initialBalance,
        ], 201);
    }

    if ($action === 'register' || $action === 'send_otp' || $action === 'admin_create_user') {
        $agentAuth = verifyAgentSession($pdo, $columns, $nameColumn, $balanceCol, $data);
        $isPrivileged = isAdminAuthenticated($data) || ($agentAuth !== null);
        enforceRegistrationGuard($data, $isPrivileged);

        $username = trim((string)($data['username'] ?? ''));
        $password = (string)($data['password'] ?? '');
        if ($username === '' || $password === '') send_json(['status' => 'error', 'success' => false, 'message' => 'الرجاء إدخال اسم المستخدم وكلمة المرور.'], 400);

        if (!$isPrivileged) {
            $blockedName = str_contains($username, '$') || preg_match('/^t_[a-z0-9]{6,}$/i', $username);
            $blockedPass = ($password === 'Test1234');
            if ($blockedName || $blockedPass) {
                send_json(['status' => 'error', 'success' => false, 'message' => 'بيانات التسجيل غير مسموحة.'], 400);
            }
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $customAccount = preg_replace('/\s+/', '', trim((string)($data['account_number'] ?? '')));
        if ($action === 'admin_create_user' && isAdminAuthenticated($data) && $customAccount !== '') {
            if (!preg_match('/^[A-Za-z0-9_-]{3,20}$/', $customAccount)) {
                send_json(['status' => 'error', 'success' => false, 'message' => 'رقم الحساب غير صالح.'], 400);
            }
            $checkAcc = $pdo->prepare("SELECT id FROM users WHERE account_number = :acc LIMIT 1");
            $checkAcc->execute([':acc' => $customAccount]);
            if ($checkAcc->fetch()) {
                send_json(['status' => 'duplicate', 'success' => false, 'message' => 'رقم الحساب مستخدم مسبقاً.'], 409);
            }
            $accountNumber = $customAccount;
        } else {
            do {
                $accountNumber = (string)random_int(1000000, 9999999);
                $checkAcc = $pdo->prepare("SELECT id FROM users WHERE account_number = :acc LIMIT 1");
                $checkAcc->execute([':acc' => $accountNumber]);
            } while ($checkAcc->fetch());
        }
        $referenceNumber = generateReferenceNumber($accountNumber);
        $fullAccountNumber = $accountNumber . '0001';
        $initialBalance = INITIAL_ACCOUNT_BALANCE;

        $insertCols = ['account_number', $nameColumn, $passColumn];
        $params = [':account_number' => $accountNumber, ':username' => $username, ':password_hash' => $passwordHash];
        $optionalMap = [
            'full_name' => [':full_name', $username],
            'password' => [':password', $passwordHash],
            'plain_password' => [':plain_password', $password],
            'account_type' => [':account_type', 'savings'],
            'reference_number' => [':reference_number', $referenceNumber],
            'full_account_number' => [':full_account_number', $fullAccountNumber],
            'balance' => [':balance', $initialBalance],
            'account_balance' => [':account_balance', $initialBalance],
            'status' => [':status', 'active'],
            'role' => [':role', 'client'],
            'welcome_message' => [':welcome_message', 'أهلاً بك في دولة ماكس!'],
        ];
        foreach ($optionalMap as $col => [$ph, $val]) {
            if ($col === $nameColumn || $col === $passColumn) continue;
            if (in_array($col, $columns, true)) { $insertCols[] = $col; $params[$ph] = $val; }
        }
        $placeholders = array_map(fn($col) => $col === $nameColumn ? ':username' : ($col === $passColumn ? ':password_hash' : ':' . $col), $insertCols);
        $pdo->beginTransaction();
        $sql = sprintf("INSERT INTO users (%s) VALUES (%s) RETURNING id, account_number, %s AS username", implode(', ', $insertCols), implode(', ', $placeholders), $nameColumn);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($agentAuth) {
            logAgentAction($pdo, ['mode' => 'agent', 'agent' => $agentAuth], 'create_account', (string)$user['account_number'], (string)$user['username'], $password, $initialBalance, 'فتح حساب جديد');
        }
        $pdo->commit();
        send_json(['status' => 'success', 'success' => true, 'message' => 'تم إنشاء الحساب بنجاح', 'account_number' => $user['account_number'], 'username' => $user['username'], 'password' => $password, 'balance' => $initialBalance], 201);
    }

    send_json(['status' => 'error', 'success' => false, 'message' => 'إجراء غير مدعوم.'], 400);
} catch (Throwable $e) {
    if (isset($pdo) && ($pdo instanceof PDO) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('register/api error: ' . $e->getMessage());
    send_json(['status' => 'error', 'success' => false, 'message' => 'حدث خطأ أثناء تنفيذ العملية.'], 500);
}
