<?php
// devices_live_status.php - Real-time device status and last-seen endpoint for UPI table
header('Content-Type: application/json');
require_once __DIR__ . '/session_check.php';
require_once __DIR__ . '/child_auth_helper.php';
require_once __DIR__ . '/db.php';

$auth = getAuthRoleAndContext($conn);
if ($auth['role'] === 'guest') {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$isSuperAdmin = !empty($auth['is_superadmin']);
$permissions = $auth['permissions'] ?? [];
$assignedIds = $auth['assigned_ids'] ?? [];
$canViewPin = $isSuperAdmin || !empty($permissions['can_view_pin']);

date_default_timezone_set('Asia/Kolkata');

require_once __DIR__ . '/device_cleanup_helper.php';
require_once __DIR__ . '/ws_helper.php';
// Filters from frontend (matches upi.php filters)
$selectedDate = $_POST['date'] ?? $_GET['date'] ?? '';
$pinnedFilter = $_POST['pinned'] ?? $_GET['pinned'] ?? 'All';
$sourceFilter = $_POST['source'] ?? $_GET['source'] ?? 'All';
$statusFilter = $_POST['status'] ?? $_GET['status'] ?? 'All';
$pinFilter    = $_POST['pin'] ?? $_GET['pin'] ?? 'All';
$noteFilter   = $_POST['note'] ?? $_GET['note'] ?? 'All';
$subadminFilter = $_POST['subadmin'] ?? $_GET['subadmin'] ?? 'All';
$searchFilter   = trim($_POST['search'] ?? $_GET['search'] ?? '');

// Devices live status is called every 2.5s to update online badges & last seen timestamps.
// Heavy cross-table scans are strictly avoided here to prevent MySQL CPU spikes.
$universalMatchingDeviceIds = [];
$isUniversalSearchActive = !empty($searchFilter);

$subAdminMap = [];
if ($isSuperAdmin) {
    require_once __DIR__ . '/child_auth_helper.php';
    $subAdminMap = getSubAdminDeviceMap($conn);
}

// Uninstalled map
$uninstalledMap = [];
$resU = $conn->query("SELECT device_id FROM device_status WHERE uninstalled = 1");
if ($resU) {
    while ($r = $resU->fetch_assoc()) $uninstalledMap[$r['device_id']] = true;
}

// Online devices map (within 15 seconds) & Recent disconnected map (within 24 hours)
$onlineMap = [];
$recentMap = [];
$resDevices = $conn->query("SELECT device_id, last_seen FROM devices WHERE last_seen IS NOT NULL AND last_seen != ''");
if ($resDevices) {
    $now = new DateTime("now", new DateTimeZone("Asia/Kolkata"));
    $nowTs = $now->getTimestamp();
    while ($r = $resDevices->fetch_assoc()) {
        $did = $r['device_id'];
        $dt = parseDeviceLastSeenDateTime($r['last_seen']);
        if ($dt) {
            $diff = $nowTs - $dt->getTimestamp();
            if ($diff >= 0 && $diff <= 35) {
                $onlineMap[$did] = true;
            }
            if ($diff >= 0 && $diff <= 86400) {
                $recentMap[$did] = true;
            }
        }
        if (function_exists('isDeviceConnectedWs') && isDeviceConnectedWs($did)) {
            $onlineMap[$did] = true;
        }
    }
}

// Payment pins map
$pinData = [];
$resPins = $conn->query("SELECT device_id, pin_code FROM payment_pins WHERE pin_code IS NOT NULL AND pin_code != ''");
if ($resPins) {
    while ($r = $resPins->fetch_assoc()) {
        $did = $r['device_id'];
        if (!isset($pinData[$did])) $pinData[$did] = [];
        $pinData[$did][] = $r['pin_code'];
    }
}

// Frozen devices map
$frozenMap = [];
$resFrozen = $conn->query("SELECT device_id FROM device_data WHERE is_frozen = 1");
if ($resFrozen) {
    while ($rf = $resFrozen->fetch_assoc()) $frozenMap[$rf['device_id']] = true;
}

// Build query for devices matching active view
$sql = "SELECT id, device_id, brand, model, android_version, note, pinned, created_at, updated_at, is_frozen, order_id, source FROM device_data WHERE archived = 0";
if (!$isSuperAdmin) {
    $currentSubId = (int)($auth['id'] ?? 0);
    $ownerConditions = [];
    if ($currentSubId > 0) {
        $ownerConditions[] = "`player_id` = " . $currentSubId;
    }
    if (!empty($assignedIds)) {
        $assignedIn = implode("','", array_map([$conn, 'real_escape_string'], $assignedIds));
        $ownerConditions[] = "(`id` IN ('$assignedIn') OR `device_id` IN ('$assignedIn'))";
    }
    if (!empty($ownerConditions)) {
        $sql .= " AND (" . implode(" OR ", $ownerConditions) . ")";
    } else {
        $sql .= " AND 1=0";
    }
}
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
} elseif ($pinnedFilter === 'Not Pinned') {
    $sql .= " AND pinned = 0";
}
$sql .= " ORDER BY created_at DESC";

$totalCount = 0;
$latestId = 0;
$latestTs = null;
$matchingRows = [];

$resTotal = $conn->query($sql);
if ($resTotal) {
    while ($r = $resTotal->fetch_assoc()) {
        $did = $r['device_id'];
        if (isset($uninstalledMap[$did])) continue;

        // Apply filters
        $isDevFrozen = !empty($r['is_frozen']);
        $isOnline = isset($onlineMap[$did]);
        if (!$isSuperAdmin && $isDevFrozen) {
            $isOnline = false; // Fake uninstalled: offline for subadmin
        }
        $source = 'VibeMatch';
        if ((!empty($r['source']) && strcasecmp($r['source'], 'Flipkart') === 0) || !empty($r['order_id']) || stripos($did, 'FLIPKART') !== false) {
            $source = 'Flipkart';
        } elseif ((!empty($r['source']) && strcasecmp($r['source'], 'mParivahan') === 0) || stripos($did, 'MPARIVAHAN') !== false) {
            $source = 'mParivahan';
        }

        $hasPin = isset($pinData[$did]);

        if ($sourceFilter !== 'All' && $source !== $sourceFilter) continue;
        if ($statusFilter === 'Frozen') {
            if (!$isSuperAdmin || !$isDevFrozen) continue;
        } elseif ($statusFilter === 'Online') {
            if (!$isOnline || ($isSuperAdmin && $isDevFrozen)) continue;
        } elseif ($statusFilter === 'Disconnected') {
            $isRecent = isset($recentMap[$did]);
            if ($isOnline || !$isRecent || ($isSuperAdmin && $isDevFrozen)) continue;
        } elseif ($statusFilter === 'Inactive') {
            $isRecent = isset($recentMap[$did]);
            if ($isOnline || $isRecent || ($isSuperAdmin && $isDevFrozen)) continue;
        } elseif ($statusFilter === 'Offline') {
            if ($isOnline || ($isSuperAdmin && $isDevFrozen)) continue;
        }
        if ($pinFilter === 'With Pin' && !$hasPin) continue;
        if ($pinFilter === 'No Pin' && $hasPin) continue;

        $curNote = $r['note'] ?? '-';
        if ($noteFilter !== 'All' && $curNote !== $noteFilter) continue;

        if ($isSuperAdmin && $subadminFilter !== 'All') {
            $internalId = (string)($r['id'] ?? '');
            $assignedSubAdmins = $subAdminMap[$internalId] ?? $subAdminMap[$did] ?? [];
            $isAssigned = !empty($assignedSubAdmins);

            if ($subadminFilter === 'Unassigned') {
                if ($isAssigned) continue;
            } else {
                $hasSubAdmin = false;
                foreach ($assignedSubAdmins as $sa) {
                    if ((string)$sa['id'] === (string)$subadminFilter) {
                        $hasSubAdmin = true;
                        break;
                    }
                }
                if (!$hasSubAdmin) continue;
            }
        }

        if ($isUniversalSearchActive) {
            $searchLower = mb_strtolower($searchFilter);
            $dId = mb_strtolower((string)$did);
            $intId = (string)($r['id'] ?? '');
            $brand = mb_strtolower((string)($r['brand'] ?? ''));
            $model = mb_strtolower((string)($r['model'] ?? ''));
            $note = mb_strtolower((string)($r['note'] ?? ''));
            $phone = mb_strtolower((string)($r['mobile'] ?? $r['phone'] ?? ''));
            $ip = mb_strtolower((string)($r['ip'] ?? ''));
            $orderId = mb_strtolower((string)($r['order_id'] ?? ''));

            $directMatched = (
                strpos($dId, $searchLower) !== false ||
                $intId === $searchFilter ||
                strpos($brand, $searchLower) !== false ||
                strpos($model, $searchLower) !== false ||
                strpos(trim($brand . ' ' . $model), $searchLower) !== false ||
                strpos($note, $searchLower) !== false ||
                strpos($phone, $searchLower) !== false ||
                strpos($ip, $searchLower) !== false ||
                strpos($orderId, $searchLower) !== false
            );

            $universalMatched = isset($universalMatchingDeviceIds[(string)$did]) || isset($universalMatchingDeviceIds[(string)$intId]);
            if (!$directMatched && !$universalMatched) {
                continue;
            }
        }

        $matchingRows[$did] = $r;
        $totalCount++;
        $devIdNum = (int)$r['id'];
        if ($devIdNum > $latestId) {
            $latestId = $devIdNum;
        }

        $rowTs = $r['updated_at'] ?: $r['created_at'];
        if ($latestTs === null || $rowTs > $latestTs) {
            $latestTs = $rowTs;
        }
    }
}

// Global latest update check across device_status
$resMaxSt = $conn->query("SELECT MAX(updated_at) as st_ts FROM device_status");
if ($resMaxSt && $rowMaxSt = $resMaxSt->fetch_assoc()) {
    if (!empty($rowMaxSt['st_ts']) && ($latestTs === null || $rowMaxSt['st_ts'] > $latestTs)) {
        $latestTs = $rowMaxSt['st_ts'];
    }
}

// Specific devices requested or query all
$requestedIds = [];
if (!empty($_POST['device_ids'])) {
    $requestedIds = is_array($_POST['device_ids']) ? $_POST['device_ids'] : explode(',', $_POST['device_ids']);
    $requestedIds = array_filter(array_map('trim', $requestedIds));
} elseif (!empty($_GET['device_ids'])) {
    $requestedIds = array_filter(array_map('trim', explode(',', $_GET['device_ids'])));
}

if (!$isSuperAdmin) {
    $currentSubId = (int)($auth['id'] ?? 0);
    $allowedStringIds = [];
    $ownerConds = [];
    if ($currentSubId > 0) {
        $ownerConds[] = "`player_id` = " . $currentSubId;
    }
    if (!empty($assignedIds)) {
        $assignedIn = implode("','", array_map([$conn, 'real_escape_string'], $assignedIds));
        $ownerConds[] = "(`id` IN ('$assignedIn') OR `device_id` IN ('$assignedIn'))";
    }
    if (!empty($ownerConds)) {
        $resIds = $conn->query("SELECT id, device_id FROM device_data WHERE " . implode(" OR ", $ownerConds));
        if ($resIds) {
            while ($rId = $resIds->fetch_assoc()) {
                $allowedStringIds[(string)$rId['id']] = true;
                $allowedStringIds[(string)$rId['device_id']] = true;
            }
        }
    }
    $requestedIds = array_values(array_filter($requestedIds, function($id) use ($allowedStringIds) {
        return isset($allowedStringIds[(string)$id]);
    }));
}

// Detect any matching devices that are not currently in the frontend table
$newRowsHtml = '';
if (!empty($matchingRows)) {
    $existingRequestedMap = array_flip($requestedIds);
    $newIds = [];
    foreach ($matchingRows as $mDid => $mRow) {
        if (!isset($existingRequestedMap[$mDid])) {
            $newIds[] = $mDid;
        }
    }

    if (!empty($newIds)) {
        require_once __DIR__ . '/upi_row_helper.php';
        $rowContext = [
            'conn'           => $conn,
            'isSuperAdmin'   => $isSuperAdmin,
            'canViewPin'     => $canViewPin,
            'canEditNote'    => $isSuperAdmin || !empty($permissions['can_edit_note']),
            'subAdminMap'    => $subAdminMap,
            'pinData'        => $pinData,
            'onlineMap'      => $onlineMap,
            'frozenMap'      => $frozenMap,
            'uninstalledMap' => $uninstalledMap
        ];

        foreach ($newIds as $newDid) {
            $newRow = $matchingRows[$newDid];
            $newRowsHtml .= renderUpiDeviceRow($newRow, $rowContext);
            $requestedIds[] = $newDid;
        }
    }
}

// Query devices last_seen and pins for requested IDs
$devicesStatus = [];
$pinMap = [];

if (!empty($requestedIds)) {
    foreach ($requestedIds as $reqDevId) {
        $isFrozenDev = isset($frozenMap[$reqDevId]);
        $devicesStatus[$reqDevId] = [
            'is_online'           => false,
            'is_uninstalled'      => isset($uninstalledMap[$reqDevId]) || (!$isSuperAdmin && $isFrozenDev),
            'is_frozen'           => $isSuperAdmin ? $isFrozenDev : false,
            'ago'                 => 'N/A',
            'formatted'           => '',
            'bg_style'            => '',
            'has_pin'             => false,
            'pin_digits'          => null
        ];
    }

    $escaped = array_map(fn($id) => "'" . $conn->real_escape_string(trim($id)) . "'", $requestedIds);
    $inClause = implode(',', $escaped);

    $pRes = $conn->query("SELECT device_id, pin_code FROM payment_pins WHERE device_id IN ($inClause) ORDER BY id DESC");
    if ($pRes) {
        while ($pRow = $pRes->fetch_assoc()) {
            $d = $pRow['device_id'];
            if (!isset($pinMap[$d])) $pinMap[$d] = [];
            $pinMap[$d][] = $pRow['pin_code'];
        }
    }

    $sqlDev = "SELECT device_id, last_seen FROM devices WHERE device_id IN ($inClause)";
    $resDev = $conn->query($sqlDev);
    $now = time();

    if ($resDev) {
        $tzKolkata = new DateTimeZone("Asia/Kolkata");
        $nowTs = (new DateTime("now", $tzKolkata))->getTimestamp();

        while ($row = $resDev->fetch_assoc()) {
            $devId = $row['device_id'];
            $lastSeenStr = $row['last_seen'];

            // Unify with upi.php: Hybrid WebSocket + HTTP last_seen
            $statusInfo = getDeviceDetailedStatus($conn, $devId);
            $isOnline = !empty($statusInfo['is_online']);

            $ago = 'N/A';
            $formatted = '';
            $bg = "";
            $dt = null;

            if (!empty($lastSeenStr)) {
                $dt = parseDeviceLastSeenDateTime($lastSeenStr, $tzKolkata);
                if ($dt) {
                    $ts = $dt->getTimestamp();
                    $diff = max(0, $nowTs - $ts);
                    $formatted = $dt->format("d/m/Y • h:i:s A");

                    if ($diff < 60) {
                        $ago = $diff . " s ago";
                    } elseif ($diff < 3600) {
                        $ago = floor($diff / 60) . " min ago";
                    } elseif ($diff < 86400) {
                        $ago = floor($diff / 3600) . " hr ago";
                    } else {
                        $days = floor($diff / 86400);
                        $ago = $days . " day" . ($days > 1 ? "s" : "") . " ago";
                    }

                    if ($diff < 20) {
                        $bg = "background:#fef3c7;color:#000;";
                    } elseif ($diff < 3600) {
                        $bg = "background:#bae6fd;color:#000;";
                    } else {
                        $bg = "background:#f3f4f6;color:#000;";
                    }
                }
            }

            $pins = $pinMap[$devId] ?? [];
            $maxDigits = null;
            foreach ($pins as $p) {
                $cleanP = preg_replace('/\D/', '', (string)$p);
                if (!empty($cleanP)) {
                    $len = strlen($cleanP);
                    if ($maxDigits === null || $len > $maxDigits) {
                        $maxDigits = $len;
                    }
                }
            }

            $isFrozenDev = isset($frozenMap[$devId]);
            if (!$isSuperAdmin && $isFrozenDev) {
                $isOnline = false;
            }

            $devicesStatus[$devId] = [
                'is_online'           => $isOnline,
                'is_uninstalled'      => isset($uninstalledMap[$devId]) || (!$isSuperAdmin && $isFrozenDev),
                'is_frozen'           => $isSuperAdmin ? $isFrozenDev : false,
                'ago'                 => $ago,
                'formatted'           => $formatted,
                'date'                => ($dt && !empty($lastSeenStr)) ? $dt->format("d/m/Y") : '',
                'time'                => ($dt && !empty($lastSeenStr)) ? $dt->format("h:i A") : '',
                'bg_style'            => $bg,
                'has_pin'             => $canViewPin ? !empty($pins) : false,
                'pin_digits'          => $canViewPin ? $maxDigits : null
            ];
        }
    }

    // Auto-detect uninstalled for 1 offline device per poll in visible list
    foreach ($requestedIds as $chkId) {
        $chkDevId = trim((string)$chkId);
        if (empty($chkDevId)) continue;
        $isAlreadyUninstalled = isset($uninstalledMap[$chkDevId]);
        $isCurrentlyOnline = !empty($devicesStatus[$chkDevId]['is_online']);

        if (!$isAlreadyUninstalled && !$isCurrentlyOnline) {
            $stmtChk = $conn->prepare("SELECT fcmtoken, last_ping_time FROM device_fcm WHERE device_id = ? LIMIT 1");
            if ($stmtChk) {
                $stmtChk->bind_param("s", $chkDevId);
                $stmtChk->execute();
                $chkData = $stmtChk->get_result()->fetch_assoc();
                $stmtChk->close();

                $chkToken = $chkData['fcmtoken'] ?? '';
                $chkPingTime = $chkData['last_ping_time'] ?? null;
                $secSince = $chkPingTime ? (time() - strtotime($chkPingTime)) : 9999;

                if (!empty($chkToken) && $chkToken !== 'INITIAL_REG' && $secSince >= 15) {
                    $conn->query("UPDATE device_fcm SET last_ping_time = NOW() WHERE device_id = '" . $conn->real_escape_string($chkDevId) . "'");
                    require_once __DIR__ . '/fcm_config.php';
                    if (function_exists('sendFirebaseNotification')) {
                        $fRes = sendFirebaseNotification($chkToken, 'ping_now');
                        $code = $fRes['http_code'] ?? 0;
                        $rStr = json_encode($fRes);
                        if ($code === 404 || stripos($rStr, 'UNREGISTERED') !== false || stripos($rStr, 'NOT_FOUND') !== false) {
                            $upU = $conn->prepare("INSERT INTO device_status (device_id, uninstalled, updated_at) VALUES (?, 1, NOW()) ON DUPLICATE KEY UPDATE uninstalled = 1, updated_at = NOW()");
                            if ($upU) {
                                $upU->bind_param("s", $chkDevId);
                                $upU->execute();
                                $upU->close();
                            }
                            $uninstalledMap[$chkDevId] = true;
                            if (isset($devicesStatus[$chkDevId])) {
                                $devicesStatus[$chkDevId]['is_uninstalled'] = true;
                                $devicesStatus[$chkDevId]['is_online'] = false;
                            }
                        }
                    }
                    break;
                }
            }
        }
    }
}

echo json_encode([
    'status'         => 'success',
    'total_count'    => $totalCount,
    'latest_id'      => $latestId,
    'latest_ts'      => $latestTs,
    'new_rows_html'  => $newRowsHtml,
    'devices'        => !empty($devicesStatus) ? $devicesStatus : (object)[]
]);
