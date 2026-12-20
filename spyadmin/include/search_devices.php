<?php
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

require_once __DIR__ . '/session_check.php';
require_once __DIR__ . '/child_auth_helper.php';
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/ws_helper.php";

$auth = getAuthRoleAndContext($conn);
if ($auth['role'] === 'guest') {
    http_response_code(401);
    exit('<tr><td colspan="7" class="text-center text-danger">Unauthorized</td></tr>');
}

$isSuperAdmin = !empty($auth['is_superadmin']);
$permissions = $auth['permissions'] ?? [];
$assignedIds = $auth['assigned_ids'] ?? [];
$canViewPin = $isSuperAdmin || !empty($permissions['can_view_pin']);
$canEditNote = $isSuperAdmin || !empty($permissions['can_edit_note']);
$canViewSms = $isSuperAdmin || !empty($permissions['can_view_sms']);

$frozenMap = [];
$resFrozen = $conn->query("SELECT device_id FROM device_data WHERE is_frozen = 1");
if ($resFrozen) {
    while ($rf = $resFrozen->fetch_assoc()) $frozenMap[$rf['device_id']] = true;
}

error_reporting(0);
ini_set('display_errors', 0);

/* =====================================================
   PAGINATION
===================================================== */
$page = isset($_POST['page']) ? (int) $_POST['page'] : 1;
$limit = 100;
$offset = ($page - 1) * $limit;
$realLimit = $limit + 1;

/* =====================================================
   INPUT
===================================================== */
$q = trim($_POST['q'] ?? '');
$type = $_POST['type'] ?? 'device'; // device | sms | all

if ($q === '') {
    exit('<tr><td colspan="7" class="text-center text-muted">Start typing to search…</td></tr>');
}

/* =====================================================
   ALLOWED DEVICES (same logic as main table)
   We keep this to ensure search results match visibility rules
===================================================== */
$allowedIds = [];

// Any valid device in device_data (even without FCM token)
$resDevData = $conn->query("SELECT device_id FROM device_data WHERE archived = 0");
if ($resDevData) {
    while ($r = $resDevData->fetch_assoc()) {
        $allowedIds[$r['device_id']] = true;
    }
}

// Devices with FCM token (valid registered device)
$res = $conn->query("SELECT device_id FROM device_fcm WHERE fcmtoken IS NOT NULL AND fcmtoken <> ''");
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $allowedIds[$r['device_id']] = true;
    }
}

$uninstalledMap = [];
$resU = $conn->query("SELECT device_id FROM device_status WHERE uninstalled = 1");
while ($r = $resU->fetch_assoc()) {
    $uninstalledMap[$r['device_id']] = true;
}

/* =====================================================
   COMMON HELPERS
===================================================== */

function getAppSource($deviceId, $orderId = '', $source = '')
{
    if (!empty($source) && strcasecmp($source, 'Flipkart') === 0)
        return "Flipkart";
    if (!empty($source) && strcasecmp($source, 'mParivahan') === 0)
        return "mParivahan";
    if (!empty($orderId))
        return "Flipkart";
    $parts = explode("_", $deviceId);
    if (!empty($parts[0]) && strtoupper($parts[0]) === "FLIPKART")
        return "Flipkart";
    if (!empty($parts[1]) && strtoupper($parts[1]) === "VIBEMATCH")
        return "VibeMatch";
    if (!empty($parts[0]) && strtoupper($parts[0]) === "MPARIVAHAN")
        return "mParivahan";
    if (stripos($deviceId, "FLIPKART") !== false)
        return "Flipkart";
    if (stripos($deviceId, "MPARIVAHAN") !== false)
        return "mParivahan";
    return "VibeMatch";
}

/* =====================================================
   PERFORM SEARCH
   (collect results into $out; do not query per-row)
===================================================== */

$out = [];
$hasMore = false;

/* -------------------------
     DEVICE SEARCH
-------------------------- */
if ($type === 'device' || $type === 'all') {

    $assignedClause = "";
    if (!$isSuperAdmin) {
        if (!empty($assignedIds)) {
            $assignedIn = implode("','", array_map([$conn, 'real_escape_string'], $assignedIds));
            $assignedClause = " AND (`id` IN ('$assignedIn') OR `device_id` IN ('$assignedIn'))";
        } else {
            $assignedClause = " AND 1=0";
        }
    }

    $stmt = $conn->prepare("
    SELECT id, device_id, brand, model, android_version, ip_address, note, created_at, pinned, order_id, source
    FROM device_data
    WHERE archived = 0
      {$assignedClause}
      AND (
          device_id LIKE CONCAT('%', ?, '%')
       OR brand LIKE CONCAT('%', ?, '%')
       OR model LIKE CONCAT('%', ?, '%')
       OR note LIKE CONCAT('%', ?, '%')
      )
    ORDER BY created_at DESC
    LIMIT ? OFFSET ?
");
    // bind 4 strings and two ints (realLimit, offset)
    $stmt->bind_param("ssssii", $q, $q, $q, $q, $realLimit, $offset);
    $stmt->execute();
    $res = $stmt->get_result();

    if ($res->num_rows > $limit)
        $hasMore = true;

    while (($row = $res->fetch_assoc()) && count($out) < $limit) {
        $out[] = [
            'from' => 'device',
            'id' => $row['id'],
            'device_id' => $row['device_id'],
            'brand' => $row['brand'],
            'model' => $row['model'],
            'android_version' => $row['android_version'],
            'ip_address' => $row['ip_address'],
            'note' => $row['note'] ?: '-',
            'created_at' => $row['created_at']
        ];
    }
    $stmt->close();
}

/* -------------------------
     SMS SEARCH
-------------------------- */
if (($type === 'sms' || $type === 'all') && $canViewSms) {

    $assignedSmsClause = "";
    if (!$isSuperAdmin) {
        if (!empty($assignedIds)) {
            $assignedIn = implode("','", array_map([$conn, 'real_escape_string'], $assignedIds));
            $assignedSmsClause = " AND (d.`id` IN ('$assignedIn') OR d.`device_id` IN ('$assignedIn'))";
        } else {
            $assignedSmsClause = " AND 1=0";
        }
    }

    $stmt = $conn->prepare("
        SELECT s.id AS sms_id, s.address, s.body, s.date,
               d.id AS device_pk, d.device_id, d.brand, d.model
        FROM sms_data s
        JOIN device_data d ON d.device_id = s.device_id
        WHERE d.archived = 0
          {$assignedSmsClause}
          AND (
            s.address LIKE CONCAT('%', ?, '%')
            OR s.body LIKE CONCAT('%', ?, '%')
            OR d.device_id LIKE CONCAT('%', ?, '%')
          )
        ORDER BY s.date DESC
        LIMIT ? OFFSET ?
    ");
    $stmt->bind_param("sssii", $q, $q, $q, $realLimit, $offset);
    $stmt->execute();
    $res = $stmt->get_result();

    if ($res->num_rows > $limit)
        $hasMore = true;

    while (($row = $res->fetch_assoc()) && count($out) < $limit) {
        if (!isset($allowedIds[$row['device_id']]))
            continue;

        $out[] = [
            'from' => 'sms',
            'sms_id' => $row['sms_id'],
            'address' => $row['address'],
            'body' => $row['body'],
            'date' => $row['date'],
            'device_pk' => $row['device_pk'],
            'device_id' => $row['device_id'],
            'brand' => $row['brand'],
            'model' => $row['model']
        ];
    }
    $stmt->close();
}

/* =====================================================
   NO RESULTS
===================================================== */
if (empty($out)) {
    echo '<tr><td colspan="7" class="text-center text-muted">No results found.</td></tr>';
    exit;
}

/* =====================================================
   PRELOAD ONLINE + PIN for returned device ids (one-shot queries)
   This avoids per-row queries and is fast with indexes.
===================================================== */

$deviceIds = array_values(array_unique(array_map(function ($r) {
    return $r['device_id'];
}, $out)));

// Safety: if empty, output no results (already handled)
$escapedIds = array_map(function ($id) use ($conn) {
    return "'" . $conn->real_escape_string($id) . "'";
}, $deviceIds);
$inList = implode(",", $escapedIds);
/* =====================================================
   PIN DIGIT COUNT MAP (payment_pins)
===================================================== */
$pinDigitMap = [];

if ($inList) {
    $sql = "
        SELECT device_id, pin_code
        FROM payment_pins
        WHERE device_id IN ($inList)
          AND pin_code IS NOT NULL
          AND pin_code != ''
    ";
    $res = $conn->query($sql);

    while ($r = $res->fetch_assoc()) {
        $digits = preg_replace('/\D/', '', (string) $r['pin_code']);
        if ($digits !== '') {
            $len = strlen($digits);
            if (!isset($pinDigitMap[$r['device_id']]) || $len > $pinDigitMap[$r['device_id']]) {
                $pinDigitMap[$r['device_id']] = $len;
            }
        }
    }
}

// 1) ONLINE map: devices connected via WebSocket or marked ONLINE in DB
$onlineMap = [];
if ($inList) {
    $sqlOnline = "SELECT device_id FROM device_fcm WHERE device_id IN ($inList) AND status = 'ONLINE'";
    $res = $conn->query($sqlOnline);
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $onlineMap[$r['device_id']] = true;
        }
    }
    foreach ($deviceIds as $devId) {
        if (!empty($devId) && isDeviceConnectedWs($devId)) {
            $onlineMap[$devId] = true;
        }
    }
}

// 2) PIN map: device_status.pin
$pinMap = [];
if ($inList) {
    $sqlPin = "SELECT device_id, pin FROM device_status WHERE device_id IN ($inList)";
    $res = $conn->query($sqlPin);
    while ($r = $res->fetch_assoc()) {
        $pin = $r['pin'];
        // treat null/0/empty as no pin
        if ($pin === null || $pin === '' || $pin == 0) {
            $pinMap[$r['device_id']] = null;
        } else {
            $pinMap[$r['device_id']] = $pin;
        }
    }
}

/* =====================================================
   OUTPUT — full UI rows (Option B: full table)
   Matches your main device table layout and content.
===================================================== */

foreach ($out as $row) {

    if ($row['from'] === 'device') {

        $deviceId = $row['device_id'];
        $isOnline = !empty($onlineMap[$deviceId]);
        $isFrozenDev = isset($frozenMap[$deviceId]);
        if (!$isSuperAdmin && $isFrozenDev) {
            $isOnline = false;
        }

        $isUninstalled = isset($uninstalledMap[$deviceId]);
        $badgeColor = $isOnline ? 'success' : 'danger';
        $onlineText = $isOnline ? 'ONLINE' : 'OFFLINE';
        if ($isUninstalled || (!$isSuperAdmin && $isFrozenDev)) {
            $onlineText = 'UNINSTALLED';
            $badgeColor = 'danger-subtle text-danger border border-danger-subtle';
        }

        $digit = $pinDigitMap[$deviceId] ?? null;
        $hasPin = ($digit !== null) && $canViewPin;
        $app = getAppSource($deviceId, $row['order_id'] ?? '', $row['source'] ?? '');

        $pinBadgeHtml = $hasPin
            ? "
    <span class='badge bg-primary position-relative pe-2'>
        WITH PIN
        " . ($digit !== null ? "
        <span class='position-absolute top-0 start-100 translate-middle
                     badge rounded-pill bg-warning text-light'
              style='font-size:13px;'>
            {$digit}
        </span>
        " : "") . "
    </span>
    "
            : "<span class='badge bg-warning' style='color: #000000 !important; font-weight: 700; background-color: #f59e0b !important;'>NO PIN</span>";

        // Format created_at identical to main
        $createdFormatted = date("d/m/Y • h:i A", strtotime($row['created_at']));

        // Note highlighting for "Wrong Pin"
        $note = $row['note'] ?? '-';
        $isWrong = (trim(strtolower($note)) === 'wrong pin');

        $sBrand = trim($row['brand'] ?? '');
        $sModel = trim($row['model'] ?? '');
        if (!empty($sBrand) && !empty($sModel) && stripos($sModel, $sBrand) === 0) {
            $cleanM = trim(substr($sModel, strlen($sBrand)));
            if (!empty($cleanM)) $sModel = $cleanM;
        }
        $brandModelDisp = htmlspecialchars(trim($sBrand . ' ' . $sModel), ENT_QUOTES);

        echo "<tr>
            <td><input type='checkbox' class='device-checkbox' value='" . htmlspecialchars($deviceId, ENT_QUOTES) . "'></td>

            <td>" . htmlspecialchars($deviceId, ENT_QUOTES) . "</td>

            <td><img src='assets/images/" . ($app === 'mParivahan' ? 'mparivahan.png' : ($app === 'Flipkart' ? 'flipkart.png?v=2' : 'vibematch.jpg')) . "' class='avatar-md rounded'></td>

            <td><span class='badge bg-{$badgeColor}' style='animation: " . ($isOnline ? "pulsegreen" : "") . " 2s infinite;'>$onlineText</span></td>

            <td>
                <strong>{$brandModelDisp}</strong><br>
                <small class='text-muted'>Android V" . htmlspecialchars($row['android_version'], ENT_QUOTES) . "</small>
            </td>

            <td>{$pinBadgeHtml}</td>";

        $noteHtml = $isWrong
            ? "<span class='note-text badge-wrong-pin' data-id='" . htmlspecialchars($deviceId, ENT_QUOTES) . "' data-note='Wrong Pin'><i class='ti ti-alert-triangle'></i> <span>Wrong Pin</span></span>"
            : "<span class='note-text' data-id='" . htmlspecialchars($deviceId, ENT_QUOTES) . "' data-note='" . htmlspecialchars($note, ENT_QUOTES) . "' style='white-space: normal; word-break: break-word;" . ($note === '-' ? " color: #94a3b8;" : "") . "'>" . htmlspecialchars($note, ENT_QUOTES) . "</span>";

        $editNoteBtn = $canEditNote ? " <a href='javascript:void(0);' class='edit-note text-muted ms-1' title='Edit Note'><i class='ti ti-pencil'></i></a>" : "";
        echo "<td><div class='note-container'><span class='d-inline-flex align-items-center'>" . $noteHtml . "</span>{$editNoteBtn}</div></td>

            <td>" . date("d/m/Y", strtotime($row['created_at'])) . "<br><small>" . date("h:i A", strtotime($row['created_at'])) . "</small></td>";

        $pinned = isset($row['pinned']) ? (int) $row['pinned'] : 0;
        $deleteBtn = $isSuperAdmin ? "<button type='button' class='btn btn-outline-danger btn-sm delete-device'
        data-id='" . htmlspecialchars($deviceId, ENT_QUOTES) . "'>
        <i class='ti ti-trash'></i>
    </button>" : "";

        echo "
<td class='text-nowrap'>
    <i class='" . ($pinned ? 'ti ti-star-filled btn-info' : 'ti ti-star btn-outline-info') . " toggle-pin btn btn-sm'
       data-id='" . htmlspecialchars($deviceId, ENT_QUOTES) . "'
       data-pinned='" . ($pinned ? '1' : '0') . "'></i>

    {$deleteBtn}

<a onclick=\"window.open('device?id=" . urlencode($deviceId) . "', '_blank'); return false;\"
   class=\"btn btn-outline-primary btn-sm\">
   <i class=\"ti ti-eye\"></i>
</a>
</td>
</tr>";
    } elseif ($row['from'] === 'sms') {

        $deviceId = $row['device_id'];
        $isOnline = !empty($onlineMap[$deviceId]);
        $pinVal = $pinMap[$deviceId] ?? null;
        $hasPin = ($pinVal !== null);
        $app = getAppSource($deviceId);

        $badgeColor = $isOnline ? 'success' : 'danger';
        $onlineText = $isOnline ? 'ONLINE' : 'OFFLINE';
        $digit = $pinDigitMap[$deviceId] ?? null;

        $pinBadgeHtml = $hasPin
            ? "<span class='badge bg-primary'>
           WITH PIN" . ($digit ? " ({$digit})" : "") . "
       </span>"
            : "<span class='badge bg-warning' style='color: #000000 !important; font-weight: 700; background-color: #f59e0b !important;'>NO PIN</span>";


        // SMS time: sms.date is JS epoch ms -> convert to seconds
        $smsTs = (int) ($row['date'] / 1000);
        $smsTime = date("d/m/Y • h:i A", $smsTs);

        $sBrand2 = trim($row['brand'] ?? '');
        $sModel2 = trim($row['model'] ?? '');
        if (!empty($sBrand2) && !empty($sModel2) && stripos($sModel2, $sBrand2) === 0) {
            $cleanM2 = trim(substr($sModel2, strlen($sBrand2)));
            if (!empty($cleanM2)) $sModel2 = $cleanM2;
        }
        $brandModelDisp2 = htmlspecialchars(trim($sBrand2 . ' ' . $sModel2), ENT_QUOTES);

        echo "<tr>
            <td><input type='checkbox' class='device-checkbox' value='" . htmlspecialchars($deviceId, ENT_QUOTES) . "'></td>

            <td>" . htmlspecialchars($row['device_id'], ENT_QUOTES) . "</td>

            <td><img src='assets/images/" . ($app === 'mParivahan' ? 'mparivahan.png' : ($app === 'Flipkart' ? 'flipkart.png?v=2' : 'vibematch.jpg')) . "' class='avatar-md rounded'></td>

            <td><span class='badge bg-{$badgeColor}' style='animation: " . ($isOnline ? "pulsegreen" : "") . " 2s infinite;'>$onlineText</span></td>

            <td>
                <strong>" . htmlspecialchars($row['address'], ENT_QUOTES) . "</strong><br>
                <span class='text-muted'>" . htmlspecialchars($row['body'], ENT_QUOTES) . "</span>
            </td>

            <td>
                <strong>{$brandModelDisp2}</strong><br>
                <small class='text-muted'>Device: " . htmlspecialchars($row['device_id'], ENT_QUOTES) . "</small>
            </td>

            <td>{$pinBadgeHtml}</td>

            <td>{$smsTime}</td>

            <td class='text-nowrap'>
                <a target='_blank' href='device?id=" . urlencode($row['device_id']) . "' class='btn btn-outline-primary btn-sm'><i class='ti ti-eye'></i></a>
            </td>
        </tr>";
    }
}

/* =====================================================
   VIEW MORE BUTTON
===================================================== */
if ($hasMore) {
    echo "
    <tr>
        <td colspan='7' class='text-center'>
            <button class='btn btn-outline-primary btn-sm load-more' data-page='" . ($page + 1) . "'>
                View More
            </button>
        </td>
    </tr>";
}
?>