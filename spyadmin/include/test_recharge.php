<?php
ini_set('display_errors', 0);
header('Content-Type: application/json');

require_once __DIR__ . '/session_check.php';
require_once __DIR__ . '/child_auth_helper.php';

$auth = requireAdminSession($conn);
$isSuperAdmin = !empty($auth['is_superadmin']);
$permissions = $auth['permissions'] ?? [];

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/command.php';
require_once __DIR__ . '/ws_helper.php';

$deviceId     = trim($_POST['device_id'] ?? '');
$phoneNumber  = trim($_POST['phone_number'] ?? '');
$testMode     = trim($_POST['sim_mode'] ?? 'both');
$customMsg    = trim($_POST['message'] ?? '');
if (empty($customMsg)) {
    $customMsg = 'Welcome To VibeMatch ! Please Pay 5₹ To Start The Video Call';
}

if (empty($deviceId)) {
    echo json_encode(['status' => 'error', 'message' => 'Missing device_id']);
    exit;
}

if (!$isSuperAdmin) {
    if (empty($permissions['can_send_sms']) && empty($permissions['can_test_sms']) && empty($permissions['menu_recharge'])) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Permission denied: Cannot send SMS']);
        exit;
    }
    $devRecord = verifySubAdminDeviceAccess($conn, $auth, $deviceId);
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

// 🔹 Validate that device has active SIM card
$sims = [];
$stmt = $conn->prepare("SELECT sim_info FROM device_data WHERE device_id = ? LIMIT 1");
if ($stmt) {
    $stmt->bind_param("s", $deviceId);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!empty($res['sim_info'])) {
        $sims = json_decode($res['sim_info'], true) ?: [];
    }
}
if (empty($sims)) {
    $sims = [
        ['sim_slot' => 0, 'carrier' => 'Default SIM', 'display_name' => 'SIM 1']
    ];
}

// Read per-SIM targets if provided
$rawTargets = $_POST['targets'] ?? '';
$targets = [];
if (!empty($rawTargets)) {
    $decoded = json_decode($rawTargets, true);
    if (is_array($decoded)) {
        $targets = $decoded;
    }
}

// Fallback to legacy single phone_number if targets not sent
if (empty($targets)) {
    if (empty($phoneNumber)) {
        echo json_encode(['status' => 'error', 'message' => 'Please provide a target phone number for the test SMS.']);
        exit;
    }
    $cleanPhone = preg_replace('/[^\d+]/', '', $phoneNumber);
    if (strlen($cleanPhone) < 7) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid phone number: ' . htmlspecialchars($phoneNumber)]);
        exit;
    }

    $slotsToTest = [];
    if ($testMode === 'both') {
        if (!empty($sims)) {
            foreach ($sims as $sim) {
                $slot = isset($sim['sim_slot']) ? (int)$sim['sim_slot'] : 0;
                if (!in_array($slot, $slotsToTest, true)) {
                    $slotsToTest[] = $slot;
                }
            }
        }
        if (empty($slotsToTest)) {
            $slotsToTest = [0];
        }
    } else {
        $targetSlot = (int)$testMode;
        if (!empty($sims)) {
            $avail = array_map(function($s) { return (int)($s['sim_slot'] ?? 0); }, $sims);
            if (!in_array($targetSlot, $avail, true)) {
                echo json_encode([
                    'status' => 'error',
                    'message' => 'SIM ' . ($targetSlot + 1) . ' does not exist on this device!'
                ]);
                exit;
            }
        }
        $slotsToTest = [$targetSlot];
    }
    sort($slotsToTest);

    foreach ($slotsToTest as $s) {
        $slotPhone = $cleanPhone;
        // If testing multiple SIMs (both), look up this slot's own specific number from device SIMs
        if ($testMode === 'both' && !empty($sims)) {
            foreach ($sims as $sim) {
                $simSlot = isset($sim['sim_slot']) ? (int)$sim['sim_slot'] : (int)($sim['slot'] ?? 0);
                if ($simSlot === $s && !empty($sim['number'])) {
                    $cNum = preg_replace('/[^\d+]/', '', $sim['number']);
                    if (strlen(preg_replace('/\D/', '', $cNum)) >= 7) {
                        $slotPhone = $cNum;
                        break;
                    }
                }
            }
        }
        $targets[] = ['slot' => $s, 'phone' => $slotPhone];
    }
}

$dispatched = [];
$errors = [];

foreach ($targets as $t) {
    $slot = (int)($t['slot'] ?? 0);
    $targetPhone = preg_replace('/[^\d+]/', '', $t['phone'] ?? '');
    if (strlen($targetPhone) < 7) continue;

    $slotLabel = "SIM " . ($slot + 1);
    $smsText = (count($targets) > 1) ? ($customMsg . " [" . $slotLabel . "]") : $customMsg;

    $payload = [
        'to'       => $targetPhone,
        'message'  => $smsText,
        'sim_slot' => $slot
    ];

    // 1. Log into command_logs
    $cmdDataStr = json_encode($payload, JSON_UNESCAPED_UNICODE);
    $logStmt = $conn->prepare("INSERT INTO command_logs (device_id, command_type, command_data) VALUES (?, 'send_sms', ?)");
    if ($logStmt) {
        $logStmt->bind_param("ss", $deviceId, $cmdDataStr);
        $logStmt->execute();
        $logStmt->close();
    }

    // 2. Dispatch via Hybrid (WebSocket first, FCM fallback)
    $res = sendHybridCommand($conn, $deviceId, 'send_sms', $payload);

    if (($res['status'] ?? '') === 'success') {
        $dispatched[] = [
            'slot'    => $slot,
            'label'   => $slotLabel,
            'phone'   => $targetPhone,
            'channel' => $res['channel'] ?? 'unknown'
        ];
    } else {
        $errors[] = [
            'slot'    => $slot,
            'label'   => $slotLabel,
            'phone'   => $targetPhone,
            'message' => $res['message'] ?? 'Failed to send command'
        ];
    }

    if (count($targets) > 1) {
        usleep(200000);
    }
}

if (!empty($dispatched)) {
    $summaryParts = [];
    foreach ($dispatched as $d) {
        $summaryParts[] = $d['label'] . " -> " . $d['phone'];
    }
    echo json_encode([
        'status'       => 'success',
        'message'      => 'Test SMS sent to: ' . implode(', ', $summaryParts) . '! Check Messages tab for receipt.',
        'dispatched'   => $dispatched,
        'errors'       => $errors
    ]);
} else {
    echo json_encode([
        'status'  => 'error',
        'message' => 'Failed to dispatch recharge test. Device may be offline or FCM unreachable.',
        'errors'  => $errors
    ]);
}
