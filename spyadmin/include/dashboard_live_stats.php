<?php
// dashboard_live_stats.php - Real-time statistics endpoint for Dashboard
header('Content-Type: application/json');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/child_auth_helper.php';
require_once __DIR__ . '/session_check.php';
require_once __DIR__ . '/ws_helper.php';

$authContext = getAuthRoleAndContext($conn);
if ($authContext['role'] === 'guest') {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$isSuperAdmin = !empty($authContext['is_superadmin']);
$playerFilter = $isSuperAdmin ? ($_GET['player'] ?? $_GET['subadmin'] ?? 'All') : 'All';
$subAdminMap = $isSuperAdmin ? getSubAdminDeviceMap($conn) : [];

$assignedIds = $isSuperAdmin ? [] : ($authContext['assigned_ids'] ?? []);
$assignedMap = !empty($assignedIds) ? array_flip($assignedIds) : [];

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

if (!function_exists('isDeviceAllowedByPlayerFilter')) {
    function isDeviceAllowedByPlayerFilter($devId, $internalId, $playerFilter, $subAdminMap, $isSuperAdmin) {
        if (!$isSuperAdmin || $playerFilter === 'All') return true;
        $assigned = $subAdminMap[$internalId] ?? $subAdminMap[$devId] ?? [];
        if ($playerFilter === 'superadmin' || $playerFilter === 'Unassigned') {
            return empty($assigned);
        }
        foreach ($assigned as $sa) {
            if ((string)$sa['id'] === (string)$playerFilter) {
                return true;
            }
        }
        return false;
    }
}

date_default_timezone_set('Asia/Kolkata');

$currentSubId = (int)($authContext['id'] ?? 0);
$allowedIds = [];
$deviceDataMap = [];
$totalDevices = 0;
$activePool = 0;
$joinedToday = 0;
$today = date("Y-m-d");

// 1. Uninstalled Devices Map
$uninstalledMap = [];
$resU = $conn->query("SELECT device_id FROM device_status WHERE uninstalled = 1");
if ($resU) {
    while ($r = $resU->fetch_assoc()) {
        $devId = $r['device_id'];
        if (!$isSuperAdmin && !isset($assignedMap[$devId])) continue;
        if (!isDeviceAllowedByPlayerFilter($devId, $devId, $playerFilter, $subAdminMap, $isSuperAdmin)) continue;
        $uninstalledMap[$devId] = true;
    }
}

// Stealth disguise: frozen devices are counted as uninstalled for Sub-Admins
if (!$isSuperAdmin) {
    $resFrozen = $conn->query("SELECT device_id FROM device_data WHERE is_frozen = 1");
    if ($resFrozen) {
        while ($rf = $resFrozen->fetch_assoc()) {
            $devId = $rf['device_id'];
            if (isset($assignedMap[$devId])) {
                $uninstalledMap[$devId] = true;
            }
        }
    }
}

// 2. Fetch device_data in a single optimized pass
$uninstalled = 0;
$resData = $conn->query("SELECT id, device_id, player_id, created_at, updated_at FROM device_data WHERE archived = 0");
if ($resData) {
    while ($r = $resData->fetch_assoc()) {
        $devId = $r['device_id'];
        $internalId = (string)($r['id'] ?? '');
        $isOwned = (!$isSuperAdmin && $currentSubId > 0 && !empty($r['player_id']) && (int)$r['player_id'] === $currentSubId);
        if (!$isSuperAdmin && !isset($assignedMap[$devId]) && !$isOwned) continue;
        if (!isDeviceAllowedByPlayerFilter($devId, $internalId, $playerFilter, $subAdminMap, $isSuperAdmin)) continue;

        $allowedIds[$devId] = true;
        $totalDevices++;

        $isUninstalled = isset($uninstalledMap[$devId]);
        if ($isUninstalled) {
            $uninstalled++;
        } else {
            $deviceDataMap[$devId] = true;
            $activePool++;
            if (substr($r['created_at'], 0, 10) === $today) {
                $joinedToday++;
            }
        }
    }
}

// 3. Active & Disconnected Recently (strictly from non-uninstalled devices present in device_data)
$activeDevices = 0;
$disconnected = 0;

$tzKolkata = new DateTimeZone("Asia/Kolkata");
$now = new DateTime("now", $tzKolkata);
$nowTs = $now->getTimestamp();

$bulkWs = getAllWsConnectedDevices();
$resDev = $conn->query("SELECT device_id, last_seen FROM devices");
if ($resDev) {
    while ($d = $resDev->fetch_assoc()) {
        $devId = $d['device_id'];
        if (!isset($deviceDataMap[$devId])) continue;

        $isWsOnline = !empty($bulkWs[$devId]);
        $isHttpOnline = false;
        $dt = !empty($d['last_seen']) ? parseDeviceLastSeenDateTime($d['last_seen'], $tzKolkata) : null;
        if ($dt) {
            $diff = $nowTs - $dt->getTimestamp();
            if ($diff >= 0 && $diff <= 45) {
                $isHttpOnline = true;
            } elseif ($diff >= 0 && $diff <= 86400) {
                if (!$isWsOnline) {
                    $disconnected++;
                }
            }
        }

        if ($isWsOnline || $isHttpOnline) {
            $activeDevices++;
        }
    }
}

// Inactive = All remaining non-uninstalled devices (offline > 24h or never connected)
$inactive = max(0, $activePool - $activeDevices - $disconnected);

// 🚀 Instant JSON output to browser (sub-10ms response time, zero lag!)
echo json_encode([
    'status' => 'success',
    'timestamp' => time(),
    'stats' => [
        'total'        => $totalDevices,
        'active'       => $activeDevices,
        'disconnected' => $disconnected,
        'inactive'     => $inactive,
        'uninstalled'  => $uninstalled,
        'joined_today' => $joinedToday
    ]
]);

// Detach HTTP connection immediately so browser receives stats instantly
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}

// 6. Background Uninstall Verification for Offline Devices (asynchronous after response has finished)
if (file_exists(__DIR__ . '/fcm_config.php')) {
    require_once __DIR__ . '/fcm_config.php';
    $whereAssigned = "";
    if (!$isSuperAdmin) {
        if (!empty($assignedIds)) {
            $escaped = array_map(function($id) use ($conn) { return "'" . $conn->real_escape_string($id) . "'"; }, $assignedIds);
            $whereAssigned = " AND d.device_id IN (" . implode(',', $escaped) . ") ";
        } else {
            $whereAssigned = " AND 1=0 ";
        }
    }
    // Find an offline device not checked via FCM in the last 60 seconds
    $offlineCheckRes = $conn->query("
        SELECT d.device_id, f.fcmtoken
        FROM device_data dt
        INNER JOIN devices d ON dt.device_id = d.device_id
        INNER JOIN device_fcm f ON d.device_id = f.device_id
        LEFT JOIN device_status s ON d.device_id = s.device_id
        WHERE dt.archived = 0
          AND dt.is_frozen = 0
          $whereAssigned
          AND d.last_seen < DATE_FORMAT(NOW() - INTERVAL 12 SECOND, '%Y%m%d%H%i%s')
          AND (s.uninstalled IS NULL OR s.uninstalled = 0)
          AND f.fcmtoken IS NOT NULL
          AND f.fcmtoken <> ''
          AND f.fcmtoken <> 'INITIAL_REG'
          AND (f.last_ping_time IS NULL OR f.last_ping_time < NOW() - INTERVAL 15 SECOND)
        ORDER BY d.last_seen DESC
        LIMIT 1
    ");

    if ($offlineCheckRes && $offlineCheck = $offlineCheckRes->fetch_assoc()) {
        $checkDevId = $offlineCheck['device_id'];
        $checkToken = $offlineCheck['fcmtoken'];

        // Send silent ping
        $fcmRes = sendFirebaseNotification($checkToken, 'ping_now');
        $httpCode = $fcmRes['http_code'] ?? 0;
        $respStr = json_encode($fcmRes);

        // Check if app is uninstalled (HTTP 404, UNREGISTERED, NOT_FOUND)
        if ($httpCode === 404 || stripos($respStr, 'UNREGISTERED') !== false || stripos($respStr, 'NOT_FOUND') !== false) {
            $stmtU = $conn->prepare("
                INSERT INTO device_status (device_id, uninstalled, updated_at)
                VALUES (?, 1, NOW())
                ON DUPLICATE KEY UPDATE uninstalled = 1, updated_at = NOW()
            ");
            if ($stmtU) {
                $stmtU->bind_param("s", $checkDevId);
                $stmtU->execute();
                $stmtU->close();
            }
        } else {
            // Update last_ping_time so we don't spam Google FCM
            $stmtP = $conn->prepare("UPDATE device_fcm SET last_ping_time = NOW() WHERE device_id = ?");
            if ($stmtP) {
                $stmtP->bind_param("s", $checkDevId);
                $stmtP->execute();
                $stmtP->close();
            }
        }
    }
}
exit;
