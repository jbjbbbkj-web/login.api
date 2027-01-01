<?php
// ================================================================
// Meka Pro - API Backend (PostgreSQL / PDO + حماية طلبات)
// ================================================================

declare(strict_types=1);

header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("X-Content-Type-Options: nosniff");
error_reporting(E_ALL);
ini_set('display_errors', '0');

session_start();

function respond(array $payload, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

register_shutdown_function(function () {
    $err = error_get_last();
    if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log("PHP Fatal: {$err['message']} in " . basename($err['file'] ?? '') . ":" . ($err['line'] ?? 0));
        if (!headers_sent()) {
            header("Content-Type: application/json; charset=utf-8");
            http_response_code(500);
        }
        echo json_encode([
            "status"  => "error",
            "success" => false,
            "message" => "خطأ داخلي في الخادم."
        ], JSON_UNESCAPED_UNICODE);
    }
});

// ==================== Rate Limiting لكل IP ====================
function enforceRateLimit(string $bucket, int $maxHits, int $windowSec): void
{
    $ip = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    $file = sys_get_temp_dir() . '/meka_rl_' . $bucket . '_' . md5($ip) . '.json';
    $now = time();
    $hits = [];

    if (is_file($file)) {
        $decoded = json_decode((string)file_get_contents($file), true);
        if (is_array($decoded)) {
            $hits = array_values(array_filter($decoded, static fn($t) => is_int($t) && ($now - $t) < $windowSec));
        }
    }

    if (count($hits) >= $maxHits) {
        respond([
            "status"  => "error",
            "success" => false,
            "message" => "تم تجاوز الحد المسموح للطلبات، حاول لاحقاً."
        ], 429);
    }

    $hits[] = $now;
    file_put_contents($file, json_encode($hits), LOCK_EX);
}

// ==================== قراءة المدخلات (JSON / POST / GET) ====================
$rawBody = (string)file_get_contents('php://input');
$jsonBody = json_decode($rawBody, true);
$in = is_array($jsonBody) ? array_merge($_POST, $jsonBody) : array_merge($_GET, $_POST);

$action = trim((string)($in['action'] ?? ''));
if ($action === '') {
    respond(["status" => "error", "success" => false, "message" => "Action مطلوب"], 400);
}

// ==================== تصنيف الإجراءات ومنع GET على الحساسة ====================
$adminActions = [
    'dashboard_stats', 'list_users', 'list_agents', 'set_agent', 'remove_agent',
    'edit_user', 'search_edit_user', 'reset_device', 'admin_action', 'row_action_by_account',
    'get_free_mode', 'toggle_free_mode', 'load_app_versions', 'update_app_versions',
    'load_welcome_message', 'get_welcome_message', 'update_welcome_message',
    'bulk_block_all', 'bulk_unblock_all', 'bulk_delete_all', 'bulk_reset_all_devices',
    'bulk_delete_low_balance', 'bulk_charge_all', 'bulk_zero_all_balances',
    'get_agent_daily_stats'
];

$writeActions = [
    'toggle_free_mode', 'update_app_versions', 'deduct_balance', 'charge_balance',
    'set_agent', 'remove_agent', 'create_account', 'edit_user', 'search_edit_user',
    'reset_device', 'admin_action', 'row_action_by_account', 'update_welcome_message',
    'bulk_block_all', 'bulk_unblock_all', 'bulk_delete_all', 'bulk_reset_all_devices',
    'bulk_delete_low_balance', 'bulk_charge_all', 'bulk_zero_all_balances'
];

if (in_array($writeActions ? $action : '', $writeActions, true) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(["status" => "error", "success" => false, "message" => "Method Not Allowed"], 405);
}

enforceRateLimit(in_array($action, $adminActions, true) ? 'admin' : 'api', 90, 60);

// ==================== التحقق من صلاحية المدير ====================
$adminSecret = (string)(getenv('ADMIN_PANEL_PASSWORD') ?: 'Meka#Pro@2026!Admin');
if ($action === 'admin_login') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respond(["status" => "error", "success" => false, "message" => "Method Not Allowed"], 405);
    }
    $pass = trim((string)($in['password'] ?? $in['admin_password'] ?? ''));
    if ($pass === '' || !hash_equals($adminSecret, $pass)) {
        respond(["status" => "error", "success" => false, "message" => "بيانات الدخول غير صحيحة"], 401);
    }
    $_SESSION['meka_admin_ok'] = true;
    respond(["status" => "success", "success" => true, "message" => "تم تسجيل الدخول"]);
}

function requireAdmin(array $in, string $adminSecret): void
{
    if (!empty($_SESSION['meka_admin_ok'])) {
        return;
    }
    $headerKey = (string)($_SERVER['HTTP_X_ADMIN_KEY'] ?? '');
    $bodyKey   = (string)($in['admin_password'] ?? '');
    $candidate = $headerKey !== '' ? $headerKey : $bodyKey;

    if ($candidate !== '' && hash_equals($adminSecret, $candidate)) {
        $_SESSION['meka_admin_ok'] = true;
        return;
    }
    respond(["status" => "error", "success" => false, "message" => "غير مصرح لك بالوصول"], 401);
}

if (in_array($action, $adminActions, true)) {
    requireAdmin($in, $adminSecret);
}

// ==================== الاتصال بقاعدة بيانات PostgreSQL ====================
$pdo = null;
if (file_exists(__DIR__ . '/db.php')) {
    require_once __DIR__ . '/db.php';
}

if (!($pdo instanceof PDO)) {
    $databaseUrl = getenv('DATABASE_URL') ?: '';
    if ($databaseUrl !== '') {
        $parts  = parse_url($databaseUrl);
        $host   = $parts['host'] ?? '';
        $port   = $parts['port'] ?? 5432;
        $dbname = ltrim($parts['path'] ?? 'maxpro_g8b4', '/');
        $dbuser = $parts['user'] ?? '';
        $dbpass = $parts['pass'] ?? '';
    } else {
        $host   = getenv('DB_HOST') ?: '';
        $port   = getenv('DB_PORT') ?: '5432';
        $dbname = getenv('DB_NAME') ?: 'maxpro_g8b4';
        $dbuser = getenv('DB_USER') ?: '';
        $dbpass = getenv('DB_PASS') ?: '';
    }

    if ($host === '' || $dbuser === '') {
        error_log("DB config missing");
        respond(["status" => "error", "success" => false, "message" => "فشل الاتصال بقاعدة البيانات."], 500);
    }

    try {
        $dsn = "pgsql:host={$host};port={$port};dbname={$dbname};sslmode=require";
        $pdo = new PDO($dsn, $dbuser, $dbpass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT            => 5,
        ]);
    } catch (Throwable $e) {
        error_log("DB connection error: " . $e->getMessage());
        respond(["status" => "error", "success" => false, "message" => "فشل الاتصال بقاعدة البيانات."], 500);
    }
}

// ==================== تهيئة الجداول عند الطلب فقط ====================
function ensureTablesExist(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id SERIAL PRIMARY KEY,
            account_number VARCHAR(20) UNIQUE NOT NULL,
            username VARCHAR(100) NOT NULL,
            full_name VARCHAR(255) NOT NULL,
            password VARCHAR(255) NOT NULL,
            plain_password VARCHAR(255) DEFAULT NULL,
            account_type VARCHAR(20) DEFAULT 'savings',
            reference_number VARCHAR(50) DEFAULT NULL,
            full_account_number VARCHAR(100) DEFAULT NULL,
            balance NUMERIC(15,2) DEFAULT 0.00,
            account_balance NUMERIC(15,2) DEFAULT 0.00,
            status VARCHAR(20) DEFAULT 'active',
            device_id VARCHAR(255) DEFAULT NULL,
            role VARCHAR(20) DEFAULT 'client',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS transactions (
            id SERIAL PRIMARY KEY,
            account_number VARCHAR(50) NOT NULL,
            amount NUMERIC(15,2) NOT NULL,
            type VARCHAR(20) NOT NULL,
            description VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS welcome_message (
            id SERIAL PRIMARY KEY,
            title VARCHAR(255) NOT NULL DEFAULT 'أهلاً بك',
            message TEXT NOT NULL,
            is_active SMALLINT DEFAULT 0,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS app_settings (
            id SERIAL PRIMARY KEY,
            current_version VARCHAR(20) NOT NULL DEFAULT '1.0',
            disabled_version VARCHAR(20) DEFAULT '',
            free_mode SMALLINT NOT NULL DEFAULT 0
        );
        CREATE TABLE IF NOT EXISTS agent_daily_logs (
            id SERIAL PRIMARY KEY,
            agent_account VARCHAR(64) NOT NULL,
            log_type VARCHAR(30) NOT NULL,
            amount NUMERIC(15,2) DEFAULT 0.00,
            target_account VARCHAR(64) DEFAULT '',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
    ");
    $chk = $pdo->query("SELECT id FROM app_settings LIMIT 1")->fetch();
    if (!$chk) {
        $pdo->exec("INSERT INTO app_settings (current_version, disabled_version, free_mode) VALUES ('1.0', '', 0)");
    }
}

if (($in['init_db'] ?? '') === '1') {
    requireAdmin($in, $adminSecret);
    ensureTablesExist($pdo);
    respond(["status" => "success", "success" => true, "message" => "DB Initialized"]);
}

function generateReferenceNumber(string $accountNumber): string
{
    $prefixes = ['04001', '04530', '00331', '01001'];
    return $prefixes[array_rand($prefixes)] . $accountNumber . '0001';
}

function logAgentActivity(PDO $pdo, string $agentAcc, string $type, float $amount = 0.00, string $targetAcc = ''): void
{
    if ($agentAcc === '') return;
    $stmt = $pdo->prepare("INSERT INTO agent_daily_logs (agent_account, log_type, amount, target_account, created_at) VALUES (?, ?, ?, ?, NOW())");
    $stmt->execute([$agentAcc, $type, $amount, $targetAcc]);
}

function isFreeModeActive(PDO $pdo): bool
{
    try {
        $row = $pdo->query("SELECT free_mode FROM app_settings LIMIT 1")->fetch();
        return $row ? ((int)($row['free_mode'] ?? 0) === 1) : false;
    } catch (Throwable $e) {
        return false;
    }
}

switch ($action) {
    case 'get_free_mode':
        $free = isFreeModeActive($pdo) ? 1 : 0;
        respond(["status" => "success", "success" => true, "free_mode" => $free, "enabled" => ($free === 1)]);

    case 'toggle_free_mode':
        $enable = (int)($in['enable'] ?? 0) === 1 ? 1 : 0;
        $chk = $pdo->query("SELECT id FROM app_settings LIMIT 1")->fetch();
        if ($chk) {
            $pdo->prepare("UPDATE app_settings SET free_mode=? WHERE id=?")->execute([$enable, (int)$chk['id']]);
        } else {
            $pdo->prepare("INSERT INTO app_settings (current_version, disabled_version, free_mode) VALUES ('1.0','',?)")->execute([$enable]);
        }
        respond(["status" => "success", "success" => true, "free_mode" => $enable, "enabled" => ($enable === 1)]);

    case 'dashboard_stats':
        $total = (int)($pdo->query("SELECT COUNT(*) c FROM users")->fetch()['c'] ?? 0);
        $active = (int)($pdo->query("SELECT COUNT(*) c FROM users WHERE status='active'")->fetch()['c'] ?? 0);
        $blocked = (int)($pdo->query("SELECT COUNT(*) c FROM users WHERE status='blocked'")->fetch()['c'] ?? 0);
        $totalBalance = (float)($pdo->query("SELECT COALESCE(SUM(balance),0) s FROM users")->fetch()['s'] ?? 0);
        respond(["status" => "success", "success" => true, "total" => $total, "active" => $active, "blocked" => $blocked, "total_balance" => $totalBalance]);

    case 'deduct_balance':
        $acc = trim((string)($in['account_number'] ?? ''));
        $amount = (float)($in['amount'] ?? 0);
        if ($acc === '' || $amount <= 0) respond(["status" => "error", "success" => false, "message" => "بيانات غير صحيحة"], 400);
        if (isFreeModeActive($pdo)) {
            respond(["status" => "success", "success" => true, "free_mode" => true, "message" => "تم التحويل بنجاح (الوضع المجاني مفعل)"]);
        }
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT account_number, balance FROM users WHERE account_number = ? OR full_account_number = ? LIMIT 1 FOR UPDATE");
        $stmt->execute([$acc, $acc]);
        $u = $stmt->fetch();
        if (!$u) { $pdo->rollBack(); respond(["status" => "error", "success" => false, "message" => "الحساب غير موجود"], 404); }
        if ((float)$u['balance'] < $amount) { $pdo->rollBack(); respond(["status" => "error", "success" => false, "message" => "الرصيد غير كافي"], 400); }
        $pdo->prepare("UPDATE users SET balance = balance - ? WHERE account_number = ?")->execute([$amount, $u['account_number']]);
        $pdo->prepare("INSERT INTO transactions (account_number, amount, type, description) VALUES (?, ?, 'خصم', 'تحويل نقدي')")->execute([$u['account_number'], $amount]);
        $pdo->commit();
        respond(["status" => "success", "success" => true, "message" => "تم سحب المبلغ بنجاح"]);

    case 'charge_balance':
        requireAdmin($in, $adminSecret);
        $acc = trim((string)($in['account_number'] ?? ''));
        $amount = (float)($in['amount'] ?? 0);
        $agentAcc = trim((string)($in['agent_account'] ?? $acc));
        if ($acc === '' || $amount <= 0) respond(["status" => "error", "success" => false, "message" => "رقم الحساب أو المبلغ غير صحيح"], 400);
        $pdo->beginTransaction();
        $sel = $pdo->prepare("SELECT account_number FROM users WHERE account_number = ? OR full_account_number = ? LIMIT 1 FOR UPDATE");
        $sel->execute([$acc, $acc]);
        $u = $sel->fetch();
        if (!$u) { $pdo->rollBack(); respond(["status" => "error", "success" => false, "message" => "لم يتم العثور على الحساب"], 404); }
        $pdo->prepare("UPDATE users SET balance = balance + ? WHERE account_number = ?")->execute([$amount, $u['account_number']]);
        $pdo->prepare("INSERT INTO transactions (account_number, amount, type, description) VALUES (?, ?, 'إيداع', 'شحن رصيد')")->execute([$u['account_number'], $amount]);
        logAgentActivity($pdo, $agentAcc, 'charge', $amount, (string)$u['account_number']);
        $pdo->commit();
        respond(["status" => "success", "success" => true, "message" => "تم شحن الرصيد بنجاح"]);

    case 'create_account':
        if (!empty($in['website'] ?? '')) {
            respond(["status" => "error", "success" => false, "message" => "طلب غير صالح"], 400);
        }
        $username = trim((string)($in['username'] ?? ''));
        $password = (string)($in['password'] ?? '');
        $accountType = trim((string)($in['account_type'] ?? 'savings'));
        $agentAcc = trim((string)($in['agent_account'] ?? ''));
        if ($username === '' || strlen($password) < 4) {
            respond(["status" => "error", "success" => false, "message" => "اسم المستخدم وكلمة المرور (4 أحرف+) مطلوبان"], 400);
        }
        $accNum = (string)random_int(1000000, 9999999);
        $ref = generateReferenceNumber($accNum);
        $full = $accNum . '0001';
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("INSERT INTO users (account_number, username, full_name, password, account_type, reference_number, full_account_number, balance, account_balance, status, role) VALUES (?,?,?,?,?,?,?,0,0,'active','client')");
        $stmt->execute([$accNum, $username, $username, $hash, $accountType, $ref, $full]);
        if ($agentAcc !== '') logAgentActivity($pdo, $agentAcc, 'create_account', 0.00, $accNum);
        respond(["status" => "success", "success" => true, "account_number" => $accNum, "username" => $username], 201);

    case 'list_users':
        $rows = $pdo->query("SELECT id, account_number, username, status, device_id, role, balance FROM users ORDER BY id DESC LIMIT 500")->fetchAll();
        respond(["status" => "success", "success" => true, "users" => $rows]);

    case 'get_account_details':
        $acc = trim((string)($in['account_number'] ?? ''));
        if ($acc === '') respond(["status" => "error", "success" => false, "message" => "رقم الحساب مفقود"], 400);
        $stmt = $pdo->prepare("SELECT account_number, username, full_name, account_type, balance, role, reference_number FROM users WHERE account_number = ? OR full_account_number = ? LIMIT 1");
        $stmt->execute([$acc, $acc]);
        $u = $stmt->fetch();
        if (!$u) respond(["status" => "error", "success" => false, "message" => "الحساب غير موجود"], 404);
        respond(["status" => "success", "success" => true, "account_number" => $u['account_number'], "full_name" => $u['full_name'], "balance" => $u['balance'], "role" => $u['role']]);

    case 'get_transactions':
        $acc = trim((string)($in['account_number'] ?? ''));
        if ($acc === '') respond(["status" => "error", "success" => false, "message" => "رقم الحساب مفقود"], 400);
        $stmt = $pdo->prepare("SELECT id, amount, type, description, created_at FROM transactions WHERE account_number = ? ORDER BY id DESC LIMIT 100");
        $stmt->execute([$acc]);
        respond(["status" => "success", "success" => true, "transactions" => $stmt->fetchAll()]);

    case 'bulk_block_all':
        $cnt = $pdo->exec("UPDATE users SET status='blocked' WHERE role='client'");
        respond(["status" => "success", "success" => true, "message" => "تم حظر العملاء ({$cnt})"]);

    case 'bulk_unblock_all':
        $cnt = $pdo->exec("UPDATE users SET status='active' WHERE role='client'");
        respond(["status" => "success", "success" => true, "message" => "تم فك حظر العملاء ({$cnt})"]);

    default:
        respond(["status" => "error", "success" => false, "message" => "Action غير معروف"], 400);
}
