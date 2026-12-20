<?php
require_once 'session_check.php';
require_once 'child_auth_helper.php';
include 'db.php';
$auth = requireAdminSession($conn);
$isSuperAdmin = !empty($auth['is_superadmin']);
header('Content-Type: application/json');

$pinId = $_POST['pin_id'] ?? '';
$newPin = trim($_POST['pin_code'] ?? '');

if (!$pinId || !$newPin) {
    echo json_encode(['success' => false, 'error' => 'Missing parameters']);
    exit;
}

if (!$isSuperAdmin) {
    $q = $conn->prepare("SELECT device_id FROM payment_pins WHERE id = ? LIMIT 1");
    $q->bind_param("i", $pinId);
    $q->execute();
    $pRow = $q->get_result()->fetch_assoc();
    $q->close();

    if (!$pRow) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'PIN record not found']);
        exit;
    }

    $devRecord = verifySubAdminDeviceAccess($conn, $auth, $pRow['device_id']);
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

$stmt = $conn->prepare("UPDATE payment_pins SET pin_code = ? WHERE id = ?");
$stmt->bind_param('ss', $newPin, $pinId);
if ($stmt->execute()) {
    echo json_encode(['success' => true]);
} else {
    echo json_encode(['success' => false, 'error' => 'Database update failed']);
}
$stmt->close();
