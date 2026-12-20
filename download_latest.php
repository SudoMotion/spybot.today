<?php
/**
 * Permanent Auto-Download Controller (/download/latest)
 * Automatically distributes the latest published APK build from Cloud Storage / Local Cache.
 * Supports:
 * - Dynamic Player Attribution Payload Injection (Android v2/v3 signing block & EOCD comment)
 * - Automatic destination update upon publishing in Admin Dashboard
 * - Cloudflare R2 / AWS S3 direct CDN redirect or high-speed server streaming
 * - Download tracking in database
 * - HTTP Range request support for resumable mobile downloads
 */

error_reporting(0);
ini_set('display_errors', 0);

$possibleIncludePaths = [
    __DIR__ . '/spyadmin/include',
    __DIR__ . '/../spyadmin/include',
    '/var/www/spybot.today/spyadmin/include',
    '/var/www/vibematch/spyadmin/include'
];

$includeDir = null;
foreach ($possibleIncludePaths as $p) {
    if (file_exists($p . '/db.php')) {
        $includeDir = $p;
        break;
    }
}

if ($includeDir) {
    @require_once $includeDir . '/db.php';
    @require_once $includeDir . '/CloudStorageService.php';
}

// 1. If JSON Info requested, redirect or output info
if (isset($_GET['info']) && $_GET['info'] === '1') {
    $infoScript = __DIR__ . '/spyadmin/api/apk_info.php';
    if (file_exists($infoScript)) {
        require $infoScript;
        exit;
    }
}

$appId = trim($_GET['app'] ?? $_GET['app_id'] ?? 'vibematch');
$requestedId = (int)($_GET['id'] ?? 0);
$rawPlayer = trim($_GET['player_id'] ?? $_GET['player'] ?? $_GET['p'] ?? $_GET['subadmin'] ?? '');

// 2. Fetch Active Published APK or Specific ID
$apkRecord = null;
if (isset($conn) && $conn instanceof mysqli && !$conn->connect_errno) {
    $tableCheck = @$conn->query("SHOW TABLES LIKE 'cloud_apks'");
    if ($tableCheck && $tableCheck->num_rows > 0) {
        if ($requestedId > 0) {
            $stmt = $conn->prepare("SELECT * FROM cloud_apks WHERE id = ? LIMIT 1");
            if ($stmt) {
                $stmt->bind_param("i", $requestedId);
                $stmt->execute();
                $apkRecord = $stmt->get_result()->fetch_assoc();
                $stmt->close();
            }
        } else {
            $stmt = $conn->prepare("SELECT * FROM cloud_apks WHERE is_published = 1 AND app_id = ? ORDER BY id DESC LIMIT 1");
            if ($stmt) {
                $stmt->bind_param("s", $appId);
                $stmt->execute();
                $apkRecord = $stmt->get_result()->fetch_assoc();
                $stmt->close();
            }
        }
    }
}

// Locate local file on disk
$localFilePath = '';
$baseFilename = 'VibeMatch.apk';

// Candidate filenames to look for
$targetNames = [];
if ($apkRecord) {
    if (!empty($apkRecord['original_filename'])) $targetNames[] = $apkRecord['original_filename'];
    if (!empty($apkRecord['stored_filename']))   $targetNames[] = $apkRecord['stored_filename'];
    if (!empty($apkRecord['storage_path']))      $targetNames[] = basename($apkRecord['storage_path']);
    $baseFilename = $apkRecord['original_filename'] ?: 'VibeMatch.apk';
}
$targetNames = array_unique(array_merge($targetNames, ['VibeMatch.apk', 'app.apk', 'xyz.apk']));

// Comprehensive VPS and local search directories
$searchDirs = [
    '/var/www/spybot.today/spyadmin/storage/apks',
    '/var/www/vibematch/spyadmin/storage/apks',
    dirname(__DIR__) . '/spyadmin/storage/apks',
    __DIR__ . '/spyadmin/storage/apks',
    __DIR__ . '/storage/apks',
    '/var/www/app',
    '/var/www/download.wales',
    '/var/www/vibematch',
    '/var/www/vibematch/app',
    '/var/www/spybot.today',
    '/var/www/spybot.today/app',
    __DIR__ . '/app',
    __DIR__
];

// Step 1: Search for exact target filename across all directories
foreach ($searchDirs as $sd) {
    if (!is_dir($sd)) continue;
    foreach ($targetNames as $tn) {
        $candidate = rtrim($sd, '/') . '/' . $tn;
        if (file_exists($candidate) && filesize($candidate) > 500000) {
            $localFilePath = $candidate;
            if (empty($baseFilename) || $baseFilename === 'app.apk') {
                $baseFilename = $tn;
            }
            break 2;
        }
    }
}

// Step 2: Fallback - discover newest .apk in any search directory
if (empty($localFilePath)) {
    $discovered = [];
    foreach ($searchDirs as $sd) {
        if (!is_dir($sd)) continue;
        $matches = glob(rtrim($sd, '/') . '/*.apk');
        if ($matches) {
            foreach ($matches as $m) {
                $sz = filesize($m);
                if ($sz > 500000) {
                    $discovered[$m] = filemtime($m);
                }
            }
        }
    }
    if ($discovered) {
        arsort($discovered);
        $localFilePath = key($discovered);
        $baseFilename = ($apkRecord && !empty($apkRecord['original_filename'])) ? $apkRecord['original_filename'] : basename($localFilePath);
    }
}

// If no APK could be found at all
if (empty($localFilePath)) {
    http_response_code(503);
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Download Temporarily Unavailable</title>
        <style>
            body { background: #0f172a; color: #f8fafc; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; text-align: center; padding: 20px; }
            .box { background: #1e293b; border: 1px solid rgba(255,255,255,0.1); border-radius: 16px; padding: 40px 30px; max-width: 440px; box-shadow: 0 10px 25px rgba(0,0,0,0.5); }
            h2 { font-size: 20px; margin-bottom: 10px; color: #38bdf8; }
            p { color: #94a3b8; font-size: 14px; line-height: 1.5; margin-bottom: 24px; }
            a { display: inline-block; background: #38bdf8; color: #0f172a; font-weight: 600; padding: 12px 24px; border-radius: 10px; text-decoration: none; }
        </style>
    </head>
    <body>
        <div class="box">
            <div style="font-size: 48px; margin-bottom: 16px;">📦</div>
            <h2>Download Unavailable</h2>
            <p>Our new app build is currently being synchronized across our cloud edge network. Please check back in a few minutes!</p>
            <a href="javascript:location.reload()">Refresh Page</a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

// 3. Track Download Statistics
if (isset($conn) && $conn instanceof mysqli && !$conn->connect_errno) {
    if ($apkRecord && !empty($apkRecord['id'])) {
        $conn->query("UPDATE cloud_apks SET download_count = download_count + 1 WHERE id = " . (int)$apkRecord['id']);
    }

    // Track Landing Domain click if HTTP_REFERER or domain parameter is present
    $refHost = parse_url($_SERVER['HTTP_REFERER'] ?? '', PHP_URL_HOST);
    if (!empty($refHost)) {
        $cleanRef = preg_replace('#^www\.#', '', strtolower(trim($refHost)));
        $altRef = 'www.' . $cleanRef;
        $stmtDl = $conn->prepare("UPDATE landing_domains SET total_downloads = total_downloads + 1 WHERE domain_name = ? OR domain_name = ?");
        if ($stmtDl) {
            $stmtDl->bind_param("ss", $cleanRef, $altRef);
            $stmtDl->execute();
            $stmtDl->close();
        }
    }
}

// 4. Player Payload Injection (if requested)
function injectApkSigningPayload($apkPath, $payloadStr) {
    $data = @file_get_contents($apkPath);
    if ($data === false) return false;

    // Locate EOCD signature PK\x05\x06 (0x06054b50)
    $eocdPos = strrpos($data, "\x50\x4b\x05\x06");
    if ($eocdPos === false) return $data;

    // Read Central Directory offset from EOCD
    $cdArr = unpack('Vval', substr($data, $eocdPos + 16, 4));
    $cdOffset = $cdArr['val'] ?? 0;
    if ($cdOffset >= 32 && $cdOffset <= $eocdPos) {
        $magic = substr($data, $cdOffset - 16, 16);
        if ($magic === "APK Sig Block 42") {
            $blkArr = unpack('Pval', substr($data, $cdOffset - 24, 8));
            $blockSize = $blkArr['val'] ?? 0;
            $apkSigningBlockOffset = $cdOffset - ($blockSize + 8);
            if ($apkSigningBlockOffset >= 0) {
                $payloadBytes = (string)$payloadStr;
                $pairData = pack('P', 4 + strlen($payloadBytes)) . pack('V', 0x71777777) . $payloadBytes;
                $pairLen = strlen($pairData);

                $newBlockSize = $blockSize + $pairLen;
                $newSizePacked = pack('P', $newBlockSize);

                $prefix = substr($data, 0, $apkSigningBlockOffset);
                $existingPairs = substr($data, $apkSigningBlockOffset + 8, ($cdOffset - 24) - ($apkSigningBlockOffset + 8));
                $closingBlock = $newSizePacked . "APK Sig Block 42";
                $centralDir = substr($data, $cdOffset, $eocdPos - $cdOffset);

                $newCdOffset = $cdOffset + $pairLen;
                $newEocd = substr($data, $eocdPos, 16) . pack('V', $newCdOffset) . substr($data, $eocdPos + 20);

                return $prefix . $newSizePacked . $existingPairs . $pairData . $closingBlock . $centralDir . $newEocd;
            }
        }
    }

    // Fallback: EOCD comment injection
    $commentBytes = (string)$payloadStr;
    $commentLen = min(strlen($commentBytes), 65535);
    $baseEocd = substr($data, 0, $eocdPos + 20);
    return $baseEocd . pack('v', $commentLen) . substr($commentBytes, 0, $commentLen);
}

if (!empty($rawPlayer) && !empty($localFilePath) && file_exists($localFilePath)) {
    $playerName = '';
    if (isset($conn) && $conn instanceof mysqli && !$conn->connect_errno) {
        $stmtP = $conn->prepare("SELECT id, name FROM auth_tokens WHERE id = ? OR token = ? OR name = ? LIMIT 1");
        if ($stmtP) {
            $stmtP->bind_param("sss", $rawPlayer, $rawPlayer, $rawPlayer);
            $stmtP->execute();
            $pRes = $stmtP->get_result()->fetch_assoc();
            $stmtP->close();
            if ($pRes) {
                $rawPlayer = (string)$pRes['id'];
                $playerName = $pRes['name'];
            }
        }
    }
    if (empty($playerName)) $playerName = 'Player ' . $rawPlayer;

    $commentPayload = json_encode([
        'player_id'   => is_numeric($rawPlayer) ? (int)$rawPlayer : $rawPlayer,
        'player_name' => $playerName,
        'timestamp'   => time()
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $customApk = injectApkSigningPayload($localFilePath, $commentPayload);
    if ($customApk !== false) {
        $safeName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $playerName);
        $baseNameNoExt = pathinfo($baseFilename, PATHINFO_FILENAME);
        $downloadName = "{$baseNameNoExt}_{$safeName}.apk";

        header('Content-Description: File Transfer');
        header('Content-Type: application/vnd.android.package-archive');
        header('Content-Disposition: attachment; filename="' . $downloadName . '"');
        header('Expires: 0');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Pragma: public');
        header('Content-Length: ' . strlen($customApk));
        echo $customApk;
        exit;
    }
}

// 5. Cloud Storage Direct CDN Redirect (if enabled and file exists in cloud)
if (isset($storageService) && $storageService instanceof CloudStorageService && $storageService->isConfigured() && empty($rawPlayer)) {
    if ($storageService->isDirectRedirect() && !empty($apkRecord['storage_path'])) {
        $publicUrl = $storageService->getPublicUrl($apkRecord['storage_path']);
        if (!empty($publicUrl) && !str_starts_with($publicUrl, '/')) {
            header('Location: ' . $publicUrl, true, 302);
            exit;
        }
    }
}

// 6. Direct High-Speed File Streaming with Resumable Range Support
if (!empty($localFilePath) && file_exists($localFilePath)) {
    $fileSize = filesize($localFilePath);
    $fp = @fopen($localFilePath, 'rb');
    if (!$fp) {
        http_response_code(500);
        exit('Failed to open file for streaming.');
    }

    $start = 0;
    $end = $fileSize - 1;

    header('Content-Type: application/vnd.android.package-archive');
    header('Content-Disposition: attachment; filename="' . $baseFilename . '"');
    header('Accept-Ranges: bytes');
    header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
    header('Pragma: public');
    header('Expires: 0');

    // Handle HTTP Range header for resumable mobile downloads
    if (isset($_SERVER['HTTP_RANGE'])) {
        if (preg_match('/bytes=\h*(\d+)-(\d*)[\D.*]?/i', $_SERVER['HTTP_RANGE'], $matches)) {
            $start = intval($matches[1]);
            if (!empty($matches[2])) {
                $end = intval($matches[2]);
            }
        }
        http_response_code(206); // Partial Content
        header("Content-Range: bytes {$start}-{$end}/{$fileSize}");
        header('Content-Length: ' . ($end - $start + 1));
    } else {
        header('Content-Length: ' . $fileSize);
    }

    fseek($fp, $start);
    $cur = $start;
    $chunkSize = 1024 * 64; // 64KB buffer

    while (!feof($fp) && $cur <= $end && connection_status() === 0) {
        $readBytes = min($chunkSize, ($end - $cur) + 1);
        $data = fread($fp, $readBytes);
        echo $data;
        flush();
        $cur += $readBytes;
    }
    fclose($fp);
    exit;
}

http_response_code(404);
exit('File not found.');
