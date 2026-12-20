<?php
// active_sms_device.php - Manages the active target device for instant Telegram Auto-SMS

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/ws_helper.php';

$stateFile = __DIR__ . '/.active_sms_device.json';

/**
 * Ensure the active_sms_target table exists in MySQL
 */
function ensureActiveSmsTargetSchema($conn): void {
    static $schemaChecked = false;
    if ($schemaChecked || !$conn) return;
    $conn->query("
        CREATE TABLE IF NOT EXISTS `active_sms_target` (
            `id` INT PRIMARY KEY DEFAULT 1,
            `device_id` VARCHAR(64) NOT NULL,
            `sim_slot` INT DEFAULT 0,
            `brand` VARCHAR(64) DEFAULT '',
            `model` VARCHAR(64) DEFAULT '',
            `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $schemaChecked = true;
}

/**
 * Get the currently designated target device for Telegram Auto-SMS
 */
function getActiveSmsDevice($conn): array {
    global $stateFile;

    // 1. Check database table active_sms_target first (immune to file permission issues)
    if ($conn) {
        ensureActiveSmsTargetSchema($conn);
        $res = $conn->query("SELECT t.device_id, t.sim_slot, t.brand, t.model, d.brand AS dev_brand, d.model AS dev_model 
                             FROM active_sms_target t 
                             JOIN device_data d ON t.device_id = d.device_id 
                             WHERE t.id = 1 LIMIT 1");
        if ($res && ($row = $res->fetch_assoc())) {
            return [
                'device_id'  => $row['device_id'],
                'sim_slot'   => (int)($row['sim_slot'] ?? 0),
                'brand'      => !empty($row['dev_brand']) ? $row['dev_brand'] : ($row['brand'] ?? ''),
                'model'      => !empty($row['dev_model']) ? $row['dev_model'] : ($row['model'] ?? ''),
                'source'     => 'database',
                'is_running' => true
            ];
        }
    }

    // 2. Check explicitly set device from state file
    if (file_exists($stateFile)) {
        $raw = @file_get_contents($stateFile);
        $data = json_decode($raw, true);
        if (!empty($data['device_id'])) {
            $devId = $data['device_id'];
            $simSlot = (int)($data['sim_slot'] ?? 0);

            // Verify device still exists
            $stmt = $conn->prepare("SELECT brand, model FROM device_data WHERE device_id = ? LIMIT 1");
            $stmt->bind_param("s", $devId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if ($row) {
                return [
                    'device_id'  => $devId,
                    'sim_slot'   => $simSlot,
                    'brand'      => $row['brand'] ?? '',
                    'model'      => $row['model'] ?? '',
                    'source'     => 'explicit',
                    'is_running' => true
                ];
            }
        }
    }

    // 3. Fallback to Pinned Device in database
    $pinnedStmt = $conn->query("SELECT device_id, brand, model FROM device_data WHERE pinned = 1 ORDER BY updated_at DESC LIMIT 1");
    if ($pinnedStmt && $pinnedRow = $pinnedStmt->fetch_assoc()) {
        return [
            'device_id'  => $pinnedRow['device_id'],
            'sim_slot'   => 0,
            'brand'      => $pinnedRow['brand'] ?? '',
            'model'      => $pinnedRow['model'] ?? '',
            'source'     => 'pinned',
            'is_running' => false
        ];
    }

    // 4. Fallback to most recently online WebSocket / FCM device
    $latestStmt = $conn->query("SELECT d.device_id, d.brand, d.model FROM device_data d JOIN device_fcm f ON d.device_id = f.device_id ORDER BY f.last_ping_time DESC LIMIT 1");
    if ($latestStmt && $latestRow = $latestStmt->fetch_assoc()) {
        return [
            'device_id'  => $latestRow['device_id'],
            'sim_slot'   => 0,
            'brand'      => $latestRow['brand'] ?? '',
            'model'      => $latestRow['model'] ?? '',
            'source'     => 'latest_online',
            'is_running' => false
        ];
    }

    return [
        'device_id'  => '',
        'sim_slot'   => 0,
        'brand'      => '',
        'model'      => '',
        'source'     => 'none',
        'is_running' => false
    ];
}

/**
 * Explicitly set the active target device for Telegram Auto-SMS
 */
function setActiveSmsDevice($conn, string $deviceId, int $simSlot = 0): array {
    global $stateFile;

    $deviceId = trim($deviceId);
    if (empty($deviceId)) {
        return ['status' => 'error', 'message' => 'Empty device ID'];
    }

    $stmt = $conn->prepare("SELECT brand, model FROM device_data WHERE device_id = ? LIMIT 1");
    $stmt->bind_param("s", $deviceId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return ['status' => 'error', 'message' => "Device `$deviceId` not found in database"];
    }

    $brand = $row['brand'] ?? '';
    $model = $row['model'] ?? '';

    // 1. Persist to Database table (always succeeds regardless of file permissions)
    if ($conn) {
        ensureActiveSmsTargetSchema($conn);
        $ins = $conn->prepare("REPLACE INTO active_sms_target (id, device_id, sim_slot, brand, model, updated_at) VALUES (1, ?, ?, ?, ?, NOW())");
        if ($ins) {
            $ins->bind_param("siss", $deviceId, $simSlot, $brand, $model);
            $ins->execute();
            $ins->close();
        }
    }

    // 2. Persist to State File as secondary cache
    $data = [
        'device_id'  => $deviceId,
        'sim_slot'   => $simSlot,
        'brand'      => $brand,
        'model'      => $model,
        'updated_at' => date('Y-m-d H:i:s')
    ];
    @file_put_contents($stateFile, json_encode($data, JSON_PRETTY_PRINT));

    return [
        'status'    => 'success',
        'message'   => "Active SMS device set to {$deviceId} ({$brand} {$model})",
        'device_id' => $deviceId,
        'sim_slot'  => $simSlot,
        'brand'     => $brand,
        'model'     => $model
    ];
}

/**
 * Clear the active target device for Telegram Auto-SMS
 */
function clearActiveSmsDevice($conn = null): array {
    global $stateFile;

    if ($conn) {
        ensureActiveSmsTargetSchema($conn);
        $conn->query("DELETE FROM active_sms_target WHERE id = 1");
    }

    if (file_exists($stateFile)) {
        @unlink($stateFile);
    }
    return ['status' => 'success', 'message' => 'Active SMS device cleared'];
}

// Handle HTTP API calls if accessed directly (e.g. from Admin Panel JavaScript)
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'active_sms_device.php') {
    header('Content-Type: application/json');
    require_once __DIR__ . '/session_check.php';
    requireAdminSession($conn);

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'POST') {
        $action = $_POST['action'] ?? '';
        if ($action === 'stop' || $action === 'clear') {
            $res = clearActiveSmsDevice($conn);
            echo json_encode($res);
            exit;
        }

        $devId = $_POST['device_id'] ?? '';
        $slot = (int)($_POST['sim_slot'] ?? 0);
        $res = setActiveSmsDevice($conn, $devId, $slot);
        echo json_encode($res);
        exit;
    }

    // GET request returns current active device
    $active = getActiveSmsDevice($conn);
    echo json_encode([
        'status' => 'success',
        'active' => $active
    ]);
    exit;
}
