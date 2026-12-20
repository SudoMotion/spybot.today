<?php
/**
 * Cloud Storage Manager API
 * SuperAdmin REST Controller for APK uploads, cloud distribution, version management,
 * rollbacks, publishing, and storage analytics.
 */

error_reporting(0);
ini_set('display_errors', 0);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../include/db.php';
require_once __DIR__ . '/../include/session_check.php';
require_once __DIR__ . '/../include/CloudStorageService.php';
require_once __DIR__ . '/../include/ApkParser.php';

// SuperAdmin Authentication Check
$authContext = requireAdminSession($conn);
if (empty($authContext['is_superadmin'])) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'SuperAdmin privileges required']);
    exit;
}

// Auto-run migration if table does not exist
$tableCheck = $conn->query("SHOW TABLES LIKE 'cloud_apks'");
if (!$tableCheck || $tableCheck->num_rows === 0) {
    require_once __DIR__ . '/../migrations/20261118_cloud_apk_storage.php';
    runCloudApkStorageMigration($conn);
}

$storageService = new CloudStorageService($conn);
$action = $_GET['action'] ?? $_POST['action'] ?? 'list';

// Helper for server base URL & Dedicated Download Domain (NEVER use spybot.today panel domain for downloads)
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

switch ($action) {

    // =========================================================================
    // 1. LIST APK BUILDS & STORAGE ANALYTICS
    // =========================================================================
    case 'list':
        $appId = trim($_GET['app_id'] ?? '');
        $whereClause = "";
        $params = [];
        $types = "";
        if (!empty($appId)) {
            $whereClause = "WHERE app_id = ?";
            $params[] = $appId;
            $types = "s";
        }

        // Summary Statistics
        $totalUploads = 0;
        $totalStorageBytes = 0;
        $totalDownloads = 0;
        $publishedCount = 0;

        $statsQuery = "SELECT COUNT(*) as total_count, COALESCE(SUM(file_size), 0) as total_size, COALESCE(SUM(download_count), 0) as total_dl, COALESCE(SUM(is_published), 0) as total_pub FROM cloud_apks " . $whereClause;
        if (!empty($params)) {
            $stmtStats = $conn->prepare($statsQuery);
            $stmtStats->bind_param($types, ...$params);
            $stmtStats->execute();
            $resStats = $stmtStats->get_result()->fetch_assoc();
            $stmtStats->close();
        } else {
            $resStats = $conn->query($statsQuery)->fetch_assoc();
        }

        if ($resStats) {
            $totalUploads      = (int)$resStats['total_count'];
            $totalStorageBytes = (int)$resStats['total_size'];
            $totalDownloads    = (int)$resStats['total_dl'];
            $publishedCount    = (int)$resStats['total_pub'];
        }

        // Fetch Published APK Details
        $publishedApk = null;
        $pubSql = "SELECT * FROM cloud_apks WHERE is_published = 1 " . (!empty($appId) ? "AND app_id = ?" : "") . " ORDER BY id DESC LIMIT 1";
        if (!empty($appId)) {
            $stmtPub = $conn->prepare($pubSql);
            $stmtPub->bind_param("s", $appId);
            $stmtPub->execute();
            $publishedApk = $stmtPub->get_result()->fetch_assoc();
            $stmtPub->close();
        } else {
            $resPub = $conn->query($pubSql);
            if ($resPub) $publishedApk = $resPub->fetch_assoc();
        }

        if ($publishedApk) {
            $publishedApk['file_size_formatted'] = CloudStorageService::formatBytes($publishedApk['file_size']);
            $publishedApk['download_url'] = $permanentDownloadUrl . ($publishedApk['app_id'] !== 'vibematch' ? '?app=' . urlencode($publishedApk['app_id']) : '');
        }

        // Fetch All Uploads History
        $listSql = "SELECT * FROM cloud_apks " . $whereClause . " ORDER BY is_published DESC, id DESC";
        $list = [];
        if (!empty($params)) {
            $stmtList = $conn->prepare($listSql);
            $stmtList->bind_param($types, ...$params);
            $stmtList->execute();
            $resList = $stmtList->get_result();
            while ($row = $resList->fetch_assoc()) {
                $row['file_size_formatted'] = CloudStorageService::formatBytes($row['file_size']);
                $row['direct_download_url'] = $serverBase . '/download/latest?id=' . (int)$row['id'];
                $list[] = $row;
            }
            $stmtList->close();
        } else {
            $resList = $conn->query($listSql);
            if ($resList) {
                while ($row = $resList->fetch_assoc()) {
                    $row['file_size_formatted'] = CloudStorageService::formatBytes($row['file_size']);
                    $row['direct_download_url'] = $serverBase . '/download/latest?id=' . (int)$row['id'];
                    $list[] = $row;
                }
            }
        }

        echo json_encode([
            'status' => 'success',
            'analytics' => [
                'total_uploads'          => $totalUploads,
                'total_storage_bytes'    => $totalStorageBytes,
                'total_storage_formatted'=> CloudStorageService::formatBytes($totalStorageBytes),
                'total_downloads'        => $totalDownloads,
                'published_count'        => $publishedCount,
            ],
            'published_apk'          => $publishedApk,
            'permanent_download_url' => $permanentDownloadUrl,
            'cloud_configured'       => $storageService->isConfigured(),
            'storage_driver'         => $storageService->getDriver(),
            'bucket'                 => $storageService->getBucket(),
            'list'                   => $list
        ]);
        exit;

    // =========================================================================
    // 2. UPLOAD NEW APK BUILD DIRECTLY TO CLOUD STORAGE
    // =========================================================================
    case 'upload':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['status' => 'error', 'message' => 'POST method required']);
            exit;
        }

        if (!isset($_FILES['file']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'No file uploaded (key: file)']);
            exit;
        }

        $file = $_FILES['file'];
        $appId = trim($_POST['app_id'] ?? 'vibematch');
        $appName = trim($_POST['app_name'] ?? 'VibeMatch');
        $customVersion = trim($_POST['version_name'] ?? '');
        $customVersionCode = (int)($_POST['version_code'] ?? 0);
        $releaseNotes = trim($_POST['release_notes'] ?? '');
        $publishNow = filter_var($_POST['publish_now'] ?? true, FILTER_VALIDATE_BOOLEAN);

        // Max File Size: 250MB
        $maxBytes = 250 * 1024 * 1024;
        if ($file['size'] > $maxBytes) {
            http_response_code(413);
            echo json_encode(['status' => 'error', 'message' => 'APK exceeds 250MB limit']);
            exit;
        }

        // Validate APK Integrity, Signature & Metadata
        $inspectResult = ApkParser::inspect($file['tmp_name'], $file['name']);
        if (!$inspectResult['valid']) {
            http_response_code(422);
            echo json_encode(['status' => 'error', 'message' => $inspectResult['error']]);
            exit;
        }

        $versionName = !empty($customVersion) ? $customVersion : $inspectResult['version_name'];
        $versionCode = ($customVersionCode > 0) ? $customVersionCode : $inspectResult['version_code'];
        $sha256 = $inspectResult['sha256'];
        $md5 = $inspectResult['md5'];
        $origName = $inspectResult['original_filename'];
        $fileSize = $inspectResult['file_size'];

        // Generate isolated, unique storage key
        $shortHash = substr($sha256, 0, 10);
        $timestamp = date('Ymd_His');
        $uniqueKey = "apks/{$appId}/v{$versionName}_{$shortHash}/{$origName}";

        // Upload to Cloudflare R2 / AWS S3 / MinIO
        $uploadRes = $storageService->putObject(
            $uniqueKey,
            $file['tmp_name'],
            'application/vnd.android.package-archive',
            [
                'app_id'       => $appId,
                'version_name' => $versionName,
                'version_code' => (string)$versionCode,
                'sha256'       => $sha256
            ]
        );

        if (!$uploadRes['success']) {
            http_response_code(500);
            echo json_encode([
                'status'  => 'error',
                'message' => 'Cloud storage upload failed: ' . ($uploadRes['error'] ?? 'Unknown error')
            ]);
            exit;
        }

        // Mirror locally for instant fallback & fast local injection
        $mirrorDirs = [
            '/var/www/app',
            dirname(__DIR__, 2) . '/app',
            '/var/www/download.wales',
            '/var/www/vibematch',
            '/var/www/vibematch/app',
            '/var/www/spybot.today',
            '/var/www/spybot.today/app'
        ];

        // Auto-Cleanup: Jab new apk dalu old delete ho jaye storage se
        $stmtOld = $conn->prepare("SELECT id, storage_path, stored_filename, original_filename FROM cloud_apks WHERE app_id = ?");
        if ($stmtOld) {
            $stmtOld->bind_param("s", $appId);
            $stmtOld->execute();
            $resOld = $stmtOld->get_result();
            $oldFilenames = [];
            while ($oldRow = $resOld->fetch_assoc()) {
                if (!empty($oldRow['storage_path'])) {
                    @$storageService->deleteObject($oldRow['storage_path']);
                }
                $fallbackDir = dirname(__DIR__) . '/storage/apks';
                if (!empty($oldRow['stored_filename']) && file_exists($fallbackDir . '/' . $oldRow['stored_filename'])) {
                    @unlink($fallbackDir . '/' . $oldRow['stored_filename']);
                }
                if (!empty($oldRow['original_filename']) && file_exists($fallbackDir . '/' . $oldRow['original_filename'])) {
                    @unlink($fallbackDir . '/' . $oldRow['original_filename']);
                }
                if (!empty($oldRow['original_filename']) && $oldRow['original_filename'] !== $origName) {
                    $oldFilenames[] = $oldRow['original_filename'];
                }
            }
            $stmtOld->close();

            // Clean up old named files from mirror directories
            foreach ($mirrorDirs as $md) {
                foreach ($oldFilenames as $ofn) {
                    if (file_exists($md . '/' . $ofn)) {
                        @unlink($md . '/' . $ofn);
                    }
                }
            }

            // Remove prior records from DB so only the latest APK remains
            $stmtDel = $conn->prepare("DELETE FROM cloud_apks WHERE app_id = ?");
            if ($stmtDel) {
                $stmtDel->bind_param("s", $appId);
                $stmtDel->execute();
                $stmtDel->close();
            }
        }

        foreach ($mirrorDirs as $md) {
            if (is_dir($md) && is_writable($md)) {
                @copy($file['tmp_name'], $md . '/' . $origName);
                @copy($file['tmp_name'], $md . '/VibeMatch.apk');
                @copy($file['tmp_name'], $md . '/app.apk');
            }
        }

        $isPubInt = $publishNow ? 1 : 0;
        $publishedAtVal = $publishNow ? date('Y-m-d H:i:s') : null;
        $storageDriver = $uploadRes['driver'] ?? $storageService->getDriver();
        $storedFilename = basename($uniqueKey);

        $stmtIns = $conn->prepare("INSERT INTO cloud_apks 
            (app_id, app_name, package_name, version_name, version_code, original_filename, stored_filename, storage_driver, storage_path, file_size, sha256_hash, md5_hash, is_published, download_count, release_notes, published_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)");

        if (!$stmtIns) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => 'Database error: ' . $conn->error]);
            exit;
        }

        $packageName = $inspectResult['package_name'] ?? 'com.vibematch.app';
        $stmtIns->bind_param(
            "ssssissssississ",
            $appId,
            $appName,
            $packageName,
            $versionName,
            $versionCode,
            $origName,
            $storedFilename,
            $storageDriver,
            $uniqueKey,
            $fileSize,
            $sha256,
            $md5,
            $isPubInt,
            $releaseNotes,
            $publishedAtVal
        );

        $stmtIns->execute();
        $newId = $conn->insert_id;
        $stmtIns->close();

        // Update landing_domains to point to this new APK
        if ($publishNow) {
            $conn->query("UPDATE landing_domains SET active_apk_id = " . (int)$newId . " WHERE active_apk_id IS NOT NULL OR apk_source = 'latest'");
        }

        echo json_encode([
            'status'  => 'success',
            'message' => 'APK uploaded successfully' . ($publishNow ? ' and set as active download!' : ''),
            'apk'     => [
                'id'           => $newId,
                'version_name' => $versionName,
                'version_code' => $versionCode,
                'size'         => CloudStorageService::formatBytes($fileSize),
                'sha256'       => $sha256,
                'is_published' => $publishNow,
                'download_url' => $permanentDownloadUrl
            ]
        ]);
        exit;

    // =========================================================================
    // 3. PUBLISH / SET ACTIVE APK BUILD
    // =========================================================================
    case 'publish':
        $id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid APK ID']);
            exit;
        }

        // Get app_id of target build
        $stmtTarget = $conn->prepare("SELECT app_id, original_filename, storage_path FROM cloud_apks WHERE id = ? LIMIT 1");
        $stmtTarget->bind_param("i", $id);
        $stmtTarget->execute();
        $target = $stmtTarget->get_result()->fetch_assoc();
        $stmtTarget->close();

        if (!$target) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'APK build not found']);
            exit;
        }

        $appId = $target['app_id'];

        // Unpublish all for this app_id
        $conn->query("UPDATE cloud_apks SET is_published = 0 WHERE app_id = '" . $conn->real_escape_string($appId) . "'");

        // Publish target build
        $stmtSet = $conn->prepare("UPDATE cloud_apks SET is_published = 1, published_at = NOW() WHERE id = ?");
        $stmtSet->bind_param("i", $id);
        $stmtSet->execute();
        $stmtSet->close();

        // Update landing_domains
        $conn->query("UPDATE landing_domains SET active_apk_id = " . $id);

        echo json_encode([
            'status'       => 'success',
            'message'      => 'APK build published! The permanent download URL is now live with this version.',
            'download_url' => $permanentDownloadUrl
        ]);
        exit;

    // =========================================================================
    // 4. UNPUBLISH APK BUILD
    // =========================================================================
    case 'unpublish':
        $id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid APK ID']);
            exit;
        }

        $conn->query("UPDATE cloud_apks SET is_published = 0 WHERE id = " . $id);
        echo json_encode(['status' => 'success', 'message' => 'APK build unpublished']);
        exit;

    // =========================================================================
    // 5. ROLLBACK TO PREVIOUS APK BUILD (1-CLICK)
    // =========================================================================
    case 'rollback':
        $id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid APK ID for rollback']);
            exit;
        }

        $stmtTarget = $conn->prepare("SELECT id, app_id, version_name, original_filename FROM cloud_apks WHERE id = ? LIMIT 1");
        $stmtTarget->bind_param("i", $id);
        $stmtTarget->execute();
        $target = $stmtTarget->get_result()->fetch_assoc();
        $stmtTarget->close();

        if (!$target) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'Target rollback APK not found']);
            exit;
        }

        // Unpublish others, publish this one
        $conn->query("UPDATE cloud_apks SET is_published = 0 WHERE app_id = '" . $conn->real_escape_string($target['app_id']) . "'");
        $conn->query("UPDATE cloud_apks SET is_published = 1, published_at = NOW() WHERE id = " . $id);
        $conn->query("UPDATE landing_domains SET active_apk_id = " . $id);

        echo json_encode([
            'status'       => 'success',
            'message'      => "Rolled back successfully to version {$target['version_name']}!",
            'version'      => $target['version_name'],
            'download_url' => $permanentDownloadUrl
        ]);
        exit;

    // =========================================================================
    // 6. SAFE DELETE APK BUILD
    // =========================================================================
    case 'delete':
        $id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Invalid APK ID']);
            exit;
        }

        $stmt = $conn->prepare("SELECT id, storage_path, is_published, version_name FROM cloud_apks WHERE id = ? LIMIT 1");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            http_response_code(404);
            echo json_encode(['status' => 'error', 'message' => 'APK record not found']);
            exit;
        }

        // Safeguard: Prevent deleting currently active published APK
        $force = filter_var($_POST['force'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($row['is_published'] && !$force) {
            http_response_code(400);
            echo json_encode([
                'status'  => 'error',
                'message' => 'Cannot delete active published build. Please publish another build first or unpublish this build.'
            ]);
            exit;
        }

        // Delete from Cloud Storage
        if (!empty($row['storage_path'])) {
            $storageService->deleteObject($row['storage_path']);
        }

        // Delete DB Record
        $conn->query("DELETE FROM cloud_apks WHERE id = " . $id);

        echo json_encode([
            'status'  => 'success',
            'message' => "APK build {$row['version_name']} permanently deleted"
        ]);
        exit;

    // =========================================================================
    // 7. TEST CLOUD STORAGE CONNECTION
    // =========================================================================
    case 'test_connection':
        $result = $storageService->testConnection();
        echo json_encode($result);
        exit;

    // =========================================================================
    // 8. GET & SAVE CLOUD STORAGE SETTINGS
    // =========================================================================
    case 'get_settings':
        $res = $conn->query("SELECT * FROM cloud_storage_settings WHERE is_active = 1 ORDER BY id DESC LIMIT 1");
        $settings = $res ? $res->fetch_assoc() : null;

        $driver = $settings['driver'] ?? getEnvVar('STORAGE_DRIVER', 'cloudflare_r2');
        $endpoint = $settings['endpoint'] ?? getEnvVar('STORAGE_ENDPOINT', '');
        $bucket = $settings['bucket'] ?? getEnvVar('STORAGE_BUCKET', '');
        $region = $settings['region'] ?? getEnvVar('STORAGE_REGION', 'auto');
        $accessKey = $settings['access_key'] ?? getEnvVar('STORAGE_ACCESS_KEY', '');
        $secretKey = $settings['secret_key'] ?? getEnvVar('STORAGE_SECRET_KEY', '');
        $publicUrl = $settings['public_url'] ?? getEnvVar('STORAGE_PUBLIC_URL', '');

        // Mask secret key for security
        $maskedSecret = !empty($secretKey) ? (substr($secretKey, 0, 4) . '••••••••••••' . substr($secretKey, -4)) : '';

        echo json_encode([
            'status' => 'success',
            'settings' => [
                'driver'        => $driver,
                'endpoint'      => $endpoint,
                'bucket'        => $bucket,
                'region'        => $region,
                'access_key'    => $accessKey,
                'secret_key'    => $maskedSecret,
                'has_secret'    => !empty($secretKey),
                'public_url'    => $publicUrl,
                'is_configured' => !empty($endpoint) && !empty($bucket) && !empty($accessKey) && !empty($secretKey)
            ]
        ]);
        exit;

    case 'save_settings':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['status' => 'error', 'message' => 'POST method required']);
            exit;
        }

        $driver = trim($_POST['driver'] ?? 'cloudflare_r2');
        $endpoint = rtrim(trim($_POST['endpoint'] ?? ''), '/');
        $bucket = trim($_POST['bucket'] ?? '');
        $region = trim($_POST['region'] ?? 'auto');
        $accessKey = trim($_POST['access_key'] ?? '');
        $secretKey = trim($_POST['secret_key'] ?? '');
        $publicUrl = rtrim(trim($_POST['public_url'] ?? ''), '/');

        // If secret key left empty and previous exists, keep previous
        if (empty($secretKey) || str_contains($secretKey, '••••')) {
            $resPrev = $conn->query("SELECT secret_key FROM cloud_storage_settings WHERE is_active = 1 ORDER BY id DESC LIMIT 1");
            if ($resPrev && $rowPrev = $resPrev->fetch_assoc()) {
                $secretKey = $rowPrev['secret_key'];
            }
            if (empty($secretKey)) {
                $secretKey = (string)getEnvVar('STORAGE_SECRET_KEY', '');
            }
        }

        $conn->query("UPDATE cloud_storage_settings SET is_active = 0");
        $stmtSave = $conn->prepare("INSERT INTO cloud_storage_settings 
            (driver, endpoint, bucket, region, access_key, secret_key, public_url, is_active)
            VALUES (?, ?, ?, ?, ?, ?, ?, 1)");
        $stmtSave->bind_param("sssssss", $driver, $endpoint, $bucket, $region, $accessKey, $secretKey, $publicUrl);
        $stmtSave->execute();
        $stmtSave->close();

        // Refresh service and test connection
        $storageService->loadConfiguration();
        $testResult = $storageService->testConnection();

        echo json_encode([
            'status'      => 'success',
            'message'     => 'Storage settings saved successfully',
            'test_result' => $testResult
        ]);
        exit;

    case 'save_download_domain':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['status' => 'error', 'message' => 'POST method required']);
            exit;
        }
        $newDomain = trim($_POST['domain'] ?? '');
        if (empty($newDomain)) {
            echo json_encode(['status' => 'error', 'message' => 'Domain cannot be empty']);
            exit;
        }
        if (str_contains($newDomain, 'spybot.today')) {
            echo json_encode(['status' => 'error', 'message' => 'Panel domain spybot.today cannot be used for public downloads to prevent flagging.']);
            exit;
        }
        if (!str_starts_with($newDomain, 'http://') && !str_starts_with($newDomain, 'https://')) {
            $newDomain = 'https://' . $newDomain;
        }
        $newDomain = rtrim($newDomain, '/');

        // Check if settings record exists in cloud_storage_settings
        $resCheck = $conn->query("SELECT id FROM cloud_storage_settings WHERE is_active = 1 LIMIT 1");
        if ($resCheck && $rowC = $resCheck->fetch_assoc()) {
            $stmtUp = $conn->prepare("UPDATE cloud_storage_settings SET public_url = ? WHERE id = ?");
            if ($stmtUp) {
                $stmtUp->bind_param("si", $newDomain, $rowC['id']);
                $stmtUp->execute();
                $stmtUp->close();
            }
        } else {
            $stmtIns = $conn->prepare("INSERT INTO cloud_storage_settings (driver, public_url, is_active) VALUES ('vps_local', ?, 1)");
            if ($stmtIns) {
                $stmtIns->bind_param("s", $newDomain);
                $stmtIns->execute();
                $stmtIns->close();
            }
        }
        echo json_encode(['status' => 'success', 'message' => 'Dedicated download domain updated to ' . $newDomain]);
        exit;

    default:
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => "Unknown action: {$action}"]);
        exit;
}
