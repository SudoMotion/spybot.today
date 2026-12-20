<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/session_check.php';
require_once __DIR__ . '/child_auth_helper.php';

$auth = requireAdminSession($conn);
$isSuperAdmin = !empty($auth['is_superadmin']);

header("Content-Type: application/json");

$device = $_POST['device_id'] ?? '';
$slot   = $_POST['simslot'] ?? '';

if (!$device || $slot === '') {
    echo json_encode(["status"=>"error","message"=>"Missing fields"]);
    exit;
}

if (!$isSuperAdmin) {
    $devRecord = verifySubAdminDeviceAccess($conn, $auth, $device);
    if (!$devRecord) {
        http_response_code(403);
        echo json_encode(["status"=>"error","message"=>"Access Denied: Device not assigned to you"]);
        exit;
    }
}

$stmt = $conn->prepare("UPDATE sms_forwarding SET status=0 WHERE deviceid=? AND simslot=?");
$stmt->bind_param("si", $device, $slot);
$stmt->execute();
$stmt->close();

$logData = json_encode(['sim_slot' => $slot], JSON_UNESCAPED_UNICODE);
$logStmt = $conn->prepare("INSERT INTO command_logs (device_id, command_type, command_data) VALUES (?, 'disable_sms_forward', ?)");
if ($logStmt) {
    $logStmt->bind_param("sss", $device, $logData);
    $logStmt->execute();
    $logStmt->close();
}

echo json_encode(["status"=>"success","message"=>"SMS forwarding disabled"]);
