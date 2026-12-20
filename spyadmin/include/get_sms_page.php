<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/session_check.php';
require_once __DIR__ . '/child_auth_helper.php';

$auth = requireAdminSession($conn);
$isSuperAdmin = !empty($auth['is_superadmin']);
$permissions = $auth['permissions'] ?? [];

header("Content-Type: application/json");

// Inputs
$device_id = $_POST["device_id"] ?? "";
$page      = max(1, intval($_POST["page"] ?? 1));
$sim       = $_POST["sim"] ?? "all";  
$type      = $_POST["type"] ?? "all"; 
$category  = $_POST["category"] ?? "all"; 
$search    = trim($_POST["search"] ?? "");

if (empty($device_id)) {
    echo json_encode(["html" => "", "pagination" => ""]);
    exit;
}

if (!$isSuperAdmin) {
    $canViewSms = isset($permissions['can_view_sms']) ? (bool)$permissions['can_view_sms'] : true;
    if (!$canViewSms) {
        echo json_encode(["html" => "<tr><td colspan='7' class='text-center py-4 text-warning'><i class='ti ti-lock me-1'></i>You do not have permission to view SMS.</td></tr>", "pagination" => ""]);
        exit;
    }
    $devRecord = verifySubAdminDeviceAccess($conn, $auth, $device_id);
    if (!$devRecord) {
        http_response_code(403);
        echo json_encode(["html" => "<tr><td colspan='7' class='text-center py-4 text-danger'><i class='ti ti-alert-triangle me-1'></i>Access Denied: Device not assigned to you.</td></tr>", "pagination" => ""]);
        exit;
    }
    if (!empty($devRecord['is_frozen'])) {
        echo json_encode(["html" => "<tr><td colspan='7' class='text-center py-4 text-danger'><i class='ti ti-trash-x me-1'></i>Device unreachable: Application service has been removed or uninstalled.</td></tr>", "pagination" => ""]);
        exit;
    }
}

// Pagination setup (50 data per page)
$limit  = 50;
$offset = ($page - 1) * $limit;

// Base SQL filters
$where  = ["device_id = ?"];
$params = [$device_id];
$types  = "s";

// Apply SIM filter ONLY when sim != all
if ($sim !== "all") {
    $where[] = "simslot = ?";
    $params[] = intval($sim);
    $types   .= "i";
}

// Type filter
if ($type === "failed") {
    $where[] = "status = 'failed'";
} elseif ($type !== "all") {
    $where[] = "type = ?";
    $params[] = intval($type);
    $types   .= "i";
}

// Search filter
if (!empty($search)) {
    $where[] = "(address LIKE ? OR body LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $types   .= "ss";
}

// Category filter
if ($category !== "all") {
    switch ($category) {
        case "credit":
            $where[] = "(body LIKE '%credit%' OR body LIKE '%credited%' OR body LIKE '%received%' OR body LIKE '%deposit%')";
            break;
        case "debit":
            $where[] = "(body LIKE '%debit%' OR body LIKE '%debited%' OR body LIKE '%withdraw%' OR body LIKE '%spent%' OR body LIKE '%purchase%' OR body LIKE '%paid%')";
            break;
        case "bank":
            $where[] = "(address LIKE '%bank%' OR address LIKE '%bnk%' OR body LIKE '%bank%' OR body LIKE '%bnk%')";
            break;
        case "upi":
            $where[] = "(body LIKE '%upi%' OR body LIKE '%@%' OR body LIKE '%gpay%' OR body LIKE '%paytm%' OR body LIKE '%phonepe%' OR body LIKE '%bhim%' OR body LIKE '%imps%' OR body LIKE '%neft%')";
            break;
    }
}

$whereSQL = implode(" AND ", $where);

// Count rows
$countSQL = "SELECT COUNT(*) FROM sms_data WHERE $whereSQL";
$stmt = $conn->prepare($countSQL);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$stmt->bind_result($totalRows);
$stmt->fetch();
$stmt->close();

$totalPages = max(1, ceil($totalRows / $limit));

// Fetch rows
$sql = "SELECT id, address, body, date, type, simslot, status
        FROM sms_data
        WHERE $whereSQL
        ORDER BY date DESC, id DESC
        LIMIT $limit OFFSET $offset";

$stmt2 = $conn->prepare($sql);
$stmt2->bind_param($types, ...$params);
$stmt2->execute();
$res = $stmt2->get_result();

// Get SIM names
$simInfo = [];
$simQuery = $conn->prepare("SELECT sim_info FROM device_data WHERE device_id = ? LIMIT 1");
$simQuery->bind_param("s", $device_id);
$simQuery->execute();
$simRaw = $simQuery->get_result()->fetch_assoc()["sim_info"] ?? "[]";
$simQuery->close();

$simArray = json_decode($simRaw, true);
foreach ($simArray as $s) {
    $simInfo[intval($s["sim_slot"])] = strtoupper(htmlspecialchars($s["carrier"]));
}

$html = "";

// Build HTML
while ($sms = $res->fetch_assoc()) {

    $id   = $sms["id"];
    $slot = intval($sms["simslot"]);

    // SIM slot fix for -1
    $displaySlot = $slot < 0 ? "-" : ($slot == 0 ? "1" : "2");
    $simName     = $simInfo[$slot] ?? "UNKNOWN";

    $isSlot0   = ($slot == 0);
    $slotBg    = $isSlot0 ? '#2563eb' : '#f59e0b';
    $slotColor = $isSlot0 ? '#ffffff' : '#000000';
    $simBadge  = $displaySlot === '-' ? '-' : "<span class='badge' style='background:{$slotBg}; color:{$slotColor} !important; font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;'>SIM {$displaySlot}</span>";

    $isIncoming = ($sms["type"] == 1);
    $typeBadge  = $isIncoming 
        ? "<span class='badge' style='background:rgba(34, 197, 94, 0.15); color:#4ade80 !important; border:1px solid rgba(34, 197, 94, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;'>INCOMING</span>"
        : "<span class='badge' style='background:rgba(168, 85, 247, 0.15); color:#c084fc !important; border:1px solid rgba(168, 85, 247, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;'>OUTGOING</span>";

    $deliveryBadge = '';
    $st = strtolower(trim($sms["status"] ?? ''));
    if ($st === 'failed') {
        $deliveryBadge = " <span class='badge' style='background:rgba(239, 68, 68, 0.15); color:#f87171 !important; border:1px solid rgba(239, 68, 68, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;'><i class='ti ti-x me-1'></i>FAILED</span>";
    } elseif (!$isIncoming) {
        if ($st === 'success') {
            $deliveryBadge = " <span class='badge' style='background:rgba(34, 197, 94, 0.15); color:#4ade80 !important; border:1px solid rgba(34, 197, 94, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;'><i class='ti ti-check me-1'></i>SUCCESS</span>";
        } else {
            $deliveryBadge = " <span class='badge' style='background:rgba(234, 179, 8, 0.15); color:#facc15 !important; border:1px solid rgba(234, 179, 8, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;'><i class='ti ti-clock me-1'></i>PENDING</span>";
        }
    }

    $date     = date("d-m-Y | h:i A", $sms["date"] / 1000);
    $address  = htmlspecialchars($sms["address"]);
    $body     = nl2br(htmlspecialchars($sms["body"]));
    $copyBody = htmlspecialchars($sms["body"], ENT_QUOTES);

    $html .= "
        <tr data-type='{$slot}' data-sms-type='{$sms["type"]}'>
            <td>{$simBadge}{$deliveryBadge}</td>
            <td class='fw-semibold' style='color:#94a3b8;'>{$simName}</td>
            <td>{$typeBadge}</td>
            <td>
                <div class='fw-semibold text-truncate' style='color:#e5e7eb; max-width: 180px;'>
                    <i class='ti ti-user me-1' style='color:#22c55e;'></i>
                    {$address}
                </div>
            </td>
            <td class='whitespace-normal break-words' style='max-width: 500px; color:#cbd5f5;'>{$body}</td>
            <td>
                <span class='small' style='color:#94a3b8;'>
                    <i class='ti ti-clock me-1'></i>{$date}
                </span>
            </td>
            <td class='text-end'>
                <button class='btn btn-sm copy-sms' style='color:#38bdf8;' data-message=\"{$copyBody}\" title='Copy Message'>
                    <i class='ti ti-copy'></i>
                </button>
                <i class='ti ti-trash btn btn-sm cursor-pointer delete-sms ms-1' style='color:#f87171;' data-id='{$id}' title='Delete SMS'></i>
            </td>
        </tr>
    ";
}

$stmt2->close();

// No results
if (empty($html)) {
    $html = "<tr><td colspan='7' class='text-center py-4 text-muted fw-semibold'><i class='ti ti-info-circle me-1'></i>NO DATA FOUND FOR THIS DEVICE.</td></tr>";
}

// Pagination UI
$pagination = "";
if ($totalPages > 1) {

    $pagination .= "<div class='pagination-wrapper d-flex gap-2 justify-content-center'>";

    // Prev
    $pagination .= ($page > 1)
        ? "<button class='btn btn-sm btn-outline-warning sms-page-btn' data-page='".($page-1)."'><i class='ti ti-chevron-left'></i></button>"
        : "<button class='btn btn-sm btn-outline-light disabled'><i class='ti ti-chevron-left'></i></button>";

    $shownPages = [];

    // Always show first page
    $shownPages[] = 1;

    // Pages around current page
    for ($i = $page - 1; $i <= $page + 1; $i++) {
        if ($i > 1 && $i < $totalPages) {
            $shownPages[] = $i;
        }
    }

    // Always show last page
    if ($totalPages > 1) {
        $shownPages[] = $totalPages;
    }

    // Remove duplicates & sort
    $shownPages = array_unique($shownPages);
    sort($shownPages);

    // Generate buttons with "..."
    $prev = 0;
    foreach ($shownPages as $p) {

        if ($prev > 0 && $p > $prev + 1) {
            $pagination .= "<span class='mx-1 text-muted'>...</span>";
        }

        $active = ($p == $page) ? "btn-primary text-white" : "btn-outline-primary";

        $pagination .= "
            <button class='btn btn-sm {$active} sms-page-btn' data-page='{$p}'>{$p}</button>
        ";

        $prev = $p;
    }

    // Next
    $pagination .= ($page < $totalPages)
        ? "<button class='btn btn-sm btn-outline-warning sms-page-btn' data-page='".($page+1)."'><i class='ti ti-chevron-right'></i></button>"
        : "<button class='btn btn-sm btn-outline-light disabled'><i class='ti ti-chevron-right'></i></button>";

    $pagination .= "</div>";
}

echo json_encode([
    "html" => $html,
    "pagination" => $pagination
]);
