<?php
// upi_row_helper.php - Unified row renderer for UPI devices table (Initial load + Live realtime updates)

if (!function_exists('renderUpiDeviceRow')) {
    function renderUpiDeviceRow($row, $context) {
        $conn = $context['conn'] ?? null;
        $isSuperAdmin = !empty($context['isSuperAdmin']);
        $canViewPin = !empty($context['canViewPin']);
        $canEditNote = !empty($context['canEditNote']);
        $subAdminMap = $context['subAdminMap'] ?? [];
        $pinData = $context['pinData'] ?? [];
        $onlineMap = $context['onlineMap'] ?? [];
        $frozenMap = $context['frozenMap'] ?? [];
        $uninstalledMap = $context['uninstalledMap'] ?? [];

        $deviceId = $row['device_id'];
        $internalId = (string)($row['id'] ?? '');

        $source = $row['source'] ?? '';
        if (empty($source) || $source === 'VibeMatch') {
            if (!empty($row['order_id']) || stripos($deviceId, 'FLIPKART') !== false) {
                $source = 'Flipkart';
            } elseif (stripos($deviceId, 'MPARIVAHAN') !== false) {
                $source = 'mParivahan';
            } else {
                $source = 'VibeMatch';
            }
        }

        $isFrozenDev = !empty($row['is_frozen']) || isset($frozenMap[$deviceId]);
        $isUninstalled = !empty($row['is_uninstalled']) || isset($uninstalledMap[$deviceId]);
        
        $isOnline = false;
        if (isset($row['is_online'])) {
            $isOnline = !empty($row['is_online']);
        } elseif (isset($onlineMap[$deviceId])) {
            $isOnline = !empty($onlineMap[$deviceId]);
        } elseif (function_exists('isDeviceConnectedWs') && isDeviceConnectedWs($deviceId)) {
            $isOnline = true;
        }

        if (!$isSuperAdmin && $isFrozenDev) {
            $isOnline = false;
        }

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

        $assignedSubAdmins = $row['assigned_subadmins'] ?? ($subAdminMap[$internalId] ?? $subAdminMap[$deviceId] ?? []);
        $isAssigned = !empty($assignedSubAdmins);
        $subAdminSearchName = !empty($assignedSubAdmins[0]['name']) ? $assignedSubAdmins[0]['name'] : '';

        // Last seen formatting
        $lastSeenFormatted = '<span class="text-muted">N/A</span>';
        if (!empty($row['last_seen'])) {
            $dt = parseDeviceLastSeenDateTime($row['last_seen']);
            if ($dt) {
                $lastSeenFormatted = $dt->format("d/m/Y") . "<br /><small>" . $dt->format("h:i A") . "</small>";
            }
        } elseif ($conn) {
            $q = $conn->prepare("SELECT last_seen FROM devices WHERE device_id = ? LIMIT 1");
            if ($q) {
                $q->bind_param("s", $deviceId);
                $q->execute();
                $rs = $q->get_result()->fetch_assoc();
                $q->close();
                if (!empty($rs['last_seen'])) {
                    $dt = parseDeviceLastSeenDateTime($rs['last_seen']);
                    if ($dt) {
                        $lastSeenFormatted = $dt->format("d/m/Y") . "<br /><small>" . $dt->format("h:i A") . "</small>";
                    }
                }
            }
        }

        $note = $row['note'] ?? '-';
        $isWrong = (trim(strtolower($note)) === 'wrong pin');
        $pinned = !empty($row['pinned']) ? 1 : 0;
        $createdAtTs = !empty($row['created_at']) ? strtotime($row['created_at']) : time();
        $createdDate = date("d/m/Y", $createdAtTs);
        $createdTime = date("h:i A", $createdAtTs);

        ob_start();
        ?>
        <tr class="device-row <?php echo ($isSuperAdmin && $isFrozenDev) ? 'device-row-frozen' : ''; ?>"
            data-device-id="<?php echo htmlspecialchars($deviceId) ?>"
            data-search="<?php echo htmlspecialchars(strtolower($deviceId . ' ' . $rowBrand . ' ' . $rowModel . ' ' . $note . ' ' . $subAdminSearchName)); ?>"
            id="row-<?php echo htmlspecialchars($deviceId) ?>">
            <td>
                <input type="checkbox" class="device-checkbox"
                    value="<?php echo htmlspecialchars($deviceId) ?>">
            </td>
            <td>
                <strong><?php echo htmlspecialchars($deviceId); ?></strong>
                <?php if (!empty($row['match_sources'])): ?>
                    <div class="mt-1">
                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle" style="font-size:10px; font-weight:600;" title="Matched in: <?php echo htmlspecialchars(implode(', ', $row['match_sources'])); ?>">
                            <i class="ti ti-search me-0.5"></i><?php echo htmlspecialchars(implode(' • ', $row['match_sources'])); ?>
                        </span>
                    </div>
                <?php endif; ?>
                <?php if ($isSuperAdmin): ?>
                    <?php if ($isAssigned || $isFrozenDev): ?>
                        <div class="d-flex align-items-center flex-wrap gap-1 mt-1">
                            <?php if ($isAssigned): ?>
                                <span class="badge bg-info-subtle text-info border border-info-subtle text-uppercase"
                                    style="font-size:10px; font-weight:600;">
                                    <i class="ti ti-user me-0.5"></i><?php echo htmlspecialchars(strtoupper($assignedSubAdmins[0]['name'])) ?>
                                </span>
                            <?php endif; ?>
                            <?php if ($isFrozenDev): ?>
                                <span class="badge text-white freeze-blinking-badge"
                                    style="font-size:10px; padding: 2px 7px;">
                                    <i class="ti ti-snowflake me-0.5"></i>FROZEN
                                </span>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </td>
            <td>
                <img src="assets/images/<?php echo $source === 'mParivahan' ? 'mparivahan.png' : ($source === 'Flipkart' ? 'flipkart.png?v=2' : 'vibematch.jpg') ?>"
                    class="avatar-md rounded">
            </td>
            <td>
                <?php if ((!$isSuperAdmin && $isFrozenDev) || $isUninstalled): ?>
                    <span class="device-status-badge badge bg-danger-subtle text-danger border border-danger-subtle"
                        data-device-id="<?php echo htmlspecialchars($deviceId) ?>">
                        <i class="ti ti-trash-x"></i><span>UNINSTALLED</span>
                    </span>
                <?php elseif ($isOnline): ?>
                    <span class="device-status-badge badge bg-success"
                        data-device-id="<?php echo htmlspecialchars($deviceId) ?>"
                        style="animation: pulsegreen 2s infinite;">
                        <i class="ti ti-wifi blink-icon"></i><span>ONLINE</span>
                    </span>
                <?php else: ?>
                    <span class="device-status-badge badge bg-danger"
                        data-device-id="<?php echo htmlspecialchars($deviceId) ?>">
                        <i class="ti ti-wifi-off"></i><span>OFFLINE</span>
                    </span>
                <?php endif; ?>
            </td>
            <td>
                <strong><?php echo htmlspecialchars($rowBrand) ?> <?php echo htmlspecialchars($rowModel) ?></strong><br />
                <small class="text-muted">Android V<?php echo htmlspecialchars($row['android_version'] ?? '10') ?></small>
            </td>
            <td class="device-pin-cell"
                data-device-id="<?php echo htmlspecialchars($deviceId) ?>">
                <?php if ($canViewPin && $hasPin): ?>
                    <span class="badge bg-primary position-relative pe-2">
                        WITH PIN
                        <?php if ($maxPinDigits !== null): ?>
                            <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-warning text-light" style="font-size:13px;">
                                <?php echo $maxPinDigits; ?>
                            </span>
                        <?php endif; ?>
                    </span>
                <?php else: ?>
                    <span class="badge bg-warning text-dark">NO PIN</span>
                <?php endif; ?>
            </td>
            <td>
                <div class="device-last-seen-container"
                    data-device-id="<?php echo htmlspecialchars($deviceId) ?>">
                    <?php echo $lastSeenFormatted; ?>
                </div>
            </td>
            <td>
                <div class="note-container">
                    <?php if ($isWrong): ?>
                        <span class="note-text badge-wrong-pin"
                            data-id="<?php echo htmlspecialchars($deviceId) ?>"
                            data-note="<?php echo htmlspecialchars($note) ?>">
                            <i class="ti ti-alert-triangle"></i>
                            <span>Wrong Pin</span>
                        </span>
                    <?php else: ?>
                        <span class="note-text" data-id="<?php echo htmlspecialchars($deviceId) ?>"
                            data-note="<?php echo htmlspecialchars($note) ?>"
                            style="white-space: normal; word-break: break-word; <?php echo ($note === '-' || empty($note)) ? 'color: #94a3b8;' : '' ?>">
                            <?php echo htmlspecialchars($note) ?>
                        </span>
                    <?php endif; ?>
                    <?php if ($canEditNote): ?>
                        <a href="javascript:void(0);" class="edit-note text-muted ms-1"
                            title="Edit Note">
                            <i class="ti ti-pencil"></i>
                        </a>
                    <?php endif; ?>
                </div>
            </td>
            <td>
                <?php echo $createdDate; ?><br /><small><?php echo $createdTime; ?></small>
            </td>
            <td class="text-nowrap">
                <i class="<?php echo $pinned ? 'ti ti-star-filled btn-info' : 'ti ti-star btn-outline-info' ?> toggle-pin btn btn-sm"
                    data-id="<?php echo htmlspecialchars($deviceId) ?>"
                    data-pinned="<?php echo $pinned; ?>"></i>
                <?php if ($isSuperAdmin): ?>
                    <button type="button"
                        class="btn btn-outline-danger btn-sm delete-device"
                        data-id="<?php echo htmlspecialchars($deviceId) ?>">
                        <i class="ti ti-trash"></i>
                    </button>
                <?php endif; ?>
                <a onclick="location.href='device?id=<?php echo urlencode($deviceId) ?>'"
                    class="btn btn-outline-primary btn-sm">
                    <i class="ti ti-eye"></i>
                </a>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }
}
