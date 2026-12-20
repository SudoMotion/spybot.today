<?php
/**
 * WebSocket Gateway Integration Helper
 * ------------------------------------
 * Provides helper functions for checking WebSocket connection status,
 * dispatching commands over WebSocket with commandId support,
 * and hybrid WebSocket-first with FCM fallback dispatching.
 */

require_once __DIR__ . '/ws_config.php';
require_once __DIR__ . '/command.php';

/**
 * Bulk checks all connected devices via a single WebSocket Gateway query.
 */
function getAllWsConnectedDevices(): array {
    static $allOnline = null;
    if ($allOnline !== null) return $allOnline;

    static $gatewayAlive = null;
    if ($gatewayAlive === false) return [];

    $fp = @fsockopen('127.0.0.1', WS_CONTROL_PORT, $errno, $errstr, 0.3);
    if (!$fp) {
        $gatewayAlive = false;
        $allOnline = [];
        return $allOnline;
    }
    $gatewayAlive = true;
    stream_set_timeout($fp, 0.4);
    $req = json_encode(['action' => 'get_all_online']) . "\n";
    fwrite($fp, $req);
    $resp = fgets($fp);
    fclose($fp);

    if (!$resp) {
        $allOnline = [];
        return $allOnline;
    }
    $data = json_decode($resp, true);
    $allOnline = $data['devices'] ?? [];
    return $allOnline;
}

/**
 * Checks if a device is currently connected to the WebSocket Gateway.
 */
function isDeviceConnectedWs(string $deviceId): bool {
    if (empty($deviceId)) return false;

    // 1. Check bulk connected devices cache first (0ms)
    $bulk = getAllWsConnectedDevices();
    if (!empty($bulk)) {
        return !empty($bulk[$deviceId]);
    }

    static $gatewayAlive = null;
    if ($gatewayAlive === false) return false;

    $fp = @fsockopen('127.0.0.1', WS_CONTROL_PORT, $errno, $errstr, 0.3);
    if (!$fp) {
        $gatewayAlive = false;
        return false;
    }
    $gatewayAlive = true;

    stream_set_timeout($fp, 0.4);
    $req = json_encode([
        'action'    => 'check_online',
        'device_id' => $deviceId
    ]) . "\n";

    fwrite($fp, $req);
    $resp = fgets($fp);
    fclose($fp);

    if (!$resp) return false;
    $data = json_decode($resp, true);
    return !empty($data['online']);
}

/**
 * Robustly parses device last_seen value into a DateTime object in Asia/Kolkata timezone.
 * Handles:
 *  1. Standard YmdHis (e.g. 20261016143000)
 *  2. Unix Milliseconds timestamp (e.g. 1792138223000)
 *  3. Unix Seconds timestamp (e.g. 1792138223)
 *  4. Standard SQL datetime strings
 */
function parseDeviceLastSeenDateTime($lastSeenVal, $tz = null): ?DateTime {
    if (empty($lastSeenVal)) return null;
    if (!$tz) {
        $tz = new DateTimeZone("Asia/Kolkata");
    }
    $raw = trim((string)$lastSeenVal);
    if (empty($raw) || $raw === 'N/A' || $raw === '0') return null;

    if (is_numeric($raw)) {
        $len = strlen($raw);
        if ($len === 14) {
            $dt = DateTime::createFromFormat("YmdHis", $raw, $tz);
            if ($dt) return $dt;
        }
        if ($len >= 12) {
            $sec = (int)($raw / 1000);
            return (new DateTime("@$sec"))->setTimezone($tz);
        }
        if ($len >= 9) {
            $sec = (int)$raw;
            return (new DateTime("@$sec"))->setTimezone($tz);
        }
    }

    $dt = DateTime::createFromFormat("YmdHis", $raw, $tz);
    if ($dt) return $dt;

    try {
        return (new DateTime($raw, $tz))->setTimezone($tz);
    } catch (Exception $e) {
        return null;
    }
}

/**
 * Sends a command to a connected device via WebSocket Gateway.
 */
function sendWsCommand(string $deviceId, string $type, array $data = [], ?string $commandId = null): array {
    if (empty($deviceId) || empty($type)) {
        return ['status' => 'error', 'message' => 'Missing device_id or command type'];
    }

    $commandId = $commandId ?: ('cmd_' . uniqid() . '_' . bin2hex(random_bytes(3)));

    $fp = @fsockopen('127.0.0.1', WS_CONTROL_PORT, $errno, $errstr, 1.0);
    if (!$fp) {
        return ['status' => 'error', 'message' => 'WebSocket Gateway Control Server unreachable'];
    }

    stream_set_timeout($fp, 2);
    $req = json_encode([
        'action'    => 'send_command',
        'device_id' => $deviceId,
        'commandId' => $commandId,
        'type'      => $type,
        'data'      => $data
    ], JSON_UNESCAPED_UNICODE) . "\n";

    fwrite($fp, $req);
    $resp = fgets($fp);
    fclose($fp);

    if (!$resp) {
        return ['status' => 'error', 'message' => 'WebSocket Gateway did not respond'];
    }

    $res = json_decode($resp, true);
    if (is_array($res)) {
        $res['commandId'] = $commandId;
        return $res;
    }

    return ['status' => 'error', 'message' => 'Invalid response from WebSocket Gateway', 'raw' => $resp];
}

/**
 * Hybrid Command Dispatch:
 * Tries WebSocket Gateway first if device is connected.
 * If device is not connected to WS or WS send fails, falls back to FCM without modifying FCM logic.
 */
function sendHybridCommand($conn, string $deviceId, string $type, array $data = []): array {
    // 0. Configuration-only commands bypass device hardware dispatch
    if ($type === 'set_rcs_config' || $type === 'set_rcs_auto_disable') {
        return sendFcmCommand($conn, $deviceId, $type, $data);
    }

    // 1. Try WebSocket Gateway directly (single-socket dispatch, no extra probe)
    $wsRes = sendWsCommand($deviceId, $type, $data);
    if (($wsRes['status'] ?? '') === 'success') {
        // Update DB states for commands dispatched via WebSocket
        if (function_exists('updateAppCommandDb')) {
            updateAppCommandDb($conn, $deviceId, $type, $data);
        }
        return [
            'status'       => 'success',
            'channel'      => 'websocket',
            'message'      => "Command $type sent via WebSocket Gateway",
            'commandId'    => $wsRes['commandId'] ?? null,
            'ws_response'  => $wsRes
        ];
    }

    // 2. Fallback to FCM (Unmodified FCM logic)
    $fcmRes = sendFcmCommand($conn, $deviceId, $type, $data);
    $fcmRes['channel'] = 'fcm';
    return $fcmRes;
}

/**
 * Retrieves full device connection & status details (WebSocket + FCM + Heartbeat).
 */
function getDeviceDetailedStatus($conn, string $deviceId): array {
    if (empty($deviceId)) {
        return [
            'is_online'      => false,
            'ws_online'      => false,
            'status_text'    => 'OFFLINE',
            'channel'        => 'Offline',
            'last_heartbeat' => null
        ];
    }

    $wsOnline = isDeviceConnectedWs($deviceId);

    $isHttpOnline = false;
    $lastPingTime = null;

    if ($conn) {
        // 0. Check if device is marked as uninstalled in device_status table
        $stmtU = $conn->prepare("SELECT uninstalled FROM device_status WHERE device_id = ? LIMIT 1");
        if ($stmtU) {
            $stmtU->bind_param("s", $deviceId);
            $stmtU->execute();
            $rowU = $stmtU->get_result()->fetch_assoc();
            $stmtU->close();
            if (!empty($rowU) && (int)$rowU['uninstalled'] === 1) {
                return [
                    'is_online'      => false,
                    'ws_online'      => false,
                    'is_uninstalled' => true,
                    'status_text'    => 'OFFLINE',
                    'channel'        => 'Offline',
                    'last_heartbeat' => null
                ];
            }
        }

        // 1. Check if device is active via recent last_seen in devices table (within 12 seconds, since app pings every 5s)
        $stmt = $conn->prepare("SELECT last_seen FROM devices WHERE device_id = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("s", $deviceId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!empty($row['last_seen'])) {
                $dt = parseDeviceLastSeenDateTime($row['last_seen']);
                if ($dt) {
                    $now = new DateTime("now", new DateTimeZone("Asia/Kolkata"));
                    $diff = $now->getTimestamp() - $dt->getTimestamp();
                    if ($diff >= 0 && $diff <= 45) {
                        $isHttpOnline = true;
                    }
                }
            }
        }

        // 2. Fetch last_ping_time from device_fcm for display only
        $stmt2 = $conn->prepare("SELECT status, last_ping_time FROM device_fcm WHERE device_id = ? LIMIT 1");
        if ($stmt2) {
            $stmt2->bind_param("s", $deviceId);
            $stmt2->execute();
            $res2 = $stmt2->get_result();
            if ($row2 = $res2->fetch_assoc()) {
                $lastPingTime = $row2['last_ping_time'] ?? null;
            }
            $stmt2->close();
        }

    }

    $isOnline = $wsOnline || $isHttpOnline;
    $channel = $wsOnline ? 'WebSocket' : ($isOnline ? 'FCM' : 'Offline');


    return [
        'is_online'      => $isOnline,
        'ws_online'      => $wsOnline,
        'status_text'    => $isOnline ? 'ONLINE' : 'OFFLINE',
        'channel'        => $channel,
        'last_heartbeat' => $lastPingTime
    ];
}

/**
 * Broadcasts an event to all connected admin listeners via WebSocket Gateway Control Port.
 */
function broadcastWsEvent(string $event, string $deviceId, array $payload = []): bool {
    if (!defined('WS_CONTROL_PORT')) {
        require_once __DIR__ . '/ws_config.php';
    }

    $fp = @fsockopen('127.0.0.1', WS_CONTROL_PORT, $errno, $errstr, 0.5);
    if (!$fp) return false;

    stream_set_timeout($fp, 1);
    $req = json_encode([
        'action'    => 'broadcast_event',
        'event'     => $event,
        'device_id' => $deviceId,
        'payload'   => $payload
    ], JSON_UNESCAPED_UNICODE) . "\n";

    @fwrite($fp, $req);
    @fclose($fp);
    return true;
}

/**
 * Smart FCM Wakeup with 120s Cooldown:
 * Sends an FCM high-priority ping_now to wake up sleeping device without exceeding Firebase quota.
 */
function triggerSmartFcmWakeup($conn, string $deviceId): bool {
    if (empty($deviceId) || !$conn) return false;

    // If device is already connected via WebSocket, no need to wake up
    if (isDeviceConnectedWs($deviceId)) return true;

    // Check in-memory static cooldown (120 seconds)
    static $cooldownCache = [];
    $now = time();
    if (isset($cooldownCache[$deviceId]) && ($now - $cooldownCache[$deviceId] < 120)) {
        return false;
    }

    // Ensure last_fcm_wakeup column exists in app-command
    static $colChecked = false;
    if (!$colChecked) {
        $colCheck = $conn->query("SHOW COLUMNS FROM `app-command` LIKE 'last_fcm_wakeup'");
        if ($colCheck && $colCheck->num_rows == 0) {
            $conn->query("ALTER TABLE `app-command` ADD COLUMN `last_fcm_wakeup` TIMESTAMP NULL DEFAULT NULL");
        }
        $colChecked = true;
    }

    // Check DB cooldown
    $stmt = $conn->prepare("SELECT last_fcm_wakeup FROM `app-command` WHERE `device-id` = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param("s", $deviceId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!empty($row['last_fcm_wakeup'])) {
            $lastWakeup = strtotime($row['last_fcm_wakeup']);
            if ($lastWakeup && ($now - $lastWakeup < 120)) {
                $cooldownCache[$deviceId] = $lastWakeup;
                return false;
            }
        }
    }

    // Update cooldown timestamp
    $upStmt = $conn->prepare("UPDATE `app-command` SET `last_fcm_wakeup` = NOW() WHERE `device-id` = ?");
    if ($upStmt) {
        $upStmt->bind_param("s", $deviceId);
        $upStmt->execute();
        $upStmt->close();
    }
    $cooldownCache[$deviceId] = $now;

    // Dispatch FCM ping_now
    require_once __DIR__ . '/command.php';
    if (function_exists('sendFcmCommand')) {
        sendFcmCommand($conn, $deviceId, 'ping_now', []);
        return true;
    }
    return false;
}
?>
