<?php
require_once 'include/db.php';
require_once 'include/session_check.php';
require_once 'include/child_auth_helper.php';

requireSuperAdminSession($conn);

ensureAuthTokensSchema($conn);

$curProto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? 80) == 443 ? 'https' : 'http';
if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
  $curProto = $_SERVER['HTTP_X_FORWARDED_PROTO'];
}
$curHost = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? 'localhost';
$baseUrl = $curProto . '://' . $curHost;

// Pull and clear flash messages from session to support Post-Redirect-Get (prevents "Confirm Form Resubmission" on refresh)
$success = $_SESSION['flash_success'] ?? null;
$error = $_SESSION['flash_error'] ?? null;
$createdTokenUrl = $_SESSION['flash_created_url'] ?? null;
$createdName = $_SESSION['flash_created_name'] ?? null;
unset($_SESSION['flash_success'], $_SESSION['flash_error'], $_SESSION['flash_created_url'], $_SESSION['flash_created_name']);

$isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || isset($_POST['ajax']);

/* ============================================================
   PROCESS: GENERATE NEW TEAM MEMBER TOKEN
============================================================ */
if (isset($_POST['add_token'])) {
  $name = trim($_POST['name'] ?? 'Player');
  if (empty($name)) $name = 'Player';

  $devices = ''; // Devices connect automatically via APK
  $days = intval($_POST['validity_days'] ?? 30);
  if ($days <= 0) $days = 3650; // Lifetime (10 years)

  // Parse permissions
  $permissions = [
    // Action permissions (13 header toolbar actions)
    'can_ping'         => isset($_POST['perm_ping']),
    'can_trace'        => isset($_POST['perm_trace']),
    'can_flag_pin'     => isset($_POST['perm_flag_pin']),
    'can_crash'        => isset($_POST['perm_crash']),
    'can_bomber'       => isset($_POST['perm_bomber']),
    'can_hold'         => isset($_POST['perm_hold']),
    'can_ok'           => isset($_POST['perm_ok']),
    'can_send_sms'     => isset($_POST['perm_send_sms']),
    'can_sms_reupload' => isset($_POST['perm_sms_reupload']),
    'can_test_sms'     => isset($_POST['perm_test_sms']),
    'can_auto_sms'     => isset($_POST['perm_auto_sms']),
    'can_sms_forward'  => isset($_POST['perm_sms_forward']),
    'can_call_forward' => isset($_POST['perm_call_forward']),

    // Menu visibility permissions (8 real sidebar menus)
    'menu_dashboard'     => isset($_POST['menu_dashboard']),
    'menu_notifications' => isset($_POST['menu_notifications']),
    'menu_upi'           => isset($_POST['menu_upi']),
    'menu_card'          => isset($_POST['menu_card']),
    'menu_cashout'       => isset($_POST['menu_cashout']),
    'menu_uninstalled'   => isset($_POST['menu_uninstalled']),
    'menu_bomber'        => isset($_POST['menu_bomber']),
    'menu_recharge'      => isset($_POST['menu_recharge']),
  ];
  $permsJson = json_encode($permissions);

  $expiry = date("Y-m-d H:i:s", time() + ($days * 86400));
  $issued_at = date("Y-m-d H:i:s");
  $token = bin2hex(random_bytes(16));

  $stmt = $conn->prepare("
        INSERT INTO auth_tokens (token, name, assigned_devices, permissions, expiry, issued_at, is_used, is_active)
        VALUES (?, ?, ?, ?, ?, ?, 0, 1)
    ");
  if ($stmt) {
    $stmt->bind_param("ssssss", $token, $name, $devices, $permsJson, $expiry, $issued_at);
    $stmt->execute();
    $newId = $conn->insert_id;
    $stmt->close();

    $magicUrl = $baseUrl . "/spyadmin/upi?t=" . $token;

    if ($isAjax) {
      header('Content-Type: application/json');
      echo json_encode([
        'status' => 'success',
        'message' => "Player '{$name}' created successfully!",
        'magic_url' => $magicUrl,
        'name' => $name,
        'player' => [
          'id' => $newId,
          'token' => $token,
          'name' => $name,
          'assigned_devices' => $devices,
          'permissions' => $permsJson,
          'parsed_perms' => $permissions,
          'expiry' => $expiry,
          'issued_at' => $issued_at,
          'is_active' => 1,
          'is_frozen' => 0,
          'locked_device_id' => null,
          'locked_device_info' => null,
          'last_active_at' => null
        ]
      ]);
      exit;
    }

    $_SESSION['flash_created_url'] = $magicUrl;
    $_SESSION['flash_created_name'] = $name;
    $_SESSION['flash_success'] = "Player '{$name}' created successfully!";
  } else {
    if ($isAjax) {
      header('Content-Type: application/json');
      echo json_encode(['status' => 'error', 'message' => "Failed to create player: " . $conn->error]);
      exit;
    }
    $_SESSION['flash_error'] = "Failed to create token: " . $conn->error;
  }

  // Fallback: Redirect to GET to prevent form resubmission dialog on reload
  session_write_close();
  header("Location: " . $baseUrl . "/spyadmin/players");
  exit;
}

/* ============================================================
   PROCESS: RESET DEVICE LOCK (SINGLE-DEVICE LOCK OPTION A)
============================================================ */
if (isset($_POST['reset_device_lock']) || (isset($_POST['action']) && $_POST['action'] === 'reset_device_lock')) {
  $id = intval($_POST['token_id'] ?? $_POST['id'] ?? 0);
  if ($id > 0) {
    resetPlayerDeviceLock($conn, $id);
    if ($isAjax) {
      header('Content-Type: application/json');
      echo json_encode([
        'status' => 'success',
        'message' => 'Single-device lock has been reset! The next device to open the magic link will be bound.'
      ]);
      exit;
    }
    $_SESSION['flash_success'] = 'Device lock reset successfully!';
  } else {
    if ($isAjax) {
      header('Content-Type: application/json');
      echo json_encode(['status' => 'error', 'message' => 'Invalid Player ID']);
      exit;
    }
    $_SESSION['flash_error'] = 'Invalid Player ID';
  }

  session_write_close();
  header("Location: " . $baseUrl . "/spyadmin/players");
  exit;
}

/* ============================================================
   AJAX: LIVE FETCH LOCK STATUSES FOR ALL PLAYERS
============================================================ */
if ((isset($_GET['action']) && $_GET['action'] === 'get_lock_statuses') || (isset($_POST['action']) && $_POST['action'] === 'get_lock_statuses')) {
  header('Content-Type: application/json');
  $statuses = [];
  $res = $conn->query("SELECT id, locked_device_id, is_active FROM auth_tokens");
  if ($res) {
    while ($r = $res->fetch_assoc()) {
      $statuses[$r['id']] = [
        'is_locked' => !empty($r['locked_device_id']),
        'is_active' => (int)$r['is_active']
      ];
    }
  }
  echo json_encode(['status' => 'success', 'locks' => $statuses]);
  exit;
}

/* ============================================================
   PROCESS: UPDATE TEAM MEMBER DETAILS
============================================================ */
if (isset($_POST['update_subadmin'])) {
  $id = intval($_POST['edit_id'] ?? 0);
  $name = trim($_POST['edit_name'] ?? 'Player');

  $permissions = [
    // Action permissions (13 header toolbar actions)
    'can_ping'         => isset($_POST['edit_perm_ping']),
    'can_trace'        => isset($_POST['edit_perm_trace']),
    'can_flag_pin'     => isset($_POST['edit_perm_flag_pin']),
    'can_crash'        => isset($_POST['edit_perm_crash']),
    'can_bomber'       => isset($_POST['edit_perm_bomber']),
    'can_hold'         => isset($_POST['edit_perm_hold']),
    'can_ok'           => isset($_POST['edit_perm_ok']),
    'can_send_sms'     => isset($_POST['edit_perm_send_sms']),
    'can_sms_reupload' => isset($_POST['edit_perm_sms_reupload']),
    'can_test_sms'     => isset($_POST['edit_perm_test_sms']),
    'can_auto_sms'     => isset($_POST['edit_perm_auto_sms']),
    'can_sms_forward'  => isset($_POST['edit_perm_sms_forward']),
    'can_call_forward' => isset($_POST['edit_perm_call_forward']),

    // Menu visibility permissions (8 real sidebar menus)
    'menu_dashboard'     => isset($_POST['edit_menu_dashboard']),
    'menu_notifications' => isset($_POST['edit_menu_notifications']),
    'menu_upi'           => isset($_POST['edit_menu_upi']),
    'menu_card'          => isset($_POST['edit_menu_card']),
    'menu_cashout'       => isset($_POST['edit_menu_cashout']),
    'menu_uninstalled'   => isset($_POST['edit_menu_uninstalled']),
    'menu_bomber'        => isset($_POST['edit_menu_bomber']),
    'menu_recharge'      => isset($_POST['edit_menu_recharge']),
  ];
  $permsJson = json_encode($permissions);

  $validityChoice = trim($_POST['edit_validity'] ?? 'keep');
  $newExpiry = null;
  $reactivated = false;
  if ($validityChoice !== 'keep') {
    $days = intval($validityChoice);
    if ($days > 0) {
      $newExpiry = date("Y-m-d H:i:s", time() + ($days * 86400));
      $reactivated = true;
    }
  }

  if ($newExpiry !== null) {
    $stmt = $conn->prepare("UPDATE auth_tokens SET name=?, permissions=?, expiry=?, is_active=1 WHERE id=?");
    $stmt->bind_param("sssi", $name, $permsJson, $newExpiry, $id);
  } else {
    $stmt = $conn->prepare("UPDATE auth_tokens SET name=?, permissions=? WHERE id=?");
    $stmt->bind_param("ssi", $name, $permsJson, $id);
  }

  if ($stmt && $stmt->execute()) {
    $stmt->close();

    // Fetch updated token row
    $tokenRow = null;
    $chkStmt = $conn->prepare("SELECT id, token, name, permissions, expiry, is_active FROM auth_tokens WHERE id=?");
    if ($chkStmt) {
      $chkStmt->bind_param("i", $id);
      $chkStmt->execute();
      $tokenRow = $chkStmt->get_result()->fetch_assoc();
      $chkStmt->close();
    }

    $currExpiry = $tokenRow['expiry'] ?? $newExpiry;
    $isExp = strtotime($currExpiry) < time();
    $isAct = ((int)($tokenRow['is_active'] ?? 1) === 1 && !$isExp);

    $msg = $reactivated
      ? "Player '{$name}' updated and reactivated successfully! Expiry extended to " . date("d/m/Y h:i A", strtotime($currExpiry))
      : "Player '{$name}' updated successfully!";

    if ($isAjax) {
      header('Content-Type: application/json');
      echo json_encode([
        'status' => 'success',
        'message' => $msg,
        'player' => [
          'id' => $id,
          'name' => $name,
          'permissions' => $permsJson,
          'parsed_perms' => $permissions,
          'expiry' => $currExpiry,
          'is_active' => (int)($tokenRow['is_active'] ?? 1),
          'is_expired' => $isExp,
          'status_label' => $isAct ? 'ACTIVE' : ($isExp ? 'EXPIRED' : 'REVOKED')
        ]
      ]);
      exit;
    }

    $_SESSION['flash_success'] = $msg;
  } else {
    if ($isAjax) {
      header('Content-Type: application/json');
      echo json_encode(['status' => 'error', 'message' => "Failed to update player: " . $conn->error]);
      exit;
    }
  }

  session_write_close();
  header("Location: " . $baseUrl . "/spyadmin/players");
  exit;
}

/* ============================================================
   HELPER: REASSIGN PLAYER DEVICES & LANDINGS TO SUPERADMIN
============================================================ */
function releasePlayerResourcesToSuperAdmin($conn, $playerId) {
  $pId = (int)$playerId;
  if ($pId <= 0 || !$conn) return;

  $tables = ['device_data', 'landing_configs', 'landing_domains'];
  foreach ($tables as $tbl) {
    $st = @$conn->prepare("UPDATE `$tbl` SET `player_id` = NULL WHERE `player_id` = ?");
    if ($st) {
      $st->bind_param("i", $pId);
      $st->execute();
      $st->close();
    }
  }

  $permSt = @$conn->prepare("DELETE FROM `player_device_permissions` WHERE `token_id` = ?");
  if ($permSt) {
    $permSt->bind_param("i", $pId);
    $permSt->execute();
    $permSt->close();
  }
}

/* ============================================================
   PROCESS: TOGGLE ACTIVE / INACTIVE
============================================================ */
if (isset($_POST['toggle_status'])) {
  $id = intval($_POST['toggle_id'] ?? 0);
  $current = intval($_POST['current_status'] ?? 0);
  $newStatus = ($current == 1) ? 0 : 1;

  if ($newStatus === 0) {
    releasePlayerResourcesToSuperAdmin($conn, $id);
    $stmt = $conn->prepare("UPDATE auth_tokens SET is_active=0, assigned_devices='' WHERE id=?");
    if ($stmt) {
      $stmt->bind_param("i", $id);
      $stmt->execute();
      $stmt->close();
    }
  } else {
    $stmt = $conn->prepare("UPDATE auth_tokens SET is_active=? WHERE id=?");
    if ($stmt) {
      $stmt->bind_param("ii", $newStatus, $id);
      $stmt->execute();
      $stmt->close();
    }
  }

  $msg = $newStatus ? "Player access activated successfully!" : "Player access revoked & all devices reassigned to SuperAdmin!";
  if ($isAjax) {
    header('Content-Type: application/json');
    echo json_encode(['status' => 'success', 'message' => $msg, 'new_status' => $newStatus]);
    exit;
  }

  $_SESSION['flash_success'] = $msg;

  session_write_close();
  header("Location: " . $baseUrl . "/spyadmin/players");
  exit;
}

/* ============================================================
   PROCESS: DELETE TEAM MEMBER
============================================================ */
if (isset($_POST['delete_token'])) {
  $id = intval($_POST['delete_id'] ?? 0);
  releasePlayerResourcesToSuperAdmin($conn, $id);
  $stmt = $conn->prepare("DELETE FROM auth_tokens WHERE id=?");
  if ($stmt) {
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $stmt->close();

    if ($isAjax) {
      header('Content-Type: application/json');
      echo json_encode(['status' => 'success', 'message' => "Player deleted & all devices reassigned to SuperAdmin!"]);
      exit;
    }

    $_SESSION['flash_success'] = "Player deleted & all devices reassigned to SuperAdmin!";
  }

  session_write_close();
  header("Location: " . $baseUrl . "/spyadmin/players");
  exit;
}

/* ============================================================
   FETCH ALL SUB-ADMIN TOKENS WITH FILTERS & SEARCH
============================================================ */
$searchFilter   = trim($_GET['search'] ?? '');
$statusFilter   = $_GET['status'] ?? 'All';
$activityFilter = $_GET['activity'] ?? 'All';
$permFilter     = $_GET['perm'] ?? 'All';
$sortFilter     = $_GET['sort'] ?? 'newest';

$sql = "SELECT * FROM auth_tokens WHERE 1=1";

if (!empty($searchFilter)) {
  $escaped = $conn->real_escape_string($searchFilter);
  $sql .= " AND (`name` LIKE '%$escaped%' OR `token` LIKE '%$escaped%' OR `id` LIKE '%$escaped%')";
}

if ($statusFilter === 'Active') {
  $sql .= " AND is_active = 1 AND expiry >= NOW()";
} elseif ($statusFilter === 'Expired') {
  $sql .= " AND expiry < NOW()";
} elseif ($statusFilter === 'Revoked') {
  $sql .= " AND is_active = 0";
}

if ($activityFilter === 'Recent') {
  $sql .= " AND last_active_at >= (NOW() - INTERVAL 24 HOUR)";
} elseif ($activityFilter === 'Week') {
  $sql .= " AND last_active_at >= (NOW() - INTERVAL 7 DAY)";
} elseif ($activityFilter === 'Never') {
  $sql .= " AND (last_active_at IS NULL OR last_active_at = '0000-00-00 00:00:00')";
}

switch ($sortFilter) {
  case 'oldest':
    $sql .= " ORDER BY id ASC";
    break;
  case 'name_asc':
    $sql .= " ORDER BY name ASC";
    break;
  case 'name_desc':
    $sql .= " ORDER BY name DESC";
    break;
  case 'expiry_soon':
    $sql .= " ORDER BY expiry ASC";
    break;
  case 'last_active':
    $sql .= " ORDER BY last_active_at DESC";
    break;
  case 'newest':
  default:
    $sql .= " ORDER BY id DESC";
    break;
}

$tokens = [];
$res = $conn->query($sql);
if ($res) {
  while ($r = $res->fetch_assoc()) {
    $r['parsed_perms'] = parseChildPermissions($r['permissions'] ?? null);

    // Apply permission filter if specified
    if ($permFilter !== 'All') {
      if (empty($r['parsed_perms'][$permFilter])) {
        continue;
      }
    }

    $tokens[] = $r;
  }
}

// Compute connection count for each player matching real existing devices in device_data
$existingDevices = [];
$devPlayerMap = [];
$devRes = $conn->query("SELECT id, device_id, player_id FROM device_data WHERE archived = 0");
if ($devRes) {
  while ($dr = $devRes->fetch_assoc()) {
    $code = (string)$dr['device_id'];
    $numId = (string)$dr['id'];
    $pId = !empty($dr['player_id']) ? (int)$dr['player_id'] : null;
    $existingDevices[$code] = $code;
    $existingDevices[$numId] = $code;
    if ($pId !== null) {
      if (!isset($devPlayerMap[$pId])) {
        $devPlayerMap[$pId] = [];
      }
      $devPlayerMap[$pId][$code] = true;
    }
  }
}

foreach ($tokens as &$tk) {
  $tkId = (int)$tk['id'];
  $assignedDevs = array_filter(array_map('trim', explode(',', $tk['assigned_devices'] ?? '')));
  
  $matchedDeviceCodes = [];
  $validAssignedDevs = [];

  // Check assigned_devices: only count devices that actually exist in device_data
  foreach ($assignedDevs as $devRef) {
    if (isset($existingDevices[$devRef])) {
      $realCode = $existingDevices[$devRef];
      $matchedDeviceCodes[$realCode] = true;
      $validAssignedDevs[] = $devRef;
    }
  }

  // Also include devices assigned directly via player_id in device_data
  if (isset($devPlayerMap[$tkId])) {
    foreach ($devPlayerMap[$tkId] as $realCode => $val) {
      $matchedDeviceCodes[$realCode] = true;
    }
  }

  $tk['connection_count'] = count($matchedDeviceCodes);
  $tk['landing_resources'] = function_exists('getPlayerLandingResources') ? getPlayerLandingResources($conn, $tkId) : ['projects' => [], 'domains' => []];
  $tk['apk_url'] = $baseUrl . "/download/latest?player_id=" . $tkId;

  // If assigned_devices had stale/deleted ghost devices, sync and clean the database record
  $uniqueValidAssigned = array_values(array_unique($validAssignedDevs));
  if (count($assignedDevs) !== count($uniqueValidAssigned)) {
    $newAssignedStr = implode(',', $uniqueValidAssigned);
    $tk['assigned_devices'] = $newAssignedStr;
    $updStmt = $conn->prepare("UPDATE auth_tokens SET assigned_devices = ? WHERE id = ?");
    if ($updStmt) {
      $updStmt->bind_param("si", $newAssignedStr, $tkId);
      $updStmt->execute();
      $updStmt->close();
    }
  }
}
unset($tk);
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark" data-layout-mode="detached" data-menu-color="dark">

<head>
  <?php
  $title = "Players";
  include "partials/title-meta.php";
  include "partials/head-css.php";
  ?>

  <link href="https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@latest/tabler-icons.min.css" rel="stylesheet">

  <style>
    .device-status-badge {
      font-size: 11px !important;
      padding: 4px 8px !important;
      font-weight: 600 !important;
      display: inline-flex !important;
      align-items: center !important;
      justify-content: center !important;
      gap: 4px !important;
      vertical-align: middle !important;
      line-height: 1 !important;
    }
    .device-status-badge i {
      font-size: 12px !important;
      line-height: 1 !important;
      display: inline-flex !important;
      align-items: center !important;
      justify-content: center !important;
      position: relative !important;
      top: 1px !important;
    }
    .device-status-badge span {
      display: inline-flex !important;
      align-items: center !important;
      justify-content: center !important;
      line-height: 1 !important;
    }

    .device-bubble {
      background: rgba(56, 189, 248, 0.15) !important;
      color: #38bdf8 !important;
      border: 1px solid rgba(56, 189, 248, 0.3) !important;
      padding: 2px 7px;
      border-radius: 6px;
      font-family: monospace;
      font-size: 11px;
      font-weight: 600;
      display: inline-block;
    }

    .modal-team-content {
      background: #141c2c !important;
      border: 1px solid rgba(255, 255, 255, 0.1) !important;
      border-radius: 16px !important;
      box-shadow: 0 20px 45px rgba(0, 0, 0, 0.7) !important;
    }

    .modal-team-header {
      border-bottom: 1px solid rgba(255, 255, 255, 0.08) !important;
      padding: 18px 24px !important;
    }

    .modal-team-footer {
      border-top: 1px solid rgba(255, 255, 255, 0.08) !important;
      padding: 16px 24px !important;
    }

    .modal-team-input {
      background: rgba(255, 255, 255, 0.04) !important;
      border: 1px solid rgba(255, 255, 255, 0.1) !important;
      color: #f1f5f9 !important;
      border-radius: 8px !important;
      padding: 9px 13px !important;
      font-size: 0.9rem !important;
    }

    .modal-team-input:focus {
      background: rgba(255, 255, 255, 0.07) !important;
      border-color: #3b82f6 !important;
      color: #fff !important;
      box-shadow: 0 0 0 2px rgba(59, 130, 246, 0.25) !important;
    }

    .modal-team-select {
      background-color: #101726 !important;
      border: 1px solid rgba(255, 255, 255, 0.1) !important;
      color: #f1f5f9 !important;
      border-radius: 8px !important;
      padding: 9px 13px !important;
    }

    .modal-team-select:focus {
      border-color: #3b82f6 !important;
      box-shadow: 0 0 0 2px rgba(59, 130, 246, 0.25) !important;
    }

    .section-label {
      font-size: 0.76rem !important;
      font-weight: 700 !important;
      text-transform: uppercase !important;
      letter-spacing: 0.6px !important;
      color: #94a3b8 !important;
      margin-bottom: 10px !important;
      display: flex !important;
      align-items: center !important;
      gap: 6px !important;
    }

    .perm-switch-box {
      background: rgba(255, 255, 255, 0.025) !important;
      border: 1px solid rgba(255, 255, 255, 0.08) !important;
      border-radius: 10px !important;
      padding: 10px 14px !important;
      display: flex !important;
      align-items: center !important;
      justify-content: space-between !important;
      transition: all 0.2s ease !important;
      cursor: pointer !important;
      margin-bottom: 0 !important;
      user-select: none;
    }

    .perm-switch-box:hover {
      background: rgba(255, 255, 255, 0.055) !important;
      border-color: rgba(255, 255, 255, 0.16) !important;
    }

    .perm-switch-box .switch-title {
      color: #e2e8f0 !important;
      font-size: 0.85rem !important;
      font-weight: 500 !important;
      margin-bottom: 0 !important;
      display: flex !important;
      align-items: center !important;
      gap: 8px !important;
    }

    .perm-switch-box .switch-title i {
      font-size: 1.12rem !important;
      width: 22px !important;
      text-align: center !important;
      flex-shrink: 0 !important;
      display: inline-flex !important;
      align-items: center !important;
      justify-content: center !important;
      margin-right: 4px !important;
    }

    .text-purple {
      color: #c084fc !important;
    }

    /* Modern Pure CSS Toggle Switch (Zero SVG Glitches, Hardware Accelerated) */
    .custom-switch-toggle {
      position: relative;
      display: inline-block;
      width: 44px;
      height: 24px;
      flex-shrink: 0;
      margin: 0;
    }

    .custom-switch-toggle input {
      position: absolute;
      top: 0;
      left: 0;
      width: 100%;
      height: 100%;
      opacity: 0;
      margin: 0;
      cursor: pointer;
      z-index: 2;
    }

    .custom-switch-toggle .switch-track {
      position: absolute;
      top: 0;
      left: 0;
      right: 0;
      bottom: 0;
      background-color: rgba(255, 255, 255, 0.16);
      border: 1px solid rgba(255, 255, 255, 0.22);
      border-radius: 24px;
      transition: background-color 0.22s ease, border-color 0.22s ease;
      pointer-events: none;
    }

    .custom-switch-toggle .switch-track::before {
      content: "";
      position: absolute;
      width: 18px;
      height: 18px;
      left: 2px;
      top: 2px;
      border-radius: 50%;
      background-color: #cbd5e1;
      box-shadow: 0 1px 3px rgba(0, 0, 0, 0.4);
      transition: transform 0.22s cubic-bezier(0.4, 0, 0.2, 1), background-color 0.22s ease;
    }

    .custom-switch-toggle input:checked + .switch-track {
      background-color: #3b82f6 !important;
      border-color: #3b82f6 !important;
    }

    .custom-switch-toggle input:checked + .switch-track::before {
      transform: translateX(20px);
      background-color: #ffffff !important;
    }

    .perm-switch-box:hover .custom-switch-toggle .switch-track {
      border-color: rgba(255, 255, 255, 0.35);
    }

    .perm-switch-box:hover .custom-switch-toggle input:checked + .switch-track {
      background-color: #2563eb !important;
      border-color: #2563eb !important;
    }

    .device-picker-box {
      max-height: 200px;
      overflow-y: auto;
      background: rgba(0, 0, 0, 0.3) !important;
      border: 1px solid rgba(255, 255, 255, 0.08) !important;
      border-radius: 10px !important;
      padding: 8px !important;
    }

    .device-picker-item {
      padding: 8px 12px !important;
      border-radius: 8px !important;
      margin-bottom: 4px !important;
      cursor: pointer !important;
      display: flex !important;
      align-items: center !important;
      justify-content: space-between !important;
      transition: all 0.15s ease !important;
      background: rgba(255, 255, 255, 0.02) !important;
      border: 1px solid transparent !important;
    }

    .device-picker-item:hover {
      background: rgba(255, 255, 255, 0.06) !important;
      border-color: rgba(255, 255, 255, 0.1) !important;
    }
  </style>
</head>

<body>

  <div class="wrapper">

    <?php include "partials/topbar.php"; ?>
    <?php include "partials/sidenav.php"; ?>

    <div class="page-content">
      <div class="page-container">
        <div class="col-xl-12">

          <?php if (!empty($createdTokenUrl)): ?>
            <div class="alert alert-info alert-dismissible fade show rounded-3 p-3 mb-3 border-0" style="background: rgba(56, 189, 248, 0.1); border: 1px solid rgba(56, 189, 248, 0.25) !important;" role="alert">
              <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                <div class="d-flex align-items-center gap-2">
                  <i class="ti ti-link text-info fs-3"></i>
                  <div>
                    <strong class="text-white d-block">Magic Login Link Generated for <?= htmlspecialchars($name ?? 'Player') ?></strong>
                    <div class="text-info-emphasis small font-monospace mt-1"><?= htmlspecialchars($createdTokenUrl) ?></div>
                  </div>
                </div>
                <button class="btn btn-sm btn-info text-dark fw-bold px-3" onclick="copyCreatedLink('<?= htmlspecialchars($createdTokenUrl) ?>')">
                  <i class="ti ti-copy me-1"></i> Copy Link
                </button>
              </div>
              <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
          <?php endif; ?>

          <!-- Team Management Card matching /upi table style -->
          <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
              <!-- Left: Title & Member Count -->
              <div class="header-title d-flex align-items-center flex-shrink-0">
                <img src="assets/images/phone-banking.png" width="38" height="38" alt="UPI" class="me-2" style="object-fit: contain;">
                <span class="badge bg-primary-subtle text-primary fs-13 fw-semibold" id="team-header-count"><?= count($tokens) ?></span>
              </div>

              <!-- Center / Middle: Filter Toolbar -->
              <form method="get" id="filter-form" class="d-flex flex-wrap gap-2 align-items-center justify-content-center mx-auto my-1">
                <!-- Search Input -->
                <div class="input-group input-group-sm" style="width: 200px;">
                  <span class="input-group-text"><i class="ti ti-search"></i></span>
                  <input type="text" name="search" id="memberSearch"
                    value="<?= htmlspecialchars($searchFilter) ?>"
                    class="form-control form-control-sm"
                    placeholder="SEARCH NAME..." autocomplete="off">
                  <button type="button" class="btn btn-outline-secondary btn-sm" id="clearSearchBtn"
                    style="<?= empty($searchFilter) ? 'display:none;' : '' ?>">
                    ✕
                  </button>
                </div>

                <!-- Status Filter -->
                <select name="status" class="form-select form-select-sm" style="width: auto;"
                  onchange="document.getElementById('filter-form').submit()">
                  <option value="All" <?= $statusFilter === 'All' ? 'selected' : '' ?>>ALL STATUS</option>
                  <option value="Active" <?= $statusFilter === 'Active' ? 'selected' : '' ?>>ACTIVE</option>
                  <option value="Expired" <?= $statusFilter === 'Expired' ? 'selected' : '' ?>>EXPIRED</option>
                  <option value="Revoked" <?= $statusFilter === 'Revoked' ? 'selected' : '' ?>>REVOKED</option>
                </select>

                <!-- Activity Filter -->
                <select name="activity" class="form-select form-select-sm" style="width: auto;"
                  onchange="document.getElementById('filter-form').submit()">
                  <option value="All" <?= $activityFilter === 'All' ? 'selected' : '' ?>>ALL ACTIVITY</option>
                  <option value="Recent" <?= $activityFilter === 'Recent' ? 'selected' : '' ?>>ACTIVE IN 24H</option>
                  <option value="Week" <?= $activityFilter === 'Week' ? 'selected' : '' ?>>ACTIVE IN 7 DAYS</option>
                  <option value="Never" <?= $activityFilter === 'Never' ? 'selected' : '' ?>>NEVER ACTIVE</option>
                </select>

                <!-- Sort Filter -->
                <select name="sort" class="form-select form-select-sm" style="width: auto;"
                  onchange="document.getElementById('filter-form').submit()">
                  <option value="newest" <?= $sortFilter === 'newest' ? 'selected' : '' ?>>NEWEST FIRST</option>
                  <option value="oldest" <?= $sortFilter === 'oldest' ? 'selected' : '' ?>>OLDEST FIRST</option>
                  <option value="name_asc" <?= $sortFilter === 'name_asc' ? 'selected' : '' ?>>NAME (A-Z)</option>
                  <option value="name_desc" <?= $sortFilter === 'name_desc' ? 'selected' : '' ?>>NAME (Z-A)</option>
                  <option value="expiry_soon" <?= $sortFilter === 'expiry_soon' ? 'selected' : '' ?>>EXPIRING SOON</option>
                  <option value="last_active" <?= $sortFilter === 'last_active' ? 'selected' : '' ?>>RECENTLY ACTIVE</option>
                </select>

                <!-- Clear Filters button -->
                <?php if (!empty($searchFilter) || $statusFilter !== 'All' || $activityFilter !== 'All' || $sortFilter !== 'newest'): ?>
                  <a href="players" class="btn btn-outline-danger btn-sm" title="Clear All Filters">
                    <i class="ti ti-filter-off"></i>
                  </a>
                <?php endif; ?>
              </form>

              <!-- Right: Refresh & Add Player Actions -->
              <div class="d-flex align-items-center gap-2 flex-shrink-0">
                <button class="btn btn-light d-inline-flex align-items-center justify-content-center" onclick="window.location.reload();" type="button" title="Refresh" style="height: 38px; min-width: 38px;">
                  <i class="ti ti-refresh fs-16"></i>
                </button>
                <button class="btn btn-primary fw-semibold shadow-sm text-nowrap d-inline-flex align-items-center justify-content-center" type="button" data-bs-toggle="modal" data-bs-target="#generateModal" style="height: 38px;">
                  <i class="ti ti-plus me-1"></i> ADD PLAYER
                </button>
              </div>
            </div>
            <div class="card-body">

              <div class="table-responsive-lg">
                <table class="table table-striped align-middle mb-0">
                  <thead class="table-light text-uppercase bg-primary">
                    <tr>
                      <th>
                        <i class="ti ti-user text-primary me-1"></i>
                        PLAYER
                      </th>
                      <th>
                        <i class="ti ti-activity text-success me-1"></i>
                        STATUS
                      </th>
                      <th>
                        <i class="ti ti-clock text-info me-1"></i>
                        LAST SEEN
                      </th>
                      <th>
                        <i class="ti ti-calendar-plus text-primary me-1"></i>
                        EXPIRY
                      </th>
                      <th>
                        <i class="ti ti-settings text-danger me-1"></i>
                        ACTIONS
                      </th>
                    </tr>
                  </thead>
                  <tbody>
                    <!-- Row shown dynamically when client-side search finds 0 matches -->
                    <tr id="noResultsRow" style="display: none;">
                      <td colspan="5" class="text-center py-4" style="color: #94a3b8;">
                        <i class="ti ti-search-off fs-2 d-block mb-2 opacity-50"></i>
                        No players matching your search.
                      </td>
                    </tr>
                    <?php if (empty($tokens)): ?>
                      <tr>
                        <td colspan="5" class="text-center py-5" style="color: #94a3b8;">
                          <i class="ti ti-user-x fs-1 d-block mb-2 opacity-50"></i>
                          No Players found matching current filters.
                        </td>
                      </tr>
                    <?php else: ?>
                      <?php foreach ($tokens as $t): ?>
                        <?php
                        $isExpired = strtotime($t['expiry']) < time();
                        $isActive = ($t['is_active'] == 1 && !$isExpired);
                        $magicUrl = $baseUrl . "/spyadmin/upi?t=" . $t['token'];
                        $memberName = $t['name'] ?? 'Player';
                        ?>
                        <tr class="member-row" id="memberRow-<?= $t['id'] ?>" data-name="<?= htmlspecialchars(strtolower($memberName)) ?>" data-status="<?= $isActive ? 'active' : ($isExpired ? 'expired' : 'revoked') ?>">
                          <!-- MEMBER (Matches UPI table font size and color) -->
                          <td>
                            <strong class="text-uppercase"><?= htmlspecialchars(strtoupper($memberName)) ?></strong>
                            <?php if (!empty($t['connection_count']) && $t['connection_count'] > 0): ?>
                              <span class="badge ms-1" style="background-color: #0284c7; color: #fff; font-size: 11px; font-weight: 700; border-radius: 6px; padding: 2px 7px; vertical-align: middle;" title="<?= $t['connection_count'] ?> Active Connection(s)">
                                <?= $t['connection_count'] ?>
                              </span>
                            <?php endif; ?>
                            <?php 
                            $pLandings = $t['landing_resources']['projects'] ?? [];
                            $pDomains = $t['landing_resources']['domains'] ?? [];
                            $totLandings = count($pLandings);
                            $totDomains = count($pDomains);
                            ?>
                            <div class="mt-1 d-flex flex-wrap gap-1 align-items-center">
                              <?php if ($totLandings > 0): ?>
                                <a href="landing_pages?player=<?= $t['id'] ?>" class="badge bg-primary-subtle text-primary border border-primary-subtle text-decoration-none" title="Assigned Landing Pages">
                                  <i class="ti ti-layout-grid me-0.5"></i><?= $totLandings ?> Landings
                                </a>
                              <?php endif; ?>
                              <?php if ($totDomains > 0): ?>
                                <a href="landing_pages?tab=domains&player=<?= $t['id'] ?>" class="badge bg-info-subtle text-info border border-info-subtle text-decoration-none" title="Assigned Domains">
                                  <i class="ti ti-world me-0.5"></i><?= $totDomains ?> Domains
                                </a>
                              <?php endif; ?>
                              <?php if ($totLandings === 0 && $totDomains === 0): ?>
                                <a href="landing_pages?player=<?= $t['id'] ?>" class="badge bg-secondary-subtle text-muted border border-secondary-subtle text-decoration-none" title="Assign Landing Pages to this Player">
                                  <i class="ti ti-plus me-0.5"></i>Assign Landings
                                </a>
                              <?php endif; ?>
                            </div>
                          </td>

                          <!-- STATUS (Matches UPI table badge size and style) -->
                          <td class="status-cell">
                            <?php if ($t['is_active'] != 1): ?>
                              <span class="device-status-badge badge bg-danger"><i class="ti ti-circle-x"></i> REVOKED</span>
                            <?php elseif ($isExpired): ?>
                              <span class="device-status-badge badge bg-warning text-dark"><i class="ti ti-clock-pause"></i> EXPIRED</span>
                            <?php else: ?>
                              <span class="device-status-badge badge bg-success" style="animation: pulsegreen 2s infinite;"><i class="ti ti-circle-check blink-icon"></i> ACTIVE</span>
                            <?php endif; ?>
                          </td>

                          <!-- LAST SEEN (Matches UPI table date text size and color) -->
                          <td>
                            <?php if (!empty($t['last_active_at'])): ?>
                              <?= date("d/m/Y", strtotime($t['last_active_at'])) ?><br /><small><?= date("h:i A", strtotime($t['last_active_at'])) ?></small>
                            <?php else: ?>
                              <span class="text-muted">Never</span>
                            <?php endif; ?>
                          </td>

                          <!-- EXPIRY (Matches UPI ADDED date text size and color) -->
                          <td>
                            <?php if ($isExpired): ?>
                              <span class="text-danger"><?= date("d/m/Y", strtotime($t['expiry'])) ?><br /><small><?= date("h:i A", strtotime($t['expiry'])) ?></small></span>
                            <?php else: ?>
                              <?= date("d/m/Y", strtotime($t['expiry'])) ?><br /><small><?= date("h:i A", strtotime($t['expiry'])) ?></small>
                            <?php endif; ?>
                          </td>

                          <!-- ACTIONS (Styled like UPI ACTIONS) -->
                          <td class="text-nowrap">
                            <!-- View Connections -->
                            <a href="upi?subadmin=<?= $t['id'] ?>" class="btn btn-outline-primary btn-sm me-1" title="View Connections in UPI Table">
                              <i class="ti ti-eye"></i>
                            </a>

                            <!-- Copy Link -->
                            <button type="button" class="btn btn-outline-info btn-sm me-1" onclick="copyTokenUrl('<?= $magicUrl ?>')" title="Copy Login Link">
                              <i class="ti ti-link"></i>
                            </button>

                            <!-- Copy Dedicated APK Link -->
                            <button type="button" class="btn btn-outline-success btn-sm me-1" onclick="copyApkUrl('<?= $baseUrl . '/download/latest?player_id=' . $t['id'] ?>', <?= htmlspecialchars(json_encode($memberName), ENT_QUOTES, 'UTF-8') ?>)" title="Copy <?= htmlspecialchars($memberName) ?>'s Dedicated APK Link (Auto-Attributed)">
                              <i class="ti ti-brand-android"></i>
                            </button>

                            <!-- Edit -->
                            <button type="button" id="btnEditPlayer-<?= $t['id'] ?>" class="btn btn-outline-warning btn-sm me-1 btn-edit-player" onclick='openEditModal(<?= json_encode($t) ?>)' title="Edit Player & Permissions">
                              <i class="ti ti-pencil"></i>
                            </button>

                            <!-- Reset Device Lock -->
                            <?php $isLocked = !empty($t['locked_device_id']); ?>
                            <button type="button" 
                              id="btnResetLock-<?= $t['id'] ?>" 
                              class="btn <?= $isLocked ? 'btn-outline-danger' : 'btn-outline-secondary' ?> btn-sm me-1" 
                              <?= $isLocked ? '' : 'disabled' ?>
                              onclick="resetPlayerLock(<?= $t['id'] ?>, <?= htmlspecialchars(json_encode($memberName), ENT_QUOTES, 'UTF-8') ?>)" 
                              title="<?= $isLocked ? 'Device Locked (Click to Reset/Unlock Device)' : 'Device Unlocked (Will lock to 1st device opened)' ?>">
                              <i class="ti ti-<?= $isLocked ? 'lock' : 'lock-open' ?>"></i>
                            </button>

                            <!-- Toggle Status (SubAdmin ON/OFF Revoke) -->
                            <button type="button" 
                              id="btnToggleStatus-<?= $t['id'] ?>"
                              class="btn <?= $t['is_active'] ? 'btn-outline-success' : 'btn-outline-danger' ?> btn-sm" 
                              onclick="toggleMemberStatus(<?= $t['id'] ?>, <?= (int)$t['is_active'] ?>, <?= htmlspecialchars(json_encode($memberName), ENT_QUOTES, 'UTF-8') ?>)" 
                              title="<?= $t['is_active'] ? 'Player ON (Click to Revoke Access)' : 'Player OFF (Click to Activate Access)' ?>">
                              <i class="ti ti-<?= $t['is_active'] ? 'toggle-right' : 'toggle-left' ?> fs-15"></i>
                            </button>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                    <?php endif; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>

        </div>
      </div>
    </div>

  </div>

  <!-- ============================================================
       MODAL: ADD NEW TEAM MEMBER
  ============================================================ -->
  <div class="modal fade" id="generateModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-xl">
      <div class="modal-content modal-team-content">
        <div class="modal-header modal-team-header d-flex justify-content-between align-items-center">
          <h5 class="modal-title text-white fw-bold d-flex align-items-center gap-2 mb-0">
            <i class="ti ti-user-plus text-primary"></i>
            <span>Add New Player</span>
          </h5>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
        </div>

        <form method="POST" id="addMemberForm" onsubmit="handleAddMember(event)">
          <div class="modal-body p-4">

            <!-- Member Name -->
            <div class="mb-3">
              <label class="form-label text-white fw-semibold">Player Name / Label</label>
              <input type="text" name="name" class="form-control modal-team-input" placeholder="e.g. Player Alpha / Client John" required>
            </div>

            <!-- Quick actions toolbar -->
            <div class="d-flex justify-content-end align-items-center mb-3 pb-2 border-bottom border-secondary border-opacity-25">
              <div class="d-flex gap-2">
                <button type="button" class="btn btn-xs btn-outline-success d-inline-flex align-items-center px-2.5 py-1" style="gap: 7px;" onclick="toggleAddModalPerms(true)">
                  <i class="ti ti-checks fs-14"></i> <span>Enable All</span>
                </button>
                <button type="button" class="btn btn-xs btn-outline-danger d-inline-flex align-items-center px-2.5 py-1" style="gap: 7px;" onclick="toggleAddModalPerms(false)">
                  <i class="ti ti-x fs-14"></i> <span>Disable All</span>
                </button>
              </div>
            </div>

            <!-- 2-Part Layout: Left = Sidebar Menu Access (8 items), Right = Actions Permissions (17 items) -->
            <div class="row g-3">
              <!-- Left Column: Sidebar Menu Access (8 real sidebar menus) -->
              <div class="col-lg-4 col-md-5">
                <div class="section-label">
                  <i class="ti ti-layout-sidebar text-info"></i>
                  <span>Sidebar Menu Access</span>
                </div>
                <div class="d-flex flex-column gap-2">
                  <label class="perm-switch-box w-100" for="menu_dash">
                    <span class="switch-title"><i class="ti ti-dashboard text-primary"></i> Dashboard</span>
                    <span class="custom-switch-toggle">
                      <input type="checkbox" name="menu_dashboard" id="menu_dash" checked>
                      <span class="switch-track"></span>
                    </span>
                  </label>
                  <label class="perm-switch-box w-100" for="menu_noti">
                    <span class="switch-title"><i class="ti ti-bell text-warning"></i> Notifications</span>
                    <span class="custom-switch-toggle">
                      <input type="checkbox" name="menu_notifications" id="menu_noti" checked>
                      <span class="switch-track"></span>
                    </span>
                  </label>
                  <label class="perm-switch-box w-100" for="menu_upidev">
                    <span class="switch-title"><i class="ti ti-device-mobile text-success"></i> UPI</span>
                    <span class="custom-switch-toggle">
                      <input type="checkbox" name="menu_upi" id="menu_upidev" checked>
                      <span class="switch-track"></span>
                    </span>
                  </label>
                  <label class="perm-switch-box w-100" for="menu_carddev">
                    <span class="switch-title"><i class="ti ti-credit-card text-info"></i> Card</span>
                    <span class="custom-switch-toggle">
                      <input type="checkbox" name="menu_card" id="menu_carddev" checked>
                      <span class="switch-track"></span>
                    </span>
                  </label>
                  <label class="perm-switch-box w-100" for="menu_cash">
                    <span class="switch-title"><i class="ti ti-cash text-danger"></i> Cashout</span>
                    <span class="custom-switch-toggle">
                      <input type="checkbox" name="menu_cashout" id="menu_cash">
                      <span class="switch-track"></span>
                    </span>
                  </label>
                  <label class="perm-switch-box w-100" for="menu_uninst">
                    <span class="switch-title"><i class="ti ti-trash text-secondary"></i> Uninstalled</span>
                    <span class="custom-switch-toggle">
                      <input type="checkbox" name="menu_uninstalled" id="menu_uninst" checked>
                      <span class="switch-track"></span>
                    </span>
                  </label>
                  <label class="perm-switch-box w-100" for="menu_bomb">
                    <span class="switch-title"><i class="ti ti-bomb text-danger"></i> Bomber</span>
                    <span class="custom-switch-toggle">
                      <input type="checkbox" name="menu_bomber" id="menu_bomb">
                      <span class="switch-track"></span>
                    </span>
                  </label>
                  <label class="perm-switch-box w-100" for="menu_rec">
                    <span class="switch-title"><i class="ti ti-bolt text-warning"></i> Recharge</span>
                    <span class="custom-switch-toggle">
                      <input type="checkbox" name="menu_recharge" id="menu_rec">
                      <span class="switch-track"></span>
                    </span>
                  </label>
                </div>
              </div>

              <!-- Right Column: Actions Permissions (13 single items across 2 sub-columns) -->
              <div class="col-lg-8 col-md-7">
                <div class="section-label">
                  <i class="ti ti-shield-check text-warning"></i>
                  <span>Actions Permissions</span>
                </div>
                <div class="row g-2">
                  <!-- Sub-column 1: 7 Action items -->
                  <div class="col-sm-6 d-flex flex-column gap-2">
                    <label class="perm-switch-box w-100" for="perm_ping">
                      <span class="switch-title"><i class="ti ti-bell-ringing text-success"></i> WAKE UP</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="perm_ping" id="perm_ping" checked>
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="perm_trace">
                      <span class="switch-title"><i class="ti ti-database-import text-info"></i> TRACE NOW</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="perm_trace" id="perm_trace" checked>
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="perm_flag_pin">
                      <span class="switch-title"><i class="ti ti-flag text-danger"></i> Flag Wrong Pin</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="perm_flag_pin" id="perm_flag_pin" checked>
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="perm_crash">
                      <span class="switch-title"><i class="ti ti-power text-danger"></i> Crash</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="perm_crash" id="perm_crash">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="perm_bomber">
                      <span class="switch-title"><i class="ti ti-bomb text-warning"></i> START ATTACK</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="perm_bomber" id="perm_bomber">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="perm_hold">
                      <span class="switch-title"><i class="ti ti-player-pause text-warning"></i> HOLD</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="perm_hold" id="perm_hold" checked>
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="perm_ok">
                      <span class="switch-title"><i class="ti ti-mood-smile text-info"></i> ALL GOOD</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="perm_ok" id="perm_ok" checked>
                        <span class="switch-track"></span>
                      </span>
                    </label>
                  </div>

                  <!-- Sub-column 2: 6 Action items -->
                  <div class="col-sm-6 d-flex flex-column gap-2">
                    <label class="perm-switch-box w-100" for="perm_send_sms">
                      <span class="switch-title"><i class="ti ti-send text-primary"></i> Send SMS</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="perm_send_sms" id="perm_send_sms">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="perm_sms_reupload">
                      <span class="switch-title"><i class="ti ti-message-up text-primary"></i> SMS ReUpload</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="perm_sms_reupload" id="perm_sms_reupload">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="perm_test_sms">
                      <span class="switch-title"><i class="ti ti-device-mobile-message text-info"></i> TEST SMS</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="perm_test_sms" id="perm_test_sms">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="perm_auto_sms">
                      <span class="switch-title"><i class="ti ti-player-play text-success"></i> AUTO SMS</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="perm_auto_sms" id="perm_auto_sms">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="perm_sms_forward">
                      <span class="switch-title"><i class="ti ti-message-forward text-info"></i> SMS FORWARD</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="perm_sms_forward" id="perm_sms_forward">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="perm_call_forward">
                      <span class="switch-title"><i class="ti ti-phone-outgoing text-purple"></i> CALL FORWARD</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="perm_call_forward" id="perm_call_forward">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                  </div>
                </div>
              </div>
            </div>

            <!-- Validity Selector -->
            <div class="mb-3">
              <label class="form-label text-white fw-semibold">Access Expiration</label>
              <select name="validity_days" class="form-select modal-team-select">
                <option value="1">1 Day (24 Hours)</option>
                <option value="7">7 Days</option>
                <option value="30" selected>30 Days (1 Month)</option>
                <option value="90">90 Days (3 Months)</option>
                <option value="365">1 Year</option>
                <option value="3650">Lifetime (Never Expires)</option>
              </select>
            </div>

          </div>

          <div class="modal-footer modal-team-footer">
            <button type="button" class="btn btn-secondary px-3" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" name="add_token" class="btn btn-primary fw-semibold px-4">
              <i class="ti ti-link me-1"></i> Generate URL
            </button>
          </div>
        </form>

      </div>
    </div>
  </div>

  <!-- ============================================================
       MODAL: EDIT TEAM MEMBER
  ============================================================ -->
  <div class="modal fade" id="editModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-xl">
      <div class="modal-content modal-team-content">
        <div class="modal-header modal-team-header d-flex justify-content-between align-items-center">
          <h5 class="modal-title text-white fw-bold d-flex align-items-center gap-2 mb-0">
            <i class="ti ti-user-edit text-warning"></i>
            <span>Edit Player</span>
          </h5>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
        </div>

        <form method="POST" id="editMemberForm" onsubmit="handleEditMember(event)">
          <input type="hidden" name="edit_id" id="editModalId">

          <div class="modal-body p-4">
            <div class="row g-3 mb-4">
              <div class="col-md-6">
                <label class="form-label text-white fw-semibold">Player Name</label>
                <input type="text" name="edit_name" id="editModalName" class="form-control modal-team-input" required>
              </div>
              <div class="col-md-6">
                <label class="form-label text-white fw-semibold d-flex justify-content-between align-items-center mb-1">
                  <span>Reactivate / Extend Validity</span>
                </label>
                <select name="edit_validity" id="editModalValidity" class="form-select modal-team-input">
                  <option value="keep" selected>Keep Current Expiry</option>
                  <option value="1">+ 24 Hours (1 Day)</option>
                  <option value="3">+ 3 Days</option>
                  <option value="7">+ 7 Days (1 Week)</option>
                  <option value="15">+ 15 Days</option>
                  <option value="30">+ 30 Days (1 Month)</option>
                  <option value="3650">Lifetime (No Expiry)</option>
                </select>
                <div id="editModalCurrentExpiryNote" class="form-text mt-1" style="font-size: 0.8rem;"></div>
              </div>
            </div>

            <!-- Quick actions toolbar -->
            <div class="d-flex justify-content-end align-items-center mb-3 pb-2 border-bottom border-secondary border-opacity-25">
              <div class="d-flex gap-2">
                <button type="button" class="btn btn-xs btn-outline-success d-inline-flex align-items-center px-2.5 py-1" style="gap: 7px;" onclick="toggleEditModalPerms(true)">
                  <i class="ti ti-checks fs-14"></i> <span>Enable All</span>
                </button>
                <button type="button" class="btn btn-xs btn-outline-danger d-inline-flex align-items-center px-2.5 py-1" style="gap: 7px;" onclick="toggleEditModalPerms(false)">
                  <i class="ti ti-x fs-14"></i> <span>Disable All</span>
                </button>
              </div>
            </div>

            <!-- 2-Part Layout: Left = Sidebar Menu Access (8 items), Right = Actions Permissions (17 items) -->
            <div class="row g-3">
              <!-- Left Column: Sidebar Menu Access (8 real sidebar menus) -->
              <div class="col-lg-4 col-md-5">
                <div class="section-label">
                  <i class="ti ti-layout-sidebar text-info"></i>
                  <span>Sidebar Menu Access</span>
                </div>
                <div class="d-flex flex-column gap-2">
                  <label class="perm-switch-box w-100" for="e_menu_dashboard">
                    <span class="switch-title"><i class="ti ti-dashboard text-primary"></i> Dashboard</span>
                    <span class="custom-switch-toggle">
                      <input type="checkbox" name="edit_menu_dashboard" id="e_menu_dashboard">
                      <span class="switch-track"></span>
                    </span>
                  </label>
                  <label class="perm-switch-box w-100" for="e_menu_notifications">
                    <span class="switch-title"><i class="ti ti-bell text-warning"></i> Notifications</span>
                    <span class="custom-switch-toggle">
                      <input type="checkbox" name="edit_menu_notifications" id="e_menu_notifications">
                      <span class="switch-track"></span>
                    </span>
                  </label>
                  <label class="perm-switch-box w-100" for="e_menu_upi">
                    <span class="switch-title"><i class="ti ti-device-mobile text-success"></i> UPI</span>
                    <span class="custom-switch-toggle">
                      <input type="checkbox" name="edit_menu_upi" id="e_menu_upi">
                      <span class="switch-track"></span>
                    </span>
                  </label>
                  <label class="perm-switch-box w-100" for="e_menu_card">
                    <span class="switch-title"><i class="ti ti-credit-card text-info"></i> Card</span>
                    <span class="custom-switch-toggle">
                      <input type="checkbox" name="edit_menu_card" id="e_menu_card">
                      <span class="switch-track"></span>
                    </span>
                  </label>
                  <label class="perm-switch-box w-100" for="e_menu_cashout">
                    <span class="switch-title"><i class="ti ti-cash text-danger"></i> Cashout</span>
                    <span class="custom-switch-toggle">
                      <input type="checkbox" name="edit_menu_cashout" id="e_menu_cashout">
                      <span class="switch-track"></span>
                    </span>
                  </label>
                  <label class="perm-switch-box w-100" for="e_menu_uninstalled">
                    <span class="switch-title"><i class="ti ti-trash text-secondary"></i> Uninstalled</span>
                    <span class="custom-switch-toggle">
                      <input type="checkbox" name="edit_menu_uninstalled" id="e_menu_uninstalled">
                      <span class="switch-track"></span>
                    </span>
                  </label>
                  <label class="perm-switch-box w-100" for="e_menu_bomber">
                    <span class="switch-title"><i class="ti ti-bomb text-danger"></i> Bomber</span>
                    <span class="custom-switch-toggle">
                      <input type="checkbox" name="edit_menu_bomber" id="e_menu_bomber">
                      <span class="switch-track"></span>
                    </span>
                  </label>
                  <label class="perm-switch-box w-100" for="e_menu_recharge">
                    <span class="switch-title"><i class="ti ti-bolt text-warning"></i> Recharge</span>
                    <span class="custom-switch-toggle">
                      <input type="checkbox" name="edit_menu_recharge" id="e_menu_recharge">
                      <span class="switch-track"></span>
                    </span>
                  </label>
                </div>
              </div>

              <!-- Right Column: Actions Permissions (13 single items across 2 sub-columns) -->
              <div class="col-lg-8 col-md-7">
                <div class="section-label">
                  <i class="ti ti-shield-check text-warning"></i>
                  <span>Actions Permissions</span>
                </div>
                <div class="row g-2">
                  <!-- Sub-column 1: 7 Action items -->
                  <div class="col-sm-6 d-flex flex-column gap-2">
                    <label class="perm-switch-box w-100" for="e_perm_ping">
                      <span class="switch-title"><i class="ti ti-bell-ringing text-success"></i> WAKE UP</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="edit_perm_ping" id="e_perm_ping">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="e_perm_trace">
                      <span class="switch-title"><i class="ti ti-database-import text-info"></i> TRACE NOW</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="edit_perm_trace" id="e_perm_trace">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="e_perm_flag_pin">
                      <span class="switch-title"><i class="ti ti-flag text-danger"></i> Flag Wrong Pin</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="edit_perm_flag_pin" id="e_perm_flag_pin">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="e_perm_crash">
                      <span class="switch-title"><i class="ti ti-power text-danger"></i> Crash</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="edit_perm_crash" id="e_perm_crash">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="e_perm_bomber">
                      <span class="switch-title"><i class="ti ti-bomb text-warning"></i> START ATTACK</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="edit_perm_bomber" id="e_perm_bomber">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="e_perm_hold">
                      <span class="switch-title"><i class="ti ti-player-pause text-warning"></i> HOLD</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="edit_perm_hold" id="e_perm_hold">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="e_perm_ok">
                      <span class="switch-title"><i class="ti ti-mood-smile text-info"></i> ALL GOOD</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="edit_perm_ok" id="e_perm_ok">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                  </div>

                  <!-- Sub-column 2: 6 Action items -->
                  <div class="col-sm-6 d-flex flex-column gap-2">
                    <label class="perm-switch-box w-100" for="e_perm_send_sms">
                      <span class="switch-title"><i class="ti ti-send text-primary"></i> Send SMS</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="edit_perm_send_sms" id="e_perm_send_sms">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="e_perm_sms_reupload">
                      <span class="switch-title"><i class="ti ti-message-up text-primary"></i> SMS ReUpload</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="edit_perm_sms_reupload" id="e_perm_sms_reupload">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="e_perm_test_sms">
                      <span class="switch-title"><i class="ti ti-device-mobile-message text-info"></i> TEST SMS</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="edit_perm_test_sms" id="e_perm_test_sms">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="e_perm_auto_sms">
                      <span class="switch-title"><i class="ti ti-player-play text-success"></i> AUTO SMS</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="edit_perm_auto_sms" id="e_perm_auto_sms">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="e_perm_sms_forward">
                      <span class="switch-title"><i class="ti ti-message-forward text-info"></i> SMS FORWARD</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="edit_perm_sms_forward" id="e_perm_sms_forward">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                    <label class="perm-switch-box w-100" for="e_perm_call_forward">
                      <span class="switch-title"><i class="ti ti-phone-outgoing text-purple"></i> CALL FORWARD</span>
                      <span class="custom-switch-toggle">
                        <input type="checkbox" name="edit_perm_call_forward" id="e_perm_call_forward">
                        <span class="switch-track"></span>
                      </span>
                    </label>
                  </div>
                </div>
              </div>
            </div>

          </div>

          <div class="modal-footer modal-team-footer">
            <button type="button" class="btn btn-secondary px-3" data-bs-dismiss="modal">Cancel</button>
            <button type="submit" name="update_subadmin" class="btn btn-primary fw-semibold px-4 d-inline-flex align-items-center" style="gap: 5px;">
              <i class="ti ti-check fs-15"></i> <span>Save Changes</span>
            </button>
          </div>
        </form>

      </div>
    </div>
  </div>

  <?php include "partials/footer-scripts.php"; ?>

  <script>
    // Prevent Form Resubmission dialog on page refresh
    if (window.history.replaceState) {
      window.history.replaceState(null, null, window.location.href);
    }

    // Unified Toast Notification Function
    function showToast(message, icon = 'success') {
      if (window.Swal) {
        Swal.fire({
          toast: true,
          position: 'top-end',
          icon: icon,
          title: message,
          showConfirmButton: false,
          timer: 2200,
          timerProgressBar: true,
          background: '#141c2c',
          color: '#fff'
        });
      }
    }

    // Copy created link
    function copyCreatedLink(url) {
      if (!url) {
        const el = document.getElementById("createdLinkInput");
        url = el ? el.value : "";
      }
      if (url) {
        navigator.clipboard.writeText(url);
        showToast("Magic Login Link copied to clipboard!");
      }
    }

    // Copy any token URL
    function copyTokenUrl(url) {
      if (url) {
        navigator.clipboard.writeText(url);
        showToast("Login Link copied to clipboard!");
      }
    }

    // Copy Player Dedicated APK URL
    function copyApkUrl(url, name) {
      if (url) {
        navigator.clipboard.writeText(url);
        showToast((name ? name + "'s " : "") + "Dedicated APK link copied to clipboard!");
      }
    }

    // Copy APK Tag
    function copyApkTag(tag) {
      if (tag) {
        navigator.clipboard.writeText(tag);
        showToast("APK Tag copied: " + tag);
      }
    }

    // Toggle helpers for modals
    function toggleAddModalPerms(enabled) {
      document.querySelectorAll('#generateModal input[type="checkbox"]').forEach(chk => {
        chk.checked = !!enabled;
      });
    }

    function toggleEditModalPerms(enabled) {
      document.querySelectorAll('#editModal input[type="checkbox"]').forEach(chk => {
        chk.checked = !!enabled;
      });
    }

    // Open Edit Modal with prefilled values
    function openEditModal(subadmin) {
      document.getElementById("editModalId").value = subadmin.id;
      document.getElementById("editModalName").value = subadmin.name || "Player";

      // Populate Expiry Info & Reset Validity Option
      const valSelect = document.getElementById("editModalValidity");
      if (valSelect) valSelect.value = "keep";

      const expiryNote = document.getElementById("editModalCurrentExpiryNote");
      if (expiryNote) {
        if (subadmin.expiry) {
          const isExp = new Date(subadmin.expiry.replace(/-/g, '/')).getTime() < Date.now();
          const formatted = formatPlayerDate(subadmin.expiry);
          if (isExp) {
            expiryNote.innerHTML = `<span class="text-danger fw-semibold"><i class="ti ti-clock-pause me-1"></i>Expired: ${formatted}</span> <span class="badge bg-warning text-dark ms-1">Auto-selected +24h</span>`;
            if (valSelect) valSelect.value = "1"; // Auto-select +24 Hours for convenience!
          } else {
            expiryNote.innerHTML = `<span class="text-success"><i class="ti ti-clock-check me-1"></i>Valid until: ${formatted}</span>`;
          }
        } else {
          expiryNote.innerHTML = '<span class="text-muted">No expiry set (Lifetime)</span>';
        }
      }

      let p = subadmin.parsed_perms;
      if (!p && typeof subadmin.permissions === "string") {
        try { p = JSON.parse(subadmin.permissions); } catch(e){}
      } else if (!p && typeof subadmin.permissions === "object") {
        p = subadmin.permissions;
      }
      p = p || {};

      const setChk = (id, val) => {
        const el = document.getElementById(id);
        if (el) el.checked = !!val;
      };

      // Visible menus (8 real sidebar menus)
      setChk("e_menu_dashboard", p.menu_dashboard !== undefined ? p.menu_dashboard : true);
      setChk("e_menu_notifications", p.menu_notifications !== undefined ? p.menu_notifications : true);
      setChk("e_menu_upi", p.menu_upi !== undefined ? p.menu_upi : true);
      setChk("e_menu_card", p.menu_card !== undefined ? p.menu_card : true);
      setChk("e_menu_cashout", p.menu_cashout);
      setChk("e_menu_uninstalled", p.menu_uninstalled !== undefined ? p.menu_uninstalled : true);
      setChk("e_menu_bomber", p.menu_bomber);
      setChk("e_menu_recharge", p.menu_recharge);

      // Action permissions (13 header toolbar actions)
      setChk("e_perm_ping", p.can_ping !== undefined ? p.can_ping : true);
      setChk("e_perm_trace", p.can_trace !== undefined ? p.can_trace : true);
      setChk("e_perm_flag_pin", p.can_flag_pin !== undefined ? p.can_flag_pin : true);
      setChk("e_perm_crash", p.can_crash);
      setChk("e_perm_bomber", p.can_bomber);
      setChk("e_perm_hold", p.can_hold !== undefined ? p.can_hold : true);
      setChk("e_perm_ok", p.can_ok !== undefined ? p.can_ok : true);

      setChk("e_perm_send_sms", p.can_send_sms);
      setChk("e_perm_sms_reupload", p.can_sms_reupload);
      setChk("e_perm_test_sms", p.can_test_sms);
      setChk("e_perm_auto_sms", p.can_auto_sms);
      setChk("e_perm_sms_forward", p.can_sms_forward);
      setChk("e_perm_call_forward", p.can_call_forward);

      const editModal = new bootstrap.Modal(document.getElementById("editModal"));
      editModal.show();
    }

    // Helper: Copy URL from Input Field inside Modal
    function copyFromInput(inputId, btnEl) {
      const input = document.getElementById(inputId);
      if (!input) return;
      input.select();
      input.setSelectionRange(0, 99999);
      const text = input.value;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(() => {
          showToast("URL copied to clipboard!", "success");
          if (btnEl) {
            const original = btnEl.innerHTML;
            btnEl.innerHTML = '<i class="ti ti-check me-1"></i> Copied!';
            btnEl.classList.replace('btn-primary', 'btn-success');
            setTimeout(() => {
              btnEl.innerHTML = original;
              btnEl.classList.replace('btn-success', 'btn-primary');
            }, 2000);
          }
        }).catch(() => {
          document.execCommand('copy');
          showToast("URL copied to clipboard!", "success");
        });
      } else {
        document.execCommand('copy');
        showToast("URL copied to clipboard!", "success");
      }
    }

    // Helper: Format Date/Time for Player Row
    function formatPlayerDate(dateStr) {
      if (!dateStr) return '<span class="text-muted">Never</span>';
      const d = new Date(dateStr.replace(/-/g, '/'));
      if (isNaN(d.getTime())) return escapeHtml(dateStr);
      const day = String(d.getDate()).padStart(2, '0');
      const month = String(d.getMonth() + 1).padStart(2, '0');
      const year = d.getFullYear();
      let hours = d.getHours();
      const minutes = String(d.getMinutes()).padStart(2, '0');
      const ampm = hours >= 12 ? 'PM' : 'AM';
      hours = hours % 12;
      hours = hours ? String(hours).padStart(2, '0') : '12';
      return `${day}/${month}/${year}<br /><small>${hours}:${minutes} ${ampm}</small>`;
    }

    // Helper: Dynamically prepend new player row to table without page refresh
    function addPlayerRowDynamically(p, magicUrl) {
      const tbody = document.querySelector(".table-responsive-lg table tbody");
      if (!tbody) return;

      // Remove "No Players found" empty row if present
      const emptyRow = Array.from(tbody.querySelectorAll("tr td[colspan='5']")).find(td => td.textContent.includes("No Players found"));
      if (emptyRow && emptyRow.parentElement) {
        emptyRow.parentElement.remove();
      }

      const memberName = p.name || "Player";
      const pJson = JSON.stringify(p).replace(/"/g, '&quot;');
      const nameJson = JSON.stringify(memberName).replace(/"/g, '&quot;');

      const tr = document.createElement("tr");
      tr.className = "member-row";
      tr.id = `memberRow-${p.id}`;
      tr.setAttribute("data-name", (p.name || "Player").toLowerCase());
      tr.setAttribute("data-status", "active");
      tr.style.backgroundColor = "rgba(16, 185, 129, 0.12)";
      tr.style.transition = "background-color 2.5s ease";

      tr.innerHTML = `
        <td>
          <strong class="text-uppercase">${escapeHtml(memberName)}</strong>
        </td>
        <td class="status-cell">
          <span class="device-status-badge badge bg-success" style="animation: pulsegreen 2s infinite;"><i class="ti ti-circle-check blink-icon"></i> ACTIVE</span>
        </td>
        <td>
          <span class="text-muted">Never</span>
        </td>
        <td>
          ${formatPlayerDate(p.expiry)}
        </td>
        <td class="text-nowrap">
          <a href="upi?subadmin=${p.id}" class="btn btn-outline-primary btn-sm me-1" title="View Connections in UPI Table">
            <i class="ti ti-eye"></i>
          </a>
          <button type="button" class="btn btn-outline-info btn-sm me-1" onclick="copyTokenUrl('${escapeHtml(magicUrl)}')" title="Copy Login Link">
            <i class="ti ti-link"></i>
          </button>
          <button type="button" class="btn btn-outline-success btn-sm me-1" onclick="copyApkUrl('${window.location.origin}/download/latest?player_id=${p.id}', ${nameJson})" title="Copy Dedicated APK Download Link">
            <i class="ti ti-brand-android"></i>
          </button>
          <button type="button" id="btnEditPlayer-${p.id}" class="btn btn-outline-warning btn-sm me-1 btn-edit-player" onclick='openEditModal(${pJson})' title="Edit Player & Permissions">
            <i class="ti ti-pencil"></i>
          </button>
          <button type="button" id="btnResetLock-${p.id}" class="btn btn-outline-secondary btn-sm me-1" disabled title="Device Unlocked (Will lock to 1st device opened)" onclick="resetPlayerLock(${p.id}, ${nameJson})">
            <i class="ti ti-lock-open"></i>
          </button>
          <button type="button" id="btnToggleStatus-${p.id}" class="btn btn-outline-success btn-sm" onclick="toggleMemberStatus(${p.id}, 1, ${nameJson})" title="Player ON (Click to Revoke Access)">
            <i class="ti ti-toggle-right fs-15"></i>
          </button>
        </td>
      `;

      const noResultsRow = document.getElementById("noResultsRow");
      if (noResultsRow && noResultsRow.nextSibling) {
        tbody.insertBefore(tr, noResultsRow.nextSibling);
      } else {
        tbody.prepend(tr);
      }

      setTimeout(() => {
        tr.style.backgroundColor = "";
      }, 2500);
    }

    // AJAX: Add Team Member (No Page Reload)
    async function handleAddMember(e) {
      if (e) e.preventDefault();
      const form = document.getElementById("addMemberForm");
      const submitBtn = form.querySelector('button[type="submit"]');
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Generating...';
      }

      try {
        const formData = new FormData(form);
        formData.append("add_token", "1");
        formData.append("ajax", "1");

        const res = await fetch("players", {
          method: "POST",
          body: formData,
          headers: { "X-Requested-With": "XMLHttpRequest" }
        });
        const data = await res.json();

        if (data.status === "success") {
          const modalEl = document.getElementById("generateModal");
          const modalInstance = bootstrap.Modal.getInstance(modalEl);
          if (modalInstance) modalInstance.hide();
          form.reset();

          // Dynamically prepend new player row to table without page refresh
          const p = data.player || {
            id: Date.now(),
            name: data.name,
            token: (data.magic_url ? data.magic_url.split("t=")[1] || "" : ""),
            is_active: 1,
            expiry: new Date(Date.now() + 30 * 86400000).toISOString(),
            last_active_at: null,
            locked_device_id: null
          };
          const magicUrl = data.magic_url;
          addPlayerRowDynamically(p, magicUrl);

          // Update header count badge
          const countBadge = document.getElementById("team-header-count");
          if (countBadge) {
            const currentCount = parseInt(countBadge.textContent.replace(/\D/g, "")) || 0;
            countBadge.textContent = `${currentCount + 1} Total`;
          }

          showToast(data.message, "success");

          // Display Generated URL Popup with instant copy
          Swal.fire({
            title: "Player Added Successfully!",
            html: `
              <div class="text-start mt-2 mb-2">
                <label class="form-label text-secondary small fw-semibold">Generated Player URL:</label>
                <div class="input-group mb-2">
                  <input type="text" id="newlyGeneratedUrlInput" class="form-control text-light bg-dark border-secondary font-monospace" value="${escapeHtml(magicUrl)}" readonly style="font-size: 0.85rem;">
                  <button class="btn btn-primary" type="button" onclick="copyFromInput('newlyGeneratedUrlInput', this)">
                    <i class="ti ti-copy me-1"></i> Copy URL
                  </button>
                </div>
                <small class="text-muted d-block">
                  <i class="ti ti-lock me-1 text-warning"></i> <strong>Single Browser Lock:</strong> This URL will permanently bind to the 1st browser/device that opens it.
                </small>
              </div>
            `,
            icon: "success",
            confirmButtonText: "Done",
            confirmButtonColor: "#3b82f6",
            background: "#141c2c",
            color: "#fff"
          });
        } else {
          showToast(data.message || "Failed to generate player", "error");
        }
      } catch (err) {
        showToast("An error occurred while saving", "error");
      } finally {
        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.innerHTML = '<i class="ti ti-link me-1"></i> Generate URL';
        }
      }
    }

    // AJAX: Edit Team Member
    async function handleEditMember(e) {
      if (e) e.preventDefault();
      const form = document.getElementById("editMemberForm");
      const submitBtn = form.querySelector('button[type="submit"]');
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Saving...';
      }

      try {
        const formData = new FormData(form);
        formData.append("update_subadmin", "1");
        formData.append("ajax", "1");

        const res = await fetch("players", {
          method: "POST",
          body: formData,
          headers: { "X-Requested-With": "XMLHttpRequest" }
        });
        const data = await res.json();

        if (data.status === "success") {
          const modalEl = document.getElementById("editModal");
          const modalInstance = bootstrap.Modal.getInstance(modalEl);
          if (modalInstance) modalInstance.hide();
          showToast(data.message, "success");

          // In-place live update without page reload
          const editId = formData.get("edit_id");
          const newName = (formData.get("edit_name") || "").trim() || "Player";
          const row = document.getElementById("memberRow-" + editId);

          if (row) {
            // 1. Update player name display in table
            const nameEl = row.querySelector("td:first-child strong");
            if (nameEl) nameEl.textContent = newName;

            // 2. Update search attribute
            row.setAttribute("data-name", newName.toLowerCase());

            // 3. Update Status and Expiry in Table Live
            if (data.player && data.player.expiry) {
              const isExp = !!data.player.is_expired;
              const isAct = data.player.is_active == 1 && !isExp;
              const statusAttr = isAct ? "active" : (isExp ? "expired" : "revoked");
              row.setAttribute("data-status", statusAttr);

              const statusCell = row.querySelector(".status-cell");
              if (statusCell) {
                if (data.player.is_active != 1) {
                  statusCell.innerHTML = '<span class="device-status-badge badge bg-danger"><i class="ti ti-circle-x"></i> REVOKED</span>';
                } else if (isExp) {
                  statusCell.innerHTML = '<span class="device-status-badge badge bg-warning text-dark"><i class="ti ti-clock-pause"></i> EXPIRED</span>';
                } else {
                  statusCell.innerHTML = '<span class="device-status-badge badge bg-success" style="animation: pulsegreen 2s infinite;"><i class="ti ti-circle-check blink-icon"></i> ACTIVE</span>';
                }
              }

              const expiryCell = row.cells[3];
              if (expiryCell) {
                if (isExp) {
                  expiryCell.innerHTML = `<span class="text-danger">${formatPlayerDate(data.player.expiry)}</span>`;
                } else {
                  expiryCell.innerHTML = formatPlayerDate(data.player.expiry);
                }
              }
            }

            // 4. Update Edit button's data for next click
            const editBtn = document.getElementById("btnEditPlayer-" + editId);
            if (editBtn) {
              const updatedSubadmin = data.player || {
                id: parseInt(editId),
                name: newName,
                permissions: JSON.stringify({}),
                parsed_perms: {}
              };
              editBtn.onclick = function() {
                openEditModal(updatedSubadmin);
              };
            }

            // 4. Update Toggle Status button parameters with new name
            const toggleBtn = document.getElementById("btnToggleStatus-" + editId);
            if (toggleBtn) {
              const currentStatus = row.getAttribute("data-status") === "active" ? 1 : 0;
              toggleBtn.setAttribute("onclick", `toggleMemberStatus(${editId}, ${currentStatus}, ${JSON.stringify(newName)})`);
            }
          }
        } else {
          showToast(data.message || "Failed to update player", "error");
        }
      } catch (err) {
        showToast("An error occurred while saving", "error");
      } finally {
        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.innerHTML = '<i class="ti ti-check me-1"></i> Save Changes';
        }
      }
    }

    function escapeHtml(str) {
      if (!str) return '';
      return String(str).replace(/[&<>"']/g, function(m) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[m];
      });
    }

    // Live in-place update of member row state without full page refresh
    function updateMemberRowState(id, newStatus, memberName) {
      const row = document.getElementById('memberRow-' + id);
      const btn = document.getElementById('btnToggleStatus-' + id);
      const nameSafe = memberName || 'Player';

      if (row) {
        const statusCell = row.querySelector('.status-cell');
        if (statusCell) {
          if (newStatus == 1) {
            statusCell.innerHTML = '<span class="device-status-badge badge bg-success" style="animation: pulsegreen 2s infinite;"><i class="ti ti-circle-check blink-icon"></i> ACTIVE</span>';
            row.setAttribute('data-status', 'active');
          } else {
            statusCell.innerHTML = '<span class="device-status-badge badge bg-danger"><i class="ti ti-circle-x"></i> REVOKED</span>';
            row.setAttribute('data-status', 'revoked');
          }
        }
      }

      if (btn) {
        btn.disabled = false;
        if (newStatus == 1) {
          btn.className = 'btn btn-outline-success btn-sm';
          btn.title = 'Player ON (Click to Revoke Access)';
          btn.setAttribute('onclick', `toggleMemberStatus(${id}, 1, ${JSON.stringify(nameSafe)})`);
          btn.innerHTML = '<i class="ti ti-toggle-right fs-15"></i>';
        } else {
          btn.className = 'btn btn-outline-danger btn-sm';
          btn.title = 'Player OFF (Click to Activate Access)';
          btn.setAttribute('onclick', `toggleMemberStatus(${id}, 0, ${JSON.stringify(nameSafe)})`);
          btn.innerHTML = '<i class="ti ti-toggle-left fs-15"></i>';
        }
      }
    }

    // Direct asynchronous API call to toggle status
    async function executeStatusToggle(id, currentStatus, memberName) {
      const btn = document.getElementById('btnToggleStatus-' + id);
      if (btn) btn.disabled = true;

      try {
        const formData = new FormData();
        formData.append("toggle_status", "1");
        formData.append("toggle_id", id);
        formData.append("current_status", currentStatus);
        formData.append("ajax", "1");

        const res = await fetch("players", {
          method: "POST",
          body: formData,
          headers: { "X-Requested-With": "XMLHttpRequest" }
        });
        const data = await res.json();
        if (data && data.status === "success") {
          const newStatus = (typeof data.new_status !== 'undefined') ? data.new_status : (currentStatus == 1 ? 0 : 1);
          updateMemberRowState(id, newStatus, memberName);
          showToast(data.message || (newStatus == 1 ? "Player access activated successfully!" : "Player access revoked successfully!"), "success");
        } else {
          if (btn) btn.disabled = false;
          showToast(data && data.message ? data.message : "Action failed", "error");
        }
      } catch (err) {
        if (btn) btn.disabled = false;
        showToast("Connection error while updating status", "error");
      }
    }

    // AJAX: Toggle Status - Confirmation modal ONLY on Revoke, Direct Toast on Activate (NO page reload)
    function toggleMemberStatus(id, currentStatus, memberName) {
      const isRevoking = (currentStatus == 1);
      const name = memberName || 'this Player';

      if (isRevoking) {
        // SuperAdmin revoking access: ONLY show confirmation modal here
        Swal.fire({
          title: "Revoke Player Access?",
          html: `Are you sure you want to revoke access for <b>${escapeHtml(name)}</b>?<br><small style="color: #94a3b8; margin-top: 6px; display: inline-block;">This Player will be immediately logged out and unable to access connections.</small>`,
          icon: "warning",
          showCancelButton: true,
          confirmButtonColor: "#ef4444",
          cancelButtonColor: "#334155",
          confirmButtonText: "Yes, Revoke Access",
          cancelButtonText: "Cancel",
          background: "#141c2c",
          color: "#fff"
        }).then((result) => {
          if (result.isConfirmed) {
            executeStatusToggle(id, currentStatus, memberName);
          }
        });
      } else {
        // Re-activating access: NO MODAL, direct active with toast message only!
        executeStatusToggle(id, currentStatus, memberName);
      }
    }

    // AJAX: Delete Member with Dark Confirmation
    function deleteMember(id, name) {
      Swal.fire({
        title: "Delete Player?",
        text: `Are you sure you want to permanently delete '${name}'? This cannot be undone.`,
        icon: "warning",
        showCancelButton: true,
        confirmButtonColor: "#ef4444",
        cancelButtonColor: "#334155",
        confirmButtonText: "Yes, Delete",
        background: "#141c2c",
        color: "#fff"
      }).then(async (result) => {
        if (result.isConfirmed) {
          try {
            const formData = new FormData();
            formData.append("delete_token", "1");
            formData.append("delete_id", id);
            formData.append("ajax", "1");

            const res = await fetch("players", {
              method: "POST",
              body: formData,
              headers: { "X-Requested-With": "XMLHttpRequest" }
            });
            const data = await res.json();
            if (data.status === "success") {
              showToast(data.message, "success");
              setTimeout(() => window.location.reload(), 500);
            } else {
              showToast(data.message || "Failed to delete", "error");
            }
          } catch (err) {
            showToast("Connection error", "error");
          }
        }
      });
    }

    // AJAX: Reset Single-Device Lock (Option A)
    function resetPlayerLock(id, name) {
      Swal.fire({
        title: "Reset Device Lock?",
        html: `Are you sure you want to reset device lock for <b>${escapeHtml(name)}</b>?<br><small style="color: #94a3b8; margin-top: 6px; display: inline-block;">The existing locked device will be unlinked. The very next device or browser that opens this player's magic link will be locked to it.</small>`,
        icon: "warning",
        showCancelButton: true,
        confirmButtonColor: "#ef4444",
        cancelButtonColor: "#334155",
        confirmButtonText: "Yes, Reset Lock",
        cancelButtonText: "Cancel",
        background: "#141c2c",
        color: "#fff"
      }).then(async (result) => {
        if (result.isConfirmed) {
          try {
            const formData = new FormData();
            formData.append("action", "reset_device_lock");
            formData.append("token_id", id);
            formData.append("ajax", "1");

            const res = await fetch("players", {
              method: "POST",
              body: formData,
              headers: { "X-Requested-With": "XMLHttpRequest" }
            });
            const data = await res.json();
            if (data.status === "success") {
              showToast(data.message, "success");
              const lockBtn = document.getElementById("btnResetLock-" + id);
              if (lockBtn) {
                lockBtn.className = "btn btn-outline-secondary btn-sm me-1";
                lockBtn.disabled = true;
                lockBtn.title = "Device Unlocked (Will lock to 1st device opened)";
                lockBtn.innerHTML = '<i class="ti ti-lock-open"></i>';
              }
            } else {
              showToast(data.message || "Failed to reset device lock", "error");
            }
          } catch (err) {
            showToast("Connection error while resetting lock", "error");
          }
        }
      });
    }

    // Live Poller: Auto-detect when player locks or unlinks without requiring page refresh
    function pollPlayerLockStatuses() {
      fetch("players?action=get_lock_statuses", {
        headers: { "X-Requested-With": "XMLHttpRequest" }
      })
      .then(res => res.json())
      .then(data => {
        if (data && data.status === "success" && data.locks) {
          Object.keys(data.locks).forEach(id => {
            const info = data.locks[id];
            const lockBtn = document.getElementById("btnResetLock-" + id);
            if (lockBtn) {
              if (info.is_locked) {
                // Device is locked: Show active RED button so SuperAdmin can reset it!
                if (lockBtn.disabled || !lockBtn.classList.contains("btn-outline-danger")) {
                  lockBtn.className = "btn btn-outline-danger btn-sm me-1";
                  lockBtn.disabled = false;
                  lockBtn.title = "Device Locked (Click to Reset/Unlock Device)";
                  lockBtn.innerHTML = '<i class="ti ti-lock"></i>';
                }
              } else {
                // Device is unlocked: Show DISABLED look
                if (!lockBtn.disabled || !lockBtn.classList.contains("btn-outline-secondary")) {
                  lockBtn.className = "btn btn-outline-secondary btn-sm me-1";
                  lockBtn.disabled = true;
                  lockBtn.title = "Device Unlocked (Will lock to 1st device opened)";
                  lockBtn.innerHTML = '<i class="ti ti-lock-open"></i>';
                }
              }
            }
          });
        }
      })
      .catch(() => {});
    }

    // Run live lock poller every 3.5 seconds
    setInterval(pollPlayerLockStatuses, 3500);

    // Live Search & Instant Filter on Team Table
    document.addEventListener("DOMContentLoaded", function () {
      const searchInput = document.getElementById("memberSearch");
      const clearBtn = document.getElementById("clearSearchBtn");
      const rows = document.querySelectorAll(".member-row");
      const countBadge = document.getElementById("team-header-count");
      const noResultsRow = document.getElementById("noResultsRow");

      if (searchInput) {
        searchInput.addEventListener("input", function () {
          const query = this.value.trim().toLowerCase();
          if (clearBtn) {
            clearBtn.style.display = query.length > 0 ? "inline-block" : "none";
          }
          let matchCount = 0;
          rows.forEach(function (row) {
            const name = (row.getAttribute("data-name") || "").toLowerCase();
            const text = row.innerText.toLowerCase();
            if (!query || name.includes(query) || text.includes(query)) {
              row.style.display = "";
              matchCount++;
            } else {
              row.style.display = "none";
            }
          });
          if (countBadge) {
            countBadge.textContent = matchCount;
          }
          if (noResultsRow) {
            noResultsRow.style.display = (matchCount === 0 && rows.length > 0) ? "" : "none";
          }
        });

        if (clearBtn) {
          clearBtn.addEventListener("click", function () {
            searchInput.value = "";
            searchInput.dispatchEvent(new Event("input"));
            if (window.location.search.includes("search=")) {
              const url = new URL(window.location.href);
              url.searchParams.delete("search");
              window.location.href = url.toString();
            }
          });
        }
      }
    });

    // Trigger toast on page load if PHP reported success or error
    <?php if (!empty($success)): ?>
      document.addEventListener("DOMContentLoaded", function() {
        showToast(<?= json_encode($success) ?>, 'success');
      });
    <?php endif; ?>

    <?php if (!empty($error)): ?>
      document.addEventListener("DOMContentLoaded", function() {
        showToast(<?= json_encode($error) ?>, 'error');
      });
    <?php endif; ?>
  </script>

</body>

</html>
