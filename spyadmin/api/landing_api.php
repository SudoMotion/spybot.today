<?php
// Central Landing Page & Multi-Domain Controller API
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
require_once __DIR__ . '/../include/env_helper.php';

// Auto-create table if not exists
$conn->query("CREATE TABLE IF NOT EXISTS `landing_domains` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `domain_name` varchar(255) NOT NULL,
  `status` tinyint(1) NOT NULL DEFAULT 1,
  `redirect_url` varchar(500) NOT NULL DEFAULT 'https://google.com',
  `apk_source` varchar(255) NOT NULL DEFAULT 'latest',
  `total_views` int(11) NOT NULL DEFAULT 0,
  `total_downloads` int(11) NOT NULL DEFAULT 0,
  `note` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_domain_name` (`domain_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$chkPCol = $conn->query("SHOW COLUMNS FROM `landing_domains` LIKE 'player_id'");
if ($chkPCol && $chkPCol->num_rows == 0) {
    $conn->query("ALTER TABLE `landing_domains` ADD COLUMN `player_id` INT DEFAULT NULL AFTER `apk_source`");
    $conn->query("ALTER TABLE `landing_domains` ADD INDEX `idx_ld_player` (`player_id`)");
}

// Helper to sanitize incoming domain name
function cleanDomain($d) {
    if (empty($d)) return '';
    $d = trim(strtolower($d));
    $d = preg_replace('#^https?://#', '', $d);
    $d = preg_replace('#/.*$#', '', $d);
    $d = preg_replace('#:[0-9]+$#', '', $d); // Strip port
    $d = preg_replace('#^www\.#', '', $d);   // Strip www.
    return $d;
}

$rawDomain = $_GET['domain'] ?? $_POST['domain'] ?? $_SERVER['HTTP_HOST'] ?? '';
$domain = cleanDomain($rawDomain);
$action = $_GET['action'] ?? $_POST['action'] ?? 'check';

if (empty($domain)) {
    echo json_encode([
        'status'  => 'error',
        'message' => 'Domain parameter is required'
    ]);
    exit;
}

// 🔹 Action 1: Track Download Click
if ($action === 'track_download') {
    $stmt = $conn->prepare("UPDATE landing_domains SET total_downloads = total_downloads + 1 WHERE domain_name = ?");
    if ($stmt) {
        $stmt->bind_param("s", $domain);
        $stmt->execute();
        $stmt->close();
    }
    echo json_encode([
        'status'  => 'success',
        'message' => 'Download recorded'
    ]);
    exit;
}

// 🔹 Action 2: Check Domain Status & Serve Dynamic APK
$curProto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? 80) == 443 ? 'https' : 'http';
if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
    $curProto = $_SERVER['HTTP_X_FORWARDED_PROTO'];
}
$curHost = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? 'localhost';
$serverBase = $curProto . '://' . $curHost;

// Detect latest APK from Cloud APK Storage or fallback
function getLatestApkUrl($serverBase, $conn = null) {
    if ($conn instanceof mysqli && !$conn->connect_errno) {
        $chk = @$conn->query("SELECT original_filename FROM cloud_apks WHERE is_published = 1 ORDER BY id DESC LIMIT 1");
        if ($chk && $r = $chk->fetch_assoc()) {
            return $serverBase . '/download/latest';
        }
    }
    return $serverBase . '/download/latest';
}

// Fetch domain status from database
$stmt = $conn->prepare("SELECT * FROM landing_domains WHERE domain_name = ? LIMIT 1");
$stmt->bind_param("s", $domain);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$row) {
    // Auto-register domain on first hit as Active
    $defaultRedirect = 'https://google.com';
    $defaultApk = 'latest';
    $insertStmt = $conn->prepare("INSERT INTO landing_domains (domain_name, status, redirect_url, apk_source, total_views, note) VALUES (?, 1, ?, ?, 1, 'Auto-registered on first visit')");
    if ($insertStmt) {
        $insertStmt->bind_param("sss", $domain, $defaultRedirect, $defaultApk);
        $insertStmt->execute();
        $insertStmt->close();
    }
    $isActive = 1;
    $redirectUrl = $defaultRedirect;
    $apkSource = $defaultApk;
} else {
    // Increment view count
    $conn->query("UPDATE landing_domains SET total_views = total_views + 1 WHERE id = " . (int)$row['id']);
    $isActive = (int)$row['status'];
    $redirectUrl = !empty($row['redirect_url']) ? $row['redirect_url'] : 'https://google.com';
    $apkSource = !empty($row['apk_source']) ? $row['apk_source'] : 'latest';
}

$apkDownloadUrl = ($apkSource === 'latest') ? getLatestApkUrl($serverBase, $conn) : $apkSource;

$assignedPlayerId = !empty($row['player_id']) ? (int)$row['player_id'] : (!empty($_GET['player_id']) ? (int)$_GET['player_id'] : (!empty($_GET['p']) ? (int)$_GET['p'] : null));
if ($assignedPlayerId && $assignedPlayerId > 0 && !empty($apkDownloadUrl)) {
    if (strpos($apkDownloadUrl, 'player_id=') === false) {
        $apkDownloadUrl .= (strpos($apkDownloadUrl, '?') !== false ? '&' : '?') . 'player_id=' . $assignedPlayerId;
    }
}

echo json_encode([
    'status'           => ($isActive === 1) ? 'active' : 'disabled',
    'allowed'          => ($isActive === 1),
    'domain'           => $domain,
    'player_id'        => $assignedPlayerId,
    'apk_download_url' => ($isActive === 1) ? $apkDownloadUrl : '',
    'redirect_url'     => ($isActive === 1) ? '' : $redirectUrl,
    'server_time'      => time()
]);
exit;
