<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/session_check.php';
require_once __DIR__ . '/child_auth_helper.php';

$auth = requireAdminSession($conn);
$isSuperAdmin = !empty($auth['is_superadmin']);

header('Content-Type: application/json');

$device_id = $_POST['device_id'] ?? '';

if (!$device_id) {
    echo json_encode(['success' => false, 'error' => 'Missing device ID']);
    exit;
}

if (!$isSuperAdmin) {
    $devRecord = verifySubAdminDeviceAccess($conn, $auth, $device_id);
    if (!$devRecord) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Access Denied: Device not assigned to you']);
        exit;
    }
    if (!empty($devRecord['is_frozen'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Device unreachable: Application service has been removed or uninstalled.']);
        exit;
    }
}

// 🔹 Check current record
$stmt = $conn->prepare("SELECT id, pin FROM device_status WHERE device_id = ? LIMIT 1");
$stmt->bind_param('s', $device_id);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

$current = $row['pin'] ?? null;

// 🔹 Toggle logic
if (is_null($current)) {
    $newPin = '0';
} else {
    $newPin = null;
}

// 🔹 If record exists → update, else insert
if ($row) {
    $stmt = $conn->prepare("UPDATE device_status SET pin = ?, updated_at = NOW() WHERE device_id = ?");
    $stmt->bind_param('ss', $newPin, $device_id);
    $ok = $stmt->execute();
    $stmt->close();
} else {
    $stmt = $conn->prepare("INSERT INTO device_status (device_id, pin, uninstalled, updated_at) VALUES (?, ?, 0, NOW())");
    $stmt->bind_param('ss', $device_id, $newPin);
    $ok = $stmt->execute();
    $stmt->close();
}

// 🔹 Respond to JS
echo json_encode([
    'success' => $ok,
    'new_status' => $newPin === '0' ? 'zero' : 'null'
]);
