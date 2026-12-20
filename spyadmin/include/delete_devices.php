<?php
require_once '../include/session_check.php';

if (!validateSession($conn)) {
    session_destroy();
    setcookie("PHPSESSID", "", time() - 3600, "/");
    header("Location: /");
    exit;
}
header('Content-Type: application/json');
require_once '../include/googleauth.php';
require_once '../include/db.php';
require_once '../include/logger.php';

$g = new PHPGangsta_GoogleAuthenticator();
$secret = getEnvVar('GA_SECRET');

$input = json_decode(file_get_contents("php://input"), true);
$codesent = $input['code'] ?? '';
$rawDeviceIds = $input['device_ids'] ?? [];
if (!is_array($rawDeviceIds)) {
    $rawDeviceIds = [$rawDeviceIds];
}

$deviceIds = [];
foreach ($rawDeviceIds as $d) {
    $d = trim((string)$d);
    if ($d !== '') {
        $deviceIds[] = $d;
    }
}
$deviceIds = array_values(array_unique($deviceIds));

if (empty($secret) || !$g->verifyCode($secret, $codesent, 2)) {
    addLog($conn, 'delete_devices_failed', "Invalid 2FA for devices: " . json_encode($deviceIds));
    echo json_encode(['success'=>false,'error'=>'Invalid 2FA code']);
    exit;
}

if (empty($deviceIds)) {
    addLog($conn, 'delete_devices_failed', "No valid devices selected");
    echo json_encode(['success'=>false,'error'=>'No valid devices selected']);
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

    $resolvedDeviceIds = [];

    foreach ($deviceIds as $target) {
        $target = trim((string)$target);
        if ($target === '') continue;

        $numId = is_numeric($target) ? (int)$target : 0;
        $actualDeviceId = $target;
        $internalId = $numId;

        // 1. Resolve actual device_id and internal numeric id from device_data
        $stmtCheck = $conn->prepare("SELECT id, device_id FROM `device_data` WHERE `device_id` = ? OR (`id` = ? AND ? > 0) LIMIT 1");
        if ($stmtCheck) {
            $stmtCheck->bind_param("sii", $target, $numId, $numId);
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

        $resolvedDeviceIds[] = $actualDeviceId;
        if ($target !== $actualDeviceId) {
            $resolvedDeviceIds[] = $target;
        }

        // 2. Delete from device_data by BOTH device_id and internal numeric id
        $stmtDd = $conn->prepare("DELETE FROM `device_data` WHERE `device_id` = ? OR (`id` = ? AND ? > 0)");
        if ($stmtDd) {
            $stmtDd->bind_param("sii", $actualDeviceId, $internalId, $internalId);
            $stmtDd->execute();
            $stmtDd->close();
        }

        // 3. Delete from all other related tables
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
            if ($target !== $actualDeviceId && $target !== '') {
                $stmt2 = $conn->prepare("DELETE FROM $table WHERE $col = ?");
                if ($stmt2) {
                    $stmt2->bind_param('s', $target);
                    $stmt2->execute();
                    $stmt2->close();
                }
            }
        }
    }

    $allTargetIds = array_values(array_unique($resolvedDeviceIds));

    // Clean up deleted devices from auth_tokens assigned_devices
    $tokRes = $conn->query("SELECT id, assigned_devices FROM auth_tokens WHERE assigned_devices IS NOT NULL AND assigned_devices != ''");
    if ($tokRes) {
        while ($tr = $tokRes->fetch_assoc()) {
            $devs = array_filter(array_map('trim', explode(',', $tr['assigned_devices'] ?? '')));
            $filtered = array_values(array_filter($devs, function($d) use ($allTargetIds) {
                return !in_array($d, $allTargetIds, true);
            }));
            if (count($devs) !== count($filtered)) {
                $newAssigned = implode(',', $filtered);
                $conn->query("UPDATE auth_tokens SET assigned_devices = '" . $conn->real_escape_string($newAssigned) . "' WHERE id = " . (int)$tr['id']);
            }
        }
    }

    $conn->commit();
    addLog($conn, 'delete_devices', "Deleted ".count($deviceIds)." devices: " . implode(', ', $deviceIds));

    require_once __DIR__ . '/ws_helper.php';
    if (function_exists('broadcastWsEvent')) {
        foreach ($allTargetIds as $dId) {
            broadcastWsEvent('device_deleted', $dId, []);
            broadcastWsEvent('device_offline', $dId, []);
        }
    }

    echo json_encode(['success'=>true, 'deleted'=>count($deviceIds)]);
} catch (Exception $e) {
    $conn->rollback();
    echo json_encode(['success'=>false, 'error'=>$e->getMessage()]);
}
