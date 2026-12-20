<?php
/**
 * RCS Worker Health Check Endpoint
 * Tests connectivity to the RCS worker on port 3055 and returns status.
 * GET include/rcs_health_check.php
 */
header('Content-Type: application/json');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/session_check.php';
require_once __DIR__ . '/child_auth_helper.php';

$auth = requireAdminSession($conn);
$isSuperAdmin = !empty($auth['is_superadmin']);

if (!$isSuperAdmin) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Permission denied: Admin only']);
    exit;
}

$workerHost = '127.0.0.1';
$workerPort = 3055;
$results = [];
$startTime = microtime(true);

// 1. TCP connectivity test
$fp = @fsockopen($workerHost, $workerPort, $errno, $errstr, 3);
$tcpOk = ($fp !== false);
$tcpLatency = round((microtime(true) - $startTime) * 1000);
if ($fp) fclose($fp);

$results['tcp'] = [
    'status'     => $tcpOk ? 'success' : 'failed',
    'host'       => $workerHost,
    'port'       => $workerPort,
    'latency_ms' => $tcpLatency,
    'error'      => $tcpOk ? null : ($errstr ?: "Connection refused (errno: $errno)")
];

// 2. HTTP /status endpoint test
$httpOk = false;
$httpLatency = 0;
$httpResponse = null;
$httpCode = 0;

if ($tcpOk) {
    $statusUrl = "http://{$workerHost}:{$workerPort}/status";
    $ch = curl_init($statusUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 5,
        CURLOPT_CONNECTTIMEOUT => 3,
    ]);
    $httpStart = microtime(true);
    $resp = curl_exec($ch);
    $httpLatency = round((microtime(true) - $httpStart) * 1000);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    $httpOk = ($resp !== false && $httpCode >= 200 && $httpCode < 400);
    $httpResponse = $resp ? json_decode($resp, true) : null;

    $results['http_status'] = [
        'status'           => $httpOk ? 'success' : 'failed',
        'url'              => $statusUrl,
        'http_code'        => $httpCode,
        'latency_ms'       => $httpLatency,
        'response_preview' => $httpResponse ?? ($resp ? substr($resp, 0, 300) : $curlErr),
    ];
} else {
    $results['http_status'] = [
        'status'  => 'skipped',
        'message' => 'TCP connection failed, skipping HTTP test'
    ];
}

// 3. Check active RCS sessions in database
$activeSessions = 0;
$lastActivity = null;
if ($conn) {
    $res = $conn->query("SELECT COUNT(*) as cnt FROM command_logs WHERE command_type = 'rcs_auto_reset' AND created_at >= (NOW() - INTERVAL 30 MINUTE)");
    if ($res && $row = $res->fetch_assoc()) {
        $activeSessions = (int)$row['cnt'];
    }

    $res2 = $conn->query("SELECT created_at FROM command_logs WHERE command_type = 'rcs_auto_reset' ORDER BY id DESC LIMIT 1");
    if ($res2 && $row2 = $res2->fetch_assoc()) {
        $lastActivity = $row2['created_at'];
    }
}

$results['database'] = [
    'recent_rcs_sessions_30m' => $activeSessions,
    'last_rcs_activity'       => $lastActivity,
];

$overallOk = $tcpOk && $httpOk;
$totalLatency = round((microtime(true) - $startTime) * 1000);

echo json_encode([
    'success'       => $overallOk,
    'worker_status' => $overallOk ? 'HEALTHY' : ($tcpOk ? 'DEGRADED' : 'DOWN'),
    'total_check_ms'=> $totalLatency,
    'checks'        => $results,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
