<?php
/**
 * CRON AUTOMATION: FCM Ping Devices (Smart Skip + 30s Threshold)
 * ---------------------------------------------------------------
 * - Skips uninstalled devices
 * - Skips devices with no FCM token
 * - Pings devices if last_seen is older than 30 seconds
 * - Reuses a single cURL handle
 * - Reconnects DB every few hundred devices
 * - Fast + resource-safe (for 2k+ devices)
 */

declare(strict_types=1);
set_time_limit(0);
ini_set('memory_limit', '512M');
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . "/../include/db.php";

$start = microtime(true);
$total = $success = $failed = $uninstalled = $skipped = 0;
$reconnectEvery = 200;
$count = 0;

echo "[INFO] Starting FCM Ping Automation (Smart Skip + 30s)\n";

// ------------------------------------------------
// 🔹 Helper Functions
// ------------------------------------------------

require_once __DIR__ . "/../include/fcm_config.php";

function getAccessToken(): ?string {
    return getGoogleOAuthAccessToken();
}

function reopenDb(): mysqli {
    require __DIR__ . "/../include/db.php";
    return $conn;
}

function getFcmToken(mysqli $conn, string $deviceId): ?string {
    $stmt = $conn->prepare("SELECT fcmtoken FROM device_fcm WHERE device_id=? LIMIT 1");
    $stmt->bind_param("s", $deviceId);
    $stmt->execute();
    $token = $stmt->get_result()->fetch_assoc()['fcmtoken'] ?? null;
    $stmt->close();
    return $token;
}

function isUninstalled(mysqli $conn, string $deviceId): bool {
    $stmt = $conn->prepare("SELECT uninstalled FROM device_status WHERE device_id=? LIMIT 1");
    $stmt->bind_param("s", $deviceId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return isset($row['uninstalled']) && (int)$row['uninstalled'] === 1;
}

function makeCurlHandle(string $accessToken) {
    $projectId = getFirebaseProjectId();
    $ch = curl_init("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send");
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => [
            "Authorization: Bearer $accessToken",
            "Content-Type: application/json"
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_POST => true
    ]);
    return $ch;
}

function sendFcmPing($ch, string $token): bool {
    $payload = json_encode([
        "message" => [
            "token" => $token,
            "android" => ["priority" => "high"],
            "data" => ["type" => "ping_now"]
        ]
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    return $code === 200;
}

// ------------------------------------------------
// 🔹 Main Logic
// ------------------------------------------------

$accessToken = getAccessToken();
if (!$accessToken) {
    echo "[ERROR] Could not fetch Firebase access token.\n";
    exit(1);
}
$ch = makeCurlHandle($accessToken);

echo "[INFO] Fetching all devices...\n";
$stmt = $conn->prepare("SELECT device_id, last_seen FROM devices ORDER BY last_seen ASC");
$stmt->execute();
$result = $stmt->get_result();
$totalDevices = $result->num_rows;
echo "[INFO] Found $totalDevices devices.\n";

while ($row = $result->fetch_assoc()) {
    $deviceId = $row['device_id'];
    $lastSeen = (int)$row['last_seen'];

    // Reconnect DB occasionally
    if (++$count % $reconnectEvery === 0) {
        $conn->close();
        $conn = reopenDb();
        echo "[INFO] Reconnected DB after $count devices.\n";
    }

    // 1️⃣ Skip if uninstalled
    if (isUninstalled($conn, $deviceId)) {
        echo "[SKIP] $deviceId - Already uninstalled\n";
        $skipped++;
        continue;
    }

    // 2️⃣ Skip if no token
    $token = getFcmToken($conn, $deviceId);
    if (!$token) {
        echo "[SKIP] $deviceId - No FCM token\n";
        $skipped++;
        continue;
    }

    // 3️⃣ Ping if last_seen older than 60s
    $now = (int) date("YmdHis");
    if (($now - $lastSeen) < 60) {
        $skipped++;
        echo "[SKIP] $deviceId - Active recently\n";
        continue;
    }

    $ok = sendFcmPing($ch, $token);
    $uninstalledValue = $ok ? 0 : 1;

    // Update status in DB
    $existsStmt = $conn->prepare("SELECT id FROM device_status WHERE device_id=? LIMIT 1");
    $existsStmt->bind_param("s", $deviceId);
    $existsStmt->execute();
    $exists = $existsStmt->get_result()->num_rows > 0;
    $existsStmt->close();

    if ($exists) {
        $update = $conn->prepare("UPDATE device_status SET uninstalled=?, updated_at=NOW() WHERE device_id=?");
        $update->bind_param("is", $uninstalledValue, $deviceId);
        $update->execute();
        $update->close();
    } else {
        $insert = $conn->prepare("INSERT INTO device_status (device_id, uninstalled) VALUES (?, ?)");
        $insert->bind_param("si", $deviceId, $uninstalledValue);
        $insert->execute();
        $insert->close();
    }

    if ($ok) {
        $success++;
        echo "[OK] $deviceId - Ping success\n";
    } else {
        $failed++;
        $uninstalled++;
        if (file_exists(__DIR__ . '/../include/device_cleanup_helper.php')) {
            require_once __DIR__ . '/../include/device_cleanup_helper.php';
            if (function_exists('stopDeviceWorkersOnUninstall')) {
                stopDeviceWorkersOnUninstall($conn, $deviceId);
            }
        }
        echo "[FAIL] $deviceId - Uninstalled/Invalid\n";
    }

    $total++;
    if ($total % 100 === 0) echo "[INFO] Processed $total / $totalDevices\n";
}

$stmt->close();
curl_close($ch);

// ------------------------------------------------
// 🔹 Log summary
// ------------------------------------------------

$runtime = round(microtime(true) - $start, 2);
$status = $failed > 0 ? 'FAILED' : 'SUCCESS';
$msg = "Completed: total=$total, success=$success, uninstalled=$uninstalled, skipped=$skipped, runtime={$runtime}s";

$log = $conn->prepare("
    INSERT INTO automation_logs (automation_name, status, message, affected_count, runtime)
    VALUES ('FCM_PING_ACTIVE_SMART', ?, ?, ?, ?)
");
$log->bind_param("ssii", $status, $msg, $total, $runtime);
$log->execute();
$log->close();

// ------------------------------------------------
// 🔹 Auto-Cleanup Real Uninstalled Devices (Never deletes frozen)
// ------------------------------------------------
require_once __DIR__ . "/../include/device_cleanup_helper.php";
echo "[INFO] Running real uninstalled device auto-cleanup...\n";
$cleanupCount = autoCleanupRealUninstalledDevices($conn);
echo "[INFO] Cleaned up $cleanupCount real uninstalled devices.\n";

echo "[DONE] $msg\n";
exit(0);
?>
