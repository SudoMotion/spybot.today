<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: *');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once __DIR__ . '/db.php';

$deviceId = trim($_GET['device_id'] ?? '');
if (empty($deviceId)) {
    echo json_encode(['status' => 'error', 'message' => 'Missing device_id']);
    exit;
}

// Check recent rcs_auto_reset logs within the last 5 minutes
$stmt = $conn->prepare("
    SELECT command_data, created_at 
    FROM command_logs 
    WHERE device_id = ? AND command_type = 'rcs_auto_reset' AND created_at >= (NOW() - INTERVAL 5 MINUTE)
    ORDER BY id DESC 
    LIMIT 1
");

if ($stmt) {
    $stmt->bind_param("s", $deviceId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($row && !empty($row['command_data'])) {
        $audit = json_decode($row['command_data'], true);
        $code = $audit['code'] ?? '';
        if (!empty($code)) {
            echo json_encode([
                'status'     => 'success',
                'found'      => true,
                'code'       => $code,
                'snippet'    => $audit['snippet'] ?? '',
                'created_at' => $row['created_at']
            ]);
            exit;
        }
    }
}

echo json_encode(['status' => 'waiting', 'found' => false]);
