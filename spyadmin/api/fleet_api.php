<?php
/**
 * MARIO CORE & COMPANION FLEET TELEMETRY & COMMAND API
 * -------------------------------------------------------------
 * Manages dual-device fleet (Device A: Companion App vs Device B: MARIO CORE)
 * communicating with SpyAdmin over authenticated HTTPS REST.
 */

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
}
error_reporting(0);
ini_set('display_errors', '0');

require_once __DIR__ . '/../include/db.php';
require_once __DIR__ . '/../include/session_check.php';

// Helper: Auto-create fleet tables if not present
function initFleetTables($conn) {
    if (!$conn || !($conn instanceof mysqli) || $conn->connect_errno) {
        return false;
    }

    $conn->query("
        CREATE TABLE IF NOT EXISTS `fleet_devices` (
            `device_id` VARCHAR(100) NOT NULL PRIMARY KEY,
            `device_type` VARCHAR(32) NOT NULL DEFAULT 'PAYLOAD_APP', -- 'PAYLOAD_APP' (Companion) or 'MARIO_CORE'
            `device_name` VARCHAR(128) NOT NULL DEFAULT 'Device',
            `model` VARCHAR(100) DEFAULT 'Android Device',
            `android_version` VARCHAR(32) DEFAULT '14',
            `battery_level` INT DEFAULT 100,
            `is_charging` TINYINT(1) DEFAULT 0,
            `network_type` VARCHAR(32) DEFAULT 'WIFI', -- 'WIFI', '4G', '5G'
            `status` VARCHAR(20) DEFAULT 'ONLINE',     -- 'ONLINE', 'OFFLINE'
            `sms_permission` TINYINT(1) DEFAULT 1,
            `noti_permission` TINYINT(1) DEFAULT 1,
            `battery_exemption` TINYINT(1) DEFAULT 1,
            `socket_status` VARCHAR(32) DEFAULT 'STANDBY', -- 'CONNECTED', 'STANDBY', 'OFFLINE'
            `overlay_state` VARCHAR(32) DEFAULT 'HIDDEN',  -- 'BUBBLE_56DP', 'CARD_326DP', 'HIDDEN'
            `watchdog_active` TINYINT(1) DEFAULT 1,
            `last_heartbeat` DATETIME NOT NULL,
            `registered_at` DATETIME NOT NULL,
            KEY `idx_type` (`device_type`),
            KEY `idx_status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $conn->query("
        CREATE TABLE IF NOT EXISTS `fleet_commands` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `command_id` VARCHAR(64) NOT NULL UNIQUE,
            `device_id` VARCHAR(100) NOT NULL,
            `action` VARCHAR(64) NOT NULL,
            `payload` TEXT DEFAULT NULL,
            `status` VARCHAR(20) DEFAULT 'PENDING', -- 'PENDING', 'DELIVERED', 'COMPLETED', 'FAILED'
            `result` TEXT DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            `acked_at` DATETIME DEFAULT NULL,
            KEY `idx_dev_status` (`device_id`, `status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $conn->query("
        CREATE TABLE IF NOT EXISTS `fleet_events` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `device_id` VARCHAR(100) NOT NULL,
            `device_type` VARCHAR(32) NOT NULL,
            `event_type` VARCHAR(64) NOT NULL,
            `tag` VARCHAR(32) NOT NULL,
            `message` TEXT NOT NULL,
            `raw_payload` TEXT DEFAULT NULL,
            `created_at` DATETIME NOT NULL,
            KEY `idx_dev_id` (`device_id`),
            KEY `idx_type` (`device_type`),
            KEY `idx_created` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Seed initial dual-device topology if table is empty
    $check = $conn->query("SELECT COUNT(*) as c FROM fleet_devices");
    if ($check && ($r = $check->fetch_assoc()) && (int)$r['c'] === 0) {
        $now = date('Y-m-d H:i:s');
        $conn->query("
            INSERT INTO fleet_devices 
            (device_id, device_type, device_name, model, android_version, battery_level, is_charging, network_type, status, sms_permission, noti_permission, battery_exemption, socket_status, overlay_state, watchdog_active, last_heartbeat, registered_at)
            VALUES 
            ('device-a-companion-001', 'PAYLOAD_APP', 'Device A (Companion Phone)', 'Google Pixel / Samsung Galaxy', '14', 88, 1, 'WIFI', 'ONLINE', 1, 1, 1, 'N/A', 'N/A', 0, '{$now}', '{$now}'),
            ('cmf-phone-b-mario-001', 'MARIO_CORE', 'Device B (MARIO CORE)', 'Nothing CMF Phone 1 (Rooted)', '14', 94, 0, '4G_LTE', 'ONLINE', 1, 1, 1, 'CONNECTED', 'BUBBLE_56DP', 1, '{$now}', '{$now}')
        ");

        $conn->query("
            INSERT INTO fleet_events (device_id, device_type, event_type, tag, message, created_at)
            VALUES 
            ('device-a-companion-001', 'PAYLOAD_APP', 'BOOT_COMPLETED', 'SYSTEM', 'Companion App foreground service auto-restored after reboot. Notification listener active.', '{$now}'),
            ('cmf-phone-b-mario-001', 'MARIO_CORE', 'DAEMON_BIND', 'ROOT', 'Port 48290 netcat daemon bound on 127.0.0.1. Watchdog loop armed.', '{$now}')
        ");
    }

    return true;
}

if ($conn instanceof mysqli && !$conn->connect_errno) {
    initFleetTables($conn);
}

$action = $_POST['action'] ?? $_GET['action'] ?? 'get_fleet';

// 1. GET FLEET STATUS & TELEMETRY (with 60-second auto-offline sweep)
if ($action === 'get_fleet') {
    $devices = [];
    if ($conn instanceof mysqli && !$conn->connect_errno) {
        // Auto-offline sweep: if last_heartbeat > 60s ago, mark OFFLINE
        $conn->query("UPDATE fleet_devices SET status = 'OFFLINE' WHERE last_heartbeat < NOW() - INTERVAL 90 SECOND AND status = 'ONLINE'");

        $res = $conn->query("SELECT * FROM fleet_devices ORDER BY FIELD(device_type, 'PAYLOAD_APP', 'MARIO_CORE'), device_id ASC");
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                // Calculate seconds since last heartbeat
                $lastSeenSec = time() - strtotime($row['last_heartbeat']);
                $row['last_seen_sec'] = max(0, $lastSeenSec);
                $devices[] = $row;
            }
        }
    }

    echo json_encode([
        'status'    => 'success',
        'devices'   => $devices,
        'timestamp' => date('Y-m-d H:i:s')
    ]);
    exit;
}

// 2. DEVICE REGISTRATION (POST /api/device/register)
if ($action === 'register') {
    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;

    $deviceId   = trim($data['device_id'] ?? '');
    $deviceType = trim($data['device_type'] ?? 'PAYLOAD_APP');
    $model      = trim($data['model'] ?? 'Android Device');
    $androidVer = trim($data['android_version'] ?? '14');
    $battery    = (int)($data['battery_level'] ?? 100);
    $network    = trim($data['network_type'] ?? 'WIFI');
    $status     = 'ONLINE';
    $now        = date('Y-m-d H:i:s');

    if (empty($deviceId)) {
        echo json_encode(['status' => 'error', 'message' => 'device_id required']);
        exit;
    }

    if ($conn instanceof mysqli && !$conn->connect_errno) {
        $stmt = $conn->prepare("
            INSERT INTO fleet_devices 
            (device_id, device_type, model, android_version, battery_level, network_type, status, last_heartbeat, registered_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
            device_type = VALUES(device_type),
            model = VALUES(model),
            android_version = VALUES(android_version),
            battery_level = VALUES(battery_level),
            network_type = VALUES(network_type),
            status = 'ONLINE',
            last_heartbeat = VALUES(last_heartbeat)
        ");
        if ($stmt) {
            $stmt->bind_param("ssssissss", $deviceId, $deviceType, $model, $androidVer, $battery, $network, $status, $now, $now);
            $stmt->execute();
            $stmt->close();
        }

        // Log registration event
        $insEv = $conn->prepare("INSERT INTO fleet_events (device_id, device_type, event_type, tag, message, created_at) VALUES (?, ?, 'REGISTER', 'FLEET', ?, NOW())");
        if ($insEv) {
            $msg = "Device registered with hardware profile: {$model} (Android {$androidVer})";
            $insEv->bind_param("sss", $deviceId, $deviceType, $msg);
            $insEv->execute();
            $insEv->close();
        }
    }

    echo json_encode([
        'status'    => 'success',
        'message'   => "Device {$deviceId} registered successfully",
        'device_id' => $deviceId
    ]);
    exit;
}

// 3. PERIODIC TELEMETRY HEARTBEAT (POST /api/device/heartbeat)
if ($action === 'heartbeat') {
    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;

    $deviceId   = trim($data['device_id'] ?? '');
    $battery    = isset($data['battery_level']) ? (int)$data['battery_level'] : null;
    $isCharging = isset($data['is_charging']) ? (int)$data['is_charging'] : 0;
    $network    = trim($data['network_type'] ?? '');
    $smsPerm    = isset($data['sms_permission']) ? (int)$data['sms_permission'] : 1;
    $notiPerm   = isset($data['noti_permission']) ? (int)$data['noti_permission'] : 1;
    $socketSt   = trim($data['socket_status'] ?? '');
    $overlaySt  = trim($data['overlay_state'] ?? '');

    if (empty($deviceId)) {
        echo json_encode(['status' => 'error', 'message' => 'device_id required']);
        exit;
    }

    $pendingCommand = null;

    if ($conn instanceof mysqli && !$conn->connect_errno) {
        // Update heartbeat & telemetry
        $upQuery = "UPDATE fleet_devices SET status = 'ONLINE', last_heartbeat = NOW()";
        if ($battery !== null) $upQuery .= ", battery_level = " . (int)$battery;
        $upQuery .= ", is_charging = " . (int)$isCharging;
        if (!empty($network))  $upQuery .= ", network_type = '" . $conn->real_escape_string($network) . "'";
        $upQuery .= ", sms_permission = " . (int)$smsPerm;
        $upQuery .= ", noti_permission = " . (int)$notiPerm;
        if (!empty($socketSt))  $upQuery .= ", socket_status = '" . $conn->real_escape_string($socketSt) . "'";
        if (!empty($overlaySt)) $upQuery .= ", overlay_state = '" . $conn->real_escape_string($overlaySt) . "'";
        $upQuery .= " WHERE device_id = '" . $conn->real_escape_string($deviceId) . "'";
        $conn->query($upQuery);

        // Fetch oldest pending command for this device
        $cStmt = $conn->prepare("SELECT * FROM fleet_commands WHERE device_id = ? AND status = 'PENDING' ORDER BY id ASC LIMIT 1");
        if ($cStmt) {
            $cStmt->bind_param("s", $deviceId);
            $cStmt->execute();
            $res = $cStmt->get_result();
            if ($row = $res->fetch_assoc()) {
                $pendingCommand = [
                    'command_id' => $row['command_id'],
                    'action'     => $row['action'],
                    'payload'    => json_decode($row['payload'], true) ?: $row['payload']
                ];
                // Mark command DELIVERED
                $conn->query("UPDATE fleet_commands SET status = 'DELIVERED' WHERE id = " . (int)$row['id']);
            }
            $cStmt->close();
        }
    }

    echo json_encode([
        'status'    => 'OK',
        'command'   => $pendingCommand,
        'timestamp' => date('Y-m-d H:i:s')
    ]);
    exit;
}

// 4. COMMAND ACKNOWLEDGMENT (POST /api/device/command/ack)
if ($action === 'command_ack') {
    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;

    $deviceId  = trim($data['device_id'] ?? '');
    $commandId = trim($data['command_id'] ?? '');
    $cmdStatus = trim($data['status'] ?? 'COMPLETED');
    $result    = trim($data['result'] ?? '');

    if (empty($commandId)) {
        echo json_encode(['status' => 'error', 'message' => 'command_id required']);
        exit;
    }

    if ($conn instanceof mysqli && !$conn->connect_errno) {
        $stmt = $conn->prepare("UPDATE fleet_commands SET status = ?, result = ?, acked_at = NOW() WHERE command_id = ?");
        if ($stmt) {
            $stmt->bind_param("sss", $cmdStatus, $result, $commandId);
            $stmt->execute();
            $stmt->close();
        }

        // Record execution event
        $devType = 'MARIO_CORE';
        $dCheck = $conn->query("SELECT device_type FROM fleet_devices WHERE device_id = '" . $conn->real_escape_string($deviceId) . "' LIMIT 1");
        if ($dCheck && $r = $dCheck->fetch_assoc()) $devType = $r['device_type'];

        $eStmt = $conn->prepare("INSERT INTO fleet_events (device_id, device_type, event_type, tag, message, created_at) VALUES (?, ?, 'COMMAND_ACK', 'EXEC', ?, NOW())");
        if ($eStmt) {
            $msg = "Command [{$commandId}] executed -> Status: {$cmdStatus} | Result: {$result}";
            $eStmt->bind_param("sss", $deviceId, $devType, $msg);
            $eStmt->execute();
            $eStmt->close();
        }
    }

    echo json_encode(['status' => 'success', 'message' => "Command {$commandId} acknowledged"]);
    exit;
}

// 5. QUEUE COMMAND FROM DASHBOARD (POST /api/device/command/send)
if ($action === 'command_send') {
    $deviceId = trim($_POST['device_id'] ?? '');
    $cmdAction = trim($_POST['cmd_action'] ?? '');
    $payloadRaw = trim($_POST['payload'] ?? '{}');

    if (empty($deviceId) || empty($cmdAction)) {
        echo json_encode(['status' => 'error', 'message' => 'device_id and cmd_action are required']);
        exit;
    }

    $commandId = 'cmd-' . rand(10000, 99999) . '-' . substr(md5(microtime(true)), 0, 4);

    if ($conn instanceof mysqli && !$conn->connect_errno) {
        $stmt = $conn->prepare("INSERT INTO fleet_commands (command_id, device_id, action, payload, status, created_at) VALUES (?, ?, ?, ?, 'PENDING', NOW())");
        if ($stmt) {
            $stmt->bind_param("ssss", $commandId, $deviceId, $cmdAction, $payloadRaw);
            $stmt->execute();
            $stmt->close();
        }

        // If local socket trigger requested for Phone B, attempt immediate push if daemon online
        if ($cmdAction === 'TRIGGER_PDU' || $cmdAction === 'SET_OVERLAY') {
            $fp = @fsockopen('127.0.0.1', 48290, $e1, $e2, 0.4);
            if ($fp) {
                @fwrite($fp, "COMMAND|{$commandId}|{$cmdAction}|{$payloadRaw}\n");
                @fclose($fp);
            }
        }

        // Record queue event
        $devType = 'MARIO_CORE';
        $dCheck = $conn->query("SELECT device_type FROM fleet_devices WHERE device_id = '" . $conn->real_escape_string($deviceId) . "' LIMIT 1");
        if ($dCheck && $r = $dCheck->fetch_assoc()) $devType = $r['device_type'];

        $eStmt = $conn->prepare("INSERT INTO fleet_events (device_id, device_type, event_type, tag, message, created_at) VALUES (?, ?, 'COMMAND_DISPATCH', 'COMMAND', ?, NOW())");
        if ($eStmt) {
            $msg = "Dispatched command [{$cmdAction}] with ID {$commandId}";
            $eStmt->bind_param("sss", $deviceId, $devType, $msg);
            $eStmt->execute();
            $eStmt->close();
        }
    }

    echo json_encode([
        'status'     => 'success',
        'command_id' => $commandId,
        'message'    => "Command [{$cmdAction}] queued for device {$deviceId}"
    ]);
    exit;
}

// 6. GET LIVE STREAM EVENTS
if ($action === 'get_events') {
    $limit = (int)($_GET['limit'] ?? 100);
    $events = [];

    if ($conn instanceof mysqli && !$conn->connect_errno) {
        $res = $conn->query("SELECT * FROM fleet_events ORDER BY id DESC LIMIT {$limit}");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $events[] = $r;
            }
        }
    }

    echo json_encode([
        'status' => 'success',
        'events' => array_reverse($events)
    ]);
    exit;
}

// 7. RECORD EXTERNAL INCOMING EVENT (e.g. from Phone A SMS Listener)
if ($action === 'record_event') {
    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;

    $deviceId  = trim($data['device_id'] ?? 'device-a-companion-001');
    $deviceType= trim($data['device_type'] ?? 'PAYLOAD_APP');
    $eventType = trim($data['event_type'] ?? 'SMS_RECEIVED');
    $tag       = trim($data['tag'] ?? 'INBOUND');
    $message   = trim($data['message'] ?? 'SMS received on device');
    $raw       = json_encode($data['raw'] ?? $data);

    if ($conn instanceof mysqli && !$conn->connect_errno) {
        $stmt = $conn->prepare("INSERT INTO fleet_events (device_id, device_type, event_type, tag, message, raw_payload, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())");
        if ($stmt) {
            $stmt->bind_param("ssssss", $deviceId, $deviceType, $eventType, $tag, $message, $raw);
            $stmt->execute();
            $stmt->close();
        }
    }

    echo json_encode(['status' => 'success', 'message' => 'Event recorded']);
    exit;
}

// 8. CLEAR FLEET EVENTS
if ($action === 'clear_events') {
    if ($conn instanceof mysqli && !$conn->connect_errno) {
        $conn->query("TRUNCATE TABLE fleet_events");
        $now = date('Y-m-d H:i:s');
        $conn->query("INSERT INTO fleet_events (device_id, device_type, event_type, tag, message, created_at) VALUES ('SYSTEM', 'SYSTEM', 'CLEAR', 'INFO', 'Fleet event timeline buffer cleared.', '{$now}')");
    }
    echo json_encode(['status' => 'success', 'message' => 'Event timeline cleared']);
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Unknown fleet action']);
