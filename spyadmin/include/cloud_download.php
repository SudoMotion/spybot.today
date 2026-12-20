<?php
/**
 * Byte-identical APK streamer from panel cloud storage.
 */
require_once __DIR__ . '/cloud_storage.php';

$key = trim((string)($_GET['key'] ?? ''));
if ($key === '') {
    $key = (string)(cloudGetPublishedKey() ?? '');
}

$path = $key !== '' ? cloudGetPath($key) : null;
if (!$path) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('APK not found in cloud storage');
}

header('Content-Description: File Transfer');
header('Content-Type: application/vnd.android.package-archive');
header('Content-Disposition: attachment; filename="VibeMatch.apk"');
header('Content-Length: ' . filesize($path));
header('Cache-Control: no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');
readfile($path);
exit;
