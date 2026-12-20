<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/session_check.php';
require_once __DIR__ . '/child_auth_helper.php';
require_once __DIR__ . '/logger.php';

$auth = getAuthRoleAndContext($conn);
if ($auth['role'] === 'guest') {
    http_response_code(401);
    echo "Unauthorized";
    exit;
}

$device_id = trim($_POST['device_id'] ?? '');
$note = $_POST['note'] ?? '';

if (!$device_id) {
    http_response_code(400);
    echo "missing device_id";
    exit;
}

if ($auth['role'] === 'subadmin') {
    if (empty($auth['permissions']['can_edit_note'])) {
        http_response_code(403);
        echo "Permission Denied";
        exit;
    }
    if (!verifySubAdminDeviceAccess($conn, $auth['token'], $device_id)) {
        http_response_code(403);
        echo "Access Denied: Device not assigned to you";
        exit;
    }
}

$stmt = $conn->prepare("UPDATE device_data SET note = ? WHERE device_id = ?");
if ($stmt) {
    $stmt->bind_param("ss", $note, $device_id);
    $stmt->execute();
    $stmt->close();
    echo "saved";
    addLog($conn, 'note_updated', "Updated note for device_id=$device_id to '$note' by " . $auth['name']);
    require_once __DIR__ . '/ws_helper.php';
    broadcastWsEvent('note_updated', $device_id, ['note' => $note]);
} else {
    http_response_code(500);
    echo "Database error";
}
exit;
