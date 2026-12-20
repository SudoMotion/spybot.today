<?php
ini_set('display_errors', 0);
error_reporting(0);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/session_check.php';

requireAdminSession($conn);

header("Content-Type: application/json");
date_default_timezone_set("Asia/Kolkata");
require_once __DIR__ . "/command.php";
require_once __DIR__ . "/ws_helper.php";

if (!isset($_POST['step'])) {
    // First call → return list of offline devices
    $offlineQuery = $conn->query("
        SELECT d.device_id 
        FROM devices d
        WHERE d.last_seen < (NOW() - INTERVAL 10 SECOND)
    ");

    $offlineDevices = [];
    while ($row = $offlineQuery->fetch_assoc()) {
        $offlineDevices[] = $row['device_id'];
    }

    echo json_encode([
        "status" => "ready",
        "devices" => $offlineDevices
    ]);
    exit;
}

// Step processing
$deviceId = $_POST['device_id'] ?? null;
if (!$deviceId) {
    echo json_encode(["status"=>"error","message"=>"Missing device_id"]);
    exit;
}

$res = sendHybridCommand($conn, $deviceId, "ping_now");

if ($res['status'] === "success") {
    echo json_encode([
        "status" => "success",
        "device_id" => $deviceId,
        "message" => "Pinged successfully"
    ]);
    exit;
}

$errStr = strtolower(json_encode($res['response'] ?? ''));
if (strpos($errStr, "notregistered") !== false || strpos($errStr, "unregistered") !== false) {
    // Archive
    $conn->begin_transaction();
    try {
        $conn->query("
            INSERT INTO archived_devices 
                (device_id, type, brand, model, android_version, sdk_int, sim_info, ip_address, created_at, updated_at, note, archive_reason, archived_at)
            SELECT device_id, type, brand, model, android_version, sdk_int, sim_info, ip_address, created_at, updated_at, note, 'FCM error / app uninstalled', NOW()
            FROM device_data
            WHERE device_id = '" . $conn->real_escape_string($deviceId) . "'
        ");
        //$conn->query("DELETE FROM device_data WHERE device_id = '" . $conn->real_escape_string($deviceId) . "'");
        //$conn->query("DELETE FROM devices WHERE device_id = '" . $conn->real_escape_string($deviceId) . "'");
        //$conn->query("DELETE FROM device_fcm WHERE device_id = '" . $conn->real_escape_string($deviceId) . "'");
        $conn->commit();

        echo json_encode([
            "status" => "archived",
            "device_id" => $deviceId,
            "message" => "Device archived"
        ]);
    } catch (Exception $e) {
        $conn->rollback();
        echo json_encode([
            "status" => "error",
            "device_id" => $deviceId,
            "message" => "Failed to archive: " . $e->getMessage()
        ]);
    }
    exit;
}

// Other error
echo json_encode([
    "status" => "error",
    "device_id" => $deviceId,
    "message" => "Ping failed"
]);