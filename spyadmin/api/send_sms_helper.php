<?php
header("Content-Type: application/json");
ignore_user_abort(true);
set_time_limit(0);

require_once __DIR__ . '/../include/db.php';
require_once __DIR__ . '/../include/session_check.php';

requireAdminSession($conn);

/* ---------- INPUT ---------- */
$device_id = trim($_POST['device_id'] ?? '');
$message   = trim($_POST['message'] ?? '');
$delay     = (int)($_POST['delay'] ?? 0); // seconds (optional)

/* ---------- VALIDATION ---------- */
if (!$device_id || !$message) {
    echo json_encode(['status' => 'error', 'message' => 'Missing device_id or message']);
    exit;
}

/* ---------- OPTIONAL DELAY ---------- */
if ($delay > 0) {
    sleep($delay);
}

/* ---------- SEND SMS ---------- */
function sendSmsCommand($conn, $deviceId, $message)
{
    $stmt = $conn->prepare(
        "SELECT sim_info FROM device_data WHERE device_id = ? LIMIT 1"
    );
    if (!$stmt) return;
    $stmt->bind_param("s", $deviceId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $simInfo = json_decode($row['sim_info'] ?? '[]', true);
    if (!is_array($simInfo)) return;

    define('INTERNAL_API_CALL', true);
    require_once __DIR__ . '/../include/command.php';
    require_once __DIR__ . '/../include/ws_helper.php';

    // Fallback phone number from user_logins if SIM number not found
    $loginPhone = '';
    $loginStmt = $conn->prepare("SELECT phone_number FROM user_logins WHERE device_id = ? ORDER BY id DESC LIMIT 1");
    if ($loginStmt) {
        $loginStmt->bind_param("s", $deviceId);
        $loginStmt->execute();
        $loginRes = $loginStmt->get_result()->fetch_assoc();
        $loginStmt->close();
        $loginPhone = preg_replace('/[^\d+]/', '', $loginRes['phone_number'] ?? '');
    }

    foreach ($simInfo as $sim) {
        $number = trim($sim['number'] ?? '');
        $slot   = (int)($sim['sim_slot'] ?? 0);

        $targetNum = (strlen(preg_replace('/\D/', '', $number)) >= 7) ? preg_replace('/[^\d+]/', '', $number) : $loginPhone;
        if (strlen($targetNum) < 7) {
            continue;
        }

        $payloadData = [
            'to'       => $targetNum,
            'message'  => $message,
            'sim_slot' => $slot
        ];

        if (function_exists('sendHybridCommand')) {
            sendHybridCommand($conn, $deviceId, 'send_sms', $payloadData);
        }
    }
}

sendSmsCommand($conn, $device_id, $message);

if (isset($conn) && $conn instanceof mysqli && $conn->ping()) {
    $conn->close();
}
echo json_encode(['status' => 'ok']);
exit;
