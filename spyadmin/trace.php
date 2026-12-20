<?php
require_once 'include/db.php';
require_once 'include/session_check.php';

$authContext = getAuthRoleAndContext($conn);
if ($authContext['role'] === 'guest') {
    header("Location: /");
    exit;
}

$isSuperAdmin = ($authContext['role'] === 'superadmin');
$permissions = $authContext['permissions'] ?? [];

if ($isSuperAdmin) {
    if (empty($_SESSION['protected_access']) || $_SESSION['protected_access'] !== true) {
        header("Location: protected?redirect=trace");
        exit;
    }
} else {
    if (empty($permissions['can_trace'])) {
        header("Location: /spyadmin/upi");
        exit;
    }
}

// -------------------------------------------------------------
// HELPER FUNCTIONS (SMART EXTRACTION LIKE DEVICE.PHP)
// -------------------------------------------------------------
if (!function_exists('findValueByKeyRecursive')) {
    function findValueByKeyRecursive($data, array $needles) {
        if (!is_array($data)) return null;
        foreach ($data as $key => $value) {
            $cleanKey = strtolower(trim((string)$key));
            foreach ($needles as $n) {
                if (str_contains($cleanKey, $n)) {
                    if (is_scalar($value) && trim((string)$value) !== '') {
                        return (string)$value;
                    }
                }
            }
            if (is_array($value)) {
                $found = findValueByKeyRecursive($value, $needles);
                if ($found !== null) return $found;
            }
        }
        return null;
    }
}

if (!function_exists('smartField')) {
    function smartField($dbValue, $rawJson, array $searchKeys) {
        if (!empty(trim((string)$dbValue)) && trim((string)$dbValue) !== '-') {
            return trim((string)$dbValue);
        }
        if (empty($rawJson)) return null;
        $json = is_array($rawJson) ? $rawJson : json_decode($rawJson, true);
        if (!is_array($json)) return null;
        return findValueByKeyRecursive($json, $searchKeys);
    }
}

// -------------------------------------------------------------
// AJAX API ENDPOINT FOR TRACING
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'trace_number') {
    header('Content-Type: application/json');

    $rawNum = trim((string)($_POST['number'] ?? ''));
    $mobile = preg_replace('/\D+/', '', $rawNum);

    if (strlen($mobile) > 10 && str_starts_with($mobile, '91')) {
        $mobile = substr($mobile, -10);
    } elseif (strlen($mobile) > 10) {
        $mobile = substr($mobile, -10);
    }

    if (strlen($mobile) !== 10) {
        echo json_encode(['status' => 'error', 'message' => 'Please enter a valid 10-digit Indian mobile number.']);
        exit;
    }

    $apiKey = 'SPIDER';
    $apiUrl = 'https://api.subhxcosmo.in/api?key=' . urlencode($apiKey) . '&type=mobile&term=' . urlencode($mobile);

    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'
    ]);

    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($code !== 200 || !$resp) {
        $msg = "Server returned HTTP $code: " . ($err ?: 'Empty response');
        if ($code === 402) {
            $msg = "NumAPI: Subscription Expired";
        } elseif ($code === 403) {
            $msg = "NumAPI: Access Denied / Invalid API Key";
        }
        echo json_encode(['status' => 'error', 'message' => $msg]);
        exit;
    }

    $cleanResp = preg_replace('/^\xEF\xBB\xBF/', '', trim($resp));
    $data = json_decode($cleanResp, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        if (stripos($cleanResp, 'SUBSCRIPTION UPDATE REQUIRED') !== false || stripos($cleanResp, 'subscription has ended') !== false) {
            echo json_encode(['status' => 'error', 'message' => 'NumAPI Subscription Expired']);
            exit;
        }
        echo json_encode(['status' => 'error', 'message' => 'Invalid response from trace gateway.']);
        exit;
    }

    // Helper functions
    function normalizeArrayKeys($arr) {
        if (!is_array($arr)) return $arr;
        $out = [];
        foreach ($arr as $k => $v) {
            $out[trim($k)] = is_array($v) ? normalizeArrayKeys($v) : $v;
        }
        return $out;
    }

    $data = normalizeArrayKeys($data);

    // Extract records
    $records = [];
    if (isset($data['result']['results']) && is_array($data['result']['results'])) {
        $records = $data['result']['results'];
    } elseif (isset($data['result']) && is_array($data['result'])) {
        $records = isset($data['result'][0]) ? $data['result'] : [$data['result']];
    } elseif (isset($data['results']) && is_array($data['results'])) {
        $records = $data['results'];
    } elseif (isset($data['data']) && is_array($data['data'])) {
        $records = isset($data['data'][0]) ? $data['data'] : [$data['data']];
    }

    $getVal = function (array $arr, array $keys, $default = '') {
        foreach ($keys as $k) {
            if (isset($arr[$k]) && $arr[$k] !== null && $arr[$k] !== '') {
                return trim((string)$arr[$k]);
            }
        }
        $lowerKeys = array_map('strtolower', $keys);
        foreach ($arr as $ak => $av) {
            if ($av !== null && $av !== '' && in_array(strtolower(trim($ak)), $lowerKeys, true)) {
                return trim((string)$av);
            }
        }
        return $default;
    };

    $r = (!empty($records) && is_array($records[0])) ? $records[0] : [];

    // Smart extraction using direct key and recursive search across entire JSON
    $p_name = $getVal($r, ['NAME', 'name', 'full_name', 'username', 'owner']);
    if (empty($p_name)) {
        $p_name = findValueByKeyRecursive($data, ['name', 'owner', 'username']) ?? '';
    }

    $p_fname = $getVal($r, ['fname', 'father_name', 'father', 'parent', 'care_of']);
    if (empty($p_fname)) {
        $p_fname = findValueByKeyRecursive($data, ['father', 'parent']) ?? '';
    }

    $p_address = $getVal($r, ['ADDRESS', 'address', 'loc', 'location', 'residence']);
    if (empty($p_address)) {
        $p_address = findValueByKeyRecursive($data, ['address', 'loc', 'location']) ?? '';
    }

    $p_alt = $getVal($r, ['alt', 'alt_mobile', 'alternate', 'alt_num', 'contact']);
    if (empty($p_alt)) {
        $p_alt = findValueByKeyRecursive($data, ['alt', 'alternate']) ?? '';
    }
    $p_alt = preg_replace('/\D+/', '', (string)$p_alt);
    if (strlen($p_alt) > 10) {
        $p_alt = substr($p_alt, -10);
    }

    $p_circle = $getVal($r, ['circle', 'operator', 'telecom_circle', 'region']);
    if (empty($p_circle)) {
        $p_circle = findValueByKeyRecursive($data, ['circle', 'operator', 'region']) ?? '';
    }

    $p_unique_id = $getVal($r, ['id_number', 'aadhaar', 'aadhar', 'unique_id', 'id']);
    if (empty($p_unique_id)) {
        $p_unique_id = findValueByKeyRecursive($data, ['aadhaar', 'aadhar', 'id_number']) ?? '';
    }
    $p_id_number = $p_unique_id;

    $p_email = $getVal($r, ['email', 'mail']);
    if (empty($p_email)) {
        $p_email = findValueByKeyRecursive($data, ['email', 'mail']) ?? '';
    }

    // Check if telecom record exists or is blank
    if (empty($p_name) && empty($p_fname) && empty($p_address) && empty($p_circle) && empty($p_alt)) {
        $apiMsg = $data['message'] ?? $data['msg'] ?? ($data['result']['message'] ?? $data['result']['msg'] ?? 'No trace records found for this mobile number.');
        echo json_encode(['status' => 'error', 'message' => $apiMsg]);
        exit;
    }

    // Clean address
    $addressParts = array_filter(array_map('trim', explode('!', $p_address)));
    $cleanParts = [];
    foreach ($addressParts as $part) {
        if (!in_array(strtolower($part), array_map('strtolower', $cleanParts))) {
            $cleanParts[] = $part;
        }
    }
    $displayAddress = !empty($cleanParts) ? implode(', ', $cleanParts) : $p_address;

    // Save or update in api_phone_data
    $rawJsonStr = json_encode($data, JSON_UNESCAPED_UNICODE);
    $device_id = 'MANUAL';

    $stmt = $conn->prepare("
        INSERT INTO api_phone_data
        (
            device_id, mobile, name, fname, address, alt, circle, unique_id, id_number, api_source, raw_json
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'trace_page', ?)
        ON DUPLICATE KEY UPDATE
            name = VALUES(name),
            fname = VALUES(fname),
            address = VALUES(address),
            alt = VALUES(alt),
            circle = VALUES(circle),
            unique_id = VALUES(unique_id),
            id_number = VALUES(id_number),
            raw_json = VALUES(raw_json),
            updated_at = CURRENT_TIMESTAMP
    ");

    if ($stmt) {
        $stmt->bind_param("ssssssssss", $device_id, $mobile, $p_name, $p_fname, $p_address, $p_alt, $p_circle, $p_unique_id, $p_id_number, $rawJsonStr);
        $stmt->execute();
    }

    echo json_encode([
        'status' => 'success',
        'message' => 'Details traced successfully!',
        'data' => [
            'name' => $p_name ?: '-',
            'email' => $p_email ?: '',
            'mobile' => $mobile,
            'father' => $p_fname ?: '-',
            'alt' => $p_alt ?: '-',
            'circle' => $p_circle ?: '-',
            'unique_id' => $p_unique_id ?: '-',
            'address' => $displayAddress ?: '-',
            'updated_at' => date('d M Y, h:i A')
        ]
    ]);
    exit;
}

// -------------------------------------------------------------
// ONLY SHOW SEARCHED RECORD (DO NOT LOAD ALL RECORDS BY DEFAULT)
// -------------------------------------------------------------
$recentRecords = [];
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark">

<head>
    <?php
    $title = "Trace Now";
    include "partials/title-meta.php";
    include "partials/head-css.php";
    ?>
    <style>
        .trace-card {
            background: rgba(30, 41, 59, 0.65);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 14px;
            backdrop-filter: blur(12px);
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.25);
        }
        
        /* High contrast dark input styling */
        .trace-input-wrap {
            max-width: 480px;
        }
        .trace-input-group {
            background: #0f172a !important;
            border: 1px solid rgba(255, 255, 255, 0.15) !important;
            border-radius: 10px !important;
            overflow: hidden;
            transition: border-color 0.2s, box-shadow 0.2s;
        }
        .trace-input-group:focus-within {
            border-color: #38bdf8 !important;
            box-shadow: 0 0 0 3px rgba(56, 189, 248, 0.2) !important;
        }
        .trace-input-group .input-group-text {
            background: #0f172a !important;
            border: none !important;
            color: #38bdf8 !important;
            font-weight: 700;
            font-size: 0.95rem;
            padding-left: 14px;
            padding-right: 10px;
        }
        .trace-input-group .form-control {
            background: #0f172a !important;
            border: none !important;
            color: #ffffff !important;
            font-size: 0.95rem;
            font-weight: 600;
            letter-spacing: 0.5px;
            padding: 10px 12px;
        }
        .trace-input-group .form-control::placeholder {
            color: #64748b !important;
            font-weight: 400;
        }
        .trace-input-group .form-control:focus {
            background: #0f172a !important;
            color: #ffffff !important;
            box-shadow: none !important;
        }
        .trace-input-group .btn-paste {
            background: #0f172a !important;
            border: none !important;
            color: #94a3b8 !important;
            padding: 10px 14px;
            transition: color 0.2s;
        }
        .trace-input-group .btn-paste:hover {
            color: #38bdf8 !important;
        }
        .trace-input-group input:-webkit-autofill,
        .trace-input-group input:-webkit-autofill:hover, 
        .trace-input-group input:-webkit-autofill:focus {
            -webkit-text-fill-color: #ffffff !important;
            -webkit-box-shadow: 0 0 0px 1000px #0f172a inset !important;
            transition: background-color 5000s ease-in-out 0s;
        }

        /* Compact clean button */
        .btn-trace-compact {
            background: linear-gradient(135deg, #0ea5e9, #2563eb);
            color: #ffffff;
            font-weight: 600;
            font-size: 0.85rem;
            letter-spacing: 0.5px;
            border: none;
            border-radius: 10px;
            height: 44px;
            padding: 0 22px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            transition: all 0.2s ease-in-out;
            white-space: nowrap;
        }
        .btn-trace-compact:hover {
            background: linear-gradient(135deg, #0284c7, #1d4ed8);
            color: #ffffff;
            transform: translateY(-1px);
            box-shadow: 0 4px 14px rgba(14, 165, 233, 0.35);
        }
        .btn-trace-compact:disabled {
            opacity: 0.65;
            cursor: not-allowed;
            transform: none;
        }

        /* Table styling */
        .trace-table th {
            background: rgba(255, 255, 255, 0.03);
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
            color: #94a3b8;
            font-size: 0.75rem;
            letter-spacing: 0.5px;
            padding: 12px 16px;
        }
        .trace-table td {
            border-bottom: 1px solid rgba(255, 255, 255, 0.04);
            padding: 12px 16px;
            vertical-align: middle;
            color: #cbd5f5;
            font-size: 0.85rem;
        }
        .highlight-new-row {
            animation: highlightGlow 2s ease-out;
        }
        @keyframes highlightGlow {
            0% { background-color: rgba(14, 165, 233, 0.25); }
            100% { background-color: transparent; }
        }
    </style>
</head>

<body>
<div class="wrapper">
    <?php include "partials/topbar.php"; ?>
    <?php $title = "Trace Now"; include "partials/sidenav.php"; ?>

    <div class="page-content">
        <div class="container-fluid py-4">

            <!-- Header -->
            <div class="d-flex align-items-center justify-content-between mb-4">
                <div>
                    <h4 class="mb-1 text-white fw-bold d-flex align-items-center gap-2">
                        <i class="ti ti-phone-call text-info"></i> TRACE NOW
                    </h4>
                    <p class="text-muted mb-0" style="font-size: 0.85rem;">Trace mobile carrier, SIM registration & owner details</p>
                </div>
            </div>

            <!-- SEARCH / TRACE FORM CARD -->
            <div class="card trace-card mb-4">
                <div class="card-body p-3 p-md-4">
                    <form id="traceForm" onsubmit="handleTraceSubmit(event)">
                        <label for="traceNumberInput" class="form-label text-white fw-semibold small mb-2 d-flex align-items-center gap-2">
                            <i class="ti ti-device-mobile text-info" style="font-size: 1.1rem;"></i> Enter 10-Digit Mobile Number
                        </label>
                        <div class="d-flex flex-wrap align-items-center gap-3">
                            <div class="trace-input-wrap flex-grow-1">
                                <div class="input-group trace-input-group">
                                    <span class="input-group-text">+91</span>
                                    <input type="tel" class="form-control font-monospace"
                                           id="traceNumberInput" name="number" maxlength="10" placeholder="e.g. 9876543210" required
                                           pattern="[0-9]{10}" inputmode="numeric" autocomplete="off" autofocus>
                                    <button type="button" class="btn btn-paste" id="btnPasteNumber" title="Paste from clipboard">
                                        <i class="ti ti-clipboard"></i>
                                    </button>
                                </div>
                            </div>
                            <div>
                                <button type="submit" class="btn btn-trace-compact" id="btnTraceSubmit">
                                    <i class="ti ti-database-import" id="traceBtnIcon"></i>
                                    <span id="traceBtnText">TRACE NOW</span>
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <!-- TRACED DETAILS TABLE CARD -->
            <div class="card trace-card">
                <div class="card-header d-flex align-items-center justify-content-between py-3" style="background: rgba(255,255,255,0.02); border-bottom: 1px solid rgba(255,255,255,0.08);">
                    <h5 class="card-title mb-0 text-uppercase d-flex align-items-center gap-2 text-white" style="font-size: 0.9rem;">
                        <i class="ti ti-list-details text-info"></i> Traced Phone Details
                        <span class="badge ms-2" id="recordsBadge" style="background: rgba(56, 189, 248, 0.15); color: #38bdf8; border: 1px solid rgba(56, 189, 248, 0.3); font-size: 0.75rem; border-radius: 6px;">
                            0 Records
                        </span>
                    </h5>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table trace-table table-hover align-middle mb-0" id="traceRecordsTable">
                            <thead class="text-uppercase">
                                <tr>
                                    <th><i class="ti ti-user me-1 text-success"></i> Name</th>
                                    <th><i class="ti ti-device-mobile me-1 text-info"></i> Mobile</th>
                                    <th><i class="ti ti-user-circle me-1" style="color:#a855f7;"></i> Father</th>
                                    <th><i class="ti ti-phone me-1 text-warning"></i> Alt Mobile</th>
                                    <th><i class="ti ti-map me-1 text-info"></i> Circle</th>
                                    <th><i class="ti ti-id me-1 text-danger"></i> Aadhaar / ID</th>
                                    <th><i class="ti ti-building me-1 text-info"></i> Address</th>
                                    <th class="text-end"><i class="ti ti-clock me-1 text-muted"></i> Date</th>
                                </tr>
                            </thead>
                            <tbody id="traceTableBody">
                                <tr id="emptyRow">
                                    <td colspan="8" class="text-center py-5 text-muted">
                                        <i class="ti ti-search mb-2" style="font-size: 2rem; display: block; opacity: 0.5;"></i>
                                        Enter a 10-digit mobile number above and click "TRACE NOW" to view details.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>

<?php include "partials/footer-scripts.php"; ?>

<script>
// Paste button
document.getElementById("btnPasteNumber").addEventListener("click", async () => {
    try {
        let text = await navigator.clipboard.readText();
        text = text.replace(/\D/g, '');
        if (text.length > 10 && text.startsWith('91')) {
            text = text.substring(text.length - 10);
        } else if (text.length > 10) {
            text = text.substring(text.length - 10);
        }
        document.getElementById("traceNumberInput").value = text;
    } catch {
        if (window.showSpyToast) showSpyToast("Clipboard access denied", "warning");
    }
});

// Copy helper
function copyText(val) {
    if (!val || val === '-') return;
    navigator.clipboard.writeText(val).then(() => {
        if (window.showSpyToast) showSpyToast("Copied: " + val, "success");
    });
}

// Trace Form Submit
function handleTraceSubmit(e) {
    e.preventDefault();
    const input = document.getElementById("traceNumberInput");
    const num = input.value.trim();

    if (num.length !== 10) {
        if (window.showSpyToast) showSpyToast("Please enter a valid 10-digit number", "error");
        return;
    }

    const btn = document.getElementById("btnTraceSubmit");
    const icon = document.getElementById("traceBtnIcon");
    const text = document.getElementById("traceBtnText");

    btn.disabled = true;
    icon.className = "spinner-border spinner-border-sm";
    text.textContent = "Tracing...";

    const formData = new FormData();
    formData.append("action", "trace_number");
    formData.append("number", num);

    fetch("/trace", {
        method: "POST",
        body: formData
    })
    .then(r => r.json())
    .then(res => {
        btn.disabled = false;
        icon.className = "ti ti-database-import";
        text.textContent = "TRACE NOW";

        if (res.status === 'success' && res.data) {
            if (window.showSpyToast) showSpyToast(res.message || "Traced successfully!", "success");
            renderSingleTraceRow(res.data);
            input.value = "";
        } else {
            if (window.Swal) {
                Swal.fire({
                    icon: 'error',
                    title: 'Trace Failed',
                    text: res.message || 'Unable to fetch trace details.',
                    confirmButtonColor: '#0ea5e9'
                });
            } else if (window.showSpyToast) {
                showSpyToast(res.message || 'Trace failed', "error");
            }
        }
    })
    .catch(err => {
        btn.disabled = false;
        icon.className = "ti ti-database-import";
        text.textContent = "TRACE NOW";
        if (window.showSpyToast) showSpyToast("Network error while tracing.", "error");
    });
}

// Render ONLY the searched number's details in the table
function renderSingleTraceRow(item) {
    const tbody = document.getElementById("traceTableBody");
    tbody.innerHTML = "";

    const tr = document.createElement("tr");
    tr.className = "highlight-new-row";
    tr.setAttribute("data-mobile", item.mobile);

    tr.innerHTML = `
        <td>
            <div class="d-flex align-items-center">
                <div class="rounded-circle d-flex align-items-center justify-content-center me-2"
                     style="background:rgba(34, 197, 94, 0.15); color:#22c55e; width:34px; height:34px; min-width:34px; font-size:0.95rem;">
                    <i class="ti ti-user"></i>
                </div>
                <div>
                    <div class="fw-bold text-uppercase text-white">${item.name}</div>
                    ${item.email && item.email !== '-' ? `<div class="text-muted small" style="font-size:0.75rem;">${item.email}</div>` : ''}
                </div>
            </div>
        </td>
        <td>
            <div class="d-flex align-items-center">
                <span class="fw-bold font-monospace text-info">${item.mobile}</span>
                <button class="btn btn-sm btn-link p-0 ms-2 text-decoration-none copy-btn text-muted"
                        onclick="copyText('${item.mobile}')" title="Copy Mobile">
                    <i class="ti ti-copy"></i>
                </button>
            </div>
        </td>
        <td class="text-uppercase">${item.father}</td>
        <td>
            <div class="d-flex align-items-center">
                <span class="font-monospace text-warning">${item.alt}</span>
                ${item.alt && item.alt !== '-' ? `
                <button class="btn btn-sm btn-link p-0 ms-2 text-decoration-none copy-btn text-muted"
                        onclick="copyText('${item.alt}')" title="Copy Alt Mobile">
                    <i class="ti ti-copy"></i>
                </button>` : ''}
            </div>
        </td>
        <td>${item.circle}</td>
        <td><span class="badge bg-dark border border-secondary text-light font-monospace">${item.unique_id}</span></td>
        <td style="max-width: 280px; white-space: normal;">${item.address}</td>
        <td class="text-end text-muted small">${item.updated_at}</td>
    `;

    tbody.appendChild(tr);

    const badge = document.getElementById("recordsBadge");
    if (badge) {
        badge.textContent = "1 Record";
    }
}
</script>

</body>
</html>
