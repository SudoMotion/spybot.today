<?php
require_once __DIR__ . '/env_helper.php';

$host = getEnvVar('DB_HOST', 'localhost');
$user = getEnvVar('DB_USER', '');
$pass = getEnvVar('DB_PASS', '');
$db   = getEnvVar('DB_NAME', '');

// Optional: increase connection timeout and charset
mysqli_report(MYSQLI_REPORT_OFF);
$conn = @new mysqli($host, $user, $pass, $db);

// Local development fallback (e.g. XAMPP on Mac where user is root and password is empty)
if ($conn->connect_errno) {
    $isLocal = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'])
        || str_contains($_SERVER['HTTP_HOST'] ?? '', 'localhost')
        || (php_sapi_name() === 'cli');
    if ($isLocal) {
        $conn = @new mysqli('127.0.0.1', 'root', '', $db ?: 'spybot_db');
    }
}

if ($conn->connect_errno) {
    error_log("MySQL connect failed: " . $conn->connect_error);
    http_response_code(500);
    echo json_encode(['status'=>'error','message'=>'Database unavailable']);
    exit;
}
$conn->set_charset('utf8mb4');
@$conn->query("SET time_zone = '+05:30'");
date_default_timezone_set('Asia/Kolkata');
?>
