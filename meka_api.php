<?php
// ================================================================
// 𝐌𝐞𝐤𝐚 𝐏𝐫𝐨 - API Backend (PostgreSQL / PDO + إنشاء وإصلاح الجداول تلقائي)
// ================================================================

header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
error_reporting(E_ALL);
ini_set('display_errors', 0);

// ✅ التقاط أي خطأ قاتل وإرجاع JSON بدلاً من HTTP 500 فارغ
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        if (!headers_sent()) header("Content-Type: application/json; charset=utf-8");
        echo json_encode([
            "status" => "error",
            "success" => false,
            "message" => "PHP Fatal: " . $err['message'],
            "file" => basename($err['file'] ?? ''),
            "line" => $err['line'] ?? 0
        ], JSON_UNESCAPED_UNICODE);
    }
});

function respond($payload) {
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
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
        respond(["status" => "error", "success" => false, "message" => "فشل الاتصال بقاعدة البيانات (بيانات الاتصال غير مضبوطة)"]);
    }

    try {
        $dsn = "pgsql:host={$host};port={$port};dbname={$dbname};sslmode=require";
        $pdo = new PDO($dsn, $dbuser, $dbpass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (Throwable $e) {
        respond(["status" => "error", "success" => false, "message" => "فشل الاتصال بقاعدة البيانات: " . $e->getMessage()]);
    }
}

// ==================== إنشاء وإصلاح الجداول تلقائياً ====================
function ensureTablesExist(PDO $pdo): void {
    // --- إنشاء الجداول إن لم تكن موجودة ---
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

    // --- ✅ إصلاح الجداول الموجودة مسبقاً بإضافة الأعمدة الناقصة ---
    $alterStatements = [
        "ALTER TABLE app_settings ADD COLUMN IF NOT EXISTS current_version VARCHAR(20) NOT NULL DEFAULT '1.0'",
        "ALTER TABLE app_settings ADD COLUMN IF NOT EXISTS disabled_version VARCHAR(20) DEFAULT ''",
        "ALTER TABLE app_settings ADD COLUMN IF NOT EXISTS free_mode SMALLINT NOT NULL DEFAULT 0",

        "ALTER TABLE users ADD COLUMN IF NOT EXISTS plain_password VARCHAR(255) DEFAULT NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS account_type VARCHAR(20) DEFAULT 'savings'",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS reference_number VARCHAR(50) DEFAULT NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS full_account_number VARCHAR(100) DEFAULT NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS balance NUMERIC(15,2) DEFAULT 0.00",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS account_balance NUMERIC(15,2) DEFAULT 0.00",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS status VARCHAR(20) DEFAULT 'active'",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS device_id VARCHAR(255) DEFAULT NULL",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS role VARCHAR(20) DEFAULT 'client'",
        "ALTER TABLE users ADD COLUMN IF NOT EXISTS created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP",

        "ALTER TABLE transactions ADD COLUMN IF NOT EXISTS description VARCHAR(255) DEFAULT NULL",
        "ALTER TABLE transactions ADD COLUMN IF NOT EXISTS created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP",

        "ALTER TABLE welcome_message ADD COLUMN IF NOT EXISTS is_active SMALLINT DEFAULT 0",
        "ALTER TABLE welcome_message ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP",

        "ALTER TABLE agent_daily_logs ADD COLUMN IF NOT EXISTS target_account VARCHAR(64) DEFAULT ''",
        "ALTER TABLE agent_daily_logs ADD COLUMN IF NOT EXISTS created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP"
    ];

    foreach ($alterStatements as $sql) {
        try { $pdo->exec($sql); } catch (Throwable $e) { /* تجاهل */ }
    }

    // --- التأكد من وجود صف واحد في app_settings ---
    $chk = $pdo->query("SELECT id FROM app_settings LIMIT 1")->fetch();
    if (!$chk) {
        $pdo->exec("INSERT INTO app_settings (current_version, disabled_version, free_mode) VALUES ('1.0', '', 0)");
    }
}

try {
    ensureTablesExist($pdo);
} catch (Throwable $e) {
    respond(["status" => "error", "success" => false, "message" => "فشل إنشاء الجداول: " . $e->getMessage()]);
}

function generateReferenceNumber($account_number) {
    $prefixes = ['04001', '04530', '00331', '01001'];
    return $prefixes[array_rand($prefixes)] . $account_number . '0001';
}

function logAgentActivity(PDO $pdo, $agent_acc, $type, $amount = 0.00, $target_acc = '') {
    $agent_acc = trim((string)$agent_acc);
    if ($agent_acc === '') return;
    $amt = floatval($amount);
    $stmt = $pdo->prepare("INSERT INTO agent_daily_logs (agent_account, log_type, amount, target_account, created_at) VALUES (?, ?, ?, ?, NOW())");
    $stmt->execute([$agent_acc, $type, $amt, $target_acc]);
}

function isFreeModeActive(PDO $pdo) {
    try {
        $r = $pdo->query("SELECT free_mode FROM app_settings LIMIT 1");
        if ($r && $row = $r->fetch()) {
            return intval($row['free_mode'] ?? 0) === 1;
        }
    } catch (Throwable $e) { /* تجاهل */ }
    return false;
}

// تهيئة الجداول عند الطلب الصريح
if (isset($_REQUEST['init_db']) && $_REQUEST['init_db'] === '1') {
    ensureTablesExist($pdo);
    respond(["status" => "success", "success" => true, "message" => "DB Initialized"]);
}

$action = trim($_REQUEST['action'] ?? '');
if ($action === '') {
    respond(["status" => "error", "success" => false, "message" => "Action مطلوب"]);
}

switch ($action) {
    // --- الوضع المجاني ---
    case 'get_free_mode':
        $free = isFreeModeActive($pdo) ? 1 : 0;
        respond([
            "status" => "success",
            "success" => true,
            "free_mode" => $free,
            "enabled" => ($free === 1),
            "label" => ($free === 1) ? "الوضع المجاني مفعل" : "الوضع المجاني غير مفعل"
        ]);

    case 'toggle_free_mode':
        $enable = intval($_REQUEST['enable'] ?? 0) === 1 ? 1 : 0;
        $chk = $pdo->query("SELECT id FROM app_settings LIMIT 1")->fetch();
        if ($chk) {
            $s = $pdo->prepare("UPDATE app_settings SET free_mode=? WHERE id=?");
            $ok = $s->execute([$enable, intval($chk['id'])]);
        } else {
            $s = $pdo->prepare("INSERT INTO app_settings (current_version, disabled_version, free_mode) VALUES ('1.0','',?)");
            $ok = $s->execute([$enable]);
        }
        respond([
            "status" => $ok ? "success" : "error",
            "success" => $ok,
            "free_mode" => $enable,
            "enabled" => ($enable === 1),
            "message" => $ok ? ($enable === 1 ? "✅ تم تفعيل الوضع المجاني بنجاح" : "✅ تم إلغاء الوضع المجاني بنجاح") : "حدث خطأ أثناء الحفظ"
        ]);

    // --- إحصائيات لوحة الإدارة ---
    case 'dashboard_stats':
        $total = (int)($pdo->query("SELECT COUNT(*) c FROM users")->fetch()['c'] ?? 0);
        $active = (int)($pdo->query("SELECT COUNT(*) c FROM users WHERE status='active'")->fetch()['c'] ?? 0);
        $blocked = (int)($pdo->query("SELECT COUNT(*) c FROM users WHERE status='blocked'")->fetch()['c'] ?? 0);
        $total_balance = (float)($pdo->query("SELECT COALESCE(SUM(balance),0) s FROM users")->fetch()['s'] ?? 0);
        respond(["status" => "success", "success" => true, "total" => $total, "active" => $active, "blocked" => $blocked, "total_balance" => $total_balance]);

    // --- إحصائيات الوكيل اليومية ---
    case 'get_agent_daily_stats':
        $agent_acc = trim($_REQUEST['agent_account'] ?? $_REQUEST['account_number'] ?? '');
        $date_str  = trim($_REQUEST['date'] ?? date('Y-m-d'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_str)) $date_str = date('Y-m-d');
        if ($agent_acc === '') respond(["status" => "error", "success" => false, "message" => "رقم حساب الوكيل مطلوب"]);

        $start_dt = $date_str . " 00:00:00";
        $end_dt   = $date_str . " 23:59:59";
        $daily_charge = 0.00;
        $daily_accounts = 0;

        $s1 = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) AS total_charge FROM agent_daily_logs WHERE agent_account = ? AND log_type = 'charge' AND created_at BETWEEN ? AND ?");
        $s1->execute([$agent_acc, $start_dt, $end_dt]);
        if ($row1 = $s1->fetch()) $daily_charge = floatval($row1['total_charge']);

        $s2 = $pdo->prepare("SELECT COUNT(*) AS total_acc FROM agent_daily_logs WHERE agent_account = ? AND log_type = 'create_account' AND created_at BETWEEN ? AND ?");
        $s2->execute([$agent_acc, $start_dt, $end_dt]);
        if ($row2 = $s2->fetch()) $daily_accounts = intval($row2['total_acc']);

        $pending_requests = 0;
        try {
            $pending_requests = (int)$pdo->query("SELECT COUNT(*) AS cnt FROM requests")->fetch()['cnt'];
        } catch (Throwable $e) {
            $pending_requests = 0;
        }

        $agent_name = $agent_acc;
        $s3 = $pdo->prepare("SELECT username, full_name FROM users WHERE account_number = ? OR full_account_number = ? LIMIT 1");
        $s3->execute([$agent_acc, $agent_acc]);
        if ($row3 = $s3->fetch()) $agent_name = !empty($row3['full_name']) ? $row3['full_name'] : $row3['username'];

        respond([
            "status" => "success",
            "success" => true,
            "agent_account" => $agent_acc,
            "agent_name" => $agent_name,
            "date" => $date_str,
            "daily_charge" => number_format($daily_charge, 2, '.', ','),
            "daily_charge_raw" => $daily_charge,
            "daily_accounts" => $daily_accounts,
            "pending_requests" => $pending_requests
        ]);

    // --- الإصدارات والتحديث ---
    case 'load_app_versions':
        $row = $pdo->query("SELECT current_version, disabled_version FROM app_settings LIMIT 1")->fetch();
        if (!$row) $row = ['current_version' => '1.0', 'disabled_version' => ''];
        respond(["status" => "success", "success" => true, "current_version" => $row['current_version'], "disabled_version" => $row['disabled_version']]);

    case 'update_app_versions':
        $cur = trim($_REQUEST['current_version'] ?? '1.0');
        $dis = trim($_REQUEST['disabled_version'] ?? '');
        $chk = $pdo->query("SELECT id FROM app_settings LIMIT 1")->fetch();
        if ($chk) {
            $s = $pdo->prepare("UPDATE app_settings SET current_version=?, disabled_version=? WHERE id=?");
            $ok = $s->execute([$cur, $dis, intval($chk['id'])]);
        } else {
            $s = $pdo->prepare("INSERT INTO app_settings (current_version, disabled_version) VALUES (?, ?)");
            $ok = $s->execute([$cur, $dis]);
        }
        respond(["status" => $ok ? "success" : "error", "success" => $ok, "message" => $ok ? "✅ تم حفظ إعدادات التحديث بنجاح" : "حدث خطأ أثناء الحفظ"]);

    // --- الخصم الذكي (يدعم الوضع المجاني) ---
    case 'deduct_balance':
        $acc = trim($_REQUEST['account_number'] ?? '');
        $amount = floatval($_REQUEST['amount'] ?? 0);
        if ($acc === '' || $amount <= 0) respond(["status" => "error", "success" => false, "message" => "بيانات غير صحيحة"]);

        if (isFreeModeActive($pdo)) {
            respond(["status" => "success", "success" => true, "free_mode" => true, "message" => "تم التحويل بنجاح (الوضع المجاني مفعل)"]);
        }

        $stmt = $pdo->prepare("SELECT account_number, balance FROM users WHERE account_number = ? OR full_account_number = ? LIMIT 1");
        $stmt->execute([$acc, $acc]);
        $u = $stmt->fetch();
        if (!$u) respond(["status" => "error", "success" => false, "message" => "الحساب غير موجود"]);
        $real_acc = $u['account_number'];
        $current_balance = floatval($u['balance']);

        if ($current_balance < $amount) respond(["status" => "error", "success" => false, "message" => "الرصيد غير كافي"]);

        $stmt = $pdo->prepare("UPDATE users SET balance = balance - ? WHERE account_number = ?");
        if ($stmt->execute([$amount, $real_acc])) {
            $type = "خصم";
            $desc = "تحويل نقدي بنكك # Transfe.21305230988";
            $stmt2 = $pdo->prepare("INSERT INTO transactions (account_number, amount, type, description) VALUES (?, ?, ?, ?)");
            $stmt2->execute([$real_acc, $amount, $type, $desc]);
            respond(["status" => "success", "success" => true, "message" => "تم سحب المبلغ بنجاح"]);
        }
        respond(["status" => "error", "success" => false, "message" => "حدث خطأ أثناء السحب"]);

    // --- الشحن ---
    case 'charge_balance':
        $acc = trim($_REQUEST['account_number'] ?? '');
        $amount = floatval($_REQUEST['amount'] ?? 0);
        $agent_acc = trim($_REQUEST['agent_account'] ?? $acc);
        if ($acc === '' || $amount <= 0) respond(["status" => "error", "success" => false, "message" => "رقم الحساب أو المبلغ غير صحيح"]);

        $sel = $pdo->prepare("SELECT account_number FROM users WHERE account_number = ? OR full_account_number = ? LIMIT 1");
        $sel->execute([$acc, $acc]);
        $uSel = $sel->fetch();
        if (!$uSel) respond(["status" => "error", "success" => false, "message" => "لم يتم العثور على الحساب"]);
        $real_acc = $uSel['account_number'];

        $stmt = $pdo->prepare("UPDATE users SET balance = balance + ? WHERE account_number = ?");
        if ($stmt->execute([$amount, $real_acc]) && $stmt->rowCount() > 0) {
            $type = "إيداع";
            $desc = "تحويل نقدي بنكك # Transfe.21305230988";
            $stmt2 = $pdo->prepare("INSERT INTO transactions (account_number, amount, type, description) VALUES (?, ?, ?, ?)");
            $stmt2->execute([$real_acc, $amount, $type, $desc]);
            logAgentActivity($pdo, $agent_acc, 'charge', $amount, $real_acc);
            respond(["status" => "success", "success" => true, "message" => "تم شحن الرصيد بنجاح"]);
        }
        respond(["status" => "error", "success" => false, "message" => "حدث خطأ أثناء الشحن"]);

    // --- الوكلاء ---
    case 'set_agent':
    case 'remove_agent':
        $acc = trim($_REQUEST['account_number'] ?? '');
        if ($acc === '') respond(["status" => "error", "success" => false, "message" => "أدخل رقم الحساب"]);
        $role = ($action === 'set_agent') ? 'agent' : 'client';
        $s = $pdo->prepare("UPDATE users SET role=? WHERE account_number=? OR full_account_number=?");
        $ok = $s->execute([$role, $acc, $acc]);
        $aff = $s->rowCount();
        if ($ok && $aff > 0) {
            respond(["status" => "success", "success" => true, "message" => $role === 'agent' ? "تم تعيين الوكيل بنجاح" : "تم إلغاء الوكيل"]);
        }
        respond(["status" => "error", "success" => false, "message" => "تعذر تحديث صلاحية الحساب"]);

    // --- إنشاء حساب ---
    case 'create_account':
        $username = trim($_REQUEST['username'] ?? '');
        $password = $_REQUEST['password'] ?? '';
        $account_type = $_REQUEST['account_type'] ?? 'savings';
        $agent_acc = trim($_REQUEST['agent_account'] ?? '');
        if ($username === '' || $password === '') respond(["status" => "error", "success" => false, "message" => "جميع الحقول مطلوبة"]);

        $acc_num = strval(rand(1000000, 9999999));
        $chk = $pdo->prepare("SELECT id FROM users WHERE account_number = ? LIMIT 1");
        $attempts = 0;
        while ($attempts < 10) {
            $chk->execute([$acc_num]);
            if (!$chk->fetch()) break;
            $acc_num = strval(rand(1000000, 9999999));
            $attempts++;
        }

        $ref = generateReferenceNumber($acc_num);
        $full = $acc_num . '0001';
        $hash = md5($password);
        $bal = 0.00;

        $total_users = (int)($pdo->query("SELECT COUNT(*) c FROM users")->fetch()['c'] ?? 0);
        $blocked_users = (int)($pdo->query("SELECT COUNT(*) c FROM users WHERE status='blocked'")->fetch()['c'] ?? 0);
        $new_status = ($total_users > 0 && $blocked_users == $total_users) ? 'blocked' : 'active';

        $stmt = $pdo->prepare("INSERT INTO users (account_number, username, full_name, password, plain_password, account_type, reference_number, full_account_number, balance, account_balance, status, role) VALUES (?,?,?,?,?,?,?,?,?,?,?,'client')");
        if ($stmt->execute([$acc_num, $username, $username, $hash, $password, $account_type, $ref, $full, $bal, $bal, $new_status])) {
            if ($agent_acc !== '') logAgentActivity($pdo, $agent_acc, 'create_account', 0.00, $acc_num);
            respond(["status" => "success", "success" => true, "account_number" => $acc_num, "username" => $username, "password" => $password, "account_status" => $new_status]);
        }
        respond(["status" => "error", "success" => false, "message" => "تعذر حفظ الحساب"]);

    // --- تعديل / جهاز / إجراءات ---
    case 'edit_user':
    case 'search_edit_user':
        $uid = intval($_REQUEST['user_id'] ?? 0);
        $new_name = trim($_REQUEST['new_username'] ?? '');
        $new_pass = $_REQUEST['new_password'] ?? '';
        if ($uid <= 0) respond(["status" => "error", "success" => false, "message" => "بيانات غير صحيحة"]);
        if ($action === 'search_edit_user' && $new_name === '' && $new_pass === '') {
            respond(["status" => "error", "success" => false, "message" => "أدخل بيانات للتعديل"]);
        }
        if ($new_name !== '') { $s = $pdo->prepare("UPDATE users SET username=?, full_name=? WHERE id=?"); $s->execute([$new_name, $new_name, $uid]); }
        if ($new_pass !== '') { $h = md5($new_pass); $s = $pdo->prepare("UPDATE users SET password=?, plain_password=? WHERE id=?"); $s->execute([$h, $new_pass, $uid]); }
        respond(["status" => "success", "success" => true, "message" => "تم الحفظ بنجاح"]);

    case 'reset_device':
        $acc = trim($_REQUEST['account_number'] ?? '');
        if ($acc === '') respond(["status" => "error", "success" => false, "message" => "أدخل رقم الحساب"]);
        $s = $pdo->prepare("UPDATE users SET device_id=NULL WHERE account_number=? OR full_account_number=?");
        $ok = $s->execute([$acc, $acc]);
        $aff = $s->rowCount();
        respond(["status" => ($ok && $aff > 0) ? "success" : "error", "success" => ($ok && $aff > 0), "message" => ($ok && $aff > 0) ? "تم فك ارتباط الجهاز بنجاح" : "رقم الحساب غير موجود"]);

    case 'admin_action':
        $acc = trim($_REQUEST['account_number'] ?? '');
        $act = $_REQUEST['admin_action'] ?? '';
        if ($acc === '') respond(["status" => "error", "success" => false, "message" => "أدخل رقم الحساب"]);
        $s = $pdo->prepare("SELECT id, status FROM users WHERE account_number=? OR full_account_number=? LIMIT 1");
        $s->execute([$acc, $acc]);
        $u = $s->fetch();
        if (!$u) respond(["status" => "error", "success" => false, "message" => "رقم الحساب غير موجود"]);

        if ($act === 'block') {
            $u2 = $pdo->prepare("UPDATE users SET status='blocked' WHERE id=?");
            $ok = $u2->execute([$u['id']]);
            respond(["status" => $ok ? "success" : "error", "success" => $ok, "message" => $ok ? "تم حظر المستخدم بنجاح" : "حدث خطأ"]);
        }
        if ($act === 'unblock') {
            $u2 = $pdo->prepare("UPDATE users SET status='active' WHERE id=?");
            $ok = $u2->execute([$u['id']]);
            respond(["status" => $ok ? "success" : "error", "success" => $ok, "message" => $ok ? "تم فك الحظر بنجاح" : "حدث خطأ"]);
        }
        if ($act === 'delete') {
            $u2 = $pdo->prepare("DELETE FROM users WHERE id=?");
            $ok = $u2->execute([$u['id']]);
            respond(["status" => $ok ? "success" : "error", "success" => $ok, "message" => $ok ? "تم حذف الحساب نهائياً" : "حدث خطأ"]);
        }
        respond(["status" => "error", "success" => false, "message" => "إجراء غير معروف"]);

    case 'row_action_by_account':
        $acc = trim($_REQUEST['account_number'] ?? '');
        $act = trim($_REQUEST['row_action'] ?? '');
        if ($acc === '') respond(["status" => "error", "success" => false, "message" => "رقم الحساب مفقود"]);
        $map = [
            'delete' => "DELETE FROM users WHERE account_number = ?",
            'block' => "UPDATE users SET status='blocked' WHERE account_number = ?",
            'unblock' => "UPDATE users SET status='active' WHERE account_number = ?",
            'remove_agent' => "UPDATE users SET role='client' WHERE account_number = ?",
            'make_agent' => "UPDATE users SET role='agent' WHERE account_number = ?"
        ];
        if (!isset($map[$act])) respond(["status" => "error", "success" => false, "message" => "إجراء غير معروف"]);
        $s = $pdo->prepare($map[$act]);
        $ok = $s->execute([$acc]);
        $aff = $s->rowCount();
        respond(["status" => ($ok && $aff > 0) ? "success" : "error", "success" => ($ok && $aff > 0), "message" => ($ok && $aff > 0) ? "تم التنفيذ بنجاح" : "لم يتم العثور على الحساب"]);

    // --- القوائم والبحث والمعاملات ---
    case 'list_users':
        $r = $pdo->query("SELECT id, account_number, username, plain_password, password, status, device_id, role, balance FROM users ORDER BY id DESC");
        $list = []; $a = 0; $b = 0;
        if ($r) {
            while ($row = $r->fetch()) {
                if ($row['status'] === 'active') $a++; else $b++;
                $list[] = [
                    "id" => intval($row['id']),
                    "account_number" => $row['account_number'],
                    "username" => $row['username'],
                    "password" => ($row['plain_password'] !== null && $row['plain_password'] !== '') ? $row['plain_password'] : '—',
                    "status" => $row['status'],
                    "role" => $row['role'],
                    "balance" => floatval($row['balance']),
                    "link_status" => ($row['device_id']) ? 'مرتبط' : 'غير مرتبط'
                ];
            }
        }
        respond(["status" => "success", "success" => true, "total" => count($list), "active" => $a, "blocked" => $b, "users" => $list]);

    case 'list_agents':
        $r = $pdo->query("SELECT id, account_number, username, plain_password, password, status, device_id, role, balance FROM users WHERE role='agent' ORDER BY id DESC");
        $list = [];
        if ($r) {
            while ($row = $r->fetch()) {
                $list[] = [
                    "id" => intval($row['id']),
                    "account_number" => $row['account_number'],
                    "username" => $row['username'],
                    "password" => ($row['plain_password'] !== null && $row['plain_password'] !== '') ? $row['plain_password'] : '—',
                    "status" => $row['status'],
                    "role" => $row['role'],
                    "balance" => floatval($row['balance']),
                    "link_status" => ($row['device_id']) ? 'مرتبط' : 'غير مرتبط'
                ];
            }
        }
        respond(["status" => "success", "success" => true, "total" => count($list), "agents" => $list]);

    // --- ✅ تم تحسينها لإرجاع account_number و iban ---
    case 'get_account_details':
        $acc = trim($_REQUEST['account_number'] ?? '');
        if ($acc === '') respond(["status" => "error", "success" => false, "message" => "رقم الحساب مفقود"]);
        $stmt = $pdo->prepare("SELECT account_number, username, full_name, account_type, balance, role, reference_number FROM users WHERE account_number = ? OR full_account_number = ? LIMIT 1");
        $stmt->execute([$acc, $acc]);
        $u = $stmt->fetch();
        if (!$u) respond(["status" => "error", "success" => false, "message" => "الحساب غير موجود"]);
        respond([
            "status" => "success",
            "success" => true,
            "account_number" => $u['account_number'],
            "full_name" => $u['full_name'],
            "account_type" => $u['account_type'],
            "balance" => $u['balance'],
            "iban" => $u['reference_number'] ?? '',
            "role" => $u['role']
        ]);

    case 'search_account':
        $acc = trim($_REQUEST['account_number'] ?? '');
        if ($acc === '') respond(["status" => "error", "success" => false, "message" => "أدخل رقم الحساب"]);
        $stmt = $pdo->prepare("SELECT id, account_number, username, full_name, plain_password, password, balance, status, role FROM users WHERE account_number = ? OR full_account_number = ? LIMIT 1");
        $stmt->execute([$acc, $acc]);
        $u = $stmt->fetch();
        if (!$u) respond(["status" => "error", "success" => false, "message" => "لا يوجد حساب بهذا الرقم"]);
        respond([
            "status" => "success",
            "success" => true,
            "id" => intval($u['id']),
            "account_number" => $u['account_number'],
            "username" => $u['username'],
            "password" => ($u['plain_password'] !== null && $u['plain_password'] !== '') ? $u['plain_password'] : '—',
            "balance" => floatval($u['balance']),
            "status_user" => $u['status'],
            "role" => $u['role']
        ]);

    case 'get_transactions':
        $acc = trim($_REQUEST['account_number'] ?? '');
        if ($acc === '') respond(["status" => "error", "success" => false, "message" => "رقم الحساب مفقود"]);
        $stmt = $pdo->prepare("SELECT id, amount, type, description, created_at FROM transactions WHERE account_number = ? OR account_number = (SELECT account_number FROM users WHERE full_account_number = ? LIMIT 1) ORDER BY id DESC");
        $stmt->execute([$acc, $acc]);
        $transactions = $stmt->fetchAll();
        respond(["status" => "success", "success" => true, "transactions" => $transactions]);

    // --- رسائل الترحيب ---
    case 'load_welcome_message':
    case 'get_welcome_message':
        $row = $pdo->query("SELECT title, message, is_active FROM welcome_message ORDER BY id ASC LIMIT 1")->fetch();
        if (!$row) $row = ['title' => 'أهلاً بك', 'message' => '', 'is_active' => 0];
        respond(["status" => "success", "success" => true, "show" => ((int)$row['is_active'] === 1), "is_active" => intval($row['is_active']), "title" => $row['title'], "message" => $row['message']]);

    case 'update_welcome_message':
        $title = trim($_REQUEST['title'] ?? 'أهلاً بك');
        $message = trim($_REQUEST['message'] ?? '');
        $is_active = intval($_REQUEST['is_active'] ?? 0);
        $chk = $pdo->query("SELECT id FROM welcome_message ORDER BY id ASC LIMIT 1")->fetch();
        if ($chk) {
            $s = $pdo->prepare("UPDATE welcome_message SET title=?, message=?, is_active=?, updated_at=NOW() WHERE id=?");
            $ok = $s->execute([$title, $message, $is_active, intval($chk['id'])]);
        } else {
            $s = $pdo->prepare("INSERT INTO welcome_message (title,message,is_active) VALUES (?,?,?)");
            $ok = $s->execute([$title, $message, $is_active]);
        }
        respond(["status" => $ok ? "success" : "error", "success" => $ok, "message" => $ok ? "تم الحفظ بنجاح" : "فشل حفظ رسالة الترحيب"]);

    // --- الإجراءات الجماعية ---
    case 'bulk_block_all':
        $cnt = $pdo->exec("UPDATE users SET status='blocked'");
        respond(["status" => "success", "success" => true, "message" => "تم حظر جميع المستخدمين ({$cnt})"]);
    case 'bulk_unblock_all':
        $cnt = $pdo->exec("UPDATE users SET status='active'");
        respond(["status" => "success", "success" => true, "message" => "تم فك حظر جميع المستخدمين ({$cnt})"]);
    case 'bulk_delete_all':
        $cnt = $pdo->exec("DELETE FROM users");
        respond(["status" => "success", "success" => true, "message" => "تم حذف جميع المستخدمين ({$cnt})"]);
    case 'bulk_reset_all_devices':
        $cnt = $pdo->exec("UPDATE users SET device_id=NULL");
        respond(["status" => "success", "success" => true, "message" => "تم فك ارتباط جميع الأجهزة ({$cnt})"]);
    case 'bulk_delete_low_balance':
        $cnt = $pdo->exec("DELETE FROM users WHERE balance < 5000");
        respond(["status" => "success", "success" => true, "message" => "تم حذف الحسابات التي رصيدها أقل من 5000 ({$cnt})"]);
    case 'bulk_charge_all':
        $amount = floatval($_REQUEST['amount'] ?? 0);
        if ($amount <= 0) respond(["status" => "error", "success" => false, "message" => "أدخل مبلغ صحيح"]);
        $stmt = $pdo->prepare("UPDATE users SET balance = balance + ?");
        $stmt->execute([$amount]);
        $cnt = $stmt->rowCount();
        respond(["status" => "success", "success" => true, "message" => "تم شحن {$amount} لجميع المستخدمين ({$cnt})"]);
    case 'bulk_zero_all_balances':
        $cnt = $pdo->exec("UPDATE users SET balance=0");
        respond(["status" => "success", "success" => true, "message" => "تم تصفير جميع الأرصدة ({$cnt})"]);

    default:
        respond(["status" => "error", "success" => false, "message" => "Action غير معروف"]);
}
