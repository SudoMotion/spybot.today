<?php
/**
 * Cloud APK Storage Manager & Distribution Hub
 * High-performance APK management with Cloudflare R2 / AWS S3 / MinIO support,
 * automated permanent download URLs, version history, instant rollbacks, and storage tracking.
 */

require_once 'include/db.php';
require_once 'include/session_check.php';
require_once 'include/CloudStorageService.php';

$authContext = getAuthRoleAndContext($conn);
if ($authContext['role'] === 'guest') {
    header("Location: /");
    exit;
}
if (empty($authContext['is_superadmin'])) {
    header("Location: /dashboard");
    exit;
}
date_default_timezone_set('Asia/Kolkata');

// Auto-run migration if table does not exist
$tableCheck = $conn->query("SHOW TABLES LIKE 'cloud_apks'");
if (!$tableCheck || $tableCheck->num_rows === 0) {
    require_once __DIR__ . '/migrations/20261118_cloud_apk_storage.php';
    runCloudApkStorageMigration($conn);
}

$storageService = new CloudStorageService($conn);

// Dedicated Download Domain (Protected: Never use panel domain spybot.today for public downloads)
$curProto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? 80) == 443 ? 'https' : 'http';
if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
    $curProto = $_SERVER['HTTP_X_FORWARDED_PROTO'];
}
$curHost = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? 'localhost';

$dedicatedDomain = getEnvVar('APK_DOWNLOAD_DOMAIN', '');
if (empty($dedicatedDomain) && isset($conn) && $conn instanceof mysqli && !$conn->connect_errno) {
    $resD = @$conn->query("SELECT public_url FROM cloud_storage_settings WHERE is_active = 1 AND public_url != '' ORDER BY id DESC LIMIT 1");
    if ($resD && $rowD = $resD->fetch_assoc()) {
        $dedicatedDomain = $rowD['public_url'];
    }
}
if (empty($dedicatedDomain)) {
    $cloudPub = $storageService->getPublicUrlBase();
    if (!empty($cloudPub)) {
        $dedicatedDomain = $cloudPub;
    }
}
if (empty($dedicatedDomain) || str_contains($dedicatedDomain, 'spybot.today')) {
    $dedicatedDomain = (str_contains($curHost, 'spybot.today') || $curHost === 'localhost' || $curHost === '127.0.0.1')
        ? 'https://download.wales'
        : $curProto . '://' . $curHost;
}
if (!str_starts_with($dedicatedDomain, 'http://') && !str_starts_with($dedicatedDomain, 'https://')) {
    $dedicatedDomain = 'https://' . $dedicatedDomain;
}
$dedicatedDomain = rtrim($dedicatedDomain, '/');
$serverBase = $dedicatedDomain;
$permanentDownloadUrl = str_contains($dedicatedDomain, '/download/latest') ? $dedicatedDomain : ($dedicatedDomain . '/download/latest');
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php
    $title = "Upload App";
    include "partials/title-meta.php";
    include "partials/head-css.php";
    ?>
    <style>
      .stat-card {
        background: #141c2c;
        border: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: 14px;
        padding: 22px;
        position: relative;
        overflow: hidden;
        transition: transform 0.2s ease, border-color 0.2s ease;
      }
      .stat-card:hover {
        border-color: rgba(56, 189, 248, 0.3);
      }
      .stat-icon {
        width: 48px;
        height: 48px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 24px;
      }
      .upload-dropzone {
        border: 2px dashed rgba(56, 189, 248, 0.35);
        border-radius: 16px;
        padding: 40px 24px;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 14px;
        cursor: pointer;
        background: rgba(15, 23, 42, 0.6);
        transition: all 0.25s ease;
      }
      .upload-dropzone:hover, .upload-dropzone.dragover {
        border-color: #38bdf8;
        background: rgba(15, 23, 42, 0.95);
        box-shadow: 0 0 25px rgba(56, 189, 248, 0.2);
        transform: translateY(-2px);
      }
      .url-copy-box {
        background: rgba(15, 23, 42, 0.8);
        border: 1px solid rgba(56, 189, 248, 0.25);
        border-radius: 12px;
        padding: 14px 18px;
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
      }
      .url-text {
        font-family: 'Consolas', 'Courier New', monospace;
        color: #38bdf8;
        font-size: 0.95rem;
        word-break: break-all;
        font-weight: 600;
      }
      .badge-published {
        background: rgba(16, 185, 129, 0.15);
        color: #10b981;
        border: 1px solid rgba(16, 185, 129, 0.3);
        padding: 5px 10px;
        border-radius: 8px;
        font-weight: 600;
        font-size: 0.78rem;
        display: inline-flex;
        align-items: center;
        gap: 5px;
      }
      .badge-archived {
        background: rgba(148, 163, 184, 0.12);
        color: #94a3b8;
        border: 1px solid rgba(148, 163, 184, 0.2);
        padding: 5px 10px;
        border-radius: 8px;
        font-weight: 500;
        font-size: 0.78rem;
        display: inline-flex;
        align-items: center;
        gap: 5px;
      }
      .badge-cloud {
        background: rgba(56, 189, 248, 0.12);
        color: #38bdf8;
        border: 1px solid rgba(56, 189, 248, 0.25);
        padding: 4px 8px;
        border-radius: 6px;
        font-size: 0.75rem;
        font-weight: 600;
      }
      .table-apk-history th {
        font-size: 0.75rem;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: #94a3b8;
        background: rgba(15, 23, 42, 0.5) !important;
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
      }
      .table-apk-history td {
        vertical-align: middle;
        border-bottom: 1px solid rgba(255, 255, 255, 0.05);
      }
      .sha-badge {
        font-family: monospace;
        font-size: 0.78rem;
        color: #cbd5e1;
        background: rgba(255, 255, 255, 0.05);
        padding: 3px 8px;
        border-radius: 6px;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 4px;
      }
      .sha-badge:hover {
        background: rgba(56, 189, 248, 0.15);
        color: #38bdf8;
      }
    </style>
</head>

<body>
<div class="wrapper">

    <?php include "partials/topbar.php"; ?>
    <?php include "partials/sidenav.php"; ?>

    <div class="page-content p-4">
        
        <!-- Header -->
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
            <div>
                <h4 class="fw-bold mb-0 text-white d-flex align-items-center gap-2">
                    <i class="ti ti-upload text-info" style="font-size: 28px;"></i> Upload App
                </h4>
            </div>
            <div class="d-flex align-items-center gap-2">
                <a href="/mario" target="_blank" class="btn btn-outline-danger btn-sm d-inline-flex align-items-center gap-1" style="border-radius: 8px; border-color: rgba(229,37,33,0.4); color: #ff5252;">
                    <i class="ti ti-external-link"></i> Mario Landing View
                </a>
                <a href="landing_pages?tab=domains" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1" style="border-radius: 8px;">
                    <i class="ti ti-world"></i> Landing Control
                </a>
            </div>
        </div>

        <!-- 1. Statistics Cards -->
        <div class="row g-3 mb-4">
            <!-- Total Builds -->
            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex align-items-center justify-content-between">
                        <div>
                            <span class="text-muted text-uppercase fw-semibold small">Total APK Builds</span>
                            <h3 class="fw-bold text-white mb-0 mt-2" id="statTotalBuilds">--</h3>
                            <span class="d-none" id="statStorageDriver"></span>
                        </div>
                        <div class="stat-icon" style="background: rgba(56, 189, 248, 0.12); color: #38bdf8;">
                            <i class="ti ti-versions"></i>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Storage Used -->
            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex align-items-center justify-content-between">
                        <div>
                            <span class="text-muted text-uppercase fw-semibold small">Storage Used</span>
                            <h3 class="fw-bold text-white mb-0 mt-2" id="statStorageUsed">--</h3>
                            <span class="d-none" id="statStorageNotice"></span>
                        </div>
                        <div class="stat-icon" style="background: rgba(168, 85, 247, 0.12); color: #a855f7;">
                            <i class="ti ti-database"></i>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Active Published Version -->
            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex align-items-center justify-content-between">
                        <div>
                            <span class="text-muted text-uppercase fw-semibold small">Active Version</span>
                            <h3 class="fw-bold text-success mb-0 mt-2 d-flex align-items-center gap-2" id="statActiveVersion">
                                --
                            </h3>
                            <span class="text-muted small mt-1 d-block" id="statActiveDate">--</span>
                        </div>
                        <div class="stat-icon" style="background: rgba(16, 185, 129, 0.15); color: #10b981;">
                            <i class="ti ti-circle-check"></i>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Total Downloads -->
            <div class="col-sm-6 col-xl-3">
                <div class="stat-card">
                    <div class="d-flex align-items-center justify-content-between">
                        <div>
                            <span class="text-muted text-uppercase fw-semibold small">Total Downloads</span>
                            <h3 class="fw-bold text-white mb-0 mt-2" id="statTotalDownloads">--</h3>
                        </div>
                        <div class="stat-icon" style="background: rgba(245, 158, 11, 0.12); color: #f59e0b;">
                            <i class="ti ti-download"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- 2. Permanent Download URL Bar -->
        <div class="stat-card mb-4">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                <span class="text-muted text-uppercase fw-semibold small"><i class="ti ti-link me-1 text-info"></i> Download URL</span>
                <span id="cloudStatusBadge" class="badge-published"><i class="ti ti-circle-filled" style="font-size: 8px;"></i> Active</span>
                <span class="d-none" id="currentBucketName">VPS NVMe Disk</span>
            </div>
            <div class="url-copy-box">
                <span class="url-text" id="permanentUrlText"><?= htmlspecialchars($permanentDownloadUrl) ?></span>
                <div class="d-flex align-items-center gap-2 flex-shrink-0">
                    <button class="btn btn-sm btn-primary px-3 d-inline-flex align-items-center gap-1" id="copyUrlBtn" onclick="copyPermanentUrl()">
                        <i class="ti ti-copy"></i> Copy URL
                    </button>
                    <button class="btn btn-sm btn-outline-info px-2 d-inline-flex align-items-center gap-1" onclick="changeDownloadDomainModal()" title="Set / Change Fresh Download Domain">
                        <i class="ti ti-world"></i> Set Domain
                    </button>
                    <a href="<?= htmlspecialchars($permanentDownloadUrl) ?>" target="_blank" class="btn btn-sm btn-outline-light px-2" title="Test Download">
                        <i class="ti ti-external-link"></i>
                    </a>
                </div>
            </div>
        </div>

        <div class="row g-4 mb-4">
            <!-- 3. Left Column: Upload New Build Form -->
            <div class="col-lg-7">
                <div class="stat-card h-100">
                    <h5 class="fw-bold text-white mb-3 d-flex align-items-center gap-2">
                        <i class="ti ti-upload text-primary"></i> Upload New APK Build
                    </h5>

                    <!-- Dropzone -->
                    <div id="drop" class="upload-dropzone mb-3">
                        <div class="rounded-circle d-flex align-items-center justify-content-center" style="width: 64px; height: 64px; background: rgba(56, 189, 248, 0.12); color: #38bdf8;">
                            <i class="ti ti-file-upload" style="font-size: 32px;"></i>
                        </div>
                        <div class="text-center">
                            <h6 id="fileName" class="text-white fw-bold mb-1">Drop APK or click to browse</h6>
                            <span class="text-muted small">.apk &bull; Max 250MB</span>
                        </div>
                        <input id="file" type="file" accept=".apk,application/vnd.android.package-archive" hidden />
                    </div>

                    <!-- Selected File Info Pill (Hidden by default) -->
                    <div id="fileInfoCard" class="p-3 rounded-3 mb-3 d-none" style="background: rgba(15, 23, 42, 0.7); border: 1px solid rgba(56, 189, 248, 0.2);">
                        <div class="d-flex justify-content-between align-items-center">
                            <div class="d-flex align-items-center gap-2">
                                <i class="ti ti-brand-android text-success fs-20"></i>
                                <div>
                                    <div class="text-white fw-bold small" id="selectedFileName">filename.apk</div>
                                    <div class="text-muted" style="font-size: 0.75rem;" id="selectedFileSize">0 MB</div>
                                </div>
                            </div>
                            <button type="button" class="btn btn-sm btn-link text-danger p-0" onclick="clearSelectedFile()">
                                <i class="ti ti-x fs-18"></i>
                            </button>
                        </div>
                    </div>

                    <!-- Version & Release Notes Inputs -->
                    <div class="row g-3 mb-3">
                        <div class="col-sm-6">
                            <label class="form-label text-white small fw-semibold">Version Name</label>
                            <input type="text" id="inputVersionName" class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="e.g. 1.2.0 (Auto-detected if empty)">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label text-white small fw-semibold">Version Code</label>
                            <input type="number" id="inputVersionCode" class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="e.g. 12 (Auto-computed)">
                        </div>
                        <div class="col-12">
                            <label class="form-label text-white small fw-semibold">Release Notes / Changelog (Optional)</label>
                            <textarea id="inputReleaseNotes" class="form-control form-control-sm bg-dark text-white border-secondary" rows="2" placeholder="e.g. Improved video chat connectivity and fixed audio sync."></textarea>
                        </div>
                        <div class="col-12">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" id="checkPublishNow" checked>
                                <label class="form-check-label text-white small fw-semibold" for="checkPublishNow">
                                    Publish immediately as active download build
                                </label>
                            </div>
                        </div>
                    </div>

                    <!-- Upload Action Button -->
                    <div class="d-flex justify-content-end">
                        <button id="uploadBtn" class="btn btn-primary px-4 py-2 fw-semibold d-inline-flex align-items-center gap-2" style="border-radius: 10px;">
                            <i class="ti ti-upload"></i> Upload & Deploy Build
                        </button>
                    </div>
                </div>
            </div>

            <!-- 4. Right Column: Currently Published Build Details -->
            <div class="col-lg-5">
                <div class="stat-card h-100">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="text-muted text-uppercase fw-bold small mb-0">
                            <i class="ti ti-device-mobile me-1 text-info"></i> Currently Active Build
                        </h6>
                        <span class="badge-published" id="activePill"><i class="ti ti-circle-filled" style="font-size: 8px;"></i> Live</span>
                    </div>

                    <div id="activeBuildDetails">
                        <div class="text-center py-5 text-muted">
                            <div class="spinner-border spinner-border-sm text-info mb-2" role="status"></div>
                            <div>Loading active build details...</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- 5. Complete Version History & Rollback Table -->
        <div class="stat-card">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                <div>
                    <h5 class="fw-bold text-white mb-0 d-flex align-items-center gap-2">
                        <i class="ti ti-history text-info"></i> Build Version History
                    </h5>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <button class="btn btn-sm btn-outline-secondary d-inline-flex align-items-center gap-1" onclick="loadBuildsList()">
                        <i class="ti ti-refresh"></i><span>Refresh</span>
                    </button>
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-hover table-apk-history align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Status</th>
                            <th>Version</th>
                            <th>File Name</th>
                            <th>File Size</th>
                            <th>SHA-256 Checksum</th>
                            <th>Uploaded</th>
                            <th>Downloads</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="historyTableBody">
                        <tr>
                            <td colspan="8" class="text-center py-4 text-muted">
                                <div class="spinner-border spinner-border-sm text-info me-2" role="status"></div>
                                Loading version history...
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

    </div>

</div>

<!-- 6. Cloud Credentials Configuration Modal -->
<div class="modal fade" id="settingsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="background: #141c2c; border: 1px solid rgba(255,255,255,0.1); border-radius: 14px;">
            <div class="modal-header border-bottom border-secondary border-opacity-25">
                <h5 class="modal-title text-white fw-bold d-flex align-items-center gap-2">
                    <i class="ti ti-cloud-cog text-info"></i> Cloud Storage Credentials
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small mb-3">
                    Configure your Cloudflare R2, AWS S3, or MinIO bucket credentials. Credentials are kept securely server-side and never exposed.
                </p>

                <div class="mb-3">
                    <label class="form-label text-white small fw-semibold">Storage Provider</label>
                    <select id="cfgDriver" class="form-select form-select-sm bg-dark text-white border-secondary">
                        <option value="cloudflare_r2">Cloudflare R2 (Recommended - $0 Egress Bandwidth)</option>
                        <option value="aws_s3">Amazon AWS S3</option>
                        <option value="minio">MinIO (Self-Hosted)</option>
                        <option value="s3_compatible">Other S3-Compatible (Backblaze B2 / Wasabi)</option>
                    </select>
                </div>

                <div class="mb-3">
                    <label class="form-label text-white small fw-semibold">Endpoint URL</label>
                    <input type="text" id="cfgEndpoint" class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="https://<ACCOUNT_ID>.r2.cloudflarestorage.com">
                    <div class="form-text text-muted" style="font-size: 0.72rem;">For Cloudflare R2: <code>https://&lt;ACCOUNT_ID&gt;.r2.cloudflarestorage.com</code></div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-8">
                        <label class="form-label text-white small fw-semibold">Bucket Name</label>
                        <input type="text" id="cfgBucket" class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="e.g. vibematch-apks">
                    </div>
                    <div class="col-4">
                        <label class="form-label text-white small fw-semibold">Region</label>
                        <input type="text" id="cfgRegion" class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="auto">
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label text-white small fw-semibold">Access Key ID</label>
                    <input type="text" id="cfgAccessKey" class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="e.g. 8f6b7...">
                </div>

                <div class="mb-3">
                    <label class="form-label text-white small fw-semibold">Secret Access Key</label>
                    <input type="password" id="cfgSecretKey" class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="••••••••••••••••">
                </div>

                <div class="mb-3">
                    <label class="form-label text-white small fw-semibold">Public CDN URL / Custom Domain (Optional)</label>
                    <input type="text" id="cfgPublicUrl" class="form-control form-control-sm bg-dark text-white border-secondary" placeholder="e.g. https://download.yourdomain.com">
                </div>
            </div>
            <div class="modal-footer border-top border-secondary border-opacity-25 d-flex justify-content-between">
                <button type="button" class="btn btn-outline-info btn-sm" onclick="testModalConnection()">
                    <i class="ti ti-bolt"></i> Test Connection
                </button>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary btn-sm" onclick="saveCloudSettings()">Save Settings</button>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include "partials/footer-scripts.php"; ?>

<script>
const API_ENDPOINT = "/api/cloud_storage_api.php";
const fileEl = document.getElementById('file');
const dropEl = document.getElementById('drop');
const uploadBtn = document.getElementById('uploadBtn');
const fileNameEl = document.getElementById('fileName');
const fileInfoCard = document.getElementById('fileInfoCard');
const selectedFileName = document.getElementById('selectedFileName');
const selectedFileSize = document.getElementById('selectedFileSize');

// 1. Initial Data Load
document.addEventListener("DOMContentLoaded", () => {
    loadBuildsList();
    loadStorageSettings();
});

// 2. Fetch and Render Builds & Stats
function loadBuildsList() {
    fetch(`${API_ENDPOINT}?action=list&_t=${Date.now()}`)
        .then(res => res.json())
        .then(data => {
            if (data.status !== 'success') return;

            // Stats
            document.getElementById('statTotalBuilds').textContent = data.analytics.total_uploads + " Builds";
            document.getElementById('statStorageUsed').textContent = data.analytics.total_storage_formatted;
            document.getElementById('statTotalDownloads').textContent = Number(data.analytics.total_downloads).toLocaleString();
            const isVpsStorage = (data.storage_driver === 'vps_local' || data.storage_driver === 'local');
            document.getElementById('statStorageDriver').textContent = isVpsStorage ? "Driver: VPS High-Speed Storage" : ("Driver: " + data.storage_driver);
            document.getElementById('currentBucketName').textContent = isVpsStorage ? "VPS NVMe Disk (/storage/apks)" : (data.bucket || 'Default');

            if (isVpsStorage) {
                document.getElementById('cloudStatusBadge').className = 'badge-published';
                document.getElementById('cloudStatusBadge').innerHTML = '<i class="ti ti-server" style="font-size: 11px;"></i> VPS Storage Active';
            } else if (data.cloud_configured) {
                document.getElementById('cloudStatusBadge').className = 'badge-published';
                document.getElementById('cloudStatusBadge').innerHTML = '<i class="ti ti-circle-filled" style="font-size: 8px;"></i> Cloud Ready';
            } else {
                document.getElementById('cloudStatusBadge').className = 'badge-archived';
                document.getElementById('cloudStatusBadge').innerHTML = '<i class="ti ti-device-floppy"></i> Local Storage';
            }

            // Active Version Card
            const activeApk = data.published_apk;
            if (activeApk) {
                document.getElementById('statActiveVersion').innerHTML = `<i class="ti ti-brand-android"></i> v${activeApk.version_name}`;
                document.getElementById('statActiveDate').textContent = "Updated: " + (activeApk.published_at ? activeApk.published_at.substring(0, 16) : 'Recently');
                
                document.getElementById('activeBuildDetails').innerHTML = `
                    <div class="d-flex align-items-center gap-3 mb-3 p-3 rounded-3" style="background: rgba(16, 185, 129, 0.08); border: 1px solid rgba(16, 185, 129, 0.2);">
                        <div class="rounded-circle d-flex align-items-center justify-content-center flex-shrink-0" style="width: 52px; height: 52px; background: rgba(16, 185, 129, 0.2); color: #10b981;">
                            <i class="ti ti-brand-android" style="font-size: 28px;"></i>
                        </div>
                        <div class="overflow-hidden">
                            <h6 class="text-white fw-bold mb-1 text-truncate">${escapeHtml(activeApk.original_filename)}</h6>
                            <div class="text-muted small">
                                <span><i class="ti ti-tag me-1"></i>v${escapeHtml(activeApk.version_name)} (Code ${activeApk.version_code})</span>
                                <span class="mx-2">•</span>
                                <span><i class="ti ti-weight me-1"></i>${activeApk.file_size_formatted}</span>
                            </div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <span class="text-muted small d-block mb-1">SHA-256 Cryptographic Hash:</span>
                        <div class="sha-badge w-100 justify-content-between p-2" onclick="copyText('${activeApk.sha256_hash}', 'SHA-256 copied!')">
                            <span class="text-truncate">${activeApk.sha256_hash}</span>
                            <i class="ti ti-copy ms-1"></i>
                        </div>
                    </div>
                    <div class="d-flex gap-2">
                        <a href="/download/latest" class="btn btn-sm btn-success w-100 d-inline-flex align-items-center justify-content-center gap-1 fw-semibold py-2" download>
                            <i class="ti ti-download"></i> Direct Download Active APK
                        </a>
                    </div>
                `;
            } else {
                document.getElementById('statActiveVersion').textContent = "None";
                document.getElementById('statActiveDate').textContent = "No build published yet";
                document.getElementById('activeBuildDetails').innerHTML = `
                    <div class="text-warning p-4 text-center">
                        <i class="ti ti-alert-triangle fs-24 mb-2 d-block"></i>
                        No active APK published. Please upload or publish a build.
                    </div>
                `;
            }

            // Table Render
            renderHistoryTable(data.list);
        })
        .catch(err => {
            console.error("Failed to load builds", err);
        });
}

function renderHistoryTable(list) {
    const tbody = document.getElementById('historyTableBody');
    if (!list || list.length === 0) {
        tbody.innerHTML = `<tr><td colspan="8" class="text-center py-4 text-muted">No APK builds uploaded yet.</td></tr>`;
        return;
    }

    let html = '';
    list.forEach(apk => {
        const isPub = apk.is_published == 1;
        const statusBadge = isPub 
            ? `<span class="badge-published"><i class="ti ti-circle-filled" style="font-size: 8px;"></i> Published</span>`
            : `<span class="badge-archived">Archived</span>`;

        const appBadge = (apk.app_id === 'mario')
            ? `<span class="badge bg-danger-subtle text-danger ms-1" style="font-size: 10px;">Mario</span>`
            : `<span class="badge bg-info-subtle text-info ms-1" style="font-size: 10px;">VibeMatch</span>`;

        const shortSha = apk.sha256_hash ? apk.sha256_hash.substring(0, 12) + '...' : '--';

        html += `
            <tr style="${isPub ? 'background: rgba(16, 185, 129, 0.04);' : ''}">
                <td>${statusBadge}</td>
                <td>
                    <span class="text-white fw-bold">v${escapeHtml(apk.version_name)}</span> ${appBadge}
                    <span class="text-muted small d-block">Code: ${apk.version_code}</span>
                </td>
                <td>
                    <div class="text-white small fw-semibold text-truncate" style="max-width: 200px;" title="${escapeHtml(apk.original_filename)}">
                        ${escapeHtml(apk.original_filename)}
                    </div>
                    <span class="badge-cloud">${apk.storage_driver === 'vps_local' ? 'VPS Storage' : (apk.storage_driver === 'local' ? 'Local' : apk.storage_driver)}</span>
                </td>
                <td><span class="text-white small">${apk.file_size_formatted}</span></td>
                <td>
                    <span class="sha-badge" onclick="copyText('${apk.sha256_hash}', 'SHA-256 Hash copied!')" title="Click to copy full SHA-256">
                        ${shortSha} <i class="ti ti-copy"></i>
                    </span>
                </td>
                <td><span class="text-muted small">${(apk.created_at || '').substring(0, 16)}</span></td>
                <td><span class="text-info fw-bold small"><i class="ti ti-download me-1"></i>${Number(apk.download_count).toLocaleString()}</span></td>
                <td class="text-end">
                    <div class="d-inline-flex gap-1">
                        ${!isPub ? `
                            <button class="btn btn-sm btn-outline-success px-2 py-1" onclick="publishBuild(${apk.id})" title="Publish this version as active download">
                                <i class="ti ti-check"></i> Publish
                            </button>
                            <button class="btn btn-sm btn-outline-warning px-2 py-1" onclick="rollbackBuild(${apk.id}, '${escapeHtml(apk.version_name)}')" title="Rollback to this version">
                                <i class="ti ti-arrow-back-up"></i> Rollback
                            </button>
                        ` : `
                            <button class="btn btn-sm btn-outline-secondary px-2 py-1" onclick="unpublishBuild(${apk.id})" title="Unpublish this build">
                                <i class="ti ti-eye-off"></i> Unpublish
                            </button>
                        `}
                        <a href="/download/latest?id=${apk.id}" class="btn btn-sm btn-outline-info px-2 py-1" title="Download this specific build" download>
                            <i class="ti ti-download"></i>
                        </a>
                        <button class="btn btn-sm btn-outline-danger px-2 py-1" onclick="deleteBuild(${apk.id}, '${escapeHtml(apk.version_name)}', ${isPub})" title="Delete APK">
                            <i class="ti ti-trash"></i>
                        </button>
                    </div>
                </td>
            </tr>
        `;
    });
    tbody.innerHTML = html;
}

// 3. Dropzone & File Selection Handlers
function updateSelectedFile() {
    const f = fileEl.files && fileEl.files[0];
    if (f) {
        selectedFileName.textContent = f.name;
        selectedFileSize.textContent = `${(f.size / (1024 * 1024)).toFixed(2)} MB • Genuine APK ready to upload`;
        fileInfoCard.classList.remove('d-none');
        fileNameEl.textContent = f.name;

        // Auto-detect version name if field is empty
        const vInput = document.getElementById('inputVersionName');
        if (!vInput.value) {
            const match = f.name.match(/[vV]?(\d+\.\d+(\.\d+)?)/);
            if (match) vInput.value = match[1];
        }
    } else {
        clearSelectedFile();
    }
}

function clearSelectedFile() {
    fileEl.value = '';
    fileInfoCard.classList.add('d-none');
    fileNameEl.textContent = "Click to browse or drop APK file here";
}

['dragenter', 'dragover'].forEach(ev => {
    dropEl.addEventListener(ev, e => { e.preventDefault(); dropEl.classList.add('dragover'); });
});
['dragleave', 'drop'].forEach(ev => {
    dropEl.addEventListener(ev, e => { e.preventDefault(); dropEl.classList.remove('dragover'); });
});
dropEl.addEventListener('click', () => fileEl.click());
dropEl.addEventListener('drop', (e) => {
    e.preventDefault();
    const files = e.dataTransfer.files;
    if (files && files[0]) {
        fileEl.files = files;
        updateSelectedFile();
    }
});
fileEl.addEventListener('change', updateSelectedFile);

// 4. Upload APK Handler with Real-time Progress Bar
uploadBtn.addEventListener('click', (e) => {
    e.preventDefault();
    const file = fileEl.files && fileEl.files[0];
    if (!file) {
        Swal.fire({
            icon: 'warning',
            title: 'No file selected',
            text: 'Please select an APK file to upload.',
            background: '#141c2c',
            color: '#fff',
            confirmButtonColor: '#38bdf8'
        });
        return;
    }

    const versionName = document.getElementById('inputVersionName').value.trim();
    const versionCode = document.getElementById('inputVersionCode').value.trim();
    const releaseNotes = document.getElementById('inputReleaseNotes').value.trim();
    const publishNow = document.getElementById('checkPublishNow').checked ? 1 : 0;

    const fd = new FormData();
    fd.append('file', file, file.name);
    fd.append('action', 'upload');
    const detectedAppId = file.name.toLowerCase().includes('mario') ? 'mario' : 'vibematch';
    fd.append('app_id', detectedAppId);
    fd.append('version_name', versionName);
    fd.append('version_code', versionCode);
    fd.append('release_notes', releaseNotes);
    fd.append('publish_now', publishNow);

    Swal.fire({
        title: 'Uploading APK Build...',
        background: '#141c2c',
        color: '#fff',
        html: `
            <p class="text-muted small mb-3">Uploading build, computing SHA-256 hash, and syncing destination URL...</p>
            <div class="progress mb-2" style="height: 20px; border-radius: 10px; background: rgba(255,255,255,0.08);">
                <div id="swal-progress-bar" 
                     class="progress-bar progress-bar-striped progress-bar-animated bg-info fw-bold" 
                     role="progressbar" 
                     style="width: 0%; font-size: 11px;">
                    0%
                </div>
            </div>
            <div class="d-flex justify-content-between text-muted small" style="font-size: 0.75rem;">
                <span id="swal-upload-speed">Uploading...</span>
                <span id="swal-upload-size">0 / ${(file.size / (1024*1024)).toFixed(1)} MB</span>
            </div>
        `,
        showConfirmButton: false,
        allowOutsideClick: false,
        allowEscapeKey: false,
        didOpen: () => {
            const xhr = new XMLHttpRequest();
            const progressBar = document.getElementById('swal-progress-bar');
            const speedEl = document.getElementById('swal-upload-speed');
            const sizeEl = document.getElementById('swal-upload-size');
            const startTime = Date.now();

            xhr.open("POST", API_ENDPOINT, true);

            xhr.upload.onprogress = (e) => {
                if (e.lengthComputable) {
                    const pct = Math.round((e.loaded / e.total) * 100);
                    progressBar.style.width = pct + "%";
                    progressBar.textContent = pct + "%";

                    const elapsedSec = (Date.now() - startTime) / 1000;
                    if (elapsedSec > 0) {
                        const speedMBps = ((e.loaded / (1024 * 1024)) / elapsedSec).toFixed(1);
                        speedEl.textContent = `${speedMBps} MB/s`;
                    }
                    sizeEl.textContent = `${(e.loaded / (1024*1024)).toFixed(1)} / ${(e.total / (1024*1024)).toFixed(1)} MB`;
                }
            };

            xhr.onload = () => {
                try {
                    const resp = JSON.parse(xhr.responseText);
                    if (xhr.status >= 200 && xhr.status < 300 && resp.status === 'success') {
                        Swal.fire({
                            icon: 'success',
                            title: 'Build Deployed Successfully!',
                            html: `
                                <p class="text-white-50 mb-2">${escapeHtml(resp.message)}</p>
                                <div class="p-2 rounded bg-dark border border-secondary text-info small font-monospace">
                                    Version: v${resp.apk.version_name} &bull; ${resp.apk.size}
                                </div>
                            `,
                            background: '#141c2c',
                            color: '#fff',
                            confirmButtonColor: '#10b981'
                        }).then(() => {
                            clearSelectedFile();
                            loadBuildsList();
                        });
                    } else {
                        Swal.fire({
                            icon: 'error',
                            title: 'Upload Failed',
                            text: resp.message || xhr.responseText || "An error occurred during upload.",
                            background: '#141c2c',
                            color: '#fff',
                            confirmButtonColor: '#ef4444'
                        });
                    }
                } catch(err) {
                    Swal.fire({
                        icon: 'error',
                        title: 'Server Error',
                        text: xhr.responseText || "Unexpected server response.",
                        background: '#141c2c',
                        color: '#fff',
                        confirmButtonColor: '#ef4444'
                    });
                }
            };

            xhr.onerror = () => {
                Swal.fire({
                    icon: 'error',
                    title: 'Network Error',
                    text: 'Connection failed during upload.',
                    background: '#141c2c',
                    color: '#fff',
                    confirmButtonColor: '#ef4444'
                });
            };

            xhr.send(fd);
        }
    });
});

// 5. Actions: Publish, Unpublish, Rollback, Delete
function publishBuild(id) {
    Swal.fire({
        title: 'Publish this APK build?',
        text: 'This will instantly set this build as the active download behind your permanent URL!',
        icon: 'question',
        background: '#141c2c',
        color: '#fff',
        showCancelButton: true,
        confirmButtonColor: '#10b981',
        cancelButtonColor: '#64748b',
        confirmButtonText: 'Yes, Publish Live'
    }).then(res => {
        if (res.isConfirmed) {
            postAction('publish', { id: id }, 'Build published successfully!');
        }
    });
}

function unpublishBuild(id) {
    postAction('unpublish', { id: id }, 'Build unpublished.');
}

function rollbackBuild(id, versionName) {
    Swal.fire({
        title: `Rollback to Version v${versionName}?`,
        text: `Your permanent download URL will instantly revert to serving version v${versionName} for all visitors.`,
        icon: 'warning',
        background: '#141c2c',
        color: '#fff',
        showCancelButton: true,
        confirmButtonColor: '#f59e0b',
        cancelButtonColor: '#64748b',
        confirmButtonText: 'Yes, Rollback Now'
    }).then(res => {
        if (res.isConfirmed) {
            postAction('rollback', { id: id }, `Rolled back to v${versionName}!`);
        }
    });
}

function deleteBuild(id, versionName, isPub) {
    if (isPub) {
        Swal.fire({
            icon: 'error',
            title: 'Cannot Delete Active Build',
            text: 'This build is currently published. Please publish an alternative build first before deleting this one.',
            background: '#141c2c',
            color: '#fff',
            confirmButtonColor: '#38bdf8'
        });
        return;
    }

    Swal.fire({
        title: `Permanently delete build v${versionName}?`,
        text: 'This will delete the APK from storage and remove it from version history.',
        icon: 'warning',
        background: '#141c2c',
        color: '#fff',
        showCancelButton: true,
        confirmButtonColor: '#ef4444',
        cancelButtonColor: '#64748b',
        confirmButtonText: 'Yes, Delete Permanently'
    }).then(res => {
        if (res.isConfirmed) {
            postAction('delete', { id: id }, `Build v${versionName} deleted.`);
        }
    });
}

function postAction(act, data, successMsg) {
    const fd = new FormData();
    fd.append('action', act);
    for (const k in data) fd.append(k, data[k]);

    fetch(API_ENDPOINT, { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            if (res.status === 'success') {
                Swal.fire({
                    icon: 'success',
                    title: 'Success',
                    text: res.message || successMsg,
                    background: '#141c2c',
                    color: '#fff',
                    confirmButtonColor: '#10b981',
                    timer: 2000,
                    showConfirmButton: false
                });
                loadBuildsList();
            } else {
                Swal.fire({
                    icon: 'error',
                    title: 'Action Failed',
                    text: res.message || 'Operation failed',
                    background: '#141c2c',
                    color: '#fff'
                });
            }
        })
        .catch(err => {
            Swal.fire({ icon: 'error', title: 'Error', text: 'Network error', background: '#141c2c', color: '#fff' });
        });
}

// 6. Test Cloud Connection
function testCloudConnection() {
    Swal.fire({
        title: 'Checking Storage Status...',
        background: '#141c2c',
        color: '#fff',
        didOpen: () => {
            Swal.showLoading();
            fetch(`${API_ENDPOINT}?action=test_connection&_t=${Date.now()}`)
                .then(r => r.json())
                .then(res => {
                    if (res.status === 'success') {
                        Swal.fire({
                            icon: 'success',
                            title: 'Storage Ready & Active!',
                            text: res.message,
                            background: '#141c2c',
                            color: '#fff',
                            confirmButtonColor: '#10b981'
                        });
                    } else if (res.status === 'warning') {
                        Swal.fire({
                            icon: 'info',
                            title: 'Local Storage Fallback Active',
                            text: res.message,
                            background: '#141c2c',
                            color: '#fff',
                            confirmButtonColor: '#38bdf8'
                        });
                    } else {
                        Swal.fire({
                            icon: 'error',
                            title: 'Cloud Connection Failed',
                            text: res.message,
                            background: '#141c2c',
                            color: '#fff',
                            confirmButtonColor: '#ef4444'
                        });
                    }
                })
                .catch(() => {
                    Swal.fire({ icon: 'error', title: 'Network Error', background: '#141c2c', color: '#fff' });
                });
        }
    });
}

// 7. Settings Modal Functions
function loadStorageSettings() {
    fetch(`${API_ENDPOINT}?action=get_settings&_t=${Date.now()}`)
        .then(r => r.json())
        .then(data => {
            if (data.status !== 'success') return;
            const s = data.settings;
            document.getElementById('cfgDriver').value = s.driver || 'cloudflare_r2';
            document.getElementById('cfgEndpoint').value = s.endpoint || '';
            document.getElementById('cfgBucket').value = s.bucket || '';
            document.getElementById('cfgRegion').value = s.region || 'auto';
            document.getElementById('cfgAccessKey').value = s.access_key || '';
            document.getElementById('cfgSecretKey').value = s.secret_key || '';
            document.getElementById('cfgPublicUrl').value = s.public_url || '';
        });
}

function saveCloudSettings() {
    const fd = new FormData();
    fd.append('action', 'save_settings');
    fd.append('driver', document.getElementById('cfgDriver').value);
    fd.append('endpoint', document.getElementById('cfgEndpoint').value);
    fd.append('bucket', document.getElementById('cfgBucket').value);
    fd.append('region', document.getElementById('cfgRegion').value);
    fd.append('access_key', document.getElementById('cfgAccessKey').value);
    fd.append('secret_key', document.getElementById('cfgSecretKey').value);
    fd.append('public_url', document.getElementById('cfgPublicUrl').value);

    fetch(API_ENDPOINT, { method: 'POST', body: fd })
        .then(r => r.json())
        .then(res => {
            if (res.status === 'success') {
                const modal = bootstrap.Modal.getInstance(document.getElementById('settingsModal'));
                if (modal) modal.hide();
                Swal.fire({
                    icon: 'success',
                    title: 'Settings Saved',
                    text: 'Cloud storage settings saved successfully!',
                    background: '#141c2c',
                    color: '#fff',
                    confirmButtonColor: '#10b981'
                });
                loadBuildsList();
            } else {
                Swal.fire({ icon: 'error', title: 'Save Failed', text: res.message, background: '#141c2c', color: '#fff' });
            }
        });
}

function testModalConnection() {
    testCloudConnection();
}

function changeDownloadDomainModal() {
    const curVal = document.getElementById('permanentUrlText').textContent.trim();
    Swal.fire({
        title: 'Set Dedicated Download Domain',
        html: '<p class="text-muted small mb-3">Enter your fresh domain for public downloads (e.g. <code>https://download.mydomain.com</code>). Panel domain <code>spybot.today</code> is isolated to prevent flagging.</p>',
        input: 'text',
        inputValue: curVal,
        inputPlaceholder: 'https://download.yourdomain.com',
        background: '#141c2c',
        color: '#fff',
        showCancelButton: true,
        confirmButtonText: 'Save Domain',
        confirmButtonColor: '#38bdf8',
        cancelButtonColor: '#64748b',
        preConfirm: (val) => {
            if (!val || !val.trim()) {
                Swal.showValidationMessage('Please enter a valid domain or URL');
                return false;
            }
            if (val.includes('spybot.today')) {
                Swal.showValidationMessage('Panel domain spybot.today cannot be used for public downloads to prevent flagging.');
                return false;
            }
            return val.trim();
        }
    }).then(res => {
        if (res.isConfirmed && res.value) {
            const fd = new FormData();
            fd.append('action', 'save_download_domain');
            fd.append('domain', res.value);
            fetch(API_ENDPOINT, { method: 'POST', body: fd })
                .then(r => r.json())
                .then(data => {
                    if (data.status === 'success') {
                        Swal.fire({
                            icon: 'success',
                            title: 'Domain Saved!',
                            text: data.message,
                            background: '#141c2c',
                            color: '#fff',
                            confirmButtonColor: '#10b981'
                        }).then(() => location.reload());
                    } else {
                        Swal.fire({ icon: 'error', title: 'Error', text: data.message || 'Failed to save', background: '#141c2c', color: '#fff' });
                    }
                })
                .catch(() => {
                    Swal.fire({ icon: 'error', title: 'Network Error', background: '#141c2c', color: '#fff' });
                });
        }
    });
}

// 8. Copy to Clipboard Utility
function copyPermanentUrl() {
    const text = document.getElementById('permanentUrlText').textContent.trim();
    copyText(text, 'Permanent download URL copied to clipboard!');
}

function copyText(text, msg) {
    if (navigator.clipboard) {
        navigator.clipboard.writeText(text).then(() => {
            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: 'success',
                title: msg || 'Copied to clipboard!',
                showConfirmButton: false,
                timer: 2000,
                background: '#141c2c',
                color: '#fff'
            });
        });
    } else {
        const t = document.createElement("textarea");
        t.value = text;
        document.body.appendChild(t);
        t.select();
        document.execCommand("copy");
        document.body.removeChild(t);
        Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: msg || 'Copied!', showConfirmButton: false, timer: 2000, background: '#141c2c', color: '#fff' });
    }
}

function escapeHtml(str) {
    if (!str) return '';
    return String(str).replace(/[&<>"']/g, function(m) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[m];
    });
}
</script>
</body>
</html>
