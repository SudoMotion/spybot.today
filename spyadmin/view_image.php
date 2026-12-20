<?php
/**
 * Protected Media Viewer
 * Serves files from the /uploads directory only to authenticated admins.
 */
if (session_status() === PHP_SESSION_NONE) {
    $lifetime = 604800; // 7 days
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
               (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) ||
               (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') ||
               (isset($_SERVER['HTTP_CF_VISITOR']) && str_contains($_SERVER['HTTP_CF_VISITOR'], 'https')) ||
               (!empty($_SERVER['HTTP_HOST']) && !str_starts_with($_SERVER['HTTP_HOST'], 'localhost') && !str_starts_with($_SERVER['HTTP_HOST'], '127.0.0.1'));
    @session_set_cookie_params([
        'lifetime' => $lifetime,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    session_start();
}

require_once __DIR__ . '/include/db.php';
require_once __DIR__ . '/include/session_check.php';

// 1. Verify that user has an active, valid admin session (SuperAdmin or Sub-Admin)
$authContext = getAuthRoleAndContext($conn);
if (empty($authContext) || $authContext['role'] === 'guest') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit("403 Forbidden: Access Denied. Admin login required.");
}

// 2. Extract and sanitize file parameter
$fileParam = trim($_GET['file'] ?? '');
if (empty($fileParam)) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    exit("400 Bad Request: Missing file parameter.");
}

// Normalize path: strip any leading slashes or folder prefixes
$fileParam = ltrim($fileParam, '/');
$fileParam = preg_replace('#^(?:spyadmin/)?(?:uploads/)?#i', '', $fileParam);

// Base directory for uploads
$baseUploadsDir = realpath(__DIR__ . '/uploads');
if (!$baseUploadsDir) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    exit("500 Server Error: Uploads directory missing.");
}

// Resolve full path safely to prevent directory traversal
$targetPath = realpath($baseUploadsDir . DIRECTORY_SEPARATOR . $fileParam);

// Ensure file exists, is a regular file, and is strictly within $baseUploadsDir
if (!$targetPath || !file_exists($targetPath) || !is_file($targetPath) || !str_starts_with($targetPath, $baseUploadsDir)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit("404 Not Found: Requested image or file does not exist.");
}

// 3. Determine Content-Type
$ext = strtolower(pathinfo($targetPath, PATHINFO_EXTENSION));
$mimeTypes = [
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'webp' => 'image/webp',
    'gif'  => 'image/gif',
    'mp4'  => 'video/mp4',
    'webm' => 'video/webm',
    'ogg'  => 'audio/ogg',
    'mp3'  => 'audio/mpeg',
    'wav'  => 'audio/wav',
    'pdf'  => 'application/pdf',
];
$mimeType = $mimeTypes[$ext] ?? (function_exists('mime_content_type') ? mime_content_type($targetPath) : 'application/octet-stream');

// 4. Send security & caching headers
header('Content-Type: ' . $mimeType);
header('Content-Length: ' . filesize($targetPath));
header('Cache-Control: private, no-transform, max-age=86400');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

// 5. Stream the file
readfile($targetPath);
exit;
