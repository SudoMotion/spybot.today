<?php
include('../include/db.php');
require_once __DIR__ . '/session_check.php';
require_once __DIR__ . '/child_auth_helper.php';
$auth = requireAdminSession($conn);
$isSuperAdmin = !empty($auth['is_superadmin']);
require_once './logger.php';
header('Content-Type: application/json');

$data = json_decode(file_get_contents('php://input'), true);
$id   = $data['id'] ?? '';
$note = $data['note'] ?? '';

if (!$id || !is_numeric($id)) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid ID']);
    exit;
}

$q = $conn->prepare("SELECT device_id FROM payment_pins WHERE id = ?");
$q->bind_param("i", $id);
$q->execute();
$result = $q->get_result()->fetch_assoc();
$device_id = $result['device_id'] ?? '';
$q->close();

if (!$device_id) {
    echo json_encode(['status' => 'error', 'message' => 'Record not found']);
    exit;
}

if (!$isSuperAdmin) {
    $devRecord = verifySubAdminDeviceAccess($conn, $auth, $device_id);
    if (!$devRecord) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Access Denied: Device not assigned to you']);
        exit;
    }
    if (!empty($devRecord['is_frozen'])) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Device unreachable: Application service has been removed or uninstalled.']);
        exit;
    }
}

$stmt = $conn->prepare("UPDATE payment_pins SET note = ? WHERE id = ?");
$stmt->bind_param("si", $note, $id);
$stmt->execute();
$stmt->close();

if (strcasecmp(trim($note), "Wrong Pin") === 0) {
    if ($device_id) {
        $upd = $conn->prepare("UPDATE device_data SET note = 'Wrong Pin' WHERE device_id = ?");
        $upd->bind_param("s", $device_id);
        $upd->execute();
        $upd->close();
    }
}
addLog($conn, 'note_updated', "Updated note for device_id=$device_id to '$note'");
if ($device_id) {
    require_once __DIR__ . '/ws_helper.php';
    broadcastWsEvent('note_updated', $device_id, ['note' => $note]);
}
echo json_encode(['status' => 'success']);
