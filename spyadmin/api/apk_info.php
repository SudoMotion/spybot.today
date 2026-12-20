<?php
/**
 * Public APK Information API Endpoint
 * Serves real-time metadata of the currently published APK build for Landing Pages.
 * Allows Landing Pages to display current version, file size, and last update date dynamically.
 */

error_reporting(0);
ini_set('display_errors', 0);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Requested-With');
header('Cache-Control: public, max-age=60'); // Light caching for CDN/edge

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../include/db.php';
require_once __DIR__ . '/../include/CloudStorageService.php';

$appId = trim($_GET['app'] ?? $_GET['app_id'] ?? 'vibematch');

// Server base URL helper (NEVER use spybot.today panel domain for public downloads)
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
$permanentDownloadUrl = str_contains($dedicatedDomain, '/download/latest')
    ? $dedicatedDomain
    : ($dedicatedDomain . '/download/latest' . ($appId !== 'vibematch' ? '?app=' . urlencode($appId) : ''));

// Query currently published APK from database
$apkData = null;
if (isset($conn) && $conn instanceof mysqli && !$conn->connect_errno) {
    $tableCheck = @$conn->query("SHOW TABLES LIKE 'cloud_apks'");
    if ($tableCheck && $tableCheck->num_rows > 0) {
        $stmt = $conn->prepare("SELECT * FROM cloud_apks WHERE is_published = 1 AND app_id = ? ORDER BY id DESC LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("s", $appId);
            $stmt->execute();
            $apkData = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
    }
}

// Fallback to local files if database record not found
if (!$apkData) {
    $localDirs = [
        '/var/www/app',
        dirname(__DIR__, 2) . '/app',
        __DIR__ . '/../../app'
    ];
    foreach ($localDirs as $ld) {
        if (is_dir($ld)) {
            $found = glob($ld . '/*.apk');
            if ($found) {
                usort($found, function($a, $b) { return filemtime($b) <=> filemtime($a); });
                $first = $found[0];
                $apkData = [
                    'id'                => 0,
                    'app_id'            => $appId,
                    'app_name'          => 'VibeMatch',
                    'version_name'      => '1.0.0',
                    'version_code'      => 1,
                    'original_filename' => basename($first),
                    'file_size'         => filesize($first),
                    'sha256_hash'       => hash_file('sha256', $first),
                    'published_at'      => date('Y-m-d H:i:s', filemtime($first)),
                    'download_count'    => 0,
                    'is_published'      => 1
                ];
                break;
            }
        }
    }
}

if (!$apkData) {
    http_response_code(404);
    echo json_encode([
        'status'       => 'unavailable',
        'is_available' => false,
        'success'      => false,
        'has_release'  => false,
        'message'      => 'No published APK build is currently available.'
    ]);
    exit;
}

$fileSizeBytes = (int)$apkData['file_size'];
$publishedTime = !empty($apkData['published_at']) ? strtotime($apkData['published_at']) : time();

echo json_encode([
    'status'              => 'success',
    'is_available'        => true,
    'success'             => true,
    'has_release'         => true,
    'app_id'              => $apkData['app_id'],
    'app_name'            => $apkData['app_name'] ?? 'VibeMatch',
    'version_name'        => $apkData['version_name'],
    'version_code'        => (int)$apkData['version_code'],
    'filename'            => $apkData['original_filename'],
    'file_size_bytes'     => $fileSizeBytes,
    'file_size_formatted' => CloudStorageService::formatBytes($fileSizeBytes),
    'file_size_mb'        => round($fileSizeBytes / (1024 * 1024), 1) . ' MB',
    'sha256'              => $apkData['sha256_hash'],
    'updated_at'          => date('Y-m-d H:i:s', $publishedTime),
    'updated_at_display'  => date('d M Y', $publishedTime),
    'download_url'        => $permanentDownloadUrl,
    'total_downloads'     => (int)$apkData['download_count'],
    'release'             => [
        'id'                  => (int)($apkData['id'] ?? 0),
        'app_slug'            => $apkData['app_id'],
        'app_name'            => $apkData['app_name'] ?? 'VibeMatch',
        'package_name'        => $apkData['package_name'] ?? '',
        'version_name'        => $apkData['version_name'],
        'version_code'        => (int)$apkData['version_code'],
        'file_name'           => $apkData['original_filename'],
        'file_size_bytes'     => $fileSizeBytes,
        'file_size_formatted' => CloudStorageService::formatBytes($fileSizeBytes),
        'sha256_hash'         => $apkData['sha256_hash'],
        'download_count'      => (int)$apkData['download_count'],
        'download_url'        => $permanentDownloadUrl,
        'published_at'        => $apkData['published_at'] ?? date('Y-m-d H:i:s', $publishedTime)
    ]
]);
exit;
