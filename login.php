<?php
// ==========================================
// login.php - API تسجيل الدخول (PostgreSQL + حماية ضد الضغط والتخمين)
// قاعدة البيانات: maxpro_g8b4
// ==========================================
declare(strict_types=1);

header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Device-Id");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

error_reporting(0);
ini_set('display_errors', '0');

function respondLogin(array $payload, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function getClientIp(): string
{
    return (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

function checkLoginRateLimit(string $key, int $maxHits, int $windowSec): bool
{
    $file = sys_get_temp_dir() . '/meka_login_' . md5($key) . '.json';
    $now = time();
    $hits = [];

    if (is_file($file)) {
        $decoded = json_decode((string)file_get_contents($file), true);
        if (is_array($decoded)) {
            $hits = array_values(array_filter($decoded, static fn($t) => is_int($t) && ($now - $t) < $windowSec));
        }
    }

    if (count($hits) >= $maxHits) {
        return false;
    }

    $hits[] = $now;
    file_put_contents($file, json_encode($hits), LOCK_EX);
    return true;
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
        error_log("login.php: DB config missing");
        respondLogin(["success" => false, "message" => "إعدادات اتصال قاعدة البيانات غير مكتملة"], 500);
    }

    $dsn = "pgsql:host={$host};port={$port};dbname={$dbname};sslmode=require";
    try {
        $pdo = new PDO($dsn, $dbuser, $dbpass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT            => 5,
        ]);
    } catch (Throwable $e) {
        error_log("login.php: DB connection error: " . $e->getMessage());
        respondLogin(["success" => false, "message" => "خطأ في الاتصال بقاعدة البيانات"], 500);
    }
}

// ==================== قراءة المدخلات ====================
$rawInput  = (string)file_get_contents('php://input');
$jsonInput = json_decode($rawInput, true);
$input     = is_array($jsonInput) ? array_merge($_POST, $jsonInput) : $_POST;

$app_version = trim((string)($input['app_version'] ?? $_GET['app_version'] ?? '3.0'));

// ==========================================================
// 1. نظام التحقق من التحديث الإجباري
// ==========================================================
try {
    $settingsStmt = $pdo->query("SELECT disabled_version FROM app_settings LIMIT 1");
    $settings = $settingsStmt ? $settingsStmt->fetch() : false;

    if ($settings) {
        $disabled_ver = trim((string)($settings['disabled_version'] ?? ''));
        if ($disabled_ver !== '' && $app_version === $disabled_ver) {
            if (isset($_GET['check_update'])) {
                respondLogin(["update_required" => true]);
            }
            respondLogin([
                "success"         => true,
                "update_required" => true,
                "message"         => "مطلوب تحديث"
            ]);
        }
    }
} catch (Throwable $e) {
    // تجاهل إذا لم يكن الجدول موجوداً
}

if (isset($_GET['check_update'])) {
    respondLogin(["update_required" => false]);
}

// منع تسجيل الدخول عبر GET
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respondLogin(["success" => false, "message" => "Method Not Allowed"], 405);
}

$ip = getClientIp();
if (!checkLoginRateLimit('ip_' . $ip, 30, 60)) {
    respondLogin(["success" => false, "message" => "تم تجاوز حد محاولات الدخول، حاول بعد دقيقة."], 429);
}

$account   = ltrim(trim((string)($input['account_number'] ?? '')), '0');
$password  = (string)($input['password'] ?? '');
$device_id = trim((string)($input['device_id'] ?? $_SERVER['HTTP_X_DEVICE_ID'] ?? ''));

if ($account === '' || $password === '') {
    respondLogin(["success" => false, "message" => "رقم الحساب وكلمة المرور مطلوبان"], 400);
}

if (!checkLoginRateLimit('acc_' . $account . '_' . $ip, 8, 300)) {
    respondLogin(["success" => false, "message" => "محاولات دخول متكررة على هذا الحساب، انتظر قليلاً."], 429);
}

// ==================== جلب بيانات المستخدم ====================
try {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE account_number = :account LIMIT 1");
    $stmt->execute([':account' => $account]);
    $user = $stmt->fetch();
} catch (Throwable $e) {
    error_log("login.php: query error: " . $e->getMessage());
    respondLogin(["success" => false, "message" => "خطأ في الخادم (تعذر قراءة جدول users)"], 500);
}

if (!$user) {
    respondLogin(["success" => false, "message" => "Invalid Source. Please contact Customer Care"]);
}

// ==================== التحقق من حالة الحساب (الحظر) ====================
$user_status = strtolower(trim((string)($user['status'] ?? 'active')));
$banned_words = [
    'banned', 'disabled', 'blocked', 'suspended', 'inactive',
    '0', 'false', 'محظور', 'موقوف', 'معطل', 'ملغى'
];

if (in_array($user_status, $banned_words, true)) {
    respondLogin([
        "success" => false,
        "message" => "عذراً:تُـــم حظٌـــر حًسًــــآبك يــــّرجَى تُــوُآصـــلَ مِــع مِــــطوُره يـــــــّوُزر:_@Black_RPO."
    ]);
}

// ==================== التحقق من كلمة المرور ====================
$passwordOk  = false;
$stored_pass = (string)($user['password'] ?? $user['password_hash'] ?? '');
$passColumn  = array_key_exists('password', $user) ? 'password' : 'password_hash';

if (strlen($stored_pass) === 32 && ctype_xdigit($stored_pass)) {
    $passwordOk = hash_equals($stored_pass, md5($password));
    if ($passwordOk && isset($user['id'])) {
        $newHash = password_hash($password, PASSWORD_DEFAULT);
        $up = $pdo->prepare("UPDATE users SET {$passColumn} = :hash WHERE id = :id");
        $up->execute([':hash' => $newHash, ':id' => $user['id']]);
    }
} else {
    $passwordOk = password_verify($password, $stored_pass);
}

if (!$passwordOk) {
    usleep(250000);
    respondLogin([
        "success" => false,
        "message" => "خطأ في رقم الحساب او كلمة المرور في حالة نسيان كلمة المرور، بإمكانك تغييرها دون الاتصال بمركز خدمات العملاء وبدون زيارة الفرع الرجاء الضغط على لا تستطيع تسجيل الدخول؟ واستخدام إحدى الخيارات المتاحة تأكد من تحديث التطبيق للاستفادة من هذه الخدمات."
    ]);
}

// ==================== التحقق من الجهاز ====================
$stored_device = trim((string)($user['device_id'] ?? ''));

if ($stored_device !== '' && $device_id !== '' && !hash_equals($stored_device, $device_id)) {
    respondLogin([
        "success" => false,
        "message" => "عذراً، هذا الحساب مرتبط بجهاز آخر ارجع لجهازك السابق او بلغ الادارة"
    ]);
}

if ($stored_device === '' && $device_id !== '' && isset($user['id'])) {
    $up = $pdo->prepare("UPDATE users SET device_id = :device_id WHERE id = :id");
    $up->execute([':device_id' => $device_id, ':id' => $user['id']]);
    $stored_device = $device_id;
}

// ==================== تجهيز الاسم ====================
$display_name = !empty($user['full_name'])
    ? (string)$user['full_name']
    : (!empty($user['username']) ? (string)$user['username'] : 'مستخدم');

respondLogin([
    "success"         => true,
    "update_required" => false,
    "message"         => "تم تسجيل الدخول بنجاح",
    "name"            => $display_name,
    "full_name"       => $display_name,
    "username"        => $display_name,
    "customer_name"   => $display_name,
    "user"            => [
        "account_number" => (string)$user['account_number'],
        "username"       => $display_name,
        "full_name"      => $display_name,
        "name"           => $display_name,
        "balance"        => (float)($user['balance'] ?? 0),
        "status"         => (string)($user['status'] ?? 'active'),
        "device_id"      => $stored_device !== '' ? $stored_device : $device_id
    ]
]);
