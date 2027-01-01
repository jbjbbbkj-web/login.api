<?php

declare(strict_types=1);

header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Method Not Allowed"], JSON_UNESCAPED_UNICODE);
    exit;
}

function respondJson(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

// ============================================
// ========== حماية Rate Limit بسيطة (60 طلب / دقيقة لكل IP)
// ============================================
$ip = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
$rlFile = sys_get_temp_dir() . '/meka_ben_' . md5($ip) . '.json';
$now = time();
$window = 60;
$maxReq = 60;
$hits = [];

if (is_file($rlFile)) {
    $decoded = json_decode((string)file_get_contents($rlFile), true);
    if (is_array($decoded)) {
        $hits = array_values(array_filter($decoded, static fn($t) => is_int($t) && ($now - $t) < $window));
    }
}
if (count($hits) >= $maxReq) {
    respondJson(["success" => false, "message" => "تم تجاوز الحد المسموح للطلبات، حاول لاحقاً."], 429);
}
$hits[] = $now;
file_put_contents($rlFile, json_encode($hits), LOCK_EX);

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
        error_log('Beneficiaries DB config missing');
        respondJson(["success" => false, "message" => "فشل الاتصال بقاعدة البيانات."], 500);
    }

    try {
        $dsn = "pgsql:host={$host};port={$port};dbname={$dbname};sslmode=require";
        $pdo = new PDO($dsn, $dbuser, $dbpass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (Throwable $e) {
        error_log('Beneficiaries DB error: ' . $e->getMessage());
        respondJson(["success" => false, "message" => "فشل الاتصال بقاعدة البيانات."], 500);
    }
}

// ============================================
// ========== قراءة البيانات
// ============================================
$input = (string)file_get_contents('php://input');
$data = [];
$rawInput = json_decode($input, true);
if (is_array($rawInput)) {
    $data = $rawInput;
} elseif (!empty($_POST)) {
    $data = $_POST;
} else {
    parse_str($input, $data);
}

// Honeypot ضد البوتات
if (!empty($data['website'] ?? '')) {
    respondJson(["success" => false, "message" => "طلب غير صالح."], 400);
}

$short_account = trim((string)($data['short_account'] ?? $data['shortAcc'] ?? $data['short_account_number'] ?? ''));
$full_account  = trim((string)($data['full_account']  ?? $data['fullAcc']  ?? $data['full_account_number']  ?? ''));
$name          = trim((string)($data['name']          ?? $data['account_name'] ?? $data['beneficiary_name'] ?? ''));
$type          = trim((string)($data['type']          ?? $data['account_type'] ?? ''));
$branch        = trim((string)($data['branch']        ?? $data['account_branch'] ?? 'الفرع الرئيسي'));
$owner_account = trim((string)($data['owner_account'] ?? $data['user_account_number'] ?? $data['owner'] ?? ''));

if ($short_account === '' || $name === '') {
    respondJson(["success" => false, "message" => "بيانات ناقصة - رقم الحساب والاسم مطلوبان"], 400);
}

if ($branch === '') {
    $branch = "الفرع الرئيسي";
}

$typeLower = function_exists('mb_strtolower') ? mb_strtolower($type, 'UTF-8') : strtolower($type);
if ($type === '') {
    $type = "savings";
} elseif (in_array($typeLower, ["توفير", "حساب توفير", "savings"], true)) {
    $type = "savings";
} elseif (in_array($typeLower, ["جاري", "حساب جاري", "current"], true)) {
    $type = "current";
} elseif (in_array($typeLower, ["مميز", "حساب مميز", "توفير مميز", "premium"], true)) {
    $type = "premium";
}

try {
    $colStmt = $pdo->prepare("
        SELECT column_name
        FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'beneficiaries'
    ");
    $colStmt->execute();
    $cols = $colStmt->fetchAll(PDO::FETCH_COLUMN);

    if (empty($cols)) {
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
        $cols = ['id', 'user_id', 'owner_account', 'account_number', 'reference_number', 'fullname', 'branch', 'account_type', 'created_at'];
    }

    $accCol   = in_array('account_number', $cols, true) ? 'account_number' : 'beneficiary_account';
    $nameCol  = in_array('fullname', $cols, true) ? 'fullname' : 'beneficiary_name';
    $hasRef   = in_array('reference_number', $cols, true);
    $hasBr    = in_array('branch', $cols, true);
    $hasType  = in_array('account_type', $cols, true);
    $hasUser  = in_array('user_id', $cols, true);
    $hasOwner = in_array('owner_account', $cols, true);

    $chk = $pdo->prepare("SELECT id FROM beneficiaries WHERE {$accCol} = :acc LIMIT 1");
    $chk->execute([':acc' => $short_account]);
    $existing = $chk->fetch();

    if ($existing) {
        $sets = ["{$nameCol} = :name"];
        $params = [':name' => $name, ':acc' => $short_account];

        if ($hasRef)   { $sets[] = "reference_number = :ref"; $params[':ref'] = $full_account; }
        if ($hasBr)    { $sets[] = "branch = :branch";        $params[':branch'] = $branch; }
        if ($hasType)  { $sets[] = "account_type = :type";    $params[':type'] = $type; }
        if ($hasOwner && $owner_account !== '') { $sets[] = "owner_account = :owner"; $params[':owner'] = $owner_account; }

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
    }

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
} catch (Throwable $e) {
    error_log('Beneficiaries save error: ' . $e->getMessage());
    respondJson(["success" => false, "message" => "فشل حفظ المستفيد."], 500);
}
