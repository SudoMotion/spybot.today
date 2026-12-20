<?php
header('Content-Type: application/json');
require_once __DIR__ . '/session_check.php';
require_once __DIR__ . '/child_auth_helper.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/googleauth.php';

$auth = requireAdminSession($conn);
$isSuperAdmin = !empty($auth['is_superadmin']);

$device_id = trim($_POST['device_id'] ?? '');
$flag = isset($_POST['flag']) ? (int)$_POST['flag'] : 0;
$amount_raw = $_POST['amount'] ?? null;
$code = trim($_POST['code'] ?? '');

// basic validation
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
}
if (!in_array($flag, [0, 1, 2, 3], true)) {
    echo json_encode(['success' => false, 'error' => 'Invalid flag']);
    exit;
}

// 🔐 If UNHOLDING device (flag === 0 from hold state), verify Google Authenticator code
if ($flag === 0) {
    $checkStmt = $conn->prepare("SELECT device_flags FROM device_status WHERE device_id = ? LIMIT 1");
    if ($checkStmt) {
        $checkStmt->bind_param('s', $device_id);
        $checkStmt->execute();
        $currentFlagRow = $checkStmt->get_result()->fetch_assoc();
        $checkStmt->close();

        $wasOnHold = ((int)($currentFlagRow['device_flags'] ?? 0) === 1);
        if ($wasOnHold) {
            if (empty($code) || !preg_match('/^\d{6}$/', $code)) {
                echo json_encode(['success' => false, 'error' => '6-digit Google Authenticator code is required to release hold']);
                exit;
            }

            $g = new PHPGangsta_GoogleAuthenticator();
            $secret = getEnvVar('GA_SECRET');
            $valid = (!empty($secret) && $g->verifyCode($secret, $code, 2));
            if (!$valid) {
                echo json_encode(['success' => false, 'error' => 'Invalid Google Authenticator code']);
                exit;
            }
        }
    }
}

// 🔐 Enforce per-connection button permissions for Player
if (!$isSuperAdmin) {
    $cPerms = getEffectivePlayerDevicePermissions($conn, $auth['id'], $device_id, $auth['permissions'] ?? null);
    if (($flag === 1 || ($flag === 0 && !empty($wasOnHold))) && empty($cPerms['can_hold'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Permission denied: Cannot toggle connection hold']);
        exit;
    }
    if (($flag === 3 || ($flag === 0 && empty($wasOnHold))) && empty($cPerms['can_ok'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Permission denied: Cannot toggle connection OK state']);
        exit;
    }
}

// sanitize & validate amount if present
$amount = null;
if ($amount_raw !== null && $amount_raw !== '') {
    // allow comma or dot as decimal separator
    $normalized = str_replace(',', '.', trim($amount_raw));
    if (!is_numeric($normalized)) {
        echo json_encode(['success' => false, 'error' => 'Invalid amount']);
        exit;
    }
    $amount = (float)$normalized;
    if ($amount <= 0) {
        echo json_encode(['success' => false, 'error' => 'Amount must be positive']);
        exit;
    }
    // format to 2 decimals for DB
    $amount = number_format($amount, 2, '.', '');
}

$mysqli = $conn;

// If flag is 3 (OK) and amount provided -> create cashout and update status in a transaction
if ($flag === 3 && $amount !== null) {
    $mysqli->begin_transaction();
    try {
        // generate cashout_id
        $cashout_id = 'CASH' . date('YmdHis') . str_pad(mt_rand(0, 999), 3, '0', STR_PAD_LEFT);

        // insert into cashouts
        $ins = $mysqli->prepare("INSERT INTO cashouts (cashout_id, device_id, amount) VALUES (?, ?, ?)");
        if (!$ins) throw new Exception('Prepare failed (cashouts): ' . $mysqli->error);
        $ins->bind_param('ssd', $cashout_id, $device_id, $amount);
        if (!$ins->execute()) {
            $ins->close();
            throw new Exception('Insert cashout failed: ' . $ins->error);
        }
        $ins->close();

        // upsert device_status
        $up = $mysqli->prepare("INSERT INTO device_status (device_id, device_flags) VALUES (?, ?)
                                ON DUPLICATE KEY UPDATE device_flags = VALUES(device_flags)");
        if (!$up) throw new Exception('Prepare failed (device_status): ' . $mysqli->error);
        $up->bind_param('si', $device_id, $flag);
        if (!$up->execute()) {
            $up->close();
            throw new Exception('Update device_status failed: ' . $up->error);
        }
        $up->close();

        $mysqli->commit();

        // 🔹 Trigger 3: Instant refresh on cashout
        try {
            require_once __DIR__ . '/../cron/openai_summary.php';
            runFinancialSummary($mysqli, $device_id);
        } catch (Throwable $t) {
            error_log('Summary refresh on cashout error: ' . $t->getMessage());
        }

        echo json_encode(['success' => true, 'cashout_id' => $cashout_id]);
        exit;
    } catch (Exception $e) {
        $mysqli->rollback();
        error_log('update_flag error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'error' => 'Server error: ' . $e->getMessage()]);
        exit;
    }
}

// Otherwise just update device_status (instant response for Hold/Unhold/Error)
$stmt = $mysqli->prepare("INSERT INTO device_status (device_id, device_flags) 
                          VALUES (?, ?) 
                          ON DUPLICATE KEY UPDATE device_flags = VALUES(device_flags)");
if (!$stmt) {
    echo json_encode(['success' => false, 'error' => 'Prepare failed: ' . $mysqli->error]);
    exit;
}
$stmt->bind_param("si", $device_id, $flag);
$ok = $stmt->execute();
$stmt->close();

if ($ok && $flag === 3) {
    @$mysqli->query("UPDATE device_data SET sms_error = NULL WHERE device_id = '" . $mysqli->real_escape_string($device_id) . "'");
}

echo json_encode(['success' => (bool)$ok, 'flag' => $flag]);
exit;