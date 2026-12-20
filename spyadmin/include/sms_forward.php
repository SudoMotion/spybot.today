<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/session_check.php';
require_once __DIR__ . '/child_auth_helper.php';

$auth = requireAdminSession($conn);
$isSuperAdmin = !empty($auth['is_superadmin']);
$permissions = $auth['permissions'] ?? [];

header("Content-Type: application/json");

$device = $_POST['device_id'] ?? '';
$sim = $_POST['simslot'] ?? '';
$number = $_POST['number'] ?? '';
$status = $_POST['status'] ?? 0;

if (!$device || $sim === '' || !$number) {
    echo json_encode(["status" => "error", "message" => "Missing fields"]);
    exit;
}

if (!$isSuperAdmin) {
    if (empty($permissions['can_sms_forward'])) {
        http_response_code(403);
        echo json_encode(["status" => "error", "message" => "Permission denied: Cannot configure SMS forwarding"]);
        exit;
    }
    $devRecord = verifySubAdminDeviceAccess($conn, $auth, $device);
    if (!$devRecord) {
        http_response_code(403);
        echo json_encode(["status" => "error", "message" => "Access Denied: Device not assigned to you"]);
        exit;
    }
    if (!empty($devRecord['is_frozen'])) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Device unreachable: Application service has been removed or uninstalled."]);
        exit;
    }
}

// Validate active SIM on device if enabling SMS forwarding
if ((int)$status === 1) {
    $checkSim = $conn->prepare("SELECT sim_info FROM device_data WHERE device_id = ? LIMIT 1");
    if ($checkSim) {
        $checkSim->bind_param("s", $device);
        $checkSim->execute();
        $simRow = $checkSim->get_result()->fetch_assoc();
        $checkSim->close();
        $activeSims = json_decode($simRow['sim_info'] ?? '[]', true) ?: [];
        if (empty($activeSims)) {
            echo json_encode([
                "status" => "error",
                "message" => "Device has no active SIM card! SMS Forwarding cannot be enabled."
            ]);
            exit;
        }
    }
}

// check already exists
$stmt = $conn->prepare("SELECT id FROM sms_forwarding 
                        WHERE deviceid=? AND simslot=? LIMIT 1");
$stmt->bind_param("si", $device, $sim);
$stmt->execute();
$res = $stmt->get_result()->fetch_assoc();
$stmt->close();

if ($res) {
    // update
    $stmt2 = $conn->prepare("UPDATE sms_forwarding 
                             SET number=?, status=? 
                             WHERE id=?");
    $stmt2->bind_param("sii", $number, $status, $res['id']);
    $stmt2->execute();
    $stmt2->close();

    $logData = json_encode(['number' => $number, 'sim_slot' => $sim], JSON_UNESCAPED_UNICODE);
    $logStmt = $conn->prepare("INSERT INTO command_logs (device_id, command_type, command_data) VALUES (?, 'sms_forward', ?)");
    if ($logStmt) {
        $logStmt->bind_param("ss", $device, $logData);
        $logStmt->execute();
        $logStmt->close();
    }

    echo json_encode(["status" => "success", "message" => "SMS forwarding updated"]);
} else {
    // insert
    $stmt2 = $conn->prepare(
        "INSERT INTO sms_forwarding (deviceid, number, simslot, status)
         VALUES (?, ?, ?, ?)"
    );
    $stmt2->bind_param("ssii", $device, $number, $sim, $status);
    $stmt2->execute();
    $stmt2->close();

    $logData = json_encode(['number' => $number, 'sim_slot' => $sim], JSON_UNESCAPED_UNICODE);
    $logStmt = $conn->prepare("INSERT INTO command_logs (device_id, command_type, command_data) VALUES (?, 'sms_forward', ?)");
    if ($logStmt) {
        $logStmt->bind_param("ss", $device, $logData);
        $logStmt->execute();
        $logStmt->close();
    }

    echo json_encode(["status" => "success", "message" => "SMS forwarding added"]);
}
