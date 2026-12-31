<?php
// ==========================================
// login.php - API تسجيل الدخول (PostgreSQL + التحديث)
// قاعدة البيانات: maxpro_g8b4
// ==========================================
header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Device-Id");

// منع التخزين المؤقت (Cache) لقراءة لوحة التحكم فوراً
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

error_reporting(0);
ini_set('display_errors', 0);

// ==================== الاتصال بقاعدة بيانات PostgreSQL ====================
$pdo = null;

if (file_exists(__DIR__ . '/db.php')) {
    require_once __DIR__ . '/db.php';
}

if (!($pdo instanceof PDO)) {
    $databaseUrl = getenv('DATABASE_URL') ?: '';

    if ($databaseUrl !== '') {
        $parts = parse_url($databaseUrl);
        $host = $parts['host'] ?? '';
        $port = $parts['port'] ?? 5432;
        $dbname = ltrim($parts['path'] ?? 'maxpro_g8b4', '/');
        $dbuser = $parts['user'] ?? '';
        $dbpass = $parts['pass'] ?? '';
    } else {
        $host = getenv('DB_HOST') ?: '';
        $port = getenv('DB_PORT') ?: '5432';
        $dbname = getenv('DB_NAME') ?: 'maxpro_g8b4';
        $dbuser = getenv('DB_USER') ?: '';
        $dbpass = getenv('DB_PASS') ?: '';
    }

    if ($host === '' || $dbuser === '') {
        http_response_code(500);
        echo json_encode([
            "success" => false,
            "message" => "إعدادات اتصال قاعدة البيانات غير مكتملة"
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    $dsn = "pgsql:host={$host};port={$port};dbname={$dbname};sslmode=require";
    try {
        $pdo = new PDO($dsn, $dbuser, $dbpass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            "success" => false,
            "message" => "خطأ في الاتصال بقاعدة البيانات"
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }
}

// ==================== قراءة المدخلات (JSON أو POST أو GET) ====================
$rawInput = file_get_contents('php://input');
$jsonInput = json_decode($rawInput, true);
$input = is_array($jsonInput) ? array_merge($_POST, $jsonInput) : $_POST;

$account     = trim((string)($input['account_number'] ?? $_GET['account_number'] ?? ''));
$password    = (string)($input['password'] ?? $_GET['password'] ?? '');
$device_id   = trim((string)($input['device_id'] ?? $_GET['device_id'] ?? $_SERVER['HTTP_X_DEVICE_ID'] ?? ''));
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
                echo json_encode(["update_required" => true]);
            } else {
                echo json_encode([
                    "success"         => true,
                    "update_required" => true,
                    "message"         => "مطلوب تحديث"
                ], JSON_UNESCAPED_UNICODE);
            }
            exit();
        }
    }
} catch (Throwable $e) {
    // تجاهل إذا لم يكن جدول app_settings موجوداً بعد لتجنب كسر الدخول
}

if (isset($_GET['check_update'])) {
    echo json_encode(["update_required" => false]);
    exit();
}

// ==================== التحقق الأساسي ====================
$account = ltrim($account, '0');

if ($account === '' || $password === '') {
    echo json_encode([
        "success" => false,
        "message" => "رقم الحساب وكلمة المرور مطلوبان"
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

// ==================== جلب بيانات المستخدم ====================
try {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE account_number = :account LIMIT 1");
    $stmt->execute([':account' => $account]);
    $user = $stmt->fetch();
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "خطأ في الخادم (تعذر قراءة جدول users)"
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

if (!$user) {
    echo json_encode([
        "success" => false,
        "message" => "Invalid Source. Please contact Customer Care"
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

// ==================== التحقق الصارم من حالة الحساب (الحظر) ====================
$user_status = strtolower(trim((string)($user['status'] ?? 'active')));

$banned_words = [
    'banned', 'disabled', 'blocked', 'suspended', 'inactive',
    '0', 'false', 'محظور', 'موقوف', 'معطل', 'ملغى'
];

if (in_array($user_status, $banned_words, true)) {
    echo json_encode([
        "success" => false,
        "message" => "عذراً:تُـــم حظٌـــر حًسًــــآبك يــــّرجَى تُــوُآصـــلَ مِــع مِــــطوُره يـــــــّوُزر:_@Black_RPO."
    ], JSON_UNESCAPED_UNICODE);
    exit();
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
    echo json_encode([
        "success" => false,
        "message" => "خطأ في رقم الحساب او كلمة المرور في حالة نسيان كلمة المرور، بإمكانك تغييرها دون الاتصال بمركز خدمات العملاء وبدون زيارة الفرع الرجاء الضغط على لا تستطيع تسجيل الدخول؟ واستخدام إحدى الخيارات المتاحة تأكد من تحديث التطبيق للاستفادة من هذه الخدمات."
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

// ==================== التحقق من الجهاز ====================
$stored_device = trim((string)($user['device_id'] ?? ''));

if ($stored_device !== '' && $device_id !== '' && !hash_equals($stored_device, $device_id)) {
    echo json_encode([
        "success" => false,
        "message" => "عذراً، هذا الحساب مرتبط بجهاز آخر ارجع لجهازك السابق او بلغ الادارة"
    ], JSON_UNESCAPED_UNICODE);
    exit();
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

// ==================== إرجاع النتيجة النهائية بنجاح ====================
echo json_encode([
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
], JSON_UNESCAPED_UNICODE);
