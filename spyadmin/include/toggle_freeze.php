<?php
ini_set('display_errors', 0);
error_reporting(0);
header('Content-Type: application/json');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/session_check.php';
require_once __DIR__ . '/child_auth_helper.php';

requireSuperAdminSession($conn);
ensureAuthTokensSchema($conn);

$deviceId = $_POST['device_id'] ?? $_GET['device_id'] ?? '';
$freeze = isset($_POST['freeze']) ? intval($_POST['freeze']) : (isset($_GET['freeze']) ? intval($_GET['freeze']) : null);

if (empty($deviceId)) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Missing device_id']);
    exit;
}

// Check current freeze state: Once frozen, a connection cannot be unfrozen
if (is_numeric($deviceId)) {
    $numId = (int)$deviceId;
    $stmt = $conn->prepare("SELECT is_frozen FROM `device_data` WHERE `id` = ? OR `device_id` = ? LIMIT 1");
    $stmt->bind_param("is", $numId, $deviceId);
} else {
    $stmt = $conn->prepare("SELECT is_frozen FROM `device_data` WHERE `device_id` = ? LIMIT 1");
    $stmt->bind_param("s", $deviceId);
}

$current = 0;
if ($stmt) {
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $current = intval($row['is_frozen'] ?? 0);
}

if ($current === 1) {
    http_response_code(400);
    echo json_encode([
        'success'   => false,
        'status'    => 'error',
        'is_frozen' => 1,
        'message'   => 'This connection is already permanently frozen and cannot be unfrozen.'
    ]);
    exit;
}

$freeze = 1; // Strict one-way: always freeze permanently
$ok = setDeviceFreezeStatus($conn, $deviceId, $freeze);

if ($ok) {
    echo json_encode([
        'success'   => true,
        'status'    => 'success',
        'is_frozen' => 1,
        'message'   => 'Device has been permanently FROZEN. Sub-Admin access is removed.'
    ]);
} else {
    http_response_code(500);
    echo json_encode(['success' => false, 'status' => 'error', 'message' => 'Failed to update device freeze status']);
}
