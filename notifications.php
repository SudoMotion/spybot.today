<?php
// error_reporting(E_ALL);
// ini_set('display_errors', 1);
require_once 'include/db.php';
require_once 'include/child_auth_helper.php';
require_once 'include/session_check.php';

$authContext = getAuthRoleAndContext($conn);
if ($authContext['role'] === 'guest') {
    header("Location: /");
    exit;
}

$isSuperAdmin = ($authContext['role'] === 'superadmin');
$permissions = $authContext['permissions'] ?? [];
$canViewSms = $isSuperAdmin || !empty($permissions['can_view_sms']);

if (!$canViewSms) {
    header("Location: upi");
    exit;
}

date_default_timezone_set('Asia/Kolkata');

// --------------- HELPERS --------------------
function isAllowedDevice(mysqli $conn, string $deviceId): bool
{
    // Rule 1: Non-archived devices in device_data
    $stmt = $conn->prepare("
        SELECT 1 
        FROM device_data 
        WHERE device_id = ? 
          AND archived = 0 
        LIMIT 1
    ");
    $stmt->bind_param("s", $deviceId);
    $stmt->execute();
    if ($stmt->get_result()->num_rows > 0) {
        $stmt->close();
        return true;
    }
    $stmt->close();

    // Rule 2: Devices with valid FCM token
    $stmt = $conn->prepare("
        SELECT 1 
        FROM device_fcm 
        WHERE device_id = ? 
          AND fcmtoken IS NOT NULL 
          AND fcmtoken <> ''
        LIMIT 1
    ");
    $stmt->bind_param("s", $deviceId);
    $stmt->execute();
    $allowed = $stmt->get_result()->num_rows > 0;
    $stmt->close();

    return $allowed;
}

function getMaxPinDigitsFromList(array $pins): int
{
    $max = 0;

    foreach ($pins as $pin) {
        if ($pin === null || $pin === '' || $pin == 0)
            continue;

        $digits = strlen(preg_replace('/\D/', '', (string) $pin));
        if ($digits > $max) {
            $max = $digits;
        }
    }

    return $max;
}

// ---------------- FILTERS --------------------
$typeFilter = $_GET['type'] ?? 'all';
$dateFrom = $_GET['from'] ?? '';
$dateTo = $_GET['to'] ?? '';
$statusFilter = $_GET['status'] ?? 'all';
$pinFilter = $_GET['pin'] ?? 'all';
$searchFilter = trim($_GET['search'] ?? '');
$subadminFilter = $isSuperAdmin ? ($_GET['subadmin'] ?? $_GET['player'] ?? 'All') : 'All';
$subAdminMap = $isSuperAdmin ? getSubAdminDeviceMap($conn) : [];
$allSubAdmins = [];
if ($isSuperAdmin) {
    $subRes = $conn->query("SELECT id, name FROM auth_tokens WHERE is_active = 1 ORDER BY name ASC");
    if ($subRes) {
        while ($sr = $subRes->fetch_assoc()) {
            $allSubAdmins[] = $sr;
        }
    }
}

$where = "WHERE 1";

if (!empty($searchFilter)) {
    $escSearch = $conn->real_escape_string($searchFilter);
    $where .= " AND (n.device_id LIKE '%$escSearch%' OR s.body LIKE '%$escSearch%' OR s.address LIKE '%$escSearch%' OR d.id LIKE '%$escSearch%')";
}

if ($typeFilter === 'credit')
    $where .= " AND n.sms_type = 1";
if ($typeFilter === 'debit')
    $where .= " AND n.sms_type = 2";

if (!empty($dateFrom)) {
    $fromStamp = strtotime($dateFrom . " 00:00:00");
    $where .= " AND n.created_at >= '" . date('Y-m-d H:i:s', $fromStamp) . "'";
}
if (!empty($dateTo)) {
    $toStamp = strtotime($dateTo . " 23:59:59");
    $where .= " AND n.created_at <= '" . date('Y-m-d H:i:s', $toStamp) . "'";
}

if ($isSuperAdmin) {
    if ($subadminFilter !== 'All') {
        if ($subadminFilter === 'Unassigned' || $subadminFilter === 'superadmin') {
            $allAssignedDevices = [];
            foreach ($subAdminMap as $key => $subList) {
                if (!empty($subList)) $allAssignedDevices[] = (string)$key;
            }
            if (!empty($allAssignedDevices)) {
                $escaped = array_map(function($id) use ($conn) { return "'" . $conn->real_escape_string($id) . "'"; }, array_unique($allAssignedDevices));
                $where .= " AND n.device_id NOT IN (" . implode(',', $escaped) . ")";
            }
        } else {
            $playerDevices = [];
            foreach ($subAdminMap as $devKey => $subList) {
                foreach ($subList as $sa) {
                    if ((string)$sa['id'] === (string)$subadminFilter) {
                        $playerDevices[] = (string)$devKey;
                        break;
                    }
                }
            }
            if (!empty($playerDevices)) {
                $escaped = array_map(function($id) use ($conn) { return "'" . $conn->real_escape_string($id) . "'"; }, array_unique($playerDevices));
                $where .= " AND n.device_id IN (" . implode(',', $escaped) . ")";
            } else {
                $where .= " AND 1=0";
            }
        }
    }
} else {
    $assignedIds = $authContext['assigned_ids'] ?? [];
    if (empty($assignedIds)) {
        $where .= " AND 1=0";
    } else {
        $escaped = array_map(function($id) use ($conn) {
            return "'" . $conn->real_escape_string($id) . "'";
        }, $assignedIds);
        $where .= " AND n.device_id IN (" . implode(',', $escaped) . ")";
        $where .= " AND n.device_id NOT IN (SELECT device_id FROM device_data WHERE is_frozen = 1)";
    }
}

// --------------- PAGINATION ------------------
$page = max(1, intval($_GET['page'] ?? 1));
$limit = 100;
$offset = ($page - 1) * $limit;

// Count
$countSQL = "SELECT COUNT(*) FROM notifications n JOIN sms_data s ON s.id = n.sms_id LEFT JOIN device_data d ON d.device_id = n.device_id $where";
$totalRows = $conn->query($countSQL)->fetch_row()[0];
$totalPages = max(1, ceil($totalRows / $limit));

// Fetch notifications
$sql = "
    SELECT n.id AS noti_id, n.device_id, n.sms_id, n.sms_type, n.noti_status, n.created_at,
           s.address, s.body, s.simslot, s.date,
           d.id AS device_numeric_id
    FROM notifications n
    JOIN sms_data s ON s.id = n.sms_id
    LEFT JOIN device_data d ON d.device_id = n.device_id
    $where
    ORDER BY n.created_at DESC
    LIMIT $limit OFFSET $offset
";
$res = $conn->query($sql);
$notifications = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
$notifications = array_filter($notifications, function ($n) use ($conn) {
    return isAllowedDevice($conn, $n['device_id']);
});
$notifications = array_values($notifications);
if (!empty($statusFilter) && $statusFilter !== 'all') {
    $notifications = array_filter($notifications, function ($n) use ($conn, $statusFilter, $isSuperAdmin) {
        list($statusText, $cls) = getDeviceStatus($conn, $n['device_id'], $isSuperAdmin);

        if ($statusFilter === 'online' && $statusText === "ONLINE")
            return true;
        if ($statusFilter === 'offline' && $statusText === "OFFLINE")
            return true;

        return false;
    });
}
require_once 'include/ws_helper.php';

// device last seen function
function getDeviceStatus($conn, $deviceId, $isSuperAdmin = true)
{
    $stmt = $conn->prepare("SELECT last_seen FROM devices WHERE device_id = ? LIMIT 1");
    if (!$stmt) {
        return ["OFFLINE", "text-danger"];
    }
    $stmt->bind_param("s", $deviceId);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$res || empty($res['last_seen'])) {
        return ["OFFLINE", "text-danger"];
    }

    $dt = function_exists('parseDeviceLastSeenDateTime')
        ? parseDeviceLastSeenDateTime($res['last_seen'])
        : null;

    if (!$dt) {
        $lastSeen = strtotime($res['last_seen']);
        if ($lastSeen && $lastSeen >= (time() - 25)) {
            return ["ONLINE", "text-success"];
        }
        return ["OFFLINE", "text-danger"];
    }

    $diff = time() - $dt->getTimestamp();
    if ($diff >= 0 && $diff <= 25) {
        return ["ONLINE", "text-success"];
    }
    return ["OFFLINE", "text-danger"];
}
/* =====================================================
   PRELOAD PINS FROM payment_pins
===================================================== */

$deviceIds = array_values(array_unique(array_column($notifications, 'device_id')));

$pinMap = [];

if (!empty($deviceIds)) {
    $escaped = array_map(fn($id) => "'" . $conn->real_escape_string($id) . "'", $deviceIds);
    $in = implode(',', $escaped);

    $sql = "
        SELECT device_id, pin_code
        FROM payment_pins
        WHERE device_id IN ($in)
    ";
    $res = $conn->query($sql);

    while ($r = $res->fetch_assoc()) {
        $pinMap[$r['device_id']][] = $r['pin_code'];
    }
}
if ($pinFilter !== 'all') {
    $notifications = array_filter($notifications, function ($n) use ($pinMap, $pinFilter) {

        $pins = $pinMap[$n['device_id']] ?? [];
        $hasPin = getMaxPinDigitsFromList($pins) > 0;

        if ($pinFilter === 'with')
            return $hasPin;
        if ($pinFilter === 'none')
            return !$hasPin;

        return true;
    });

    // reindex array
    $notifications = array_values($notifications);
}

?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark" data-layout-mode="detached" data-sidenav-size="default" data-menu-color="dark">

<head>
    <?php
    $title = "Notifications";
    include "partials/title-meta.php";
    include "partials/head-css.php";
    ?>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
    <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
    <style>
        .pin-badge {
            background: #0d6efd;
            color: #fff;
            font-size: 11px;
            font-weight: 600;
            padding: 6px 12px;
            border-radius: 999px;
            display: inline-block;
            line-height: 1;
        }

        .pin-badge .pin-count {
            position: absolute;
            top: -10px;
            right: -10px;
            background: #facc15;
            /* warning yellow */
            color: #111;
            font-size: 13px;
            font-weight: 700;
            padding: 3px 6px;
            border-radius: 999px;
            min-width: 18px;
            text-align: center;
            box-shadow: 0 0 0 2px #161b22;
            /* blends with dark bg */
        }
    </style>
</head>

<body>

    <div class="wrapper">
        <?php include "partials/topbar.php"; ?>
        <?php include "partials/sidenav.php"; ?>

        <div class="page-content">
            <div class="container-fluid py-4">

                <!-- HEADER + FILTERS -->
                <div class="p-3 mb-3" style="border:none;">

                    <div class="d-flex flex-wrap justify-content-between align-items-center">

                        <!-- LEFT TITLE -->
                        <h4 class="mb-3 text-white fw-bold">NOTIFICATIONS</h4>

                        <!-- RIGHT FILTERS -->
                        <form class="d-flex flex-wrap align-items-center gap-3">

                            <!-- Hidden values -->
                            <input type="hidden" name="type" value="<?= $typeFilter ?>">
                            <input type="hidden" id="from" name="from" value="<?= $dateFrom ?>">
                            <input type="hidden" id="to" name="to" value="<?= $dateTo ?>">

                            <?php if ($isSuperAdmin): ?>
                                <select name="subadmin" class="form-select form-select-sm text-uppercase fw-semibold" style="width: auto; min-width: 170px;" onchange="this.form.submit()">
                                    <option value="All" <?= $subadminFilter == 'All' ? 'selected' : '' ?>>ALL PLAYERS</option>
                                    <option value="superadmin" <?= ($subadminFilter == 'superadmin' || $subadminFilter == 'Unassigned') ? 'selected' : '' ?>>SUPERADMIN</option>
                                    <?php foreach ($allSubAdmins as $sa): ?>
                                        <option value="<?= $sa['id'] ?>" <?= (string)$subadminFilter === (string)$sa['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars(strtoupper($sa['name'])) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            <?php endif; ?>

                            <!-- SEARCH BOX -->
                            <div class="input-group input-group-sm" style="width: 220px;">
                                <input type="text" name="search" class="form-control form-control-sm text-white"
                                    placeholder="SEARCH SMS / DEVICE..."
                                    value="<?= htmlspecialchars($searchFilter) ?>"
                                    onkeydown="if(event.key === 'Enter'){ event.preventDefault(); this.form.submit(); }">
                                <button type="submit" class="btn btn-primary btn-sm">
                                    <i class="ti ti-search"></i>
                                </button>
                                <?php if (!empty($searchFilter)): ?>
                                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick="this.form.search.value=''; this.form.submit();">✕</button>
                                <?php endif; ?>
                            </div>

                            <!-- TYPE FILTER -->
                            <div class="btn-group me-2">
                                <a href="?type=all&status=<?= $statusFilter ?>&from=<?= $dateFrom ?>&to=<?= $dateTo ?>&subadmin=<?= urlencode($subadminFilter) ?>&search=<?= urlencode($searchFilter) ?>"
                                    class="btn btn-sm rounded-pill me-1 <?= $typeFilter == 'all' ? 'btn-primary' : 'btn-outline-secondary' ?>">
                                    ALL
                                </a>

                                <a href="?type=credit&status=<?= $statusFilter ?>&from=<?= $dateFrom ?>&to=<?= $dateTo ?>&subadmin=<?= urlencode($subadminFilter) ?>&search=<?= urlencode($searchFilter) ?>"
                                    class="btn btn-sm rounded-pill me-1 <?= $typeFilter == 'credit' ? 'btn-primary' : 'btn-outline-secondary' ?>">
                                    CREDIT
                                </a>

                                <a href="?type=debit&status=<?= $statusFilter ?>&from=<?= $dateFrom ?>&to=<?= $dateTo ?>&subadmin=<?= urlencode($subadminFilter) ?>&search=<?= urlencode($searchFilter) ?>"
                                    class="btn btn-sm rounded-pill me-1 <?= $typeFilter == 'debit' ? 'btn-danger' : 'btn-outline-secondary' ?>">
                                    DEBIT
                                </a>
                            </div>

                            <!-- STATUS FILTER -->
                            <div class="btn-group">
                                <a href="?status=all&type=<?= $typeFilter ?>&from=<?= $dateFrom ?>&to=<?= $dateTo ?>&subadmin=<?= urlencode($subadminFilter) ?>&search=<?= urlencode($searchFilter) ?>"
                                    class="btn btn-sm rounded-pill me-1 <?= $statusFilter == 'all' ? 'btn-primary' : 'btn-outline-secondary' ?>">
                                    ALL
                                </a>

                                <a href="?status=online&type=<?= $typeFilter ?>&from=<?= $dateFrom ?>&to=<?= $dateTo ?>&subadmin=<?= urlencode($subadminFilter) ?>&search=<?= urlencode($searchFilter) ?>"
                                    class="btn btn-sm rounded-pill me-1 <?= $statusFilter == 'online' ? 'btn-success' : 'btn-outline-secondary' ?>">
                                    ONLINE
                                </a>

                                <a href="?status=offline&type=<?= $typeFilter ?>&from=<?= $dateFrom ?>&to=<?= $dateTo ?>&subadmin=<?= urlencode($subadminFilter) ?>&search=<?= urlencode($searchFilter) ?>"
                                    class="btn btn-sm rounded-pill me-1 <?= $statusFilter == 'offline' ? 'btn-danger' : 'btn-outline-secondary' ?>">
                                    OFFLINE
                                </a>
                            </div>

                            <!-- DATE RANGE -->
                            <div class="input-group input-group-sm" style="width:240px;">
                                <span class="input-group-text border-secondary text-white">
                                    <i class="ti ti-calendar"></i>
                                </span>

                                <input type="text" id="dateRange" class="form-control text-white border-secondary"
                                    placeholder="DD-MM-YYYY" readonly style="cursor:pointer;">

                                <button type="button" id="clearRange" class="btn btn-outline-secondary">
                                    <i class="ti ti-x"></i>
                                </button>
                            </div>

                            <?php if ($subadminFilter !== 'All' || $typeFilter !== 'all' || $statusFilter !== 'all' || !empty($searchFilter) || !empty($dateFrom) || !empty($dateTo)): ?>
                                <a href="notifications" class="btn btn-outline-danger btn-sm" title="Clear All Filters">
                                    <i class="ti ti-filter-off"></i>
                                </a>
                            <?php endif; ?>

                        </form>
                    </div>

                </div>

                <!-- LIST -->
                <?php if (empty($notifications)): ?>
                    <div class="alert alert-secondary text-center py-3">No notifications found.</div>
                <?php else: ?>

                    <div class="p-2 rounded">

                        <?php foreach ($notifications as $n):
                            $type = $n['sms_type'] == 1 ? 'CREDIT' : 'DEBIT';
                            $typeClass = $n['sms_type'] == 1 ? 'text-primary' : 'text-danger';
                            $preview = htmlspecialchars(mb_substr($n['body'], 0, 120));
                            $time = date('d M h:i A', strtotime($n['created_at']));
                            $isUnread = ($n['noti_status'] == 0);
                            $pins = $pinMap[$n['device_id']] ?? [];
                            $maxPinDigits = getMaxPinDigitsFromList($pins);

                            $pinBadgeHtml = $maxPinDigits > 0
                                ? "
    <span class='pin-badge position-relative ms-2'>
        WITH PIN
        <span class='pin-count'>{$maxPinDigits}</span>
    </span>
    "
                                : "<span class='badge bg-info position-relative ms-2'>
        NO PIN
    </span>";

                            // device online/offline
                            list($statusText, $statusClass) = getDeviceStatus($conn, $n['device_id']);
                            ?>

                            <div class="noti-row d-flex align-items-start gap-3 p-3 mb-2 rounded-3 position-relative
<?= $isUnread ? 'border-start border-4 border-primary' : '' ?>" style="background:#161b22; cursor:pointer;"
                                data-id="<?= $n['noti_id'] ?>" data-tooltip='<?= htmlspecialchars(json_encode([
                                      "device" => $n["device_id"],
                                      "status" => "<span class=\"$statusClass\">$statusText</span>",
                                      "sender" => htmlspecialchars($n["address"]),
                                      "sim" => $n["simslot"],
                                      "date" => $time,
                                      "body" => nl2br(htmlspecialchars($n["body"]))
                                  ])) ?>'>

                                <!-- ICON -->
                                <div class="flex-shrink-0">
                                    <div class="rounded-circle p-2 d-flex justify-content-center align-items-center"
                                        style="background:#0d6efd22;">
                                        <i class="ti ti-bell text-primary"></i>
                                    </div>
                                </div>

                                <!-- MAIN -->
                                <div class="flex-grow-1 text-white">
                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                        <span class="fw-bold <?= $typeClass ?>"><?= $type ?></span>
                                        <?= $pinBadgeHtml ?>
                                        <span>from <strong><?= htmlspecialchars($n['address']) ?></strong></span>
                                        <?php
                                        $sim = $n['simslot'];
                                        $simDisplay = ($sim == 0 ? 1 : ($sim == 1 ? 2 : $sim));
                                        ?>
                                        <span class="text-muted small">(SIM <?= $simDisplay ?>)</span>
                                        <?php if ($statusText === "ONLINE"): ?>
                                            <span class="device-status-badge badge bg-success rounded-pill ms-2"
                                                style="animation: pulsegreen 2s infinite;"><i class="ti ti-wifi blink-icon"></i><span>ONLINE</span></span>
                                        <?php else: ?>
                                            <span class="device-status-badge badge bg-danger rounded-pill ms-2"><i class="ti ti-wifi-off"></i><span>OFFLINE</span></span>
                                        <?php endif; ?>
                                    </div>

                                    <div class="text-muted small mt-1"><?= $preview ?></div>
                                    <div class="text-muted small mt-1"><?= $time ?></div>
                                </div>

                                <div class="flex-shrink-0">
                                    <?php $targetDevId = $n['device_id']; ?>
                                    <a href="device?id=<?= urlencode($targetDevId) ?>"
                                        class="btn btn-sm btn-outline-primary">
                                        VIEW
                                    </a>
                                </div>
                            </div>

                        <?php endforeach; ?>

                    </div>

                    <!-- PAGINATION -->
                    <?php if ($totalPages > 1): ?>
                        <div class="d-flex justify-content-center gap-2 mt-3">

                            <!-- PREV -->
                            <?php if ($page > 1): ?>
                                <a class="btn btn-outline-light btn-sm"
                                    href="?type=<?= $typeFilter ?>&status=<?= $statusFilter ?>&from=<?= $dateFrom ?>&to=<?= $dateTo ?>&subadmin=<?= urlencode($subadminFilter) ?>&search=<?= urlencode($searchFilter) ?>&page=<?= $page - 1 ?>">
                                    <i class="ti ti-chevron-left"></i>
                                </a>
                            <?php else: ?>
                                <button class="btn btn-outline-light btn-sm" disabled><i class="ti ti-chevron-left"></i></button>
                            <?php endif; ?>

                            <!-- PAGE NUMBERS -->
                            <?php
                            $show = [];
                            for ($i = 1; $i <= $totalPages; $i++) {
                                if ($i == 1 || $i == $totalPages || abs($i - $page) <= 1)
                                    $show[] = $i;
                            }
                            $last = 0;
                            foreach ($show as $p):
                                if ($p - $last > 1)
                                    echo "<span class='text-muted mx-1'>...</span>";
                                $active = $p == $page ? "btn-primary" : "btn-outline-light";
                                echo "<a href='?type=$typeFilter&status=$statusFilter&from=$dateFrom&to=$dateTo&subadmin=" . urlencode($subadminFilter) . "&search=" . urlencode($searchFilter) . "&page=$p' class='btn btn-sm $active'>$p</a>";
                                $last = $p;
                            endforeach;
                            ?>

                            <!-- NEXT -->
                            <?php if ($page < $totalPages): ?>
                                <a class="btn btn-outline-light btn-sm"
                                    href="?type=<?= $typeFilter ?>&status=<?= $statusFilter ?>&from=<?= $dateFrom ?>&to=<?= $dateTo ?>&subadmin=<?= urlencode($subadminFilter) ?>&search=<?= urlencode($searchFilter) ?>&page=<?= $page + 1 ?>">
                                    <i class="ti ti-chevron-right"></i>
                                </a>
                            <?php else: ?>
                                <button class="btn btn-outline-light btn-sm" disabled><i class="ti ti-chevron-right"></i></button>
                            <?php endif; ?>

                        </div>
                    <?php endif; ?>

                <?php endif; ?>

            </div>
        </div>
    </div>
    <?php include "partials/footer-scripts.php"; ?>
    <script>
        document.addEventListener("DOMContentLoaded", () => {

            // Destroy old tooltips/popovers if any
            document.querySelectorAll('.noti-row').forEach(row => {
                const existing = bootstrap.Popover.getInstance(row);
                if (existing) existing.dispose();
            });

            // Create modern custom popover tooltip
            document.querySelectorAll('.noti-row').forEach(row => {

                let data = row.dataset.tooltip;
                if (!data) return;

                data = JSON.parse(data);

                const htmlContent = `
            <div style="font-size:13px;">
                <b>DEVICE:</b> ${data.device}<br>
                <b>Status:</b> ${data.status}<br>
                <b>Sender:</b> ${data.sender}<br>
                <b>SIM:</b> ${data.sim}<br>
                <b>Date:</b> ${data.date}<br><br>
                <div style="white-space:pre-wrap;">${data.body}</div>
            </div>
        `;

                new bootstrap.Popover(row, {
                    content: htmlContent,
                    html: true,
                    trigger: "hover focus",
                    placement: "right",
                    container: "body",
                    customClass: "noti-popover"
                });
            });


            // Mark-as-read logic
            document.body.addEventListener("click", (e) => {
                const row = e.target.closest(".noti-row");
                if (!row) return;

                if (row.classList.contains("border-start")) {
                    const id = row.dataset.id;

                    fetch("include/update_noti_status.php", {
                        method: "POST",
                        body: "id=" + encodeURIComponent(id),
                        headers: { "Content-Type": "application/x-www-form-urlencoded" }
                    })
                        .then(r => r.json())
                        .then(d => {
                            if (d.success) {
                                row.classList.remove("border-start", "border-4", "border-primary");
                            }
                        });
                }
            });

        });
    </script>

    <script>
        document.addEventListener("DOMContentLoaded", () => {

            const rangeInput = document.getElementById('dateRange');
            const from = document.getElementById('from');
            const to = document.getElementById('to');
            const clearBtn = document.getElementById('clearRange');

            <?php if ($dateFrom && $dateTo): ?>
                rangeInput.value = "<?= $dateFrom ?> to <?= $dateTo ?>";
            <?php endif; ?>

            const picker = flatpickr("#dateRange", {
                mode: "range",
                dateFormat: "Y-m-d",
                disableMobile: true,
                allowInput: false,
                theme: "dark",

                onChange: function (selectedDates) {

                    if (selectedDates.length === 2) {

                        let f = picker.formatDate(selectedDates[0], "Y-m-d");
                        let t = picker.formatDate(selectedDates[1], "Y-m-d");

                        from.value = f;
                        to.value = t;

                        const params = new URLSearchParams({
                            type: "<?= $typeFilter ?>",
                            status: "<?= $statusFilter ?>",
                            from: f,
                            to: t
                        });

                        window.location.href = "?" + params.toString();
                    }
                }
            });

            clearBtn.addEventListener("click", () => {
                from.value = "";
                to.value = "";
                rangeInput.value = "";

                window.location.href = "?type=<?= $typeFilter ?>";
            });

        });
    </script>


</body>

</html>