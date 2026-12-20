<?php
/**
 * Mario Core Management API
 * -------------------------------------------------------------
 * Provides direct management for Mario Cloud APK releases,
 * storage provider configuration, and daemon status probe.
 */

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
}
error_reporting(0);
ini_set('display_errors', '0');

require_once __DIR__ . '/../include/db.php';
require_once __DIR__ . '/../include/session_check.php';
require_once __DIR__ . '/../include/CloudStorageService.php';

$authContext = getAuthRoleAndContext($conn);
if ($authContext['role'] === 'guest') {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

$storageService = new CloudStorageService($conn);
$action = $_POST['action'] ?? $_GET['action'] ?? 'get_mario_data';

// Helper: Sync with local Mario sqlite database if present
function getMarioSqlitePath() {
    $candidates = [
        dirname(__DIR__, 4) . '/mario/mario/storage.db',
        dirname(__DIR__, 5) . '/mario/mario/storage.db',
        'C:/Users/73550/Downloads/Telegram Desktop/Imp/mario/mario/storage.db'
    ];
    foreach ($candidates as $c) {
        if (file_exists($c)) return $c;
    }
    return null;
}

// 1. GET ALL MARIO DATA (Releases, Storage Config, Daemon Status)
if ($action === 'get_mario_data') {
    $releases = [];
    $activeRelease = null;

    if ($conn instanceof mysqli && !$conn->connect_errno) {
        $tableCheck = @$conn->query("SHOW TABLES LIKE 'cloud_apks'");
        if ($tableCheck && $tableCheck->num_rows > 0) {
            $res = $conn->query("SELECT * FROM cloud_apks WHERE app_id = 'mario' ORDER BY id DESC");
            if ($res) {
                while ($row = $res->fetch_assoc()) {
                    $row['file_size_formatted'] = ($row['file_size'] > 0)
                        ? sprintf('%.1f MB', $row['file_size'] / (1024 * 1024))
                        : '0 MB';
                    $releases[] = $row;
                    if ($row['is_published'] == 1 && !$activeRelease) {
                        $activeRelease = $row;
                    }
                }
            }
        }
    }

    // If no releases found in MySQL, check Mario's SQLite DB
    if (empty($releases)) {
        $sqlitePath = getMarioSqlitePath();
        if ($sqlitePath && class_exists('SQLite3')) {
            try {
                $sqDb = new SQLite3($sqlitePath, SQLITE3_OPEN_READONLY);
                $sqRes = @$sqDb->query("SELECT * FROM apk_releases ORDER BY id DESC");
                if ($sqRes) {
                    while ($sRow = $sqRes->fetchArray(SQLITE3_ASSOC)) {
                        $item = [
                            'id'                  => (int)$sRow['id'],
                            'app_id'              => 'mario',
                            'app_name'            => $sRow['app_name'] ?? 'M A R I O',
                            'package_name'        => $sRow['package_name'] ?? 'com.mario.services',
                            'version_name'        => $sRow['version_name'] ?? '1.0.0',
                            'version_code'        => (int)($sRow['version_code'] ?? 1),
                            'original_filename'   => $sRow['file_name'] ?? 'Mario.apk',
                            'storage_driver'      => $sRow['storage_provider'] ?? 'local',
                            'file_size'           => (int)($sRow['file_size_bytes'] ?? 0),
                            'file_size_formatted' => $sRow['file_size_formatted'] ?? '0 MB',
                            'sha256_hash'         => $sRow['sha256_hash'] ?? '',
                            'is_published'        => (int)($sRow['is_published'] ?? 0),
                            'download_count'      => (int)($sRow['download_count'] ?? 0),
                            'release_notes'       => $sRow['changelog'] ?? '',
                            'min_android_version' => $sRow['min_sdk'] ?? 'Android 8.0+',
                            'created_at'          => $sRow['uploaded_at'] ?? date('Y-m-d H:i:s')
                        ];
                        $releases[] = $item;
                        if ($item['is_published'] == 1 && !$activeRelease) {
                            $activeRelease = $item;
                        }
                    }
                }
                $sqDb->close();
            } catch (Exception $e) {}
        }
    }

    // Storage Config
    $storageConfig = [
        'driver'      => $storageService->getDriver(),
        'endpoint'    => $storageService->getEndpoint(),
        'bucket'      => $storageService->getBucket(),
        'region'      => $storageService->getRegion(),
        'public_url'  => $storageService->getPublicUrlBase(),
        'is_ready'    => $storageService->isConfigured()
    ];

    // Probe Mario loopback daemon
    $fp = @fsockopen('127.0.0.1', 48290, $e1, $e2, 0.4);
    $daemonOnline = ($fp !== false);
    if ($fp) @fclose($fp);

    echo json_encode([
        'status'         => 'success',
        'active_release' => $activeRelease,
        'releases'       => $releases,
        'storage_config' => $storageConfig,
        'daemon_online'  => $daemonOnline,
        'total_builds'   => count($releases),
        'total_downloads'=> array_sum(array_column($releases, 'download_count'))
    ]);
    exit;
}

// 2. PUBLISH RELEASE
if ($action === 'publish_release') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid release ID']);
        exit;
    }

    if ($conn instanceof mysqli && !$conn->connect_errno) {
        // Unpublish existing mario releases
        $conn->query("UPDATE cloud_apks SET is_published = 0 WHERE app_id = 'mario'");
        // Publish selected
        $stmt = $conn->prepare("UPDATE cloud_apks SET is_published = 1, published_at = NOW() WHERE id = ? AND app_id = 'mario'");
        if ($stmt) {
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->close();
        }
    }

    // Sync to SQLite
    $sqlitePath = getMarioSqlitePath();
    if ($sqlitePath && class_exists('SQLite3')) {
        try {
            $sqDb = new SQLite3($sqlitePath, SQLITE3_OPEN_READWRITE);
            @$sqDb->exec("UPDATE apk_releases SET is_published = 0, status = 'staged'");
            $nowStr = date('Y-m-d\TH:i:s\Z');
            @$sqDb->exec("UPDATE apk_releases SET is_published = 1, status = 'published', published_at = '{$nowStr}' WHERE id = {$id}");
            $sqDb->close();
        } catch (Exception $e) {}
    }

    echo json_encode(['status' => 'success', 'message' => 'Mario release published as active download.']);
    exit;
}

// 3. UNPUBLISH RELEASE
if ($action === 'unpublish_release') {
    $id = (int)($_POST['id'] ?? 0);
    if ($conn instanceof mysqli && !$conn->connect_errno && $id > 0) {
        $stmt = $conn->prepare("UPDATE cloud_apks SET is_published = 0 WHERE id = ? AND app_id = 'mario'");
        if ($stmt) {
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->close();
        }
    }
    echo json_encode(['status' => 'success', 'message' => 'Release unpublished.']);
    exit;
}

// 4. ROLLBACK RELEASE
if ($action === 'rollback_release') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid release ID']);
        exit;
    }
    if ($conn instanceof mysqli && !$conn->connect_errno) {
        $conn->query("UPDATE cloud_apks SET is_published = 0 WHERE app_id = 'mario'");
        $stmt = $conn->prepare("UPDATE cloud_apks SET is_published = 1, published_at = NOW() WHERE id = ? AND app_id = 'mario'");
        if ($stmt) {
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->close();
        }
    }
    echo json_encode(['status' => 'success', 'message' => 'Rollback complete. Selected release is now active.']);
    exit;
}

// 5. DELETE RELEASE
if ($action === 'delete_release') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid release ID']);
        exit;
    }
    if ($conn instanceof mysqli && !$conn->connect_errno) {
        $stmt = $conn->prepare("DELETE FROM cloud_apks WHERE id = ? AND app_id = 'mario'");
        if ($stmt) {
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->close();
        }
    }
    echo json_encode(['status' => 'success', 'message' => 'Release record deleted.']);
    exit;
}

// 6. SAVE STORAGE CONFIG
if ($action === 'save_storage_config') {
    $driver    = trim($_POST['driver'] ?? 'cloudflare_r2');
    $endpoint  = trim($_POST['endpoint'] ?? '');
    $bucket    = trim($_POST['bucket'] ?? '');
    $accessKey = trim($_POST['access_key'] ?? '');
    $secretKey = trim($_POST['secret_key'] ?? '');
    $region    = trim($_POST['region'] ?? 'auto');
    $publicUrl = trim($_POST['public_url'] ?? '');

    if ($conn instanceof mysqli && !$conn->connect_errno) {
        $check = $conn->query("SELECT id FROM cloud_storage_settings LIMIT 1");
        if ($check && $check->num_rows > 0) {
            $stmt = $conn->prepare("UPDATE cloud_storage_settings SET driver=?, endpoint=?, bucket=?, region=?, access_key=?, secret_key=?, public_url=? WHERE id=1");
            if ($stmt) {
                $stmt->bind_param("sssssss", $driver, $endpoint, $bucket, $region, $accessKey, $secretKey, $publicUrl);
                $stmt->execute();
                $stmt->close();
            }
        } else {
            $stmt = $conn->prepare("INSERT INTO cloud_storage_settings (id, driver, endpoint, bucket, region, access_key, secret_key, public_url) VALUES (1, ?, ?, ?, ?, ?, ?, ?)");
            if ($stmt) {
                $stmt->bind_param("sssssss", $driver, $endpoint, $bucket, $region, $accessKey, $secretKey, $publicUrl);
                $stmt->execute();
                $stmt->close();
            }
        }
    }

    echo json_encode(['status' => 'success', 'message' => 'Storage configuration saved successfully!']);
    exit;
}

// 7. TEST TELEGRAM ALERT FORWARDER
if ($action === 'test_forwarder') {
    $botToken  = trim($_POST['bot_token'] ?? '');
    $channelId = trim($_POST['channel_id'] ?? '');

    if (empty($botToken) || empty($channelId)) {
        echo json_encode(['status' => 'error', 'message' => 'Bot token and channel ID are required.']);
        exit;
    }

    $text = "<b>M A R I O · Core Alert Test</b>\n\nVerified from SpyAdmin Dashboard.\nTimestamp: " . date('Y-m-d H:i:s') . "\nStatus: 🟢 OPERATIONAL";
    $api = "https://api.telegram.org/bot{$botToken}/sendMessage";
    $postData = http_build_query([
        'chat_id'    => $channelId,
        'text'       => $text,
        'parse_mode' => 'HTML'
    ]);

    $ctx = stream_context_create([
        'http' => [
            'method'  => 'POST',
            'header'  => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => $postData,
            'timeout' => 5
        ]
    ]);

    $res = @file_get_contents($api, false, $ctx);
    if ($res) {
        $json = json_decode($res, true);
        if (!empty($json['ok'])) {
            echo json_encode(['status' => 'success', 'message' => 'Telegram test message delivered successfully!']);
            exit;
        }
    }

    echo json_encode(['status' => 'error', 'message' => 'Failed to deliver Telegram message. Check bot token and channel ID.']);
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Unknown action']);
