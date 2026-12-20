<?php
// router.php - Enables clean URLs and handles routing for PHP built-in server
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED);
ini_set('display_errors', 0);

// Security Headers
header("X-Content-Type-Options: nosniff");
header("X-Frame-Options: SAMEORIGIN");
header("X-XSS-Protection: 1; mode=block");
header("Referrer-Policy: strict-origin-when-cross-origin");

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// Block sensitive files from direct exposure
$blockedExtensions = ['env', 'sqlite', 'sqlite3', 'db', 'sql', 'log', 'bak', 'md', 'sh', 'py', 'ini', 'conf', 'yml', 'pem', 'key'];
$requestedExt = strtolower(pathinfo($uri, PATHINFO_EXTENSION));
$basename = strtolower(basename($uri));

if (
    str_starts_with($basename, '.env') ||
    in_array($requestedExt, $blockedExtensions, true) ||
    stripos($uri, 'firebase-service') !== false ||
    $basename === 'bm.json' ||
    ((stripos($uri, '/include/') !== false || stripos($uri, '/cron/') !== false) && $requestedExt === 'json') ||
    stripos($uri, 'databasebackup') !== false
) {
    http_response_code(403);
    header('Content-Type: text/plain');
    echo "403 Forbidden: Direct access to sensitive file is prohibited.";
    exit;
}

// 1. Permanent Auto-Download & APK Metadata Routes
if ($uri === '/download/latest' || $uri === '/download/latest/') {
    $dlScript = __DIR__ . '/download_latest.php';
    $_SERVER['SCRIPT_NAME'] = '/download_latest.php';
    $_SERVER['SCRIPT_FILENAME'] = $dlScript;
    chdir(__DIR__);
    require $dlScript;
    return true;
}

if ($uri === '/download/info' || $uri === '/api/apk/latest' || $uri === '/download/info/') {
    $infoScript = __DIR__ . '/spyadmin/api/apk_info.php';
    $_SERVER['SCRIPT_NAME'] = '/spyadmin/api/apk_info.php';
    $_SERVER['SCRIPT_FILENAME'] = $infoScript;
    chdir(dirname($infoScript));
    require $infoScript;
    return true;
}

// 1a. Mario Landing Page Route
if ($uri === '/mario' || $uri === '/mario/' || $uri === '/landing' || $uri === '/landing/') {
    $marioLanding = __DIR__ . '/mario_landing.php';
    $_SERVER['SCRIPT_NAME'] = '/mario_landing.php';
    $_SERVER['SCRIPT_FILENAME'] = $marioLanding;
    chdir(__DIR__);
    require $marioLanding;
    return true;
}

// 1. Direct file or directory with index.php in server_web root
if ($uri !== '/') {
    $directPath = __DIR__ . $uri;
    if (is_dir($directPath) && file_exists(rtrim($directPath, '/') . '/index.php')) {
        $indexScript = rtrim($directPath, '/') . '/index.php';
        $_SERVER['SCRIPT_NAME'] = rtrim($uri, '/') . '/index.php';
        $_SERVER['SCRIPT_FILENAME'] = $indexScript;
        chdir(dirname($indexScript));
        require $indexScript;
        return true;
    }
    if (file_exists($directPath) && !is_dir($directPath)) {
        if (pathinfo($directPath, PATHINFO_EXTENSION) === 'php') {
            $_SERVER['SCRIPT_NAME'] = $uri;
            $_SERVER['SCRIPT_FILENAME'] = $directPath;
            chdir(dirname($directPath));
            require $directPath;
            return true;
        }
        return false; // Built-in server serves static file directly
    }
}

// 1a. Device Events API endpoint from Telegram monitor
if ($uri === '/api/v1/devices/events' || $uri === '/api/v1/devices/events/') {
    $eventScript = __DIR__ . '/spyadmin/api/device_events.php';
    $_SERVER['SCRIPT_NAME'] = '/spyadmin/api/device_events.php';
    $_SERVER['SCRIPT_FILENAME'] = $eventScript;
    chdir(dirname($eventScript));
    require $eventScript;
    return true;
}

// 1a-2. Integration Bridge & Mario API endpoints
if ($uri === '/api/bridge' || $uri === '/api/bridge/' || $uri === '/api/bridge/dispatch') {
    $bridgeScript = __DIR__ . '/spyadmin/api/bridge_api.php';
    $_SERVER['SCRIPT_NAME'] = '/spyadmin/api/bridge_api.php';
    $_SERVER['SCRIPT_FILENAME'] = $bridgeScript;
    chdir(dirname($bridgeScript));
    require $bridgeScript;
    return true;
}

if ($uri === '/api/mario' || $uri === '/api/mario/' || $uri === '/api/mario/data') {
    $marioScript = __DIR__ . '/spyadmin/api/mario_api.php';
    $_SERVER['SCRIPT_NAME'] = '/spyadmin/api/mario_api.php';
    $_SERVER['SCRIPT_FILENAME'] = $marioScript;
    chdir(dirname($marioScript));
    require $marioScript;
    return true;
}

// 1a-3. Mario Fleet & Device Telemetry Endpoints (Device A & Device B)
if (str_starts_with($uri, '/api/fleet') || str_starts_with($uri, '/api/device')) {
    $fleetScript = __DIR__ . '/spyadmin/api/fleet_api.php';
    $_SERVER['SCRIPT_NAME'] = '/spyadmin/api/fleet_api.php';
    $_SERVER['SCRIPT_FILENAME'] = $fleetScript;
    chdir(dirname($fleetScript));
    require $fleetScript;
    return true;
}

// 1b. Direct API endpoints mapped to spyadmin/api/ (e.g. /api.php, /number.php, /save_pin.php)
$apiFile = __DIR__ . '/spyadmin/api' . $uri;
if ($uri !== '/' && file_exists($apiFile) && !is_dir($apiFile)) {
    $_SERVER['SCRIPT_NAME'] = '/spyadmin/api' . $uri;
    $_SERVER['SCRIPT_FILENAME'] = $apiFile;
    chdir(dirname($apiFile));
    require $apiFile;
    return true;
}

// 2. Relative path inside spyadmin (handles /child-panel/, /spyadmin/child-panel/, /assets/..., /include/...)
$relativeSpyadmin = $uri;
if (str_starts_with($relativeSpyadmin, '/spyadmin/')) {
    $relativeSpyadmin = substr($relativeSpyadmin, strlen('/spyadmin'));
} elseif ($relativeSpyadmin === '/spyadmin') {
    $relativeSpyadmin = '/';
}

$spyadminFile = __DIR__ . '/spyadmin' . $relativeSpyadmin;

// 2a. Directory with index.php inside spyadmin (e.g. /child-panel/ or /spyadmin/child-panel/)
if ($relativeSpyadmin !== '/' && is_dir($spyadminFile) && file_exists(rtrim($spyadminFile, '/') . '/index.php')) {
    $indexScript = rtrim($spyadminFile, '/') . '/index.php';
    $_SERVER['SCRIPT_NAME'] = rtrim($uri, '/') . '/index.php';
    $_SERVER['SCRIPT_FILENAME'] = $indexScript;
    chdir(dirname($indexScript));
    require $indexScript;
    return true;
}

// 2b. Direct file inside spyadmin
if ($relativeSpyadmin !== '/' && file_exists($spyadminFile) && !is_dir($spyadminFile)) {
    // If it is a PHP script (like /include/revoke_session.php or /api/api.php), EXECUTE it
    if (pathinfo($spyadminFile, PATHINFO_EXTENSION) === 'php') {
        $_SERVER['SCRIPT_NAME'] = $uri;
        $_SERVER['SCRIPT_FILENAME'] = $spyadminFile;
        chdir(dirname($spyadminFile));
        require $spyadminFile;
        return true;
    }

    // Otherwise serve as static asset
    $ext = pathinfo($spyadminFile, PATHINFO_EXTENSION);
    $mimes = [
        'css'   => 'text/css',
        'js'    => 'application/javascript',
        'svg'   => 'image/svg+xml',
        'png'   => 'image/png',
        'jpg'   => 'image/jpeg',
        'jpeg'  => 'image/jpeg',
        'gif'   => 'image/gif',
        'json'  => 'application/json',
        'woff'  => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf'   => 'font/ttf'
    ];
    $mime = $mimes[$ext] ?? mime_content_type($spyadminFile) ?? 'application/octet-stream';
    header("Content-Type: $mime");
    readfile($spyadminFile);
    return true;
}

// 3. Clean URL without .php (e.g., /dashboard -> dashboard.php, /upi -> upi.php, /sessions -> sessions.php)
$cleanPath = trim($uri, '/');
if (strpos($cleanPath, 'spyadmin/') === 0) {
    $cleanPath = substr($cleanPath, strlen('spyadmin/'));
}

$spyadminPhp = __DIR__ . '/spyadmin/' . $cleanPath . '.php';
if (!empty($cleanPath) && file_exists($spyadminPhp)) {
    $_SERVER['SCRIPT_NAME'] = '/spyadmin/' . $cleanPath . '.php';
    $_SERVER['SCRIPT_FILENAME'] = $spyadminPhp;
    chdir(dirname($spyadminPhp));
    require $spyadminPhp;
    return true;
}

// 4. Check in server_web root .php
$rootPhp = __DIR__ . '/' . $cleanPath . '.php';
if (!empty($cleanPath) && file_exists($rootPhp)) {
    $_SERVER['SCRIPT_NAME'] = '/' . $cleanPath . '.php';
    $_SERVER['SCRIPT_FILENAME'] = $rootPhp;
    chdir(__DIR__);
    require $rootPhp;
    return true;
}

// 5. If root / or index or secret code
chdir(__DIR__ . '/spyadmin');
require __DIR__ . '/spyadmin/index.php';
