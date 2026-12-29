<?php
// ==========================================
// login.php - API تسجيل الدخول (مع تشخيص الأخطاء مؤقتاً)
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

// ==================== إعدادات قاعدة البيانات ====================
$host   = getenv('DB_HOST') ?: "fdb1028.awardspace.net";
$dbname = getenv('DB_NAME') ?: "4808565_ipjks";
$dbuser = getenv('DB_USER') ?: "4808565_ipjks";
$dbpass = getenv('DB_PASS') ?: "Aa12345678##";

// ==================== الاتصال بقاعدة البيانات ====================
mysqli_report(MYSQLI_REPORT_OFF);
$conn = @new mysqli($host, $dbuser, $dbpass, $dbname);

if ($conn->connect_error) {
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "خطأ في الاتصال بقاعدة البيانات",
        "debug"   => $conn->connect_error
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

$conn->set_charset("utf8mb4");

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
$settings_query = @$conn->query("SELECT disabled_version FROM app_settings LIMIT 1");
if ($settings_query && $settings_query->num_rows > 0) {
    $settings = $settings_query->fetch_assoc();
    $disabled_ver = trim($settings['disabled_version'] ?? '');

    if (!empty($disabled_ver) && $app_version == $disabled_ver) {
        if (isset($_GET['check_update']) || !empty($input['check_update'])) {
            echo json_encode(["update_required" => true]);
        } else {
            echo json_encode([
                "success" => true,
                "update_required" => true,
                "message" => "مطلوب تحديث"
            ], JSON_UNESCAPED_UNICODE);
        }
        $conn->close();
        exit();
    }
}

if (isset($_GET['check_update']) || !empty($input['check_update'])) {
    echo json_encode(["update_required" => false]);
    $conn->close();
    exit();
}

// ==================== التحقق الأساسي ====================
$account = ltrim($account, '0');

if ($account === '' || $password === '') {
    echo json_encode([
        "success" => false,
        "message" => "رقم الحساب وكلمة المرور مطلوبان"
    ], JSON_UNESCAPED_UNICODE);
    $conn->close();
    exit();
}

// ==================== جلب بيانات المستخدم ====================
$stmt = $conn->prepare("SELECT * FROM users WHERE account_number = ? LIMIT 1");
if (!$stmt) {
    echo json_encode([
        "success" => false,
        "message" => "خطأ في الخادم (الجدول غير موجود)",
        "debug"   => $conn->error
    ], JSON_UNESCAPED_UNICODE);
    $conn->close();
    exit();
}

$stmt->bind_param("s", $account);
$stmt->execute();
$result = $stmt->get_result();

if (!$result || $result->num_rows === 0) {
    echo json_encode([
        "success" => false,
        "message" => "Invalid Source. Please contact Customer Care"
    ], JSON_UNESCAPED_UNICODE);
    $stmt->close();
    $conn->close();
    exit();
}

$user = $result->fetch_assoc();
$stmt->close();

// ==================== التحقق الصارم من حالة الحساب (الحظر) ====================
$user_status = strtolower(trim($user['status'] ?? 'active'));

$banned_words = [
    'banned', 'disabled', 'blocked', 'suspended', 'inactive',
    '0', 'false', 'محظور', 'موقوف', 'معطل', 'ملغى'
];

if (in_array($user_status, $banned_words)) {
    echo json_encode([
        "success" => false,
        "message" => "عذراً:تُـــم حظٌـــر حًسًــــآبك يــــّرجَى تُــوُآصـــلَ مِــع مِــــطوُره يـــــــّوُزر:_@Black_RPO."
    ], JSON_UNESCAPED_UNICODE);
    $conn->close();
    exit();
}

// ==================== التحقق من كلمة المرور ====================
$passwordOk = false;
$stored_pass = $user['password'] ?? '';

if (strlen($stored_pass) === 32 && ctype_xdigit($stored_pass)) {
    $passwordOk = hash_equals($stored_pass, md5($password));
    if ($passwordOk) {
        $newHash = password_hash($password, PASSWORD_DEFAULT);
        $up = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
        if ($up) {
            $up->bind_param("si", $newHash, $user['id']);
            $up->execute();
            $up->close();
        }
    }
} else {
    $passwordOk = password_verify($password, $stored_pass);
}

if (!$passwordOk) {
    echo json_encode([
        "success" => false,
        "message" => "خطأ في رقم الحساب او كلمة المرور في حالة نسيان كلمة المرور، بإمكانك تغييرها دون الاتصال بمركز خدمات العملاء وبدون زيارة الفرع الرجاء الضغط على لا تستطيع تسجيل الدخول؟ واستخدام إحدى الخيارات المتاحة تأكد من تحديث التطبيق للاستفادة من هذه الخدمات."
    ], JSON_UNESCAPED_UNICODE);
    $conn->close();
    exit();
}

// ==================== التحقق من الجهاز ====================
if (!empty($user['device_id']) && $user['device_id'] !== $device_id && $device_id !== '') {
    echo json_encode([
        "success" => false,
        "message" => "عذراً، هذا الحساب مرتبط بجهاز آخر ارجع لجهازك السابق او بلغ الادارة"
    ], JSON_UNESCAPED_UNICODE);
    $conn->close();
    exit();
}

if (empty($user['device_id']) && $device_id !== '') {
    $up = $conn->prepare("UPDATE users SET device_id = ? WHERE id = ?");
    if ($up) {
        $up->bind_param("si", $device_id, $user['id']);
        $up->execute();
        $up->close();
    }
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

$conn->close();
?>
