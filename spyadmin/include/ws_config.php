<?php
// Centralized WebSocket Gateway Configuration

if (!defined('WS_GATEWAY_HOST')) {
    define('WS_GATEWAY_HOST', '0.0.0.0');
}
if (!defined('WS_GATEWAY_PORT')) {
    define('WS_GATEWAY_PORT', 8001);
}
if (!defined('WS_CONTROL_PORT')) {
    define('WS_CONTROL_PORT', 8002);
}
if (!defined('WS_HEARTBEAT_TIMEOUT')) {
    define('WS_HEARTBEAT_TIMEOUT', 75); // 75 seconds (resilient to mobile cellular network latency)
}
require_once __DIR__ . '/env_helper.php';

if (!defined('WS_SECRET_KEY')) {
    define('WS_SECRET_KEY', getEnvVar('WS_SECRET_KEY', ''));
}
?>