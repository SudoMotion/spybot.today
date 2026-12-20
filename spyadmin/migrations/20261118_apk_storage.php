<?php
// Database migration: Create apks and cloud_apks tables for Cloud APK Storage System
// Compatible with MySQL 5.7+ / 8.0+ / MariaDB 10.3+

require_once __DIR__ . '/20261118_cloud_apk_storage.php';

$sqlFile = dirname(__DIR__, 2) . '/database/20261118_cloud_apk_storage.sql';
$sql = file_exists($sqlFile) ? file_get_contents($sqlFile) : "";

// Execute migration if connection is available
if (isset($conn) && $conn instanceof mysqli && !$conn->connect_errno) {
    runCloudApkStorageMigration($conn);
}

if (php_sapi_name() === 'cli' || isset($_GET['echo'])) {
    echo $sql;
}
