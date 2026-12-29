<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}

// دعم أكثر من اسم حقل حتى يتوافق مع واجهة التطبيق
$identifier = trim($input['email'] ?? $input['account'] ?? $input['phone'] ?? $input['username'] ?? '');
$password   = $input['password'] ?? '';

if ($identifier === '' || $password === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Credentials are required']);
    exit;
}

// حساب تجريبي مؤقت للاختبار فقط
$demoAccount  = '1234567';
$demoPassword = 'DemoPassword123';

if ($identifier === $demoAccount && $password === $demoPassword) {
    echo json_encode([
        'ok' => true,
        'user_id' => 999,
        'name' => 'Demo User',
        'token' => 'demo-session-token'
    ]);
    exit;
}

$host = getenv('DB_HOST') ?: 'fdb1028.awardspace.net';
$db   = getenv('DB_NAME') ?: '4808565_ipjks';
$user = getenv('DB_USER') ?: '4808565_ipjks';
$pass = getenv('DB_PASS') ?: 'Aa12345678##';

$conn = new mysqli($host, $user, $pass, $db);
if ($conn->connect_error) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Database connection failed']);
    exit;
}
$conn->set_charset('utf8mb4');

$stmt = $conn->prepare('SELECT id, password_hash FROM users WHERE email = ? LIMIT 1');
if (!$stmt) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Query preparation failed']);
    exit;
}

$stmt->bind_param('s', $identifier);
$stmt->execute();
$result = $stmt->get_result();
$userRow = $result->fetch_assoc();

if (!$userRow || !password_verify($password, $userRow['password_hash'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Invalid credentials']);
    exit;
}

echo json_encode([
    'ok' => true,
    'user_id' => (int)$userRow['id']
]);
