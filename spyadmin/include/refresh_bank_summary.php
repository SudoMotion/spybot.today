<?php
/**
 * On-demand AJAX Refresh for Bank Summary
 */
header('Content-Type: application/json');
ini_set('display_errors', 0);
error_reporting(0);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/session_check.php';
requireAdminSession($conn);
require_once __DIR__ . '/../cron/openai_summary.php';

$device_id = trim($_POST['device_id'] ?? ($_GET['device_id'] ?? ''));

if (empty($device_id)) {
    echo json_encode(['status' => 'error', 'message' => 'Missing device ID']);
    exit;
}

$res = runFinancialSummary($conn, $device_id);
echo json_encode($res);
