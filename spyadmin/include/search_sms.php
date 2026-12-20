<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/session_check.php';
require_once __DIR__ . '/child_auth_helper.php';

$auth = requireAdminSession($conn);
$isSuperAdmin = !empty($auth['is_superadmin']);
$permissions = $auth['permissions'] ?? [];

$device_id = $_POST['device_id'] ?? '';
$q = trim($_POST['q'] ?? '');

if (!$device_id) {
    echo "<tr><td colspan='7' class='text-center text-danger'>Missing device</td></tr>";
    exit;
}

if (!$isSuperAdmin) {
    $canViewSms = isset($permissions['can_view_sms']) ? (bool)$permissions['can_view_sms'] : true;
    if (!$canViewSms) {
        echo "<tr><td colspan='7' class='text-center py-4 text-warning'><i class='ti ti-lock me-1'></i>You do not have permission to view SMS.</td></tr>";
        exit;
    }
    $devRecord = verifySubAdminDeviceAccess($conn, $auth, $device_id);
    if (!$devRecord) {
        http_response_code(403);
        echo "<tr><td colspan='7' class='text-center py-4 text-danger'><i class='ti ti-alert-triangle me-1'></i>Access Denied: Device not assigned to you.</td></tr>";
        exit;
    }
    if (!empty($devRecord['is_frozen'])) {
        echo "<tr><td colspan='7' class='text-center py-4 text-danger'><i class='ti ti-trash-x me-1'></i>Device unreachable: Application service has been removed or uninstalled.</td></tr>";
        exit;
    }
}

/* Load SIM info */
$simInfo = [];
$simQuery = $conn->prepare("SELECT sim_info FROM device_data WHERE device_id = ? LIMIT 1");
$simQuery->bind_param("s", $device_id);
$simQuery->execute();
$simRaw = $simQuery->get_result()->fetch_assoc()["sim_info"] ?? "[]";
$simQuery->close();

// Log the SIM info to debug
error_log("SIM Info: " . $simRaw);

$sims = json_decode($simRaw, true) ?: [];

$stmt = $conn->prepare("
    SELECT * FROM sms_data 
    WHERE device_id = ?
      AND (address LIKE CONCAT('%', ?, '%') OR body LIKE CONCAT('%', ?, '%'))
    ORDER BY date DESC
");
$stmt->bind_param("sss", $device_id, $q, $q);
$stmt->execute();
$res = $stmt->get_result();

if ($res->num_rows === 0) {
    echo "<tr><td colspan='7' class='text-center py-4 text-muted fw-semibold'><i class='ti ti-info-circle me-1'></i>NO DATA FOUND FOR THIS DEVICE.</td></tr>";
    exit;
}

while ($sms = $res->fetch_assoc()) {

    $simSlot = ($sms['simslot'] == 0 ? "1" : "2");

    /* Find SIM Name */
    $simName = "-";
    foreach ($sims as $sim) {
        // Debugging the SIM matching logic
        error_log("Checking SIM Slot: {$sim['sim_slot']} against SMS SimSlot: {$sms['simslot']}");

        if ((int)$sim['sim_slot'] === (int)$sms['simslot']) {
            $simName = strtoupper(htmlspecialchars($sim['carrier']));
            break;
        }
    }

    // Log the simName
    error_log("SIM Name: " . $simName);

    $slot      = intval($sms['simslot']);
    $isSlot0   = ($slot == 0);
    $slotBg    = $isSlot0 ? '#2563eb' : '#f59e0b';
    $slotColor = $isSlot0 ? '#ffffff' : '#000000';
    $simBadge  = "<span class='badge' style='background:{$slotBg}; color:{$slotColor} !important; font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;'>SIM {$simSlot}</span>";

    $isIncoming = ($sms['type'] == 1);
    $typeBadge  = $isIncoming 
        ? "<span class='badge' style='background:rgba(34, 197, 94, 0.15); color:#4ade80 !important; border:1px solid rgba(34, 197, 94, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;'>INCOMING</span>"
        : "<span class='badge' style='background:rgba(168, 85, 247, 0.15); color:#c084fc !important; border:1px solid rgba(168, 85, 247, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;'>OUTGOING</span>";

    $date     = date('d-m-Y | h:i A', $sms['date']/1000);
    $address  = htmlspecialchars($sms['address']);
    $msgBody  = htmlspecialchars($sms['body'], ENT_QUOTES);
    $bodyHtml = nl2br(htmlspecialchars($sms['body']));

    echo "
    <tr data-type='{$sms['simslot']}' data-sms-type='{$sms['type']}'> 
        <td>{$simBadge}</td>
        <td class='fw-semibold' style='color:#94a3b8;'>{$simName}</td>
        <td>{$typeBadge}</td>
        <td>
            <div class='fw-semibold text-truncate' style='color:#e5e7eb; max-width:180px;'>
                <i class='ti ti-user me-1' style='color:#22c55e;'></i>
                {$address}
            </div>
        </td>
        <td class='whitespace-normal break-words' style='max-width:500px; color:#cbd5f5;'>
            {$bodyHtml}
        </td>
        <td>
            <span class='small' style='color:#94a3b8;'>
                <i class='ti ti-clock me-1'></i>{$date}
            </span>
        </td>
        <td class='text-end'>
            <button class='btn btn-sm copy-sms' style='color:#38bdf8;'
                data-message=\"{$msgBody}\" title='Copy Message'>
                <i class='ti ti-copy'></i>
            </button>
            <i class='ti ti-trash btn btn-sm cursor-pointer delete-sms ms-1' style='color:#f87171;'
                data-id='{$sms['id']}' title='Delete SMS'></i>
        </td>
    </tr>";
}

$stmt->close();
