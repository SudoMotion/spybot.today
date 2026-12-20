<?php
require_once __DIR__ . '/spyadmin/include/env_helper.php';

$host = getEnvVar('DB_HOST', 'localhost');
$user = getEnvVar('DB_USER', '');
$pass = getEnvVar('DB_PASS', '');
$db   = getEnvVar('DB_NAME', '');

// Optional: increase connection timeout and charset
$conn = new mysqli($host, $user, $pass, $db);
if ($conn->connect_errno) {
    error_log("MySQL connect failed: " . $conn->connect_error);
    http_response_code(500);
    echo json_encode(['status'=>'error','message'=>'Database unavailable']);
    exit;
}
$conn->set_charset('utf8mb4');
date_default_timezone_set('Asia/Kolkata');
?>
