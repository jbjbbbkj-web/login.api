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

/**
 * إصلاح النصوص إذا كانت محفوظة في قاعدة البيانات بترميز Latin1/Windows-1256
 */
function fixTextEncoding(string $text): string {
    $text = trim($text);
    if ($text === '') {
        return '';
    }

    if (function_exists('mb_convert_encoding') && preg_match('/[\x{0600}-\x{06FF}]/u', $text)) {
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }
        $converted = @mb_convert_encoding($text, 'UTF-8', 'Windows-1256');
        if ($converted !== false && trim($converted) !== '') {
            return trim($converted);
        }
    }

    return $text;
}

/**
 * قراءة أول قيمة غير فارغة من عدة أسماء أعمدة محتملة
 */
function pickFirstNonEmpty(array $row, array $keys): string {
    foreach ($keys as $key) {
        if (array_key_exists($key, $row) && $row[$key] !== null) {
            $val = fixTextEncoding((string)$row[$key]);
            if ($val !== '') {
                return $val;
            }
        }
    }
    return '';
}

function getPgColumns(PDO $pdo, string $table): array {
    static $cache = [];
    if (isset($cache[$table])) {
        return $cache[$table];
    }
    try {
        $stmt = $pdo->prepare("
            SELECT column_name
            FROM information_schema.columns
            WHERE table_schema = 'public' AND table_name = :table
        ");
        $stmt->execute([':table' => $table]);
        $cache[$table] = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        $cache[$table] = [];
    }
    return $cache[$table];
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
        respondJson([
            "success" => false,
            "status"  => "failed",
            "message" => "فشل الاتصال بقاعدة البيانات: إعدادات الاتصال غير مكتملة"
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
            "status"  => "failed",
            "message" => "فشل الاتصال بقاعدة البيانات: " . $e->getMessage()
        ], 500);
    }
}

$rawInput = file_get_contents("php://input");
$jsonBody = [];
if (!empty($rawInput)) {
    $decoded = json_decode($rawInput, true);
    if (is_array($decoded)) {
        $jsonBody = $decoded;
    }
}

$rawShort = trim((string)($_POST['short_account_number'] ?? $_GET['short_account_number'] ?? $jsonBody['short_account_number'] ?? ''));
$rawUser  = trim((string)($_POST['user_account_number'] ?? $_GET['user_account_number'] ?? $jsonBody['user_account_number'] ?? ''));
$rawAcc   = trim((string)($_POST['account_number'] ?? $_GET['account_number'] ?? $jsonBody['account_number'] ?? $jsonBody['account'] ?? ''));

$rawInputAccount = $rawShort !== '' ? $rawShort : ($rawUser !== '' ? $rawUser : $rawAcc);
$rawDigits = preg_replace('/\D+/', '', $rawInputAccount);

if ($rawDigits === '') {
    respondJson([
        "success" => false,
        "status"  => "failed",
        "message" => "رقم الحساب مطلوب"
    ]);
}

$trimmedDigits = ltrim($rawDigits, '0');
$searchCandidates = array_values(array_unique(array_filter([
    $rawDigits,
    $trimmedDigits
], static fn($v) => $v !== '')));

$userData = null;
$source   = null;

$userCols = getPgColumns($pdo, 'users');
$benCols  = getPgColumns($pdo, 'beneficiaries');

// 1. بحث دقيق في جدول users
if (!empty($userCols)) {
    $hasUsername = in_array('username', $userCols, true);
    $adminFilter = $hasUsername ? " AND (username IS NULL OR username != 'admin')" : '';

    foreach ($searchCandidates as $candidate) {
        $stmt = $pdo->prepare("
            SELECT *
            FROM users
            WHERE account_number = :acc
            {$adminFilter}
            LIMIT 1
        ");
        $stmt->execute([':acc' => $candidate]);
        $row = $stmt->fetch();
        if ($row) {
            $userData = $row;
            $userData['user_type'] = 'user';
            $source = "users";
            break;
        }
    }
}

// 2. بحث دقيق في جدول beneficiaries
if (!$userData && !empty($benCols)) {
    $conditions = [];
    if (in_array('account_number', $benCols, true)) {
        $conditions[] = "account_number = :acc";
    }
    if (in_array('beneficiary_account', $benCols, true)) {
        $conditions[] = "beneficiary_account = :acc";
    }
    if (in_array('reference_number', $benCols, true)) {
        $conditions[] = "reference_number = :acc";
    }

    if (!empty($conditions)) {
        $whereSql = implode(' OR ', $conditions);
        foreach ($searchCandidates as $candidate) {
            $stmt = $pdo->prepare("
                SELECT *
                FROM beneficiaries
                WHERE ({$whereSql})
                LIMIT 1
            ");
            $stmt->execute([':acc' => $candidate]);
            $row = $stmt->fetch();
            if ($row) {
                $row['user_type'] = 'beneficiary';
                $row['balance'] = $row['balance'] ?? 0;
                $row['status'] = $row['status'] ?? 'active';
                if (!isset($row['account_number']) && isset($row['beneficiary_account'])) {
                    $row['account_number'] = $row['beneficiary_account'];
                }
                if (!isset($row['full_name']) && isset($row['beneficiary_name'])) {
                    $row['full_name'] = $row['beneficiary_name'];
                }
                $userData = $row;
                $source = "beneficiaries";
                break;
            }
        }
    }
}

// 3. بحث جزئي احتياطي في users
if (!$userData && !empty($userCols)) {
    $hasUsername = in_array('username', $userCols, true);
    $adminFilter = $hasUsername ? " AND (username IS NULL OR username != 'admin')" : '';
    $primaryCandidate = $searchCandidates[0];

    $stmt = $pdo->prepare("
        SELECT *
        FROM users
        WHERE account_number LIKE :like_acc
        {$adminFilter}
        LIMIT 1
    ");
    $stmt->execute([':like_acc' => '%' . $primaryCandidate . '%']);
    $row = $stmt->fetch();
    if ($row) {
        $userData = $row;
        $userData['user_type'] = 'user';
        $source = "users_like";
    }
}

if (!$userData) {
    respondJson([
        "success"          => false,
        "status"           => "failed",
        "found"            => false,
        "message"          => "لا يوجد حساب برقم: " . $rawDigits,
        "searched_account" => $rawDigits
    ]);
}

// قراءة نوع الحساب كما هو من أي عمود متوفر
$accTypeRaw = pickFirstNonEmpty($userData, [
    'account_type',
    'type',
    'acc_type',
    'accountType',
    'account_category',
    'category'
]);

$accountTypeMap = [
    'savings'    => 'حساب توفير',
    'saving'     => 'حساب توفير',
    'توفير'      => 'حساب توفير',
    'current'    => 'حساب جاري',
    'جاري'       => 'حساب جاري',
    'premium'    => 'توفير مميز',
    'مميز'       => 'توفير مميز',
    'investment' => 'حساب استثماري',
    'استثماري'  => 'حساب استثماري',
];

$accTypeLower = function_exists('mb_strtolower')
    ? mb_strtolower($accTypeRaw, 'UTF-8')
    : strtolower($accTypeRaw);

if ($accTypeRaw === '') {
    $accountTypeText = 'حساب توفير';
} elseif (isset($accountTypeMap[$accTypeRaw])) {
    $accountTypeText = $accountTypeMap[$accTypeRaw];
} elseif (isset($accountTypeMap[$accTypeLower])) {
    $accountTypeText = $accountTypeMap[$accTypeLower];
} else {
    $accountTypeText = $accTypeRaw;
}

$accNumber     = pickFirstNonEmpty($userData, ['account_number', 'beneficiary_account', 'reference_number']);
$fullAccNumber = pickFirstNonEmpty($userData, ['full_account_number', 'reference_number', 'account_number', 'beneficiary_account']);
$fullName      = pickFirstNonEmpty($userData, ['full_name', 'fullname', 'name', 'username', 'beneficiary_name']);
if ($fullName === '') {
    $fullName = 'مستفيد';
}

$branchRaw = pickFirstNonEmpty($userData, ['branch', 'account_branch', 'branch_name', 'bank_name']);
$branchMap = [
    'main'     => 'الفرع الرئيسي',
    'khartoum' => 'الخرطوم',
    'omdurman' => 'أم درمان',
    'bahri'    => 'الخرطوم بحري',
    'مدني'     => 'مدني',
    'كسلا'     => 'كسلا',
    'دنقلا'    => 'دنقلا',
];
if ($branchRaw === '') {
    $branchText = 'الفرع الرئيسي';
} elseif (isset($branchMap[$branchRaw])) {
    $branchText = $branchMap[$branchRaw];
} else {
    $branchText = $branchRaw;
}

$statusRaw = strtolower(pickFirstNonEmpty($userData, ['status', 'account_status']));
if ($statusRaw === '') {
    $statusRaw = 'active';
}
$isBlocked  = in_array($statusRaw, ['banned', 'disabled', 'inactive', 'blocked'], true);
$statusText = $isBlocked ? 'محظور' : 'نشط';

$balance = (float)($userData['balance'] ?? 0);
$fullTransferAccount = $accNumber . "0001";

respondJson([
    "success"              => true,
    "status"               => "success",
    "found"                => true,
    "can_transfer"         => !$isBlocked,
    "source"               => $source,
    "id"                   => $userData['id'] ?? null,
    "user_type"            => $userData['user_type'] ?? 'user',
    "username"             => pickFirstNonEmpty($userData, ['username']) ?: $fullName,
    "full_account_number"  => $fullAccNumber,
    "short_account_number" => substr($accNumber, -7),
    "account_number"       => $accNumber,
    "account_name"         => $fullName,
    "full_name"            => $fullName,
    "account_type"         => $accountTypeText,
    "account_type_raw"     => $accTypeRaw,
    "account_type_code"    => $accTypeRaw,
    "account_branch"       => $branchText,
    "branch_code"          => $branchRaw,
    "account_status"       => $statusRaw,
    "status_text"          => $statusText,
    "balance"              => $balance,
    "account_balance"      => $balance,
    "balance_formatted"    => number_format($balance, 2) . ' ج.س',
    "transfer_account"     => $fullTransferAccount,
    "phone"                => pickFirstNonEmpty($userData, ['phone']),
    "email"                => pickFirstNonEmpty($userData, ['email']),
    "created_at"           => $userData['created_at'] ?? null,
    "is_barcode"           => false
]);
