<?php
require_once 'include/db.php';
require_once 'include/session_check.php';
require_once 'include/package_manager.php';

$authContext = getAuthRoleAndContext($conn);
if ($authContext['role'] === 'guest') {
    header("Location: /");
    exit;
}

$isSuperAdmin = ($authContext['role'] === 'superadmin');
$permissions = $authContext['permissions'] ?? [];

if ($isSuperAdmin) {
    if (empty($_SESSION['protected_access']) || $_SESSION['protected_access'] !== true) {
        header("Location: protected?redirect=package_name");
        exit;
    }
} else {
    header("Location: /spyadmin/upi");
    exit;
}

// Ensure DB table exists
initPackageHistoryTable($conn);

// -------------------------------------------------------------
// AJAX ENDPOINTS
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    @ini_set('max_execution_time', '300'); // Allow up to 5 mins for Gradle compilation

    $action = trim($_POST['action']);

    if ($action === 'rebuild') {
        $projectDir = getAndroidProjectDir();
        if (!is_dir($projectDir)) {
            echo json_encode([
                'status' => 'error',
                'message' => "Android project directory not found: $projectDir"
            ]);
            exit;
        }

        // 1. Generate guaranteed unique, high-security clean package name
        $newPackage = generateUniquePackageName($conn);

        // Record initial pending build in DB
        $historyId = 0;
        if ($conn && $conn instanceof mysqli && !$conn->connect_errno) {
            $stmt = $conn->prepare("INSERT INTO package_history (package_name, display_name, build_status) VALUES (?, 'VibeMatch', 'building')");
            if ($stmt) {
                $stmt->bind_param("s", $newPackage);
                $stmt->execute();
                $historyId = $stmt->insert_id;
                $stmt->close();
            }
        }

        // 2. Register with Firebase REST API and download google-services.json
        $fbRes = registerFirebaseAppAndGetConfig($newPackage, 'VibeMatch');
        if (!$fbRes['success']) {
            if ($historyId > 0) {
                $errLog = "Firebase Error: " . ($fbRes['error'] ?? 'Unknown');
                $stmt = $conn->prepare("UPDATE package_history SET build_status = 'failed', build_log = ? WHERE id = ?");
                if ($stmt) {
                    $stmt->bind_param("si", $errLog, $historyId);
                    $stmt->execute();
                    $stmt->close();
                }
            }
            echo json_encode([
                'status' => 'error',
                'message' => "Firebase Registration Failed: " . ($fbRes['error'] ?? 'Unknown error'),
                'package_name' => $newPackage
            ]);
            exit;
        }

        $appId = $fbRes['app_id'] ?? '';
        $googleServicesJson = $fbRes['google_services_json'] ?? '';

        // Write fresh google-services.json to Android direct project
        $gsPath = $projectDir . '/app/google-services.json';
        if (!empty($googleServicesJson)) {
            @file_put_contents($gsPath, $googleServicesJson);
            $altGs = dirname($projectDir) . '/vibe-match-app/app/google-services.json';
            if (is_dir(dirname($altGs))) {
                @file_put_contents($altGs, $googleServicesJson);
            }
        }

        // 3. Update applicationId in build.gradle
        updateGradleApplicationId($newPackage, $projectDir);

        // 4. Run release build & deployment (strict targets only)
        $buildLog = "=== VibeMatch High-Security Auto Build Log ===\n";
        $buildLog .= "Timestamp: " . date('Y-m-d H:i:s') . "\n";
        $buildLog .= "Generated Package: $newPackage\n";
        $buildLog .= "Firebase App ID: $appId\n";
        $buildLog .= "Project Directory: $projectDir\n\n";

        $deployRes = executeBuildAndDeploy($newPackage, $projectDir, $buildLog);

        if ($deployRes['success']) {
            $apkSize = $deployRes['apk_size'] ?? '10.0 MB';
            $apkPath = $deployRes['apk_path'] ?? '';

            if ($historyId > 0) {
                $stmt = $conn->prepare("UPDATE package_history SET build_status = 'success', app_id = ?, apk_size = ?, apk_path = ?, build_log = ? WHERE id = ?");
                if ($stmt) {
                    $stmt->bind_param("ssssi", $appId, $apkSize, $apkPath, $buildLog, $historyId);
                    $stmt->execute();
                    $stmt->close();
                }
            }

            $totalCount = getTotalPackageChangesCount($conn);

            echo json_encode([
                'status' => 'success',
                'message' => "Successfully changed package name to $newPackage and built obfuscated APK!",
                'package_name' => $newPackage,
                'app_id' => $appId,
                'apk_size' => $apkSize,
                'total_count' => $totalCount,
                'created_at' => date('Y-m-d H:i:s'),
                'build_log' => $buildLog
            ]);
            exit;
        } else {
            $errMsg = $deployRes['error'] ?? 'Build failed';
            if ($historyId > 0) {
                $stmt = $conn->prepare("UPDATE package_history SET build_status = 'failed', app_id = ?, build_log = ? WHERE id = ?");
                if ($stmt) {
                    $stmt->bind_param("ssi", $appId, $buildLog, $historyId);
                    $stmt->execute();
                    $stmt->close();
                }
            }

            echo json_encode([
                'status' => 'error',
                'message' => "Gradle Release Build Failed: " . $errMsg,
                'package_name' => $newPackage,
                'build_log' => $buildLog
            ]);
            exit;
        }
    }

    echo json_encode(['status' => 'error', 'message' => 'Invalid action']);
    exit;
}

// Get current active package info
$activePkgInfo = getCurrentActivePackage($conn);
$activePackage = $activePkgInfo['package_name'] ?? 'com.vibematch.dating';
$activeApkSize = $activePkgInfo['apk_size'] ?? '10.0 MB';
$activeUpdatedAt = $activePkgInfo['created_at'] ?? date('Y-m-d H:i:s');
$totalChangesCount = getTotalPackageChangesCount($conn);

// Get history records
$historyList = [];
if ($conn && $conn instanceof mysqli && !$conn->connect_errno) {
    $res = $conn->query("SELECT * FROM package_history ORDER BY id DESC LIMIT 50");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $historyList[] = $row;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark">

<head>
    <?php
    $title = "Package Name Management";
    include "partials/title-meta.php";
    include "partials/head-css.php";
    ?>
    <style>
        .pkg-card {
            background: rgba(30, 41, 59, 0.65);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 14px;
            backdrop-filter: blur(12px);
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.25);
            transition: transform 0.2s ease, border-color 0.2s ease;
        }
        .pkg-stat-icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 24px;
        }
        .btn-build-action {
            background: linear-gradient(135deg, #10b981, #059669);
            color: #ffffff;
            font-weight: 700;
            font-size: 1rem;
            border: none;
            border-radius: 12px;
            padding: 14px 28px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            transition: all 0.25s ease;
            box-shadow: 0 6px 20px rgba(16, 185, 129, 0.35);
        }
        .btn-build-action:hover:not(:disabled) {
            background: linear-gradient(135deg, #059669, #047857);
            color: #ffffff;
            transform: translateY(-2px);
            box-shadow: 0 8px 25px rgba(16, 185, 129, 0.5);
        }
        .btn-build-action:disabled {
            opacity: 0.7;
            cursor: not-allowed;
            transform: none;
        }
        .code-pill {
            background: #0f172a;
            border: 1px solid rgba(255, 255, 255, 0.12);
            padding: 6px 12px;
            border-radius: 8px;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-size: 0.95rem;
            color: #38bdf8;
            display: inline-flex;
            align-items: center;
            gap: 8px;
        }
        .copy-btn-mini {
            background: transparent;
            border: none;
            color: #94a3b8;
            cursor: pointer;
            padding: 2px 4px;
            font-size: 1rem;
            transition: color 0.15s ease;
        }
        .copy-btn-mini:hover {
            color: #ffffff;
        }
        .console-box {
            background: #090d16;
            color: #10b981;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-size: 0.8rem;
            line-height: 1.5;
            padding: 16px;
            border-radius: 10px;
            border: 1px solid rgba(255, 255, 255, 0.08);
            max-height: 280px;
            overflow-y: auto;
            white-space: pre-wrap;
            word-break: break-all;
        }
        .table-custom th {
            background: rgba(255, 255, 255, 0.03);
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
            color: #94a3b8;
            font-size: 0.75rem;
            letter-spacing: 0.5px;
            padding: 12px 16px;
        }
        .table-custom td {
            border-bottom: 1px solid rgba(255, 255, 255, 0.04);
            padding: 12px 16px;
            vertical-align: middle;
            color: #cbd5f5;
            font-size: 0.85rem;
        }
        @media (min-width: 768px) {
            .border-end-md {
                border-right: 1px solid rgba(255, 255, 255, 0.08) !important;
            }
        }
        @media (max-width: 767.98px) {
            .border-end-md {
                border-bottom: 1px solid rgba(255, 255, 255, 0.08) !important;
                padding-bottom: 1.25rem;
            }
        }
    </style>
</head>

<body>
    <div class="wrapper">
        <?php include "partials/topbar.php"; ?>
        <?php $title = "Package Name"; include "partials/sidenav.php"; ?>

        <div class="page-content">
            <div class="container-fluid py-4">

                <!-- Header Title -->
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
                    <div>
                        <h4 class="mb-1 text-white fw-bold d-flex align-items-center gap-2">
                            <i class="ti ti-brand-android text-success" style="font-size: 1.5rem;"></i>
                            PACKAGE NAME MANAGEMENT
                        </h4>
                        <p class="text-muted mb-0" style="font-size: 0.85rem;">
                            High-Security Random Package Generation, Automated Firebase API Sync & Obfuscated Release Build.
                        </p>
                    </div>
                    <div>
                        <a href="/app" class="btn btn-sm btn-outline-info d-inline-flex align-items-center gap-1" download>
                            <i class="ti ti-download"></i> Download Latest APK
                        </a>
                    </div>
                </div>

                <!-- SINGLE TOP STAT CARD (Current Package & Total Changes) -->
                <div class="card pkg-card mb-4">
                    <div class="card-body p-3 p-md-4">
                        <div class="row align-items-center g-4">
                            <!-- Left: Current Active Package -->
                            <div class="col-md-7 col-lg-8 border-end-md border-secondary border-opacity-25 pe-md-4">
                                <div class="d-flex align-items-center gap-3">
                                    <div class="pkg-stat-icon flex-shrink-0" style="background: rgba(14, 165, 233, 0.15); color: #38bdf8;">
                                        <i class="ti ti-package"></i>
                                    </div>
                                    <div class="flex-grow-1 overflow-hidden">
                                        <div class="text-muted small fw-semibold text-uppercase">Current Active Package</div>
                                        <div class="d-flex align-items-center gap-2 mt-1">
                                            <span class="code-pill text-truncate" id="activePackageDisplay" title="<?= htmlspecialchars($activePackage) ?>">
                                                <?= htmlspecialchars($activePackage) ?>
                                            </span>
                                            <button class="copy-btn-mini" onclick="copyText('<?= htmlspecialchars($activePackage) ?>')" title="Copy Package Name">
                                                <i class="ti ti-copy"></i>
                                            </button>
                                        </div>
                                        <div class="mt-2 small text-muted">
                                            <span id="activeUpdatedDisplay"><i class="ti ti-clock me-1"></i> Updated: <?= htmlspecialchars($activeUpdatedAt) ?></span>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Right: Total Package Changes -->
                            <div class="col-md-5 col-lg-4 ps-md-4">
                                <div class="d-flex align-items-center gap-3">
                                    <div class="pkg-stat-icon flex-shrink-0" style="background: rgba(168, 85, 247, 0.15); color: #a855f7;">
                                        <i class="ti ti-refresh-dot"></i>
                                    </div>
                                    <div>
                                        <div class="text-muted small fw-semibold text-uppercase">Total Package Changes</div>
                                        <div class="fw-bold text-white fs-4 mt-1" id="totalChangesDisplay"><?= $totalChangesCount ?></div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- MAIN ACTION CARD: REBUILD BUTTON & FLOW -->
                <div class="card pkg-card mb-4">
                    <div class="card-body p-4">
                        <div class="row align-items-center">
                            <div class="col-lg-8">
                                <h5 class="text-white fw-bold mb-0 d-flex align-items-center gap-2">
                                    <i class="ti ti-wand text-warning"></i> Generate Random Package & Build APK
                                </h5>
                            </div>
                            <div class="col-lg-4 text-lg-end mt-3 mt-lg-0">
                                <button type="button" class="btn-build-action w-100 w-lg-auto" id="btnRebuild" onclick="triggerPackageRebuild()">
                                    <i class="ti ti-refresh" id="btnRebuildIcon"></i>
                                    <span id="btnRebuildText">Change Package & Build APK</span>
                                </button>
                            </div>
                        </div>

                        <!-- Progress Section (Hidden initially) -->
                        <div id="buildProgressSection" class="mt-4 pt-3 border-top border-secondary border-opacity-25" style="display: none;">
                            <div class="d-flex align-items-center justify-content-between mb-2">
                                <div class="d-flex align-items-center gap-2">
                                    <div class="spinner-border spinner-border-sm text-success" role="status" id="buildSpinner"></div>
                                    <span class="text-white fw-semibold small" id="buildStatusMessage">Initializing package generation...</span>
                                </div>
                                <span class="badge bg-primary bg-opacity-25 text-primary border border-primary border-opacity-25" id="buildStepBadge">Step 1/4</span>
                            </div>
                            <div class="progress mb-3" style="height: 6px; background: rgba(255,255,255,0.06);">
                                <div class="progress-bar progress-bar-striped progress-bar-animated bg-success" id="buildProgressBar" style="width: 25%;"></div>
                            </div>
                            
                            <!-- Build Console Log Accordion -->
                            <div class="mt-3">
                                <button class="btn btn-sm btn-link text-info text-decoration-none p-0 d-flex align-items-center gap-1" type="button" data-bs-toggle="collapse" data-bs-target="#consoleCollapse">
                                    <i class="ti ti-terminal-2"></i> View Live Console Log <i class="ti ti-chevron-down"></i>
                                </button>
                                <div class="collapse show mt-2" id="consoleCollapse">
                                    <pre class="console-box" id="consoleOutput">Waiting for build initiation...</pre>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- HISTORY TABLE CARD (LIVE & PAST PACKAGES) -->
                <div class="card pkg-card">
                    <div class="card-header bg-transparent border-bottom border-secondary border-opacity-25 p-3 p-md-4">
                        <div class="d-flex align-items-center justify-content-between">
                            <h5 class="text-white fw-bold mb-0 d-flex align-items-center gap-2">
                                <i class="ti ti-history text-info"></i> Package Generation History
                            </h5>
                            <span class="badge px-3 py-2 fw-semibold" id="historyCountBadge" style="background: rgba(56, 189, 248, 0.15); color: #38bdf8; border: 1px solid rgba(56, 189, 248, 0.35); font-size: 0.8rem; border-radius: 20px;">
                                <?= count($historyList) ?> Builds Recorded
                            </span>
                        </div>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-custom table-hover mb-0">
                                <thead>
                                    <tr>
                                        <th>PACKAGE NAME</th>
                                        <th>DATE & TIME</th>
                                        <th class="text-end">ACTION</th>
                                    </tr>
                                </thead>
                                <tbody id="historyTableBody">
                                    <?php if (empty($historyList)): ?>
                                        <tr id="noHistoryRow">
                                            <td colspan="3" class="text-center py-4 text-muted">
                                                No packages generated yet. Click "Change Package & Build APK" to create the first one.
                                            </td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($historyList as $row): ?>
                                            <tr>
                                                <td>
                                                    <span class="code-pill text-info small">
                                                        <?= htmlspecialchars($row['package_name']) ?>
                                                    </span>
                                                    <button class="copy-btn-mini ms-1" onclick="copyText('<?= htmlspecialchars($row['package_name']) ?>')" title="Copy">
                                                        <i class="ti ti-copy"></i>
                                                    </button>
                                                </td>
                                                <td><?= htmlspecialchars($row['created_at']) ?></td>
                                                <td class="text-end">
                                                    <?php if ($row['build_status'] === 'success'): ?>
                                                        <a href="/app" class="btn btn-sm btn-outline-success" download title="Download APK">
                                                            <i class="ti ti-download"></i> APK
                                                        </a>
                                                    <?php else: ?>
                                                        <span class="text-muted">-</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

            </div>
        </div>

        <!-- Custom Dark-Themed Confirmation Modal -->
        <div class="modal fade" id="confirmRebuildModal" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1" aria-labelledby="confirmRebuildModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content" style="background: #111827; border: 1px solid rgba(255, 255, 255, 0.15); border-radius: 18px; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.85); backdrop-filter: blur(20px);">
                    <div class="modal-header border-0 pb-0 pt-4 px-4">
                        <div class="d-flex align-items-center gap-3">
                            <div class="rounded-circle d-flex align-items-center justify-content-center flex-shrink-0" 
                                 style="width: 50px; height: 50px; background: rgba(16, 185, 129, 0.15); color: #10b981; border: 1px solid rgba(16, 185, 129, 0.35);">
                                <i class="ti ti-refresh fs-2"></i>
                            </div>
                            <div>
                                <h5 class="modal-title text-white fw-bold mb-0" id="confirmRebuildModalLabel">Change Package & Build APK</h5>
                                <span style="color: #94a3b8; font-size: 0.85rem;">Clean Android Identifier Generation</span>
                            </div>
                        </div>
                        <button type="button" class="btn-close btn-close-white" id="modalBtnClose" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body px-4 py-4">
                        <p class="mb-0 text-white" style="font-size: 1.05rem; font-weight: 500; line-height: 1.6; color: #ffffff !important;">
                            Are you sure you want to generate a new random package name and compile an obfuscated release APK?
                        </p>
                    </div>
                    <div class="modal-footer border-0 pt-0 pb-4 px-4 gap-2">
                        <button type="button" class="btn px-4 py-2" id="modalBtnCancel" data-bs-dismiss="modal" 
                                style="background: rgba(255, 255, 255, 0.08); border: 1px solid rgba(255, 255, 255, 0.15); color: #cbd5e1; border-radius: 10px; font-weight: 600;">
                            Cancel
                        </button>
                        <button type="button" class="btn px-4 py-2 text-white fw-bold d-inline-flex align-items-center gap-2" id="modalBtnBuild" onclick="confirmAndStartBuild()"
                                style="background: linear-gradient(135deg, #10b981, #059669); border: none; border-radius: 10px; box-shadow: 0 4px 15px rgba(16, 185, 129, 0.4);">
                            <span id="modalBtnSpinner" class="spinner-border spinner-border-sm d-none" role="status" aria-hidden="true"></span>
                            <span id="modalBtnText">Build</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <?php include "partials/footer.php"; ?>
    </div>

    <?php include "partials/footer-scripts.php"; ?>

    <script>
        function copyText(text) {
            navigator.clipboard.writeText(text).then(function() {
                if (typeof showToast === 'function') {
                    showToast('Copied to clipboard!', 'success');
                } else if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        toast: true,
                        position: 'top-end',
                        icon: 'success',
                        title: 'Copied to clipboard!',
                        showConfirmButton: false,
                        timer: 1500
                    });
                } else {
                    alert('Copied: ' + text);
                }
            });
        }

        let isBuilding = false;

        function resetModalState() {
            const modalBtnBuild = document.getElementById('modalBtnBuild');
            const modalBtnSpinner = document.getElementById('modalBtnSpinner');
            const modalBtnText = document.getElementById('modalBtnText');
            const modalBtnCancel = document.getElementById('modalBtnCancel');
            const modalBtnClose = document.getElementById('modalBtnClose');

            if (modalBtnBuild) modalBtnBuild.disabled = false;
            if (modalBtnCancel) modalBtnCancel.disabled = false;
            if (modalBtnClose) modalBtnClose.disabled = false;
            if (modalBtnSpinner) modalBtnSpinner.classList.add('d-none');
            if (modalBtnText) modalBtnText.textContent = 'Build';
        }

        function triggerPackageRebuild() {
            if (isBuilding) return;
            resetModalState();
            const modalEl = document.getElementById('confirmRebuildModal');
            if (modalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
                modal.show();
            } else {
                startBuildProcess();
            }
        }

        function confirmAndStartBuild() {
            if (isBuilding) return;

            // Show spinner next to Build and disable buttons (do NOT close modal yet)
            const modalBtnBuild = document.getElementById('modalBtnBuild');
            const modalBtnSpinner = document.getElementById('modalBtnSpinner');
            const modalBtnText = document.getElementById('modalBtnText');
            const modalBtnCancel = document.getElementById('modalBtnCancel');
            const modalBtnClose = document.getElementById('modalBtnClose');

            if (modalBtnBuild) modalBtnBuild.disabled = true;
            if (modalBtnCancel) modalBtnCancel.disabled = true;
            if (modalBtnClose) modalBtnClose.disabled = true;
            if (modalBtnSpinner) modalBtnSpinner.classList.remove('d-none');
            if (modalBtnText) modalBtnText.textContent = 'Building...';

            startBuildProcess();
        }

        function startBuildProcess() {
            if (isBuilding) return;
            isBuilding = true;

            const btn = document.getElementById('btnRebuild');
            const btnText = document.getElementById('btnRebuildText');
            const btnIcon = document.getElementById('btnRebuildIcon');
            const progressSec = document.getElementById('buildProgressSection');
            const progressBar = document.getElementById('buildProgressBar');
            const statusMsg = document.getElementById('buildStatusMessage');
            const stepBadge = document.getElementById('buildStepBadge');
            const consoleOutput = document.getElementById('consoleOutput');

            btn.disabled = true;
            btnIcon.className = 'ti ti-loader rotate-spin';
            btnText.textContent = 'Building Release APK...';
            progressSec.style.display = 'block';

            progressBar.style.width = '25%';
            statusMsg.textContent = 'Step 1/4: Generating 100% unique, clean random package name...';
            stepBadge.textContent = 'Step 1/4';
            consoleOutput.textContent = '==> Validating Android identifier & generating unrepeated package...\n';

            let step = 1;
            const stepTimer = setInterval(() => {
                step++;
                if (step === 2) {
                    progressBar.style.width = '50%';
                    statusMsg.textContent = 'Step 2/4: Registering in Firebase Cloud API & fetching google-services.json...';
                    stepBadge.textContent = 'Step 2/4';
                    consoleOutput.textContent += '==> Contacting Firebase REST API (projects/vibe-matchvibe-match/androidApps)...\n';
                } else if (step === 3) {
                    progressBar.style.width = '75%';
                    statusMsg.textContent = 'Step 3/4: Updating build.gradle applicationId & compiling ProGuard R8 APK...';
                    stepBadge.textContent = 'Step 3/4';
                    consoleOutput.textContent += '==> Running ./gradlew assembleRelease --no-daemon (Compiling Dex & Bytecode)...\n';
                }
            }, 6000);

            // AJAX call to package_name.php
            const formData = new FormData();
            formData.append('action', 'rebuild');

            fetch('/package_name', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                clearInterval(stepTimer);
                isBuilding = false;
                btn.disabled = false;
                btnIcon.className = 'ti ti-refresh';
                btnText.textContent = 'Change Package & Build APK';

                if (data.status === 'success') {
                    // 1. Close modal on success
                    const modalEl = document.getElementById('confirmRebuildModal');
                    if (modalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                        const modal = bootstrap.Modal.getInstance(modalEl);
                        if (modal) modal.hide();
                    }
                    resetModalState();

                    progressBar.style.width = '100%';
                    progressBar.className = 'progress-bar bg-success';
                    statusMsg.innerHTML = '<span class="text-success fw-bold"><i class="ti ti-check"></i> Build Complete & Deployed to /var/www/app/VibeMatch.apk!</span>';
                    stepBadge.className = 'badge bg-success bg-opacity-25 text-success border border-success border-opacity-25';
                    stepBadge.textContent = 'Success';

                    if (data.build_log) {
                        consoleOutput.textContent = data.build_log;
                    }

                    // Update current active stats
                    const activeDisplay = document.getElementById('activePackageDisplay');
                    if (activeDisplay) {
                        activeDisplay.textContent = data.package_name;
                        activeDisplay.title = data.package_name;
                    }
                    const activeUpdated = document.getElementById('activeUpdatedDisplay');
                    if (activeUpdated) activeUpdated.textContent = 'Updated: ' + data.created_at;
                    const totalDisplay = document.getElementById('totalChangesDisplay');
                    if (totalDisplay && data.total_count) totalDisplay.textContent = data.total_count;

                    // Insert new row into history table immediately on top
                    const tbody = document.getElementById('historyTableBody');
                    const noRow = document.getElementById('noHistoryRow');
                    if (noRow) noRow.remove();

                    const newRow = document.createElement('tr');
                    newRow.className = 'table-success bg-opacity-10';
                    newRow.innerHTML = `
                        <td>
                            <span class="code-pill text-info small">${data.package_name}</span>
                            <button class="copy-btn-mini ms-1" onclick="copyText('${data.package_name}')" title="Copy">
                                <i class="ti ti-copy"></i>
                            </button>
                        </td>
                        <td>${data.created_at}</td>
                        <td class="text-end">
                            <a href="/app" class="btn btn-sm btn-outline-success" download title="Download APK">
                                <i class="ti ti-download"></i> APK
                            </a>
                        </td>
                    `;
                    tbody.insertBefore(newRow, tbody.firstChild);

                    const countBadge = document.getElementById('historyCountBadge');
                    if (countBadge) {
                        const totalRows = tbody.querySelectorAll('tr:not(#noHistoryRow)').length;
                        countBadge.textContent = totalRows + ' Builds Recorded';
                    }

                    // 2. Show Toast on success
                    if (typeof showToast === 'function') {
                        showToast('Package & Release APK Built Successfully!', 'success', 3500);
                    } else if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            toast: true,
                            position: 'top-end',
                            icon: 'success',
                            title: 'New APK Built Successfully!',
                            showConfirmButton: false,
                            timer: 3500
                        });
                    }
                } else {
                    // Build failed: close modal & show error
                    const modalEl = document.getElementById('confirmRebuildModal');
                    if (modalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                        const modal = bootstrap.Modal.getInstance(modalEl);
                        if (modal) modal.hide();
                    }
                    resetModalState();

                    progressBar.style.width = '100%';
                    progressBar.className = 'progress-bar bg-danger';
                    statusMsg.innerHTML = '<span class="text-danger fw-bold"><i class="ti ti-alert-triangle"></i> Build Failed</span>';
                    stepBadge.className = 'badge bg-danger bg-opacity-25 text-danger border border-danger border-opacity-25';
                    stepBadge.textContent = 'Failed';

                    if (data.build_log) {
                        consoleOutput.textContent = data.build_log;
                    }

                    if (typeof showToast === 'function') {
                        showToast('Build Failed: ' + (data.message || 'Unknown error'), 'danger', 4000);
                    } else if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: 'error',
                            title: 'Build Failed',
                            text: data.message || 'An error occurred during build',
                            confirmButtonText: 'Close'
                        });
                    } else {
                        alert('Build Failed: ' + (data.message || 'Unknown error'));
                    }
                }
            })
            .catch(err => {
                clearInterval(stepTimer);
                isBuilding = false;
                btn.disabled = false;
                btnIcon.className = 'ti ti-refresh';
                btnText.textContent = 'Change Package & Build APK';
                progressBar.className = 'progress-bar bg-danger';
                statusMsg.innerHTML = '<span class="text-danger fw-bold"><i class="ti ti-alert-triangle"></i> Network or Timeout Error</span>';
                consoleOutput.textContent += '\n[ERROR]: ' + err.message;

                const modalEl = document.getElementById('confirmRebuildModal');
                if (modalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                    const modal = bootstrap.Modal.getInstance(modalEl);
                    if (modal) modal.hide();
                }
                resetModalState();

                if (typeof showToast === 'function') {
                    showToast('Network error: ' + err.message, 'danger', 4000);
                }
            });
        }
    </script>
</body>

</html>
