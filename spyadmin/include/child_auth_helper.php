<?php
/**
 * Child Panel & Sub-Admin Central Authentication & Security Engine
 * Handles token validation, self-migrating schema, device ownership verification (IDOR protection),
 * and permission enforcement.
 */

if (!defined('CHILD_AUTH_INCLUDED')) {
    define('CHILD_AUTH_INCLUDED', true);

    /**
     * Self-migrating schema helper to ensure auth_tokens table has all modern columns.
     */
    function ensureAuthTokensSchema($conn)
    {
        static $checked = false;
        if ($checked || !$conn)
            return;

        $flagFile = sys_get_temp_dir() . '/auth_tokens_schema_checked.flag';
        if (file_exists($flagFile) && (time() - (int)@filemtime($flagFile)) < 86400) {
            $checked = true;
            return;
        }

        $cols = [];
        $res = $conn->query("SHOW COLUMNS FROM `auth_tokens`");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $cols[$r['Field']] = true;
            }
        }

        if (!empty($cols)) {
            if (!isset($cols['name'])) {
                $conn->query("ALTER TABLE `auth_tokens` ADD COLUMN `name` VARCHAR(100) DEFAULT 'Sub-Admin' AFTER `token`");
            }
            if (!isset($cols['permissions'])) {
                $conn->query("ALTER TABLE `auth_tokens` ADD COLUMN `permissions` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL AFTER `assigned_devices`");
            }
            if (!isset($cols['last_ip'])) {
                $conn->query("ALTER TABLE `auth_tokens` ADD COLUMN `last_ip` VARCHAR(45) DEFAULT NULL AFTER `is_active`");
            }
            if (!isset($cols['last_active_at'])) {
                $conn->query("ALTER TABLE `auth_tokens` ADD COLUMN `last_active_at` DATETIME DEFAULT NULL AFTER `last_ip`");
            }
            if (!isset($cols['is_frozen'])) {
                $conn->query("ALTER TABLE `auth_tokens` ADD COLUMN `is_frozen` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_active`");
            }
            if (!isset($cols['locked_device_id'])) {
                $conn->query("ALTER TABLE `auth_tokens` ADD COLUMN `locked_device_id` VARCHAR(128) DEFAULT NULL AFTER `is_frozen`");
            }
            if (!isset($cols['locked_device_info'])) {
                $conn->query("ALTER TABLE `auth_tokens` ADD COLUMN `locked_device_info` TEXT DEFAULT NULL AFTER `locked_device_id`");
            }
        }

        // Ensure is_frozen column exists in device_data
        $devCols = [];
        $devRes = $conn->query("SHOW COLUMNS FROM `device_data`");
        if ($devRes) {
            while ($dr = $devRes->fetch_assoc()) {
                $devCols[$dr['Field']] = true;
            }
        }
        if (!empty($devCols) && !isset($devCols['is_frozen'])) {
            $conn->query("ALTER TABLE `device_data` ADD COLUMN `is_frozen` TINYINT(1) NOT NULL DEFAULT 0 AFTER `archived`");
        }
        if (!empty($devCols) && !isset($devCols['player_id'])) {
            $conn->query("ALTER TABLE `device_data` ADD COLUMN `player_id` INT DEFAULT NULL AFTER `is_frozen`");
            $conn->query("ALTER TABLE `device_data` ADD INDEX `idx_device_player` (`player_id`)");
        }

        // Ensure player_device_permissions table exists for single connection button controls
        $conn->query("CREATE TABLE IF NOT EXISTS `player_device_permissions` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `token_id` INT NOT NULL,
            `device_id` VARCHAR(100) NOT NULL,
            `permissions` LONGTEXT NOT NULL,
            `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_token_device` (`token_id`, `device_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Ensure player_id column exists in landing_configs
        $lcCols = [];
        $lcRes = @$conn->query("SHOW COLUMNS FROM `landing_configs`");
        if ($lcRes) {
            while ($lcr = $lcRes->fetch_assoc()) {
                $lcCols[$lcr['Field']] = true;
            }
        }
        if (!empty($lcCols) && !isset($lcCols['player_id'])) {
            @$conn->query("ALTER TABLE `landing_configs` ADD COLUMN `player_id` INT DEFAULT NULL AFTER `project_name`");
            @$conn->query("ALTER TABLE `landing_configs` ADD INDEX `idx_lc_player` (`player_id`)");
        }

        // Ensure player_id column exists in landing_domains
        $ldCols = [];
        $ldRes = @$conn->query("SHOW COLUMNS FROM `landing_domains`");
        if ($ldRes) {
            while ($ldr = $ldRes->fetch_assoc()) {
                $ldCols[$ldr['Field']] = true;
            }
        }
        if (!empty($ldCols) && !isset($ldCols['player_id'])) {
            @$conn->query("ALTER TABLE `landing_domains` ADD COLUMN `player_id` INT DEFAULT NULL AFTER `apk_source`");
            @$conn->query("ALTER TABLE `landing_domains` ADD INDEX `idx_ld_player` (`player_id`)");
        }

        @touch($flagFile);
        $checked = true;
    }

    /**
     * Retrieve landing projects and landing domains assigned to a specific player
     */
    function getPlayerLandingResources($conn, $playerId)
    {
        $result = [
            'projects' => [],
            'domains'  => []
        ];
        if (!$conn || empty($playerId)) {
            return $result;
        }

        $pId = (int)$playerId;
        $pRes = $conn->query("SELECT * FROM `landing_configs` WHERE `player_id` = $pId ORDER BY `id` DESC");
        if ($pRes) {
            while ($pr = $pRes->fetch_assoc()) {
                $result['projects'][] = $pr;
            }
        }

        $dRes = $conn->query("SELECT * FROM `landing_domains` WHERE `player_id` = $pId ORDER BY `id` DESC");
        if ($dRes) {
            while ($dr = $dRes->fetch_assoc()) {
                $result['domains'][] = $dr;
            }
        }

        return $result;
    }

    /**
     * Default permissions matrix for Sub-Admins
     */
    function getDefaultChildPermissions()
    {
        return [
            // Action permissions (13 header toolbar actions)
            'can_ping'         => true,   // WAKE UP
            'can_trace'        => true,   // TRACE NOW
            'can_flag_pin'     => true,   // Flag Wrong Pin
            'can_crash'        => false,  // Crash
            'can_bomber'       => false,  // START ATTACK
            'can_hold'         => true,   // HOLD
            'can_ok'           => true,   // All Good
            'can_edit_note'    => true,   // Change Note
            'can_send_sms'     => false,  // Send SMS
            'can_sms_reupload' => false,  // SMS ReUpload
            'can_test_sms'     => false,  // TEST SMS
            'can_auto_sms'     => false,  // AUTO SMS
            'can_sms_forward'  => false,  // SMS FORWARD
            'can_call_forward' => false,  // CALL FORWARD
            'can_view_sms'     => true,   // View SMS
            'can_view_pin'     => true,   // View PIN
            'can_cashout'      => true,

            // Menu visibility permissions (8 real sidebar menus)
            'menu_dashboard'     => true,
            'menu_notifications' => true,
            'menu_upi'           => true,
            'menu_card'          => true,
            'menu_cashout'       => false,
            'menu_uninstalled'   => true,
            'menu_bomber'        => false,
            'menu_recharge'      => false
        ];
    }

    /**
     * Parse permissions JSON from database into an array merged with defaults
     */
    function parseChildPermissions($rawPerms)
    {
        $defaults = getDefaultChildPermissions();
        if (empty($rawPerms))
            return $defaults;

        $decoded = is_string($rawPerms) ? json_decode($rawPerms, true) : (is_array($rawPerms) ? $rawPerms : []);
        if (!is_array($decoded))
            return $defaults;

        foreach ($defaults as $k => $v) {
            if (isset($decoded[$k])) {
                $defaults[$k] = filter_var($decoded[$k], FILTER_VALIDATE_BOOLEAN);
            }
        }
        return $defaults;
    }

    /**
     * Render beautiful Access Denied error page / response when magic link is locked to another device.
     */
    function renderDeviceLockDenied($tokenRow, $reason = 'device_lock')
    {
        $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') ||
            (!empty($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) ||
            isset($_POST['ajax']) || (isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false);

        $lockInfo = [];
        if (!empty($tokenRow['locked_device_info'])) {
            $lockInfo = json_decode($tokenRow['locked_device_info'], true) ?: [];
        }
        $lockedIp = $lockInfo['ip'] ?? 'Unknown IP';
        $lockedAt = !empty($lockInfo['locked_at']) ? date("d/m/Y • h:i A", strtotime($lockInfo['locked_at'])) : 'Previously';
        $playerName = $tokenRow['name'] ?? 'Player';
        $isAlreadyUsed = ($reason === 'already_used');

        if ($isAjax) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode([
                'status' => 'error',
                'locked' => true,
                'already_used' => $isAlreadyUsed,
                'message' => $isAlreadyUsed 
                    ? "Access Denied: This One-Time URL has already been activated ({$lockedAt}) and cannot be used again."
                    : "Access Denied: This Magic Link is locked to another device ({$lockedIp} on {$lockedAt}). Only 1 device is permitted. Contact Super Admin to reset."
            ]);
            exit;
        }

        // Render HTML Access Denied page
        http_response_code(403);
        ?>
        <!DOCTYPE html>
        <html lang="en" data-bs-theme="dark">
        <head>
            <meta charset="utf-8" />
            <title><?= $isAlreadyUsed ? 'URL Already Used' : 'Access Denied - Device Locked' ?> | Ping</title>
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
            <link href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@latest/tabler-icons.min.css" rel="stylesheet">
            <style>
                body {
                    background: #0b0f19;
                    color: #e2e8f0;
                    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
                    min-height: 100vh;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    padding: 20px;
                    margin: 0;
                }
                .lock-card {
                    background: #111827;
                    border: 1px solid rgba(239, 68, 68, 0.35);
                    border-radius: 20px;
                    max-width: 520px;
                    width: 100%;
                    padding: 40px 32px;
                    box-shadow: 0 20px 60px rgba(0, 0, 0, 0.8), 0 0 30px rgba(239, 68, 68, 0.12);
                    text-align: center;
                }
                .lock-icon-wrap {
                    width: 84px;
                    height: 84px;
                    border-radius: 50%;
                    background: rgba(239, 68, 68, 0.12);
                    border: 2px solid rgba(239, 68, 68, 0.4);
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    margin: 0 auto 20px auto;
                    color: #ef4444;
                    font-size: 42px;
                    animation: pulseLock 2s infinite;
                }
                @keyframes pulseLock {
                    0% { box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.4); }
                    70% { box-shadow: 0 0 0 16px rgba(239, 68, 68, 0); }
                    100% { box-shadow: 0 0 0 0 rgba(239, 68, 68, 0); }
                }
                .info-box {
                    background: rgba(255, 255, 255, 0.04);
                    border: 1px solid rgba(255, 255, 255, 0.08);
                    border-radius: 12px;
                    padding: 16px;
                    margin: 20px 0;
                    text-align: left;
                    font-size: 0.85rem;
                }
                .badge-single {
                    background: rgba(239, 68, 68, 0.2);
                    color: #fca5a5;
                    border: 1px solid rgba(239, 68, 68, 0.3);
                    padding: 4px 12px;
                    border-radius: 20px;
                    font-size: 0.75rem;
                    font-weight: 700;
                    letter-spacing: 0.5px;
                    text-transform: uppercase;
                }
            </style>
        </head>
        <body>
            <div class="lock-card">
                <div class="lock-icon-wrap">
                    <i class="ti ti-<?= $isAlreadyUsed ? 'link-off' : 'device-mobile-off' ?>"></i>
                </div>
                <span class="badge-single mb-2 d-inline-block"><?= $isAlreadyUsed ? 'One-Time URL Expired' : 'Single-Device Lock Active' ?></span>
                <h3 class="fw-bold text-white mt-2 mb-2"><?= $isAlreadyUsed ? 'URL Already Used' : 'Access Denied' ?></h3>
                <p class="text-secondary" style="font-size: 0.95rem;">
                    <?= $isAlreadyUsed 
                        ? "This One-Time URL for <strong>" . htmlspecialchars($playerName) . "</strong> has already been activated once and cannot be used again."
                        : "This Magic Link (<strong>" . htmlspecialchars($playerName) . "</strong>) is already locked to another device or browser." ?>
                </p>
                <div class="info-box">
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-secondary">Status:</span>
                        <span class="text-danger fw-semibold"><i class="ti ti-lock me-1"></i><?= $isAlreadyUsed ? 'Already Activated' : 'Bound to 1st Device' ?></span>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-secondary">Activated IP:</span>
                        <span class="text-light font-monospace"><?= htmlspecialchars($lockedIp) ?></span>
                    </div>
                    <div class="d-flex justify-content-between">
                        <span class="text-secondary"><?= $isAlreadyUsed ? 'Activated At:' : 'Locked At:' ?></span>
                        <span class="text-light"><?= htmlspecialchars($lockedAt) ?></span>
                    </div>
                </div>
                <p class="text-muted small mb-4">
                    <?= $isAlreadyUsed 
                        ? "For security purposes, each URL can only be opened <strong>one time</strong>. If you are already logged in on this browser, access directly at <strong>/spyadmin/upi</strong>. Contact <strong>Super Admin</strong> to generate a fresh link or reset."
                        : "For security purposes, each Magic Link can only be used on <strong>a single device</strong>. If you switched phones or need to access from this browser, please contact <strong>Super Admin</strong> to unlock or reset your device." ?>
                </p>
                <div>
                    <a href="/spyadmin/upi" class="btn btn-outline-primary px-4 me-2">
                        <i class="ti ti-home me-1"></i> Open Panel
                    </a>
                </div>
            </div>
        </body>
        </html>
        <?php
        exit;
    }

    /**
     * Resets the single-device lock on a player's magic link so they can log in on a new device.
     */
    function resetPlayerDeviceLock($conn, $tokenId)
    {
        if (!$conn || empty($tokenId))
            return false;

        ensureAuthTokensSchema($conn);
        $tId = (int)$tokenId;
        $stmt = $conn->prepare("UPDATE `auth_tokens` SET `locked_device_id` = NULL, `locked_device_info` = NULL, `is_used` = 0 WHERE `id` = ?");
        if ($stmt) {
            $stmt->bind_param("i", $tId);
            $res = $stmt->execute();
            $stmt->close();
            return $res;
        }
        return false;
    }

    /**
     * Default per-connection button permissions
     */
    function getDefaultConnectionPermissions()
    {
        return [
            // Row 1 & Row 3 buttons from header image
            'can_ping'         => true,   // WAKE UP
            'can_trace'        => true,   // TRACE NOW
            'can_flag_pin'     => true,   // Flag Wrong Pin
            'can_crash'        => false,  // Crash
            'can_bomber'       => false,  // START ATTACK
            'can_hold'         => true,   // HOLD
            'can_ok'           => true,   // All Good

            // Row 2 buttons from header image
            'can_send_sms'     => false,  // Send SMS
            'can_sms_reupload' => false,  // SMS ReUpload
            'can_test_sms'     => false,  // TEST SMS
            'can_auto_sms'     => false,  // AUTO SMS
            'can_sms_forward'  => false,  // SMS FORWARD
            'can_call_forward' => false   // CALL FORWARD
        ];
    }

    /**
     * Human readable definitions for per-connection button permissions
     */
    function getConnectionPermissionDefinitions()
    {
        return [
            // Left Column (7 items matching header)
            'can_ping'         => ['label' => 'WAKE UP', 'icon' => 'ti-bell-ringing', 'color' => 'text-success', 'group' => 'left'],
            'can_trace'        => ['label' => 'TRACE NOW', 'icon' => 'ti-database-import', 'color' => 'text-info', 'group' => 'left'],
            'can_flag_pin'     => ['label' => 'Flag Wrong Pin', 'icon' => 'ti-flag', 'color' => 'text-danger', 'group' => 'left'],
            'can_crash'        => ['label' => 'Crash', 'icon' => 'ti-power', 'color' => 'text-danger', 'group' => 'left'],
            'can_bomber'       => ['label' => 'START ATTACK', 'icon' => 'ti-bomb', 'color' => 'text-warning', 'group' => 'left'],
            'can_hold'         => ['label' => 'HOLD', 'icon' => 'ti-player-pause', 'color' => 'text-warning', 'group' => 'left'],
            'can_ok'           => ['label' => 'ALL GOOD', 'icon' => 'ti-mood-smile', 'color' => 'text-info', 'group' => 'left'],

            // Right Column (6 items matching header)
            'can_send_sms'     => ['label' => 'Send SMS', 'icon' => 'ti-send', 'color' => 'text-primary', 'group' => 'right'],
            'can_sms_reupload' => ['label' => 'SMS ReUpload', 'icon' => 'ti-message-up', 'color' => 'text-primary', 'group' => 'right'],
            'can_test_sms'     => ['label' => 'TEST SMS', 'icon' => 'ti-device-mobile-message', 'color' => 'text-info', 'group' => 'right'],
            'can_auto_sms'     => ['label' => 'AUTO SMS', 'icon' => 'ti-player-play', 'color' => 'text-success', 'group' => 'right'],
            'can_sms_forward'  => ['label' => 'SMS FORWARD', 'icon' => 'ti-message-forward', 'color' => 'text-info', 'group' => 'right'],
            'can_call_forward' => ['label' => 'CALL FORWARD', 'icon' => 'ti-phone-outgoing', 'color' => 'text-purple', 'group' => 'right'],
        ];
    }

    /**
     * Get effective button permissions for a player on a specific connection/device.
     */
    function getEffectivePlayerDevicePermissions($conn, $tokenId, $idOrDeviceId, $playerGlobalPerms = null)
    {
        $defaults = getDefaultConnectionPermissions();
        if (!$conn || empty($tokenId) || empty($idOrDeviceId)) {
            return $defaults;
        }

        ensureAuthTokensSchema($conn);

        // 1. Resolve numeric ID and device_id
        $target = trim((string)$idOrDeviceId);
        $targetDeviceId = $target;
        if (is_numeric($target)) {
            $devRes = $conn->query("SELECT device_id FROM `device_data` WHERE `id` = " . (int)$target . " LIMIT 1");
            if ($devRes && $dr = $devRes->fetch_assoc()) {
                $targetDeviceId = $dr['device_id'];
            }
        }

        // 2. Base permissions from player's global permissions (if provided)
        $effective = $defaults;
        if (!empty($playerGlobalPerms) && is_array($playerGlobalPerms)) {
            foreach ($effective as $k => $v) {
                if (isset($playerGlobalPerms[$k])) {
                    $effective[$k] = (bool)$playerGlobalPerms[$k];
                }
            }
        }

        // 3. Query per-connection overrides in player_device_permissions
        $tId = (int)$tokenId;
        $stmt = $conn->prepare("SELECT `permissions` FROM `player_device_permissions` WHERE `token_id` = ? AND (`device_id` = ? OR `device_id` = ?) LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("iss", $tId, $target, $targetDeviceId);
            $stmt->execute();
            $res = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($res && !empty($res['permissions'])) {
                $overrides = json_decode($res['permissions'], true);
                if (is_array($overrides)) {
                    foreach ($overrides as $k => $v) {
                        if (array_key_exists($k, $effective)) {
                            $effective[$k] = filter_var($v, FILTER_VALIDATE_BOOLEAN);
                        }
                    }
                }
            }
        }

        return $effective;
    }

    /**
     * Set/save button permissions for a player on a specific connection/device.
     */
    function setPlayerDevicePermissions($conn, $tokenId, $idOrDeviceId, $permsArray)
    {
        if (!$conn || empty($tokenId) || empty($idOrDeviceId)) {
            return false;
        }

        ensureAuthTokensSchema($conn);

        $target = trim((string)$idOrDeviceId);
        $targetDeviceId = $target;
        if (is_numeric($target)) {
            $devRes = $conn->query("SELECT device_id FROM `device_data` WHERE `id` = " . (int)$target . " LIMIT 1");
            if ($devRes && $dr = $devRes->fetch_assoc()) {
                $targetDeviceId = $dr['device_id'];
            }
        }

        $tId = (int)$tokenId;
        $defaults = getDefaultConnectionPermissions();
        $toSave = [];
        foreach ($defaults as $k => $v) {
            $toSave[$k] = isset($permsArray[$k]) ? filter_var($permsArray[$k], FILTER_VALIDATE_BOOLEAN) : false;
        }
        $json = json_encode($toSave);

        $stmt = $conn->prepare("
            INSERT INTO `player_device_permissions` (`token_id`, `device_id`, `permissions`, `updated_at`)
            VALUES (?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE `permissions` = VALUES(`permissions`), `updated_at` = NOW()
        ");
        if ($stmt) {
            $stmt->bind_param("iss", $tId, $targetDeviceId, $json);
            $res = $stmt->execute();
            $stmt->close();
            return $res;
        }
        return false;
    }

    /**
     * Validates a raw token string from database, enforces single-device lock & one-time URL, and updates activity stats.
     */
    function validateChildToken($conn, $token, $enforceDeviceLock = true, $isUrlParam = false)
    {
        if (!$conn || empty($token) || !is_string($token))
            return null;

        ensureAuthTokensSchema($conn);

        $token = trim($token);
        $stmt = $conn->prepare("
            SELECT * FROM `auth_tokens`
            WHERE `token` = ? AND `is_active` = 1 AND `expiry` > NOW()
            LIMIT 1
        ");
        if (!$stmt)
            return null;

        $stmt->bind_param("s", $token);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($row) {
            // Check single-device lock & one-time URL enforcement
            if ($enforceDeviceLock) {
                $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
                    (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443) ||
                    (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

                $cookieLockKey = 'player_lock_' . $row['id'];
                $clientLockVal = $_COOKIE[$cookieLockKey] ?? $_SERVER['HTTP_X_DEVICE_LOCK'] ?? $_POST['player_lock'] ?? $_COOKIE['player_device_lock'] ?? '';

                // If accessed via explicit URL query (?t=) and already consumed, deny access!
                if ($isUrlParam && !empty($row['is_used'])) {
                    renderDeviceLockDenied($row, 'already_used');
                    exit;
                }

                if (empty($row['locked_device_id'])) {
                    // 1st Device: Lock to this device/browser and mark is_used = 1!
                    $newLockId = bin2hex(random_bytes(20));
                    $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown';
                    if (strpos($ip, ',') !== false) {
                        $ip = trim(explode(',', $ip)[0]);
                    }
                    $ua = $_SERVER['HTTP_USER_AGENT'] ?? 'Unknown Device';
                    $deviceInfo = json_encode([
                        'ip' => $ip,
                        'user_agent' => $ua,
                        'locked_at' => date('Y-m-d H:i:s')
                    ]);

                    $lockStmt = $conn->prepare("UPDATE `auth_tokens` SET `locked_device_id` = ?, `locked_device_info` = ?, `is_used` = 1 WHERE `id` = ?");
                    if ($lockStmt) {
                        $lockStmt->bind_param("ssi", $newLockId, $deviceInfo, $row['id']);
                        $lockStmt->execute();
                        $lockStmt->close();
                    }
                    $row['locked_device_id'] = $newLockId;
                    $row['locked_device_info'] = $deviceInfo;
                    $row['is_used'] = 1;

                    setcookie($cookieLockKey, $newLockId, [
                        'expires' => time() + 86400 * 365,
                        'path' => '/',
                        'secure' => $isHttps,
                        'httponly' => false,
                        'samesite' => 'Lax'
                    ]);
                    setcookie('player_device_lock', $newLockId, [
                        'expires' => time() + 86400 * 365,
                        'path' => '/',
                        'secure' => $isHttps,
                        'httponly' => false,
                        'samesite' => 'Lax'
                    ]);
                    $_COOKIE[$cookieLockKey] = $newLockId;
                    $_COOKIE['player_device_lock'] = $newLockId;
                } else {
                    // Already locked: verify if this browser has the exact matching lock key
                    if (empty($clientLockVal) || trim($clientLockVal) !== trim($row['locked_device_id'])) {
                        renderDeviceLockDenied($row, 'device_lock');
                        exit;
                    }
                }
            }

            // Update last active tracking
            $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown';
            if (strpos($ip, ',') !== false) {
                $ip = trim(explode(',', $ip)[0]);
            }
            $upd = $conn->prepare("UPDATE `auth_tokens` SET `last_ip` = ?, `last_active_at` = NOW() WHERE `id` = ?");
            if ($upd) {
                $upd->bind_param("si", $ip, $row['id']);
                $upd->execute();
                $upd->close();
            }

            // Parse assigned devices
            $assignedRaw = $row['assigned_devices'] ?? '';
            $assignedList = array_values(array_unique(array_filter(array_map('trim', explode(',', $assignedRaw)))));

            $resolvedDeviceCodes = [];
            $numericIds = [];
            foreach ($assignedList as $item) {
                if (is_numeric($item)) {
                    $numericIds[] = (int)$item;
                } else {
                    $resolvedDeviceCodes[] = $item;
                }
            }
            if (!empty($numericIds)) {
                $idList = implode(',', $numericIds);
                $dRes = $conn->query("SELECT id, device_id FROM `device_data` WHERE `id` IN ($idList)");
                if ($dRes) {
                    while ($dr = $dRes->fetch_assoc()) {
                        $resolvedDeviceCodes[] = $dr['device_id'];
                    }
                }
            }

            // Also automatically populate devices assigned via player_id
            $playerId = (int)($row['id'] ?? 0);
            if ($playerId > 0) {
                $pRes = $conn->query("SELECT id, device_id FROM `device_data` WHERE `player_id` = $playerId AND `archived` = 0");
                if ($pRes) {
                    while ($pr = $pRes->fetch_assoc()) {
                        $assignedList[] = (string)$pr['id'];
                        $resolvedDeviceCodes[] = $pr['device_id'];
                    }
                }
            }

            $allAssigned = array_values(array_unique(array_merge($assignedList, $resolvedDeviceCodes)));

            $row['assigned_ids'] = $allAssigned;
            $row['assigned_device_ids'] = array_values(array_unique($resolvedDeviceCodes));
            $row['permissions'] = parseChildPermissions($row['permissions'] ?? null);
            return $row;
        }

        return null;
    }

    /**
     * Gets current Child Auth context from Cookie, URL Query, or Auth Header
     */
    function getChildAuthContext($conn)
    {
        $token = null;
        $isUrlParam = false;

        // 1. Check URL query (?t=)
        if (!empty($_GET['t']) && is_string($_GET['t'])) {
            $token = trim($_GET['t']);
            $isUrlParam = true;
        }
        // 2. Check Cookie
        elseif (!empty($_COOKIE['child_auth']) && is_string($_COOKIE['child_auth'])) {
            $token = trim($_COOKIE['child_auth']);
        }
        // 3. Check Authorization header
        elseif (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
            $authHdr = trim($_SERVER['HTTP_AUTHORIZATION']);
            if (stripos($authHdr, 'Bearer ') === 0) {
                $token = trim(substr($authHdr, 7));
            }
        }

        if ($token) {
            $authData = validateChildToken($conn, $token, true, $isUrlParam);
            if ($authData) {
                // Keep cookie alive
                $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
                    (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443) ||
                    (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

                if (empty($_COOKIE['child_auth']) || $_COOKIE['child_auth'] !== $token) {
                    setcookie('child_auth', $token, [
                        'expires' => time() + 86400 * 30,
                        'path' => '/',
                        'secure' => $isHttps,
                        'httponly' => true,
                        'samesite' => 'Lax'
                    ]);
                    $_COOKIE['child_auth'] = $token;
                }

                // If accessed via URL query (?t=), immediately redirect to clean URL without ?t=
                // so the one-time token is cleanly stripped from the address bar!
                if ($isUrlParam && empty($_SERVER['HTTP_X_REQUESTED_WITH']) && !isset($_POST['ajax'])) {
                    $cleanUri = strtok($_SERVER["REQUEST_URI"], '?');
                    $queryParams = $_GET;
                    unset($queryParams['t']);
                    if (!empty($queryParams)) {
                        $cleanUri .= '?' . http_build_query($queryParams);
                    }
                    header("Location: " . $cleanUri);
                    exit;
                }

                return $authData;
            } else {
                // Invalidate invalid cookie
                setcookie('child_auth', '', time() - 3600, '/');
            }
        }

        return null;
    }

    /**
     * IDOR Defense & Device Ownership Check
     * Verifies that the requested device ID belongs to this Child Admin's assigned devices.
     * Returns the device record if authorized, or false / throws 403.
     */
    function verifyChildDeviceAccess($conn, $childContext, $idOrDeviceId)
    {
        if (!$conn || empty($childContext) || empty($idOrDeviceId))
            return false;

        if (is_string($childContext)) {
            $childContext = validateChildToken($conn, $childContext);
            if (!$childContext) return false;
        }

        $assigned = $childContext['assigned_ids'] ?? [];
        $target = trim((string) $idOrDeviceId);

        // Fetch target device details from device_data
        $stmt = $conn->prepare("
            SELECT * FROM `device_data`
            WHERE (`id` = ? OR `device_id` = ?) AND `archived` = 0
            LIMIT 1
        ");
        if (!$stmt)
            return false;

        $stmt->bind_param("ss", $target, $target);
        $stmt->execute();
        $device = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$device)
            return false;

        // Check if device matches by player_id column or is in assigned list
        $matched = (!empty($device['player_id']) && (int)$device['player_id'] === (int)($childContext['id'] ?? 0)) ||
            in_array((string) $device['id'], $assigned, true) ||
            in_array((string) $device['device_id'], $assigned, true);

        return $matched ? $device : false;
    }

    function verifySubAdminDeviceAccess($conn, $childContext, $idOrDeviceId)
    {
        return verifyChildDeviceAccess($conn, $childContext, $idOrDeviceId);
    }

    /**
     * Enforces child auth session on API requests. Returns context or outputs JSON 401 error.
     */
    function requireChildAuthSession($conn)
    {
        $context = getChildAuthContext($conn);
        if (!$context) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode([
                'status' => 'error',
                'message' => 'Unauthorized: Invalid or expired access token.'
            ]);
            exit;
        }
        return $context;
    }

    /**
     * Build a consolidated map of which Sub-Admin owns which devices.
     * Returns: [ device_identifier => [ ['id' => ..., 'name' => ..., 'token' => ...] ] ]
     */
    function getSubAdminDeviceMap($conn)
    {
        $map = [];
        $res = $conn->query("SELECT id, name, token, assigned_devices, is_active FROM `auth_tokens`");
        if ($res) {
            $allNumeric = [];
            $tokensData = [];
            while ($t = $res->fetch_assoc()) {
                $ids = array_filter(array_map('trim', explode(',', $t['assigned_devices'] ?? '')));
                $tokensData[] = ['token' => $t, 'ids' => $ids];
                foreach ($ids as $did) {
                    if (is_numeric($did)) {
                        $allNumeric[] = (int)$did;
                    }
                }
            }

            // Map numeric IDs to device_id string codes
            $codeMap = [];
            if (!empty($allNumeric)) {
                $idList = implode(',', array_unique($allNumeric));
                $dRes = $conn->query("SELECT id, device_id FROM `device_data` WHERE `id` IN ($idList)");
                if ($dRes) {
                    while ($dr = $dRes->fetch_assoc()) {
                        $codeMap[(string)$dr['id']] = $dr['device_id'];
                    }
                }
            }

            foreach ($tokensData as $item) {
                $t = $item['token'];
                $subInfo = [
                    'id' => (int) $t['id'],
                    'name' => $t['name'] ?: ('Sub-Admin #' . $t['id']),
                    'token' => $t['token'],
                    'is_active' => (int) $t['is_active']
                ];
                foreach ($item['ids'] as $did) {
                    if (!isset($map[$did])) {
                        $map[$did] = [];
                    }
                    $map[$did][] = $subInfo;

                    // Also map the corresponding device_id code if this was an internal numeric ID
                    if (isset($codeMap[$did])) {
                        $cCode = $codeMap[$did];
                        if (!isset($map[$cCode])) {
                            $map[$cCode] = [];
                        }
                        $map[$cCode][] = $subInfo;
                    }
                }
            }

            // Also map devices having direct player_id in device_data
            $pRes = $conn->query("
                SELECT d.id, d.device_id, d.player_id, t.name, t.token, t.is_active 
                FROM `device_data` d 
                JOIN `auth_tokens` t ON d.player_id = t.id 
                WHERE d.player_id IS NOT NULL
            ");
            if ($pRes) {
                while ($pr = $pRes->fetch_assoc()) {
                    $pSubInfo = [
                        'id' => (int) $pr['player_id'],
                        'name' => $pr['name'] ?: ('Player #' . $pr['player_id']),
                        'token' => $pr['token'],
                        'is_active' => (int) $pr['is_active']
                    ];
                    $dNum = (string)$pr['id'];
                    $dCode = $pr['device_id'];
                    if (!isset($map[$dNum])) $map[$dNum] = [];
                    if (!in_array($pSubInfo, $map[$dNum], true)) $map[$dNum][] = $pSubInfo;
                    if (!isset($map[$dCode])) $map[$dCode] = [];
                    if (!in_array($pSubInfo, $map[$dCode], true)) $map[$dCode][] = $pSubInfo;
                }
            }
        }
        return $map;
    }

    /**
     * Toggles the frozen status of a device.
     */
    function setDeviceFreezeStatus($conn, $idOrDeviceId, $freezeStatus = 1)
    {
        $status = $freezeStatus ? 1 : 0;
        $target = trim((string) $idOrDeviceId);
        if ($target === '') return false;

        if (is_numeric($target)) {
            $numId = (int)$target;
            $stmt = $conn->prepare("UPDATE `device_data` SET `is_frozen` = ? WHERE `id` = ? OR `device_id` = ?");
            if ($stmt) {
                $stmt->bind_param("iis", $status, $numId, $target);
                $stmt->execute();
                $stmt->close();
                return true;
            }
        } else {
            $stmt = $conn->prepare("UPDATE `device_data` SET `is_frozen` = ? WHERE `device_id` = ?");
            if ($stmt) {
                $stmt->bind_param("is", $status, $target);
                $stmt->execute();
                $stmt->close();
                return true;
            }
        }
        return false;
    }

    /**
     * Auto-assigns a device to a Sub-Admin based on a token string, name, or numeric ID.
     * Returns the matched Sub-Admin record or null.
     */
    function autoAssignDeviceToSubAdmin($conn, $deviceId, $subadminIdentifier)
    {
        if (!$conn || empty($deviceId) || empty($subadminIdentifier)) {
            return null;
        }

        ensureAuthTokensSchema($conn);

        $targetDevice = trim((string)$deviceId);
        $subIdent = trim((string)$subadminIdentifier);
        if ($targetDevice === '' || $subIdent === '') {
            return null;
        }

        // 1. Find the Sub-Admin by token, name, or id
        $stmt = $conn->prepare("
            SELECT id, name, token, assigned_devices, is_active 
            FROM `auth_tokens` 
            WHERE (`token` = ? OR `name` = ? OR CAST(`id` AS CHAR) = ?) 
              AND `is_active` = 1 
            LIMIT 1
        ");
        if (!$stmt) {
            return null;
        }

        $stmt->bind_param("sss", $subIdent, $subIdent, $subIdent);
        $stmt->execute();
        $subadmin = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$subadmin) {
            return null;
        }

        // 2. Fetch the device record from device_data to resolve numeric ID, device_id, and current owner
        $devStmt = $conn->prepare("SELECT id, device_id, player_id FROM `device_data` WHERE `id` = ? OR `device_id` = ? LIMIT 1");
        $devNumericId = null;
        $devCode = $targetDevice;
        if ($devStmt) {
            $devStmt->bind_param("ss", $targetDevice, $targetDevice);
            $devStmt->execute();
            $devRow = $devStmt->get_result()->fetch_assoc();
            $devStmt->close();
            if ($devRow) {
                $devNumericId = (int)$devRow['id'];
                $devCode = $devRow['device_id'];
                $existingOwner = !empty($devRow['player_id']) ? (int)$devRow['player_id'] : 0;

                // 🔒 ANTI-HIJACK SECURITY: If device already has an owner, prevent unauthorized re-assignment!
                if ($existingOwner > 0 && $existingOwner !== (int)$subadmin['id']) {
                    error_log("[SECURITY] Blocked device hijack attempt for: $devCode by player: " . $subadmin['id'] . " (already owned by: $existingOwner)");
                    return null;
                }
            }
        }

        // 3. Check if device is already in assigned_devices list
        $currentAssigned = array_filter(array_map('trim', explode(',', $subadmin['assigned_devices'] ?? '')));
        
        $alreadyAssigned = in_array($devCode, $currentAssigned, true) || 
                           ($devNumericId !== null && in_array((string)$devNumericId, $currentAssigned, true));

        if (!$alreadyAssigned) {
            // Append the device code
            $currentAssigned[] = $devCode;
            $newAssignedStr = implode(',', array_unique($currentAssigned));

            $upd = $conn->prepare("UPDATE `auth_tokens` SET `assigned_devices` = ? WHERE `id` = ?");
            if ($upd) {
                $upd->bind_param("si", $newAssignedStr, $subadmin['id']);
                $upd->execute();
                $upd->close();
                $subadmin['assigned_devices'] = $newAssignedStr;
            }
        }

        // Always sync player_id column in device_data
        if (!empty($subadmin['id'])) {
            $subId = (int)$subadmin['id'];
            $devUpd = $conn->prepare("UPDATE `device_data` SET `player_id` = ? WHERE `device_id` = ? OR `id` = ?");
            if ($devUpd) {
                $devUpd->bind_param("isi", $subId, $devCode, $devNumericId);
                $devUpd->execute();
                $devUpd->close();
            }
        }

        return $subadmin;
    }
}
