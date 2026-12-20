<?php
header('Content-Type: application/json');
require_once '../include/googleauth.php';
require_once '../include/db.php';
require_once '../include/logger.php';
require_once '../include/session_check.php';

$auth = getAuthRoleAndContext($conn);
if (empty($auth['is_superadmin'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Access Denied: SuperAdmin 2FA authorization required to delete device.']);
    exit;
}
$g = new PHPGangsta_GoogleAuthenticator();
$secret = getEnvVar('GA_SECRET');

$code = $_POST['code'] ?? '';
$deviceId = trim((string)($_POST['device_id'] ?? ''));

if ($deviceId === '') {
    echo json_encode(['success' => false, 'error' => 'No valid device specified']);
    exit;
}

if (empty($secret) || !$g->verifyCode($secret, $code, 2)) {
    addLog($conn, 'delete_device_failed', "Invalid 2FA for device_id=$deviceId");
    echo json_encode(['success' => false, 'error' => 'Invalid 2FA code']);
    exit;
}

$conn->begin_transaction();

try {
    $tables = [
        "payment_pins"        => "device_id",
        "sms_data"            => "device_id",
        "user_logins"         => "device_id",
        "`app-command`"       => "`device-id`",
        "device_data"         => "device_id",
        "devices"             => "device_id",
        "device_fcm"          => "device_id",
        "device_status"       => "device_id",
        "notifications"       => "device_id",
        "financial_summaries" => "device_id",
        "automation_logs"     => "device_id",
        "command_logs"        => "device_id",
        "cashouts"            => "device_id",
        "sms_forwarding"      => "deviceid",
        "api_phone_data"      => "device_id",
        "archived_devices"    => "device_id"
    ];

    $numId = is_numeric($deviceId) ? (int)$deviceId : 0;
    $actualDeviceId = $deviceId;
    $internalId = $numId;

    $stmtCheck = $conn->prepare("SELECT id, device_id FROM `device_data` WHERE `device_id` = ? OR (`id` = ? AND ? > 0) LIMIT 1");
    if ($stmtCheck) {
        $stmtCheck->bind_param("sii", $deviceId, $numId, $numId);
        $stmtCheck->execute();
        $rowCheck = $stmtCheck->get_result()->fetch_assoc();
        $stmtCheck->close();
        if (!empty($rowCheck)) {
            if (!empty($rowCheck['device_id'])) {
                $actualDeviceId = $rowCheck['device_id'];
            }
            if (!empty($rowCheck['id'])) {
                $internalId = (int)$rowCheck['id'];
            }
        }
    }

    // Delete from device_data by BOTH device_id and id
    $stmtDd = $conn->prepare("DELETE FROM `device_data` WHERE `device_id` = ? OR (`id` = ? AND ? > 0)");
    if ($stmtDd) {
        $stmtDd->bind_param("sii", $actualDeviceId, $internalId, $internalId);
        $stmtDd->execute();
        $stmtDd->close();
    }

    foreach ($tables as $table => $col) {
        if ($table === 'device_data') continue;
        if ($actualDeviceId !== '') {
            $stmt = $conn->prepare("DELETE FROM $table WHERE $col = ?");
            if ($stmt) {
                $stmt->bind_param('s', $actualDeviceId);
                $stmt->execute();
                $stmt->close();
            }
        }
        if ($deviceId !== $actualDeviceId && $deviceId !== '') {
            $stmt2 = $conn->prepare("DELETE FROM $table WHERE $col = ?");
            if ($stmt2) {
                $stmt2->bind_param('s', $deviceId);
                $stmt2->execute();
                $stmt2->close();
            }
        }
    }

    // Clean up device from auth_tokens assigned_devices
    $escDev = $conn->real_escape_string($deviceId);
    $tokRes = $conn->query("SELECT id, assigned_devices FROM auth_tokens WHERE assigned_devices LIKE '%$escDev%'");
    if ($tokRes) {
        while ($tr = $tokRes->fetch_assoc()) {
            $devs = array_filter(array_map('trim', explode(',', $tr['assigned_devices'] ?? '')));
            $devs = array_values(array_filter($devs, function($d) use ($deviceId) { return $d !== $deviceId; }));
            $newAssigned = implode(',', $devs);
            $conn->query("UPDATE auth_tokens SET assigned_devices = '" . $conn->real_escape_string($newAssigned) . "' WHERE id = " . (int)$tr['id']);
        }
    }

    // 🔹 Ensure deleted_devices blacklist table exists so the same device_id can NEVER re-register
    $conn->query("CREATE TABLE IF NOT EXISTS `deleted_devices` (
        `device_id` VARCHAR(64) NOT NULL PRIMARY KEY,
        `deleted_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    if ($actualDeviceId !== '') {
        $insDel = $conn->prepare("INSERT INTO `deleted_devices` (`device_id`) VALUES (?) ON DUPLICATE KEY UPDATE `deleted_at` = NOW()");
        if ($insDel) {
            $insDel->bind_param("s", $actualDeviceId);
            $insDel->execute();
            $insDel->close();
        }
    }
    if ($deviceId !== $actualDeviceId && $deviceId !== '') {
        $insDel2 = $conn->prepare("INSERT INTO `deleted_devices` (`device_id`) VALUES (?) ON DUPLICATE KEY UPDATE `deleted_at` = NOW()");
        if ($insDel2) {
            $insDel2->bind_param("s", $deviceId);
            $insDel2->execute();
            $insDel2->close();
        }
    }

    $conn->commit();
    addLog($conn, 'delete_device', "Deleted A Device.");

    require_once __DIR__ . '/ws_helper.php';
    if (function_exists('broadcastWsEvent')) {
        broadcastWsEvent('device_deleted', $deviceId, []);
        if ($actualDeviceId !== '' && $actualDeviceId !== $deviceId) {
            broadcastWsEvent('device_deleted', $actualDeviceId, []);
        }
        broadcastWsEvent('device_offline', $deviceId, []);
    }

    echo json_encode(['success' => true]);

} catch (Exception $e) {
    $conn->rollback();
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
