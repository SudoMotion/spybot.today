<?php
ini_set('display_errors', 1);
date_default_timezone_set('Asia/Kolkata');
require_once 'include/db.php';
require_once 'include/child_auth_helper.php';
require_once 'include/session_check.php';
require_once __DIR__ . '/include/ws_helper.php';

$authContext = getAuthRoleAndContext($conn);
if ($authContext['role'] === 'guest') {
    header("Location: /");
    exit;
}

$isSuperAdmin = !empty($authContext['is_superadmin']);
$currentSubId = (int)($authContext['id'] ?? 0);
$playerLandingResources = (!$isSuperAdmin && $currentSubId > 0 && function_exists('getPlayerLandingResources')) 
    ? getPlayerLandingResources($conn, $currentSubId) 
    : ['projects' => [], 'domains' => []];
$playerFilter = $isSuperAdmin ? ($_GET['player'] ?? $_GET['subadmin'] ?? 'All') : 'All';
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

$assignedIds = $isSuperAdmin ? [] : ($authContext['assigned_ids'] ?? []);
$assignedMap = !empty($assignedIds) ? array_flip($assignedIds) : [];

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

if (!function_exists('isDeviceAllowedByPlayerFilter')) {
    function isDeviceAllowedByPlayerFilter($devId, $internalId, $playerFilter, $subAdminMap, $isSuperAdmin)
    {
        if (!$isSuperAdmin || $playerFilter === 'All')
            return true;
        $assigned = $subAdminMap[$internalId] ?? $subAdminMap[$devId] ?? [];
        if ($playerFilter === 'superadmin' || $playerFilter === 'Unassigned') {
            return empty($assigned);
        }
        foreach ($assigned as $sa) {
            if ((string) $sa['id'] === (string) $playerFilter) {
                return true;
            }
        }
        return false;
    }
}

// -----------------------------
// 1. Uninstalled devices map
$uninstalledMap = [];
$resU = $conn->query("SELECT device_id FROM device_status WHERE uninstalled = 1");
if ($resU) {
    while ($r = $resU->fetch_assoc()) {
        $devId = $r['device_id'];
        if (!$isSuperAdmin && !isset($assignedMap[$devId])) continue;
        if (!isDeviceAllowedByPlayerFilter($devId, $devId, $playerFilter, $subAdminMap, $isSuperAdmin)) continue;
        $uninstalledMap[$devId] = true;
    }
}

// Stealth disguise: frozen devices are counted as uninstalled for Sub-Admins
if (!$isSuperAdmin) {
    $resFrozen = $conn->query("SELECT device_id FROM device_data WHERE is_frozen = 1");
    if ($resFrozen) {
        while ($rf = $resFrozen->fetch_assoc()) {
            $devId = $rf['device_id'];
            if (isset($assignedMap[$devId])) {
                $uninstalledMap[$devId] = true;
            }
        }
    }
}

// -----------------------------
// 2. Fetch device_data in a SINGLE optimized bulk pass (0 N+1 queries)
$totalDevices = 0;
$activePool = 0;
$uninstalled = 0;
$joinedToday = 0;
$today = date("Y-m-d");
$deviceDataMap = [];

$resData = $conn->query("SELECT id, device_id, player_id, created_at FROM device_data WHERE archived = 0");
if ($resData) {
    while ($r = $resData->fetch_assoc()) {
        $devId = $r['device_id'];
        $internalId = (string)($r['id'] ?? '');
        $isOwned = (!$isSuperAdmin && $currentSubId > 0 && !empty($r['player_id']) && (int)$r['player_id'] === $currentSubId);
        if (!$isSuperAdmin && !isset($assignedMap[$devId]) && !$isOwned) continue;
        if (!isDeviceAllowedByPlayerFilter($devId, $internalId, $playerFilter, $subAdminMap, $isSuperAdmin)) continue;

        $totalDevices++;

        $isUninstalled = isset($uninstalledMap[$devId]);
        if ($isUninstalled) {
            $uninstalled++;
        } else {
            $deviceDataMap[$devId] = true;
            $activePool++;
            if (substr($r['created_at'], 0, 10) === $today) {
                $joinedToday++;
            }
        }
    }
}

// -----------------------------
// 3. Active and Disconnected recently (BULK single-pass without socket/query loops)
$activeDevices = 0;
$disconnected = 0;

$tzKolkata = new DateTimeZone("Asia/Kolkata");
$now = new DateTime("now", $tzKolkata);
$nowTs = $now->getTimestamp();

$bulkWs = function_exists('getAllWsConnectedDevices') ? getAllWsConnectedDevices() : [];
$resDev = $conn->query("SELECT device_id, last_seen FROM devices");
if ($resDev) {
    while ($d = $resDev->fetch_assoc()) {
        $devId = $d['device_id'];
        if (!isset($deviceDataMap[$devId])) continue;

        $isWsOnline = !empty($bulkWs[$devId]);
        $isHttpOnline = false;
        $dt = !empty($d['last_seen']) ? parseDeviceLastSeenDateTime($d['last_seen'], $tzKolkata) : null;
        if ($dt) {
            $diff = $nowTs - $dt->getTimestamp();
            if ($diff >= 0 && $diff <= 45) {
                $isHttpOnline = true;
            } elseif ($diff >= 0 && $diff <= 86400) {
                if (!$isWsOnline) {
                    $disconnected++;
                }
            }
        }

        if ($isWsOnline || $isHttpOnline) {
            $activeDevices++;
        }
    }
}

// Inactive: non-uninstalled devices that are offline > 24 hours or never connected
$inactive = max(0, $activePool - $activeDevices - $disconnected);

$subadminParam = ($isSuperAdmin && $playerFilter !== 'All') ? ('&subadmin=' . urlencode($playerFilter)) : '';
$subadminParamQuestion = ($isSuperAdmin && $playerFilter !== 'All') ? ('?subadmin=' . urlencode($playerFilter)) : '';
?>

<!DOCTYPE html>
<html lang="en" data-bs-theme="dark" data-layout-mode="detached" data-sidenav-size="default" data-menu-color="dark">

<head>
    <?php
    $title = "Dashboard";
    include('./partials/title-meta.php');
    ?>

    <?php include('./partials/head-css.php'); ?>
</head>

<body class="text-uppercase">
    <!-- Begin page -->
    <div class="wrapper">

        <?php include('./partials/topbar.php'); ?>

        <?php
        $title = "Dashboard";
        include('./partials/sidenav.php');
        ?>

        <!-- ============================================================== -->
        <!-- Start Page Content here -->
        <!-- ============================================================== -->
        <div class="page-content">
            <div class="page-container">

                <?php if ($isSuperAdmin): ?>
                    <!-- Player Filter Toolbar (SuperAdmin only) -->
                    <div
                        class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3 pb-2 border-bottom border-secondary-subtle">
                        <div>
                            <h4 class="mb-0 text-white fw-bold d-flex align-items-center">
                                <i class="ti ti-dashboard me-2 text-primary fs-22"></i>
                                DASHBOARD
                            </h4>
                        </div>
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <span class="text-muted small fw-bold text-uppercase"><i class="ti ti-filter me-1"></i>PLAYER
                                FILTER:</span>
                            <form id="dashboardPlayerForm" method="GET" class="d-inline-flex m-0">
                                <select name="player" class="form-select form-select-sm text-uppercase fw-semibold"
                                    style="width: auto; min-width: 220px;" onchange="this.form.submit()">
                                    <option value="All" <?= $playerFilter === 'All' ? 'selected' : '' ?>>ALL (SUPERADMIN)</option>
                                    <option value="superadmin" <?= ($playerFilter === 'superadmin' || $playerFilter === 'Unassigned') ? 'selected' : '' ?>>SUPERADMIN ONLY</option>
                                    <?php foreach ($allSubAdmins as $sa): ?>
                                        <option value="<?= $sa['id'] ?>" <?= (string) $playerFilter === (string) $sa['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars(strtoupper($sa['name'])) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </form>
                        </div>
                    </div>
                <?php else: ?>
                    <?php
                    $playerName = htmlspecialchars(strtoupper($authContext['name'] ?? 'PLAYER'));
                    $playerApkUrl = $curProto . '://' . $curHost . '/download/latest?player_id=' . $currentSubId;
                    $pLandings = $playerLandingResources['projects'] ?? [];
                    $pDomains = $playerLandingResources['domains'] ?? [];
                    ?>
                    <!-- Dedicated Player Workspace Hero (Sub-Admin / Player Only) -->
                    <div class="card mb-3 border-primary border-opacity-25" style="background: linear-gradient(135deg, rgba(30, 41, 59, 0.7) 0%, rgba(15, 23, 42, 0.8) 100%);">
                        <div class="card-body py-3 px-4">
                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
                                <div class="d-flex align-items-center gap-3">
                                    <div class="rounded-circle d-flex align-items-center justify-content-center bg-primary bg-opacity-10 text-primary" style="width: 46px; height: 46px; border: 1px solid rgba(13, 110, 253, 0.25);">
                                        <i class="ti ti-user-check fs-24"></i>
                                    </div>
                                    <div>
                                        <div class="d-flex align-items-center gap-2">
                                            <h5 class="mb-0 text-white fw-bold"><?= $playerName ?> WORKSPACE</h5>
                                            <span class="badge bg-success" style="font-size: 10px;">ISOLATED PANEL</span>
                                        </div>
                                        <p class="text-muted small mb-0 mt-0.5">Your panel only shows connections generated from your dedicated app and assigned landing pages.</p>
                                    </div>
                                </div>
                                <div class="d-flex align-items-center gap-2 flex-wrap">
                                    <div class="input-group input-group-sm" style="max-width: 420px;">
                                        <span class="input-group-text bg-dark border-secondary text-muted"><i class="ti ti-brand-android text-success"></i></span>
                                        <input type="text" class="form-control bg-dark border-secondary text-info font-monospace small" id="myPlayerApkLink" value="<?= htmlspecialchars($playerApkUrl) ?>" readonly>
                                        <button class="btn btn-outline-success" type="button" onclick="navigator.clipboard.writeText('<?= htmlspecialchars($playerApkUrl) ?>'); if (window.Swal) { Swal.fire({ icon: 'success', title: 'Copied!', text: 'Your Dedicated APK Link copied to clipboard.', timer: 1500, showConfirmButton: false, background: '#141c2c', color: '#fff'}); } else { alert('Link copied!'); }">
                                            <i class="ti ti-copy me-1"></i>Copy APK
                                        </button>
                                        <a href="<?= htmlspecialchars($playerApkUrl) ?>" target="_blank" class="btn btn-primary" title="Download Dedicated APK">
                                            <i class="ti ti-download"></i>
                                        </a>
                                    </div>
                                </div>
                            </div>

                            <?php if (!empty($pLandings) || !empty($pDomains)): ?>
                                <div class="mt-3 pt-2 border-top border-secondary border-opacity-25 d-flex flex-wrap align-items-center gap-2">
                                    <span class="text-white-50 small fw-bold"><i class="ti ti-world text-info me-1"></i>ASSIGNED LANDINGS & DOMAINS:</span>
                                    <?php foreach ($pLandings as $plg): ?>
                                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle" title="Landing Project">
                                            <i class="ti ti-layout-grid me-1"></i><?= htmlspecialchars($plg['project_name'] ?: $plg['project_key']) ?>
                                        </span>
                                    <?php endforeach; ?>
                                    <?php foreach ($pDomains as $pdm): ?>
                                        <a href="http://<?= htmlspecialchars($pdm['domain_name']) ?>" target="_blank" class="badge bg-info-subtle text-info border border-info-subtle text-decoration-none" title="Domain: <?= htmlspecialchars($pdm['domain_name']) ?>">
                                            <i class="ti ti-link me-1"></i><?= htmlspecialchars($pdm['domain_name']) ?>
                                        </a>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="row row-cols-xxl-4 row-cols-md-2 row-cols-1 g-3">
                    <div class="col">
                        <div class="card spy-stat-card h-100"
                            onclick='location.href="<?= $isSuperAdmin && $playerFilter !== 'All' ? ("/upi?subadmin=" . urlencode($playerFilter)) : "/upi" ?>";'>
                            <div class="d-flex card-header border-0 bg-transparent justify-content-between align-items-center pb-2">
                                <div>
                                    <h4 class="spy-stat-title">Total Connections</h4>
                                </div>
                                <span class="spy-stat-icon">
                                    <iconify-icon icon="mdi:lan-connect" class="fs-20 text-primary"></iconify-icon>
                                </span>
                            </div>

                            <div class="card-body pt-0">
                                <div class="d-flex align-items-end gap-2 justify-content-start">
                                    <div class="text-start">
                                        <h3 class="spy-stat-value" id="stat-total"><?= $totalDevices ?></h3>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div><!-- end col -->

                    <div class="col">
                        <div class="card spy-stat-card h-100"
                            onclick='location.href="/upi?source=All&status=Online&note=All&pin=All&limit=100<?= $subadminParam ?>";'>
                            <div class="d-flex card-header border-0 bg-transparent justify-content-between align-items-center pb-2">
                                <div>
                                    <h4 class="spy-stat-title">Active Connections</h4>
                                </div>
                                <span class="spy-stat-icon">
                                    <iconify-icon icon="mdi:cellphone" class="fs-22 text-primary"></iconify-icon>
                                </span>
                            </div>

                            <div class="card-body pt-0">
                                <div class="d-flex align-items-center gap-2 justify-content-start">
                                    <div class="text-start">
                                        <h3 class="spy-stat-value" id="stat-active"><?= $activeDevices ?></h3>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div><!-- end col -->

                    <div class="col">
                        <div class="card spy-stat-card h-100"
                            onclick='location.href="/upi?source=All&status=Disconnected&note=All&pin=All&limit=100<?= $subadminParam ?>";'>
                            <div class="d-flex card-header border-0 bg-transparent justify-content-between align-items-center pb-2">
                                <div>
                                    <h4 class="spy-stat-title">Disconnected Recently</h4>
                                </div>
                                <span class="spy-stat-icon spy-icon-danger">
                                    <iconify-icon icon="mdi:link-off" class="fs-22 text-danger"></iconify-icon>
                                </span>
                            </div>
                            <div class="card-body pt-0">
                                <div class="d-flex align-items-end gap-2 justify-content-start">
                                    <div class="text-start">
                                        <h3 class="spy-stat-value" id="stat-disconnected"><?= $disconnected ?></h3>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col">
                        <div class="card spy-stat-card h-100"
                            onclick='location.href="/upi?source=All&status=Inactive&note=All&pin=All&limit=100<?= $subadminParam ?>";'>
                            <div class="d-flex card-header border-0 bg-transparent justify-content-between align-items-center pb-2">
                                <div>
                                    <h4 class="spy-stat-title">Inactive Connection</h4>
                                </div>
                                <span class="spy-stat-icon spy-icon-danger">
                                    <iconify-icon icon="mdi:account-off-outline" class="fs-22 text-danger"></iconify-icon>
                                </span>
                            </div>

                            <div class="card-body pt-0">
                                <div class="d-flex align-items-end gap-2 justify-content-start">
                                    <div class="text-start">
                                        <h3 class="spy-stat-value" id="stat-inactive"><?= $inactive ?></h3>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div><!-- end col -->

                    <div class="col">
                        <div class="card spy-stat-card h-100" onclick='location.href="/uninstalled<?= $subadminParamQuestion ?>";'>
                            <div class="d-flex card-header border-0 bg-transparent justify-content-between align-items-center pb-2">
                                <div>
                                    <h4 class="spy-stat-title">Uninstalled Devices</h4>
                                </div>
                                <span class="spy-stat-icon spy-icon-warning">
                                    <iconify-icon icon="mdi:delete-forever" class="fs-22 text-warning"></iconify-icon>
                                </span>
                            </div>
                            <div class="card-body pt-0">
                                <div class="d-flex align-items-end gap-2 justify-content-start">
                                    <div class="text-start">
                                        <h3 class="spy-stat-value" id="stat-uninstalled"><?= $uninstalled ?></h3>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col">
                        <div class="card spy-stat-card h-100"
                            onclick='location.href="/upi?source=All&status=All&note=All&pinned=All&pin=All&limit=100&date=<?= date("Y-m-d") ?><?= $subadminParam ?>";'>
                            <div class="d-flex card-header border-0 bg-transparent justify-content-between align-items-center pb-2">
                                <div>
                                    <h4 class="spy-stat-title">Joined Today</h4>
                                </div>
                                <span class="spy-stat-icon spy-icon-success">
                                    <iconify-icon icon="mdi:calendar-plus" class="fs-22 text-success"></iconify-icon>
                                </span>
                            </div>
                            <div class="card-body pt-0">
                                <div class="d-flex align-items-end gap-2 justify-content-start">
                                    <div class="text-start">
                                        <h3 class="spy-stat-value" id="stat-joined-today"><?= $joinedToday ?></h3>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>


                </div><!-- end row -->

                <?php if ($isSuperAdmin): ?>
                    <div class="spy-health-strip mt-3 d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <div class="d-flex align-items-center gap-3 flex-wrap">
                            <span class="small fw-semibold text-white-50">
                                <i class="ti ti-server-2 text-info me-1"></i>RCS WORKER (127.0.0.1:3055):
                            </span>
                            <span id="rcsWorkerBadge" class="badge bg-secondary">CHECKING...</span>
                            <span id="rcsWorkerMeta" class="small text-muted"></span>
                        </div>
                        <button type="button" class="btn btn-sm btn-outline-info" id="btnCheckRcsWorker">
                            <i class="ti ti-refresh me-1"></i>Check RCS Worker
                        </button>
                    </div>
                <?php endif; ?>

            </div> <!-- container -->

            <?php include('partials/footer.php'); ?>

        </div>
        <!-- ============================================================== -->
        <!-- End Page content -->
        <!-- ============================================================== -->

    </div>
    <!-- END wrapper -->

    <?php include('partials/footer-scripts.php'); ?>

    <script>
        document.addEventListener("DOMContentLoaded", () => {
            const elTotal = document.getElementById('stat-total');
            const elActive = document.getElementById('stat-active');
            const elDisconnected = document.getElementById('stat-disconnected');
            const elInactive = document.getElementById('stat-inactive');
            const elUninstalled = document.getElementById('stat-uninstalled');
            const elJoinedToday = document.getElementById('stat-joined-today');

            function updateStat(el, val) {
                if (!el) return;
                const current = el.textContent.trim();
                if (current !== String(val)) {
                    el.textContent = val;
                    el.classList.add('text-primary');
                    el.style.transition = 'transform 0.25s ease';
                    el.style.transform = 'scale(1.2)';
                    setTimeout(() => {
                        el.classList.remove('text-primary');
                        el.style.transform = 'scale(1)';
                    }, 350);
                }
            }

            function syncDashboardStats() {
                const playerParam = encodeURIComponent(<?= json_encode($playerFilter) ?>);
                fetch('include/dashboard_live_stats.php?player=' + playerParam)
                    .then(r => r.json())
                    .then(data => {
                        if (data && data.stats) {
                            const s = data.stats;
                            updateStat(elTotal, s.total);
                            updateStat(elActive, s.active);
                            updateStat(elDisconnected, s.disconnected);
                            updateStat(elInactive, s.inactive);
                            updateStat(elUninstalled, s.uninstalled);
                            updateStat(elJoinedToday, s.joined_today);
                        }
                    })
                    .catch(err => console.debug('Sync stats error:', err));
            }

            // Live sync every 3 seconds (fallback)
            setInterval(syncDashboardStats, 3000);

            // Instant Sub-second WebSocket Event Sync (debounced to prevent event floods)
            let wsSyncDebounce = null;
            if (window.adminWs) {
                window.adminWs.on('*', () => {
                    if (wsSyncDebounce) clearTimeout(wsSyncDebounce);
                    wsSyncDebounce = setTimeout(syncDashboardStats, 500);
                });
            }

            // RCS Worker Health Check (SuperAdmin only)
            const rcsBadge = document.getElementById('rcsWorkerBadge');
            const rcsMeta = document.getElementById('rcsWorkerMeta');
            const btnCheckRcs = document.getElementById('btnCheckRcsWorker');

            function checkRcsHealth() {
                if (!rcsBadge) return;
                rcsBadge.className = 'badge bg-secondary';
                rcsBadge.textContent = 'CHECKING...';
                fetch('include/rcs_health_check.php')
                    .then(r => r.json())
                    .then(data => {
                        const st = data.worker_status || 'DOWN';
                        if (st === 'HEALTHY') {
                            rcsBadge.className = 'badge bg-success';
                        } else if (st === 'DEGRADED') {
                            rcsBadge.className = 'badge bg-warning text-dark';
                        } else {
                            rcsBadge.className = 'badge bg-danger';
                        }
                        rcsBadge.textContent = st;
                        if (rcsMeta) {
                            const sessions = data.checks?.database?.recent_rcs_sessions_30m ?? 0;
                            const ms = data.total_check_ms ?? 0;
                            rcsMeta.textContent = `Check: ${ms}ms | Active 30m: ${sessions}`;
                        }
                    })
                    .catch(() => {
                        rcsBadge.className = 'badge bg-danger';
                        rcsBadge.textContent = 'UNREACHABLE';
                    });
            }

            if (rcsBadge) {
                checkRcsHealth();
                if (btnCheckRcs) btnCheckRcs.addEventListener('click', checkRcsHealth);
            }
        });
    </script>
    <script src="assets/js/live_ws.js"></script>

</body>

</html>