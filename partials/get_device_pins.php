<?php
session_start();
session_write_close();
require_once __DIR__ . '/../include/db.php';
require_once __DIR__ . '/../include/session_check.php';

if (!validateSession($conn)) {
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

$deviceId = $_POST['device_id'] ?? '';
if (empty($deviceId)) {
    echo json_encode(['status' => 'error', 'message' => 'Missing device_id']);
    exit;
}

function getPinStatus($conn, $deviceId) {
    $stmt = $conn->prepare("SELECT pin FROM device_status WHERE device_id = ? LIMIT 1");
    $stmt->bind_param("s", $deviceId);
    $stmt->execute();
    $result = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $pin = $result['pin'] ?? null;
    if (is_null($pin)) return 'unknown';
    if ($pin === '0' || $pin == 0) return 'zero';
    return 'valid';
}

$pinStatus = getPinStatus($conn, $deviceId);

$pinStmt = $conn->prepare("SELECT * FROM payment_pins WHERE device_id = ? ORDER BY (CASE WHEN status = 'paid' THEN 1 ELSE 2 END) ASC, id DESC");
$pinStmt->bind_param("s", $deviceId);
$pinStmt->execute();
$pinResult = $pinStmt->get_result();

$rawPins = [];
$seenCodes = [];
while ($pin = $pinResult->fetch_assoc()) {
    $code = trim($pin['pin_code'] ?? '');
    if ($code === '' || isset($seenCodes[$code])) continue;
    $seenCodes[$code] = true;
    $rawPins[] = $pin;
}
$pinStmt->close();

$sixDigitCodes = [];
foreach ($rawPins as $p) {
    if (strlen(trim($p['pin_code'] ?? '')) === 6) {
        $sixDigitCodes[] = trim($p['pin_code']);
    }
}
$pinList = [];
foreach ($rawPins as $p) {
    $code = trim($p['pin_code'] ?? '');
    $status = strtolower($p['status'] ?? 'unpaid');
    if (strlen($code) === 4 && $status !== 'paid') {
        $isPrefix = false;
        foreach ($sixDigitCodes as $six) {
            if (strpos($six, $code) === 0) {
                $isPrefix = true;
                break;
            }
        }
        if ($isPrefix) continue;
    }
    $pinList[] = $p;
}

$overviewHtml = '';
$tabHtml = '';
$count = count($pinList);

if ($count > 0) {
    $i = 1;
    foreach ($pinList as $pin) {
        $method = strtolower(trim($pin["payment_method"] ?? ''));
        $note = trim($pin["note"] ?? '');
        $icon = "";

        switch ($method) {
            case 'phonepe':
                $icon = '<img src="assets/images/phonepe.png" alt="PhonePe" style="height:20px;">';
                $tabIcon = '<img src="assets/images/phonepe.png" alt="PhonePe" style="height:32px;">';
                break;
            case 'gpay':
                $icon = '<img src="assets/images/googlepay.png" alt="Google Pay" style="height:20px;">';
                $tabIcon = '<img src="assets/images/googlepay.png" alt="Google Pay" style="height:32px;">';
                break;
            case 'paytm':
                $icon = '<img src="assets/images/paytm.png" alt="Paytm" style="height:20px;">';
                $tabIcon = '<img src="assets/images/paytm.png" alt="Paytm" style="height:32px;">';
                break;
            default:
                $icon = htmlspecialchars($method ?: '-');
                $tabIcon = '<span class="fw-semibold text-uppercase" style="color:#e5e7eb;">' . htmlspecialchars($method ?: '-') . '</span>';
        }

        $noteIcon = (strcasecmp($note, 'Wrong Pin') === 0) ? '<i class="ti ti-x text-danger ms-1"></i>' : '';
        $bgClass = ($pinStatus === 'zero') ? 'bg-danger' : 'bg-primary';

        $pStatus = strtolower(trim($pin['status'] ?? 'unpaid'));
        $statusBadge = ($pStatus === 'paid')
            ? '<span class="badge bg-success-subtle text-success border border-success-subtle fw-bold ms-1" style="font-size: 0.72rem; padding: 3px 7px;">PAID</span>'
            : '<span class="badge bg-warning-subtle text-warning border border-warning-subtle fw-bold ms-1" style="font-size: 0.72rem; padding: 3px 7px;">UNPAID</span>';

        // Overview Row
        $overviewHtml .= '
        <li class="upi-pin-row" data-id="' . $pin['id'] . '" data-note="' . htmlspecialchars($note) . '">
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <span class="small fw-bold" style="min-width: 18px; color:#94a3b8;">' . $i . '.</span>
                ' . $icon . '
                <span class="fw-semibold small" style="color:#94a3b8;">UPI PIN:</span>
                <span class="pin-text badge fs-6 ' . $bgClass . ' text-white fw-bold">' . htmlspecialchars($pin["pin_code"]) . '</span>
                <i class="ti ti-copy cursor-pointer copy-pin" style="color:#94a3b8;" title="Copy PIN"></i>
                ' . $statusBadge . '
                ' . $noteIcon . '
                ' . ($note ? '<span class="badge bg-secondary-subtle upi-note" style="color:#cbd5f5;">' . htmlspecialchars($note) . '</span>' : '') . '
            </div>
            <button type="button" class="btn btn-sm btn-outline-primary edit-note-btn p-1 px-2" title="Edit Note" style="border-radius: 6px;">
                <i class="ti ti-edit"></i>
            </button>
        </li>';

        // Tab Row
        $actionBtn = '';
        if ($pinStatus === 'zero') {
            $actionBtn = '<span class="text-danger me-2 small fw-semibold">Pin Wrong</span>
                          <button class="btn btn-outline-secondary btn-sm" id="wrongpinButton">
                              <i class="ti ti-check text-secondary"></i>
                          </button>';
        } else {
            $actionBtn = '<button class="btn btn-outline-danger btn-sm" id="wrongpinButton">
                              <i class="ti ti-x"></i>
                          </button>';
        }

        $tabHtml .= '
        <tr data-id="' . $pin["id"] . '" data-note="' . htmlspecialchars($pin["note"]) . '">
            <td>' . $tabIcon . '</td>
            <td>
                <span class="pin-value fw-bold" style="color:#38bdf8; font-size:1.05rem; letter-spacing:1px;" data-id="' . $pin["id"] . '">' . htmlspecialchars($pin["pin_code"]) . '</span>
                <i class="ti ti-edit ms-2 cursor-pointer edit-pin" style="color:#38bdf8;" title="Edit Pin"></i>
                <i class="ti ti-copy ms-1 cursor-pointer copy-pin" style="color:#94a3b8;" title="Copy Pin"></i>
                ' . $statusBadge . '
            </td>
            <td>
                <span class="small" style="color:#94a3b8;">
                    <i class="ti ti-clock me-1"></i>
                    ' . date("d-m-Y | h:i A", strtotime($pin["created_at"])) . '
                </span>
            </td>
            <td>' . $actionBtn . '</td>
        </tr>';

        $i++;
    }
} else {
    $emptyMsg = '<li class="text-center py-3 small fw-semibold text-muted" id="noUpiPinsPlaceholder"><i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.</li>';
    $overviewHtml = $emptyMsg;
    $tabHtml = '<tr><td colspan="4" class="text-center py-5 text-muted fw-semibold"><i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.</td></tr>';
}

echo json_encode([
    'status' => 'success',
    'count' => $count,
    'overview_html' => $overviewHtml,
    'tab_html' => $tabHtml
]);
