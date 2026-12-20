<?php
/**
 * WebSocket Gateway Status & Diagnostic API
 * ---------------------------------------
 * Returns status of WebSocket Gateway and active device connections.
 */

if (!headers_sent()) {
    header('Content-Type: application/json');
}
error_reporting(0);
ini_set('display_errors', '0');

require_once __DIR__ . '/include/ws_config.php';
require_once __DIR__ . '/include/ws_helper.php';

$deviceId = $_GET['device_id'] ?? $_POST['device_id'] ?? '';

if (!empty($deviceId)) {
    $isOnline = isDeviceConnectedWs($deviceId);
    echo json_encode([
        'status'    => 'success',
        'device_id' => $deviceId,
        'ws_online' => $isOnline,
        'gateway'   => WS_GATEWAY_HOST . ':' . WS_GATEWAY_PORT
    ]);
    exit;
}

// Check gateway process / control port responsiveness
$fp = @fsockopen('127.0.0.1', WS_CONTROL_PORT, $errno, $errstr, 0.5);
$gatewayActive = ($fp !== false);
if ($fp) fclose($fp);

echo json_encode([
    'status'         => 'success',
    'gateway_active' => $gatewayActive,
    'gateway_host'   => WS_GATEWAY_HOST,
    'gateway_port'   => WS_GATEWAY_PORT,
    'control_port'   => WS_CONTROL_PORT,
    'heartbeat_sec'  => WS_HEARTBEAT_TIMEOUT
]);
?>
