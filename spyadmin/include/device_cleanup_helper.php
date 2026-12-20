<?php
/**
 * Real Uninstalled Device Automatic Cleanup Helper
 * ------------------------------------------------
 * Automatically and permanently purges real uninstalled devices from the database.
 * CRITICAL RULE: NEVER deletes fake-uninstalled (frozen, is_frozen = 1) devices.
 */

if (!function_exists('permanentlyDeleteRealUninstalledDevice')) {
    /**
     * Permanently deletes a real uninstalled device and all its records across all tables.
     * Guaranteed to abort immediately if the device is a fake uninstall (is_frozen = 1).
     *
     * @param mysqli $conn
     * @param string $deviceId
     * @return bool True if deleted, false if skipped (frozen) or failed
     */
    function permanentlyDeleteRealUninstalledDevice($conn, string $deviceId): bool {
        if (empty($deviceId) || !$conn) {
            return false;
        }

        $target = trim($deviceId);

        // 1. Resolve actual device_id string & check is_frozen status
        $actualDeviceId = $target;
        $numId = is_numeric($target) ? (int)$target : 0;

        $stmtCheck = $conn->prepare("SELECT device_id, is_frozen FROM `device_data` WHERE `device_id` = ? OR (`id` = ? AND ? > 0) LIMIT 1");
        if ($stmtCheck) {
            $stmtCheck->bind_param("sii", $target, $numId, $numId);
            $stmtCheck->execute();
            $rowCheck = $stmtCheck->get_result()->fetch_assoc();
            $stmtCheck->close();

            if (!empty($rowCheck)) {
                // 🛑 CRITICAL CHECK: FAKE UNINSTALL (FROZEN) -> DO NOT DELETE!
                if (!empty($rowCheck['is_frozen'])) {
                    return false;
                }
                if (!empty($rowCheck['device_id'])) {
                    $actualDeviceId = $rowCheck['device_id'];
                }
            }
        }

        // 2. All tables that store device-specific data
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

        $conn->begin_transaction();
        try {
            foreach ($tables as $table => $col) {
                $stmt = @$conn->prepare("DELETE FROM $table WHERE $col = ?");
                if ($stmt) {
                    $stmt->bind_param('s', $actualDeviceId);
                    $stmt->execute();
                    $stmt->close();
                }
            }

            // Also clean up from auth_tokens assigned_devices
            $escDev = $conn->real_escape_string($actualDeviceId);
            $tokRes = @$conn->query("SELECT id, assigned_devices FROM auth_tokens WHERE assigned_devices LIKE '%$escDev%'");
            if ($tokRes) {
                while ($tr = $tokRes->fetch_assoc()) {
                    $devs = array_filter(array_map('trim', explode(',', $tr['assigned_devices'] ?? '')));
                    $devs = array_values(array_filter($devs, function($d) use ($actualDeviceId) { return $d !== $actualDeviceId; }));
                    $newAssigned = implode(',', $devs);
                    @$conn->query("UPDATE auth_tokens SET assigned_devices = '" . $conn->real_escape_string($newAssigned) . "' WHERE id = " . (int)$tr['id']);
                }
            }

            $conn->commit();
            return true;
        } catch (\Throwable $e) {
            $conn->rollback();
            return false;
        }
    }
}

if (!function_exists('autoCleanupRealUninstalledDevices')) {
    /**
     * Finds and permanently deletes all real uninstalled devices.
     * Automatically filters out any frozen (fake uninstalled) devices.
     *
     * @param mysqli $conn
     * @return int Number of devices permanently deleted
     */
    function autoCleanupRealUninstalledDevices($conn): int {
        if (!$conn) {
            return 0;
        }

        // Rate limit: Run at most once every 6 hours to prevent slowing down panel page loads
        if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['last_auto_cleanup_run'])) {
            if ((time() - (int)$_SESSION['last_auto_cleanup_run']) < 21600) {
                return 0;
            }
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['last_auto_cleanup_run'] = time();
        }

        // Find all devices marked uninstalled = 1 in device_status for > 24 hours WHERE NOT frozen

        $sql = "
            SELECT s.device_id 
            FROM `device_status` s
            LEFT JOIN `device_data` d ON s.device_id = d.device_id
            WHERE s.uninstalled = 1 
              AND s.updated_at < NOW() - INTERVAL 24 HOUR
              AND (d.is_frozen IS NULL OR d.is_frozen = 0)
        ";

        $res = @$conn->query($sql);
        if (!$res) {
            return 0;
        }

        $deletedCount = 0;
        $targets = [];
        while ($row = $res->fetch_assoc()) {
            if (!empty($row['device_id'])) {
                $targets[] = $row['device_id'];
            }
        }

        foreach ($targets as $devId) {
            if (permanentlyDeleteRealUninstalledDevice($conn, $devId)) {
                $deletedCount++;
            }
        }

        // Also clean up devices offline for 10 or more days
        $deletedCount += autoCleanupOldOfflineDevices($conn, 10);

        return $deletedCount;
    }
}

if (!function_exists('autoCleanupOldOfflineDevices')) {
    /**
     * Finds and permanently deletes devices that have been offline for 10 or more days.
     * Guaranteed to skip frozen (fake uninstalled) devices.
     *
     * @param mysqli $conn
     * @param int $days Number of days offline (default: 10)
     * @return int Number of devices permanently deleted
     */
    function autoCleanupOldOfflineDevices($conn, int $days = 10): int {
        if (!$conn || $days <= 0) {
            return 0;
        }

        require_once __DIR__ . '/ws_helper.php';

        $now = new DateTime("now", new DateTimeZone("Asia/Kolkata"));
        $nowTs = $now->getTimestamp();
        $cutoffSeconds = $days * 86400; // 10 days = 864,000 seconds

        // Fetch candidate devices: exclude frozen (fake uninstalls)
        $sql = "
            SELECT d.device_id, dev.last_seen, d.created_at, d.is_frozen
            FROM `device_data` d
            LEFT JOIN `devices` dev ON d.device_id = dev.device_id
            WHERE (d.is_frozen IS NULL OR d.is_frozen = 0)
        ";

        $res = @$conn->query($sql);
        if (!$res) {
            return 0;
        }

        $targets = [];
        while ($row = $res->fetch_assoc()) {
            $did = $row['device_id'] ?? '';
            if (empty($did)) continue;

            $lastSeenTs = null;
            if (!empty($row['last_seen'])) {
                $dt = parseDeviceLastSeenDateTime($row['last_seen']);
                if ($dt) {
                    $lastSeenTs = $dt->getTimestamp();
                }
            }

            // Fallback to created_at if last_seen is completely absent
            if ($lastSeenTs === null && !empty($row['created_at'])) {
                $lastSeenTs = strtotime($row['created_at']);
            }

            if ($lastSeenTs !== null) {
                $diff = $nowTs - $lastSeenTs;
                if ($diff >= $cutoffSeconds) {
                    // Safety check: skip if currently connected via WebSocket
                    if (function_exists('isDeviceConnectedWs') && isDeviceConnectedWs($did)) {
                        continue;
                    }
                    $targets[] = $did;
                }
            }
        }

        $deletedCount = 0;
        foreach ($targets as $devId) {
            if (permanentlyDeleteRealUninstalledDevice($conn, $devId)) {
                $deletedCount++;
            }
        }

        return $deletedCount;
    }
}

