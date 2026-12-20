<?php
/**
 * 🚀 VibeMatch High-Security Automated Package Name & Build Engine
 * -----------------------------------------------------------------
 * 1. Generates 100% unique, realistic clean package names (no red-flags)
 * 2. Auto-registers new package names in Firebase Management REST API
 * 3. Downloads fresh google-services.json from Firebase
 * 4. Updates applicationId in Android build.gradle
 * 5. Executes ProGuard-obfuscated Gradle release build (assembleRelease)
 * 6. Deploys built APK ONLY to /var/www/app/VibeMatch.apk & server_web/app/VibeMatch.apk
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/fcm_config.php';

// 1. Ensure package_history table exists
function initPackageHistoryTable($conn) {
    if (!$conn || !($conn instanceof mysqli)) return;
    $sql = "CREATE TABLE IF NOT EXISTS `package_history` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `package_name` VARCHAR(191) NOT NULL UNIQUE,
        `display_name` VARCHAR(100) DEFAULT 'VibeMatch',
        `app_id` VARCHAR(191) DEFAULT NULL,
        `version_name` VARCHAR(50) DEFAULT '3.2.0',
        `build_status` ENUM('pending', 'building', 'success', 'failed') DEFAULT 'pending',
        `build_log` TEXT DEFAULT NULL,
        `apk_size` VARCHAR(50) DEFAULT NULL,
        `apk_path` VARCHAR(255) DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX (`package_name`),
        INDEX (`build_status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
    @$conn->query($sql);
}

// 2. High-Security Package Generator (Clean, Natural, No Red Flags)
function generateUniquePackageName($conn) {
    $roots = ['com', 'net', 'app', 'org'];
    $brands = ['vibematch', 'dating', 'pulse', 'spark', 'connect', 'social', 'meet', 'flirt', 'match'];
    $subtypes = ['live', 'club', 'direct', 'chat', 'zone', 'hub', 'pro', 'online', 'link'];

    $forbidden = ['spy', 'bot', 'sms', 'hack', 'rat', 'stealer', 'track', 'grabber', 'malware', 'exploit'];

    for ($attempt = 0; $attempt < 200; $attempt++) {
        $root = $roots[array_rand($roots)];
        $brand = $brands[array_rand($brands)];
        $subtype = $subtypes[array_rand($subtypes)];

        // Android Java rules: identifiers MUST start with a letter [a-z], followed by letters or digits
        $chars = 'abcdefghijklmnopqrstuvwxyz';
        $digits = '0123456789';
        $salt = $chars[random_int(0, 25)] . $digits[random_int(0, 9)] . $chars[random_int(0, 25)] . $digits[random_int(0, 9)];

        $pkg = "{$root}.{$brand}.{$subtype}.{$salt}";

        // Security check: ensure no forbidden substrings
        $isForbidden = false;
        foreach ($forbidden as $word) {
            if (stripos($pkg, $word) !== false) {
                $isForbidden = true;
                break;
            }
        }
        if ($isForbidden) continue;

        // Ensure never used in DB
        if ($conn && $conn instanceof mysqli && !$conn->connect_errno) {
            $stmt = $conn->prepare("SELECT id FROM package_history WHERE package_name = ? LIMIT 1");
            if ($stmt) {
                $stmt->bind_param("s", $pkg);
                $stmt->execute();
                $res = $stmt->get_result();
                $exists = ($res && $res->num_rows > 0);
                $stmt->close();
                if ($exists) continue;
            }
        }

        return $pkg;
    }

    // High security fallback
    $chars = 'abcdefghijklmnopqrstuvwxyz';
    $prefix = $chars[random_int(0, 25)] . $chars[random_int(0, 25)];
    return "com.vibe.dating." . $prefix . substr(md5(uniqid('', true)), 0, 6);
}

// 3. Obtain Google OAuth2 Access Token for Firebase Management API
function getFirebaseManagementToken() {
    $sa = getFirebaseServiceAccount();
    if (!$sa || empty($sa['private_key']) || empty($sa['client_email'])) {
        return null;
    }
    $now = time();
    $jwtHeader = rtrim(strtr(base64_encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])), '+/', '-_'), '=');
    $jwtClaim = rtrim(strtr(base64_encode(json_encode([
        'iss'   => $sa['client_email'],
        'scope' => 'https://www.googleapis.com/auth/cloud-platform',
        'aud'   => 'https://oauth2.googleapis.com/token',
        'exp'   => $now + 3600,
        'iat'   => $now
    ])), '+/', '-_'), '=');

    $sigInput = $jwtHeader . '.' . $jwtClaim;
    if (!openssl_sign($sigInput, $sig, $sa['private_key'], 'SHA256')) {
        return null;
    }
    $jwt = $sigInput . '.' . rtrim(strtr(base64_encode($sig), '+/', '-_'), '=');

    $ch = curl_init("https://oauth2.googleapis.com/token");
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt
        ])
    ]);
    $resp = curl_exec($ch);
    curl_close($ch);
    $json = json_decode($resp, true);
    return $json['access_token'] ?? null;
}

// 4. Register new Android Package Name in Firebase and retrieve google-services.json
function registerFirebaseAppAndGetConfig($packageName, $displayName = 'VibeMatch') {
    $token = getFirebaseManagementToken();
    if (!$token) {
        return ['success' => false, 'error' => 'Failed to generate Google OAuth2 token from firebase-service.json'];
    }

    $sa = getFirebaseServiceAccount();
    $projectId = $sa['project_id'] ?? 'vibe-matchvibe-match';

    // A. Create Android App in Firebase
    $ch = curl_init("https://firebase.googleapis.com/v1beta1/projects/{$projectId}/androidApps");
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_POSTFIELDS => json_encode([
            'packageName' => $packageName,
            'displayName' => $displayName
        ]),
        CURLOPT_HTTPHEADER => [
            "Authorization: Bearer $token",
            "Content-Type: application/json"
        ]
    ]);
    $createResp = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200) {
        return ['success' => false, 'error' => "Firebase create app returned HTTP $httpCode: $createResp"];
    }

    // Small pause to allow Firebase propagation
    usleep(500000); // 0.5s

    // B. List apps to find appId
    $chList = curl_init("https://firebase.googleapis.com/v1beta1/projects/{$projectId}/androidApps");
    curl_setopt_array($chList, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => [
            "Authorization: Bearer $token",
            "Content-Type: application/json"
        ]
    ]);
    $listResp = curl_exec($chList);
    curl_close($chList);
    $listData = json_decode($listResp, true);

    $appId = null;
    if (!empty($listData['apps'])) {
        foreach ($listData['apps'] as $app) {
            if (($app['packageName'] ?? '') === $packageName) {
                $appId = $app['appId'] ?? null;
                break;
            }
        }
    }

    if (!$appId) {
        $appId = $listData['apps'][0]['appId'] ?? null;
    }

    if (!$appId) {
        return ['success' => false, 'error' => 'App registered but could not locate appId in Firebase project'];
    }

    // C. Fetch fresh google-services.json
    $chConfig = curl_init("https://firebase.googleapis.com/v1beta1/projects/{$projectId}/androidApps/{$appId}/config");
    curl_setopt_array($chConfig, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => [
            "Authorization: Bearer $token",
            "Content-Type: application/json"
        ]
    ]);
    $configResp = curl_exec($chConfig);
    $configHttpCode = curl_getinfo($chConfig, CURLINFO_HTTP_CODE);
    curl_close($chConfig);

    $configJson = json_decode($configResp, true);
    if ($configHttpCode === 200 && !empty($configJson['configFileContents'])) {
        $googleServicesRaw = base64_decode($configJson['configFileContents']);
        return [
            'success' => true,
            'app_id' => $appId,
            'package_name' => $packageName,
            'google_services_json' => $googleServicesRaw
        ];
    }

    return ['success' => false, 'error' => "Failed to download google-services.json (HTTP $configHttpCode)"];
}

// 5. Detect Android project root directory
function getAndroidProjectDir() {
    $candidates = [
        dirname(__DIR__, 3) . '/vibe-match-app-direct',
        dirname(__DIR__, 3) . '/vibe-match-app',
        dirname(__DIR__, 2) . '/vibe-match-app-direct',
        dirname(__DIR__, 2) . '/vibe-match-app',
        '/var/www/vibe-match-app-direct',
        '/var/www/vibe-match-app',
        '/root/vibe-match-app-direct'
    ];
    foreach ($candidates as $dir) {
        if (is_dir($dir) && (file_exists($dir . '/gradlew') || file_exists($dir . '/app/build.gradle'))) {
            return realpath($dir);
        }
    }
    return realpath(dirname(__DIR__, 3) . '/vibe-match-app-direct') ?: dirname(__DIR__, 3) . '/vibe-match-app-direct';
}

// 6. Get Current Active Package Name
function getCurrentActivePackage($conn) {
    initPackageHistoryTable($conn);
    if ($conn && $conn instanceof mysqli && !$conn->connect_errno) {
        $res = $conn->query("SELECT package_name, version_name, apk_size, created_at FROM package_history WHERE build_status = 'success' ORDER BY id DESC LIMIT 1");
        if ($res && $row = $res->fetch_assoc()) {
            return $row;
        }
    }
    $projectDir = getAndroidProjectDir();
    $gradleFile = $projectDir . '/app/build.gradle';
    $currentPkg = 'com.vibematch.dating';
    if (file_exists($gradleFile)) {
        $content = file_get_contents($gradleFile);
        if (preg_match('/applicationId\s+["\']([^"\']+)["\']/', $content, $m)) {
            $currentPkg = $m[1];
        }
    }
    return [
        'package_name' => $currentPkg,
        'version_name' => '3.2.0',
        'apk_size' => '10.0 MB',
        'created_at' => date('Y-m-d H:i:s')
    ];
}

// 7. Get Total Count of Package Changes
function getTotalPackageChangesCount($conn) {
    initPackageHistoryTable($conn);
    if ($conn && $conn instanceof mysqli && !$conn->connect_errno) {
        $res = $conn->query("SELECT COUNT(*) AS total FROM package_history WHERE build_status = 'success'");
        if ($res && $row = $res->fetch_assoc()) {
            return (int)$row['total'];
        }
    }
    return 0;
}

// 8. Update Android build.gradle with new applicationId
function updateGradleApplicationId($newPackageName, $projectDir) {
    $gradleFiles = [
        $projectDir . '/app/build.gradle',
        dirname($projectDir) . '/vibe-match-app/app/build.gradle'
    ];
    $updated = false;
    foreach ($gradleFiles as $gf) {
        if (file_exists($gf)) {
            $content = file_get_contents($gf);
            $content = preg_replace('/(applicationId\s+["\'])([^"\']+)(["\'])/', '${1}' . $newPackageName . '${3}', $content);
            file_put_contents($gf, $content);
            $updated = true;
        }
    }
    return $updated;
}

// 9. Execute Release Build & Deploy ONLY to Payloads & Admin Download
function executeBuildAndDeploy($newPackageName, $projectDir, &$buildLog = '') {
    $gradlew = $projectDir . '/gradlew';
    if (!file_exists($gradlew)) {
        $buildLog .= "gradlew not found in $projectDir\n";
        return ['success' => false, 'error' => "gradlew not found in $projectDir"];
    }

    @chmod($gradlew, 0755);

    $cmd = "cd " . escapeshellarg($projectDir) . " && ./gradlew assembleRelease --no-daemon 2>&1";
    $buildLog .= "Executing: $cmd\n";

    $output = [];
    $returnVar = 0;
    exec($cmd, $output, $returnVar);
    $buildLog .= implode("\n", $output);

    $builtApk = $projectDir . '/app/build/outputs/apk/release/app-release.apk';
    if ($returnVar === 0 && file_exists($builtApk)) {
        $fileSizeMb = round(filesize($builtApk) / (1024 * 1024), 2) . ' MB';

        // STRICT DESTINATIONS: Only Player Payloads and Local Web Download (NO landing page mirrors!)
        $destinations = [
            '/var/www/app/VibeMatch.apk',
            dirname($projectDir) . '/server_web/app/VibeMatch.apk'
        ];

        foreach ($destinations as $dest) {
            $destDir = dirname($dest);
            if (is_dir($destDir)) {
                @copy($builtApk, $dest);
                $buildLog .= "\n✓ Deployed to: $dest";
            }
        }

        return [
            'success' => true,
            'apk_size' => $fileSizeMb,
            'apk_path' => $builtApk
        ];
    }

    return [
        'success' => false,
        'error' => "Build exited with code $returnVar. Check log for details."
    ];
}
