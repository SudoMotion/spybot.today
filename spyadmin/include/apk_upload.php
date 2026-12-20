<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/session_check.php';
require_once __DIR__ . '/cloud_storage.php';

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  http_response_code(204);
  exit;
}

header('Content-Type: application/json');

$authContext = requireAdminSession($conn);
if (empty($authContext['is_superadmin'])) {
  http_response_code(403);
  echo json_encode(['status' => 'error', 'message' => 'Only SuperAdmin can upload APK']);
  exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  echo json_encode(['status' => 'error', 'message' => 'Only POST allowed']);
  exit;
}

if (!isset($_FILES['file'])) {
  http_response_code(400);
  echo json_encode(['status' => 'error', 'message' => "No file uploaded (field must be 'file')"]);
  exit;
}

$file = $_FILES['file'];
if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
  http_response_code(400);
  echo json_encode(['status' => 'error', 'message' => 'Upload failed with PHP error code: ' . (int)($file['error'] ?? -1)]);
  exit;
}

if (!is_uploaded_file($file['tmp_name'])) {
  http_response_code(400);
  echo json_encode(['status' => 'error', 'message' => 'Invalid uploaded file']);
  exit;
}

$maxSize = 200 * 1024 * 1024; // 200MB
if ($file['size'] > $maxSize) {
  http_response_code(413);
  echo json_encode(['status' => 'error', 'message' => 'File too large. Max 200MB']);
  exit;
}

$ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
if ($ext !== 'apk') {
  http_response_code(415);
  echo json_encode(['status' => 'error', 'message' => 'Only .apk allowed']);
  exit;
}

$fh = @fopen($file['tmp_name'], 'rb');
$magic = $fh ? fread($fh, 4) : '';
if ($fh) fclose($fh);
if ($magic !== "PK\x03\x04") {
  http_response_code(415);
  echo json_encode(['status' => 'error', 'message' => 'Invalid APK archive (missing ZIP/APK header)']);
  exit;
}

$distributionDirs = [
  '/var/www/app',
  '/var/www/download.wales',
  '/var/www/vibematch',
  dirname(__DIR__, 2) . '/app'
];

/* ===============================
   1. UPLOAD TO PANEL CLOUD STORAGE FIRST
================================ */
$cloudRes = cloudUpload($file['tmp_name'], $file['name']);
if (($cloudRes['status'] ?? '') !== 'success') {
  http_response_code(500);
  echo json_encode(['status' => 'error', 'message' => $cloudRes['message'] ?? 'Cloud storage upload failed']);
  exit;
}

$cloudKey = $cloudRes['key'];
$cloudUrl = $cloudRes['url'];
$cloudPath = cloudGetPath($cloudKey);
if (!$cloudPath) {
  http_response_code(500);
  echo json_encode(['status' => 'error', 'message' => 'Cloud file verification failed']);
  exit;
}

// Publish cloud key to landing page state only after cloud upload succeeds
cloudSetPublishedKey($cloudKey);

/* ===============================
   2. DELETE OLD APK FILES ACROSS ALL MIRRORS & SYNC FROM CLOUD
================================ */
foreach ($distributionDirs as $d) {
  if (is_dir($d)) {
    $oldApks = glob($d . '/*.apk');
    if ($oldApks) {
      foreach ($oldApks as $old) {
        @unlink($old);
      }
    }
  }
}

$primaryDir = is_dir('/var/www/app') ? '/var/www/app' : dirname(__DIR__, 2) . '/app';
if (!is_dir($primaryDir) && !mkdir($primaryDir, 0755, true)) {
  http_response_code(500);
  echo json_encode(['status' => 'error', 'message' => 'Failed to create primary upload directory']);
  exit;
}

$primaryFile = $primaryDir . '/VibeMatch.apk';
if (!@copy($cloudPath, $primaryFile)) {
  http_response_code(500);
  echo json_encode(['status' => 'error', 'message' => 'Failed to sync APK from cloud to primary directory']);
  exit;
}
@chmod($primaryFile, 0644);

/* ===============================
   3. SYNCHRONIZE NEW APK TO ALL MIRRORS
================================ */
$syncWarnings = [];
foreach ($distributionDirs as $mirrorDir) {
  if (is_dir($mirrorDir) && realpath($mirrorDir) !== realpath($primaryDir)) {
    $destFile = $mirrorDir . '/VibeMatch.apk';
    if (!@copy($cloudPath, $destFile)) {
      $syncWarnings[] = $mirrorDir;
    } else {
      @chmod($destFile, 0644);
    }
  }
}

http_response_code(200);
echo json_encode([
  'status' => 'success',
  'message' => 'APK uploaded to cloud storage and published to landing page',
  'cloud_key' => $cloudKey,
  'cloud_url' => $cloudUrl,
  'sha256' => $cloudRes['sha256'],
  'size' => $cloudRes['size'],
  'sync_warnings' => $syncWarnings
]);
