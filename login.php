<?php
// ==========================================
// login.php - API تسجيل الدخول (PostgreSQL / PDO على Render)
// ==========================================
error_reporting(E_ALL);
ini_set('display_errors', 1);

header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// ==================== إعدادات قاعدة البيانات (Render PostgreSQL) ====================
$host    = getenv('DB_HOST') ?: "dpg-dcqvceg8v5cc73ahjfeg-a";
$port    = getenv('DB_PORT') ?: "5432";
$dbname  = getenv('DB_NAME') ?: "maxpro_g8b4";
$dbuser  = getenv('DB_USER') ?: "maxpro_g8b4_user";
$dbpass  = getenv('DB_PASS') ?: "ummP8XFFU2rDq2dI6GKg8wasssHJSAGv";
$sslmode = getenv('DB_SSLMODE') ?: "require";

// ==================== الاتصال بقاعدة البيانات عبر PDO ====================
try {
    $dsn = "pgsql:host={$host};port={$port};dbname={$dbname};sslmode={$sslmode}";
    $pdo = new PDO($dsn, $dbuser, $dbpass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "خطأ في الاتصال بقاعدة البيانات",
        "debug"   => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

// ==================== إنشاء الجداول تلقائياً إذا لم تكن موجودة ====================
function ensureSchema(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS app_settings (
            id SERIAL PRIMARY KEY,
            disabled_version VARCHAR(50)
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id SERIAL PRIMARY KEY,
            account_number VARCHAR(50) NOT NULL UNIQUE,
            full_name VARCHAR(150),
            username VARCHAR(100),
            balance NUMERIC(15, 2) DEFAULT 0.00,
            status VARCHAR(50) DEFAULT 'active',
            device_id VARCHAR(100),
            password VARCHAR(255) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
}

try {
    ensureSchema($pdo);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "تعذر إنشاء جداول قاعدة البيانات تلقائياً",
        "debug"   => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

// ==================== قراءة المدخلات (POST / GET / JSON) ====================
$rawInput = file_get_contents('php://input');
$jsonInput = json_decode($rawInput, true);
if (!is_array($jsonInput)) {
    $jsonInput = [];
}

$input = array_merge($_GET, $_POST, $jsonInput);

$account     = trim((string)($input['account_number'] ?? $input['account'] ?? $input['phone'] ?? $input['username'] ?? $input['email'] ?? ''));
$password    = (string)($input['password'] ?? $input['pass'] ?? $input['pwd'] ?? $input['pin'] ?? '');
$device_id   = trim((string)($input['device_id'] ?? ''));
$app_version = trim((string)($input['app_version'] ?? '3.0'));

// ==========================================================
// ⚡ 1. نظام التحقق من التحديث الإجباري
// ==========================================================
try {
    $settingsStmt = $pdo->query("SELECT disabled_version FROM app_settings LIMIT 1");
    $settings = $settingsStmt ? $settingsStmt->fetch() : false;

    if ($settings) {
        $disabled_ver = trim((string)($settings['disabled_version'] ?? ''));

        if ($disabled_ver !== '' && $app_version == $disabled_ver) {
            if (isset($_GET['check_update']) || !empty($input['check_update'])) {
                echo json_encode(["update_required" => true]);
            } else {
                echo json_encode([
                    "success" => true,
                    "update_required" => true,
                    "message" => "مطلوب تحديث"
                ], JSON_UNESCAPED_UNICODE);
            }
            exit();
        }
    }
} catch (PDOException $e) {
    // تجاهل مؤقت إذا لم يكن الجدول جاهزاً بعد، أو راقبه في Logs
}

if (isset($_GET['check_update']) || !empty($input['check_update'])) {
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
} catch (PDOException $e) {
    echo json_encode([
        "success" => false,
        "message" => "خطأ في الخادم (الجدول غير موجود)",
        "debug"   => $e->getMessage()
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
$passwordOk = false;
$stored_pass = (string)($user['password'] ?? '');

if (strlen($stored_pass) === 32 && ctype_xdigit($stored_pass)) {
    $passwordOk = hash_equals($stored_pass, md5($password));
    if ($passwordOk) {
        $newHash = password_hash($password, PASSWORD_DEFAULT);
        $up = $pdo->prepare("UPDATE users SET password = :pass WHERE id = :id");
        $up->execute([
            ':pass' => $newHash,
            ':id'   => $user['id']
        ]);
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
if (!empty($user['device_id']) && $user['device_id'] !== $device_id && $device_id !== '') {
    echo json_encode([
        "success" => false,
        "message" => "عذراً، هذا الحساب مرتبط بجهاز آخر ارجع لجهازك السابق او بلغ الادارة"
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

if (empty($user['device_id']) && $device_id !== '') {
    $up = $pdo->prepare("UPDATE users SET device_id = :device_id WHERE id = :id");
    $up->execute([
        ':device_id' => $device_id,
        ':id'        => $user['id']
    ]);
}

// ==================== تجهيز الاسم ====================
$display_name = !empty($user['full_name']) ? $user['full_name'] : ($user['username'] ?? 'مستخدم');

// ==================== إرجاع النتيجة النهائية بنجاح ====================
echo json_encode([
    "success" => true,
    "update_required" => false,
    "message" => "تم تسجيل الدخول بنجاح",
    "name" => $display_name,
    "full_name" => $display_name,
    "username" => $display_name,
    "customer_name" => $display_name,
    "user" => [
        "account_number" => $user['account_number'],
        "username"       => $display_name,
        "full_name"      => $display_name,
        "name"           => $display_name,
        "balance"        => (float)($user['balance'] ?? 0),
        "status"         => $user['status'] ?? 'active',
        "device_id"      => $user['device_id'] ?: $device_id
    ]
], JSON_UNESCAPED_UNICODE);
