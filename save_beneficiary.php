<?php

header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

function respondJson(array $payload, int $statusCode = 200): void {
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

// ============================================
// ========== الاتصال بقاعدة بيانات PostgreSQL
// ============================================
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
        respondJson([
            "success" => false,
            "message" => "خطأ في الاتصال بقاعدة البيانات: إعدادات الاتصال غير مكتملة"
        ], 500);
    }

    try {
        $dsn = "pgsql:host={$host};port={$port};dbname={$dbname};sslmode=require";
        $pdo = new PDO($dsn, $dbuser, $dbpass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (Throwable $e) {
        respondJson([
            "success" => false,
            "message" => "خطأ في الاتصال بقاعدة البيانات: " . $e->getMessage()
        ], 500);
    }
}

// ============================================
// ========== قراءة البيانات
// ============================================
$input = file_get_contents('php://input');
parse_str($input, $data);

if (empty($data) && !empty($_POST)) {
    $data = $_POST;
}

$rawInput = json_decode($input, true);
if (is_array($rawInput)) {
    $data = array_merge($data, $rawInput);
}

// ============================================
// ========== استخراج البيانات بطرق متعددة
// ============================================
$short_account = $data['short_account'] ?? $data['shortAcc'] ?? $data['short_account_number'] ?? '';
$full_account  = $data['full_account']  ?? $data['fullAcc']  ?? $data['full_account_number']  ?? '';
$name          = $data['name']          ?? $data['account_name'] ?? $data['beneficiary_name'] ?? '';
$type          = $data['type']          ?? $data['account_type'] ?? '';
$branch        = $data['branch']        ?? $data['account_branch'] ?? 'الفرع الرئيسي';
$owner_account = $data['owner_account'] ?? $data['user_account_number'] ?? $data['owner'] ?? '';

if (empty($short_account) && isset($data[0])) $short_account = $data[0];
if (empty($full_account)  && isset($data[1])) $full_account  = $data[1];
if (empty($name)          && isset($data[2])) $name          = $data[2];
if (empty($type)          && isset($data[3])) $type          = $data[3];
if (empty($branch)        && isset($data[4])) $branch        = $data[4];

// ============================================
// ========== التحقق من البيانات الأساسية
// ============================================
if (empty(trim((string)$short_account)) || empty(trim((string)$name))) {
    respondJson([
        "success"  => false,
        "message"  => "بيانات ناقصة - رقم الحساب والاسم مطلوبان",
        "received" => $data
    ], 400);
}

// ============================================
// ========== تنظيف البيانات
// ============================================
$short_account = trim((string)$short_account);
$full_account  = trim((string)$full_account);
$name          = trim((string)$name);
$branch        = trim((string)$branch);
$type          = trim((string)$type);
$owner_account = trim((string)$owner_account);

if ($branch === '') {
    $branch = "الفرع الرئيسي";
}

// ============================================
// ========== حفظ نوع الحساب كما أدخله المستخدم
// ============================================
$typeLower = function_exists('mb_strtolower')
    ? mb_strtolower($type, 'UTF-8')
    : strtolower($type);

if ($type === '') {
    $type = "savings";
} elseif (in_array($typeLower, ["توفير", "حساب توفير", "savings"], true)) {
    $type = "savings";
} elseif (in_array($typeLower, ["جاري", "حساب جاري", "current"], true)) {
    $type = "current";
} elseif (in_array($typeLower, ["مميز", "حساب مميز", "توفير مميز", "premium"], true)) {
    $type = "premium";
}

// ============================================
// ========== إنشاء / فحص جدول beneficiaries
// ============================================
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS beneficiaries (
            id SERIAL PRIMARY KEY,
            user_id INTEGER NOT NULL DEFAULT 1,
            owner_account VARCHAR(50) DEFAULT NULL,
            account_number VARCHAR(50) NOT NULL UNIQUE,
            reference_number VARCHAR(100) DEFAULT NULL,
            fullname VARCHAR(150) NOT NULL,
            branch VARCHAR(100) DEFAULT 'الفرع الرئيسي',
            account_type VARCHAR(100) DEFAULT 'savings',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");

    $colStmt = $pdo->query("
        SELECT column_name
        FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'beneficiaries'
    ");
    $cols = $colStmt->fetchAll(PDO::FETCH_COLUMN);

    $accCol  = in_array('account_number', $cols, true) ? 'account_number' : 'beneficiary_account';
    $nameCol = in_array('fullname', $cols, true) ? 'fullname' : 'beneficiary_name';
    $hasRef  = in_array('reference_number', $cols, true);
    $hasBr   = in_array('branch', $cols, true);
    $hasType = in_array('account_type', $cols, true);
    $hasUser = in_array('user_id', $cols, true);
    $hasOwner= in_array('owner_account', $cols, true);

    // التحقق من وجود المستفيد مسبقاً
    $chk = $pdo->prepare("SELECT id FROM beneficiaries WHERE {$accCol} = :acc LIMIT 1");
    $chk->execute([':acc' => $short_account]);
    $existing = $chk->fetch();

    if ($existing) {
        $sets = ["{$nameCol} = :name"];
        $params = [':name' => $name, ':acc' => $short_account];

        if ($hasRef) {
            $sets[] = "reference_number = :ref";
            $params[':ref'] = $full_account;
        }
        if ($hasBr) {
            $sets[] = "branch = :branch";
            $params[':branch'] = $branch;
        }
        if ($hasType) {
            $sets[] = "account_type = :type";
            $params[':type'] = $type;
        }
        if ($hasOwner && $owner_account !== '') {
            $sets[] = "owner_account = :owner";
            $params[':owner'] = $owner_account;
        }

        $upd = $pdo->prepare("UPDATE beneficiaries SET " . implode(', ', $sets) . " WHERE {$accCol} = :acc");
        $upd->execute($params);

        respondJson([
            "success"        => true,
            "message"        => "تم تحديث المستفيد بنجاح",
            "account_number" => $short_account,
            "name"           => $name,
            "branch"         => $branch,
            "account_type"   => $type,
            "action"         => "updated"
        ]);
    } else {
        $insertCols = [];
        $insertVals = [];
        $params = [];

        if ($hasUser) {
            $insertCols[] = 'user_id';
            $insertVals[] = '1';
        }
        if ($hasOwner) {
            $insertCols[] = 'owner_account';
            $insertVals[] = ':owner';
            $params[':owner'] = $owner_account !== '' ? $owner_account : null;
        }
        $insertCols[] = $accCol;
        $insertVals[] = ':acc';
        $params[':acc'] = $short_account;

        if ($hasRef) {
            $insertCols[] = 'reference_number';
            $insertVals[] = ':ref';
            $params[':ref'] = $full_account;
        }
        $insertCols[] = $nameCol;
        $insertVals[] = ':name';
        $params[':name'] = $name;

        if ($hasBr) {
            $insertCols[] = 'branch';
            $insertVals[] = ':branch';
            $params[':branch'] = $branch;
        }
        if ($hasType) {
            $insertCols[] = 'account_type';
            $insertVals[] = ':type';
            $params[':type'] = $type;
        }

        $sql = "INSERT INTO beneficiaries (" . implode(', ', $insertCols) . ") VALUES (" . implode(', ', $insertVals) . ")";
        $ins = $pdo->prepare($sql);
        $ins->execute($params);

        respondJson([
            "success"        => true,
            "message"        => "تم إضافة المستفيد بنجاح",
            "account_number" => $short_account,
            "name"           => $name,
            "branch"         => $branch,
            "account_type"   => $type,
            "action"         => "inserted"
        ]);
    }
} catch (Throwable $e) {
    respondJson([
        "success" => false,
        "message" => "فشل حفظ المستفيد: " . $e->getMessage()
    ], 500);
}
