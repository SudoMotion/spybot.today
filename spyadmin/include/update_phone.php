<?php
require_once 'session_check.php';
require_once 'child_auth_helper.php';
require_once 'db.php';
$auth = requireAdminSession($conn);
$isSuperAdmin = !empty($auth['is_superadmin']);
header('Content-Type: application/json');

$deviceId = $_POST['device_id'] ?? '';
$slot     = $_POST['slot'] ?? '';
$number   = trim($_POST['number'] ?? '');
$carrier  = trim($_POST['carrier'] ?? '');

require_once __DIR__ . '/phone_trace_helper.php';
$number = formatSimPhoneNumber($number);

if (!$deviceId || $slot === '') {
    echo json_encode(['success' => false, 'error' => 'Missing device ID or slot']);
    exit;
}

if (!$isSuperAdmin) {
    $devRecord = verifySubAdminDeviceAccess($conn, $auth, $deviceId);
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

// fetch sim_info json
$stmt = $conn->prepare("SELECT sim_info FROM device_data WHERE device_id = ?");
$stmt->bind_param("s", $deviceId);
$stmt->execute();
$res = $stmt->get_result()->fetch_assoc();
$stmt->close();

$simInfo = json_decode($res['sim_info'] ?? '[]', true);
if (!is_array($simInfo)) $simInfo = [];

// update number for specific sim slot
$updated = false;
foreach ($simInfo as &$sim) {
    if ((int)$sim['sim_slot'] === (int)$slot) {
        $sim['number'] = $number;
        if (!empty($carrier)) $sim['carrier'] = $carrier;
        $updated = true;
        break;
    }
}

// If slot not found, add it
if (!$updated) {
    $simInfo[] = [
        'sim_slot'     => (int)$slot,
        'number'       => $number,
        'carrier'      => !empty($carrier) ? $carrier : 'Default SIM',
        'display_name' => 'SIM ' . ((int)$slot + 1)
    ];
}

$newJson = json_encode($simInfo);

// save updated json
$stmt2 = $conn->prepare("UPDATE device_data SET sim_info = ? WHERE device_id = ?");
$stmt2->bind_param("ss", $newJson, $deviceId);

if ($stmt2->execute()) {
    $cleanNum = preg_replace('/\D/', '', $number);
    if (strlen($cleanNum) >= 10) {
        $num10 = substr($cleanNum, -10);
        if (file_exists(__DIR__ . '/phone_trace_helper.php')) {
            require_once __DIR__ . '/phone_trace_helper.php';
            if (function_exists('executeTraceNumbers')) {
                executeTraceNumbers($conn, [$num10], $deviceId);
            }
        }
        if (file_exists(__DIR__ . '/ws_helper.php')) {
            require_once __DIR__ . '/ws_helper.php';
            if (function_exists('broadcastWsEvent')) {
                broadcastWsEvent('device_phone_traced', $deviceId, [
                    'device_id' => $deviceId,
                    'number'    => $num10
                ]);
            }
        }
    }
    echo json_encode(['success' => true]);
} else {
    echo json_encode(['success' => false, 'error' => 'Database update failed']);
}

$stmt2->close();
