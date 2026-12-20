<?php
header('Content-Type: application/json');
require_once '../include/db.php';
require_once '../include/googleauth.php'; // ensure this exists

$device_id = $_POST['device_id'] ?? '';
$action = $_POST['action'] ?? 'toggle';
$code = trim($_POST['code'] ?? '');

if (!$device_id) {
    echo json_encode(['success'=>false, 'error'=>'Missing device_id']);
    exit;
}

// fetch current pinned state
$stmt = $conn->prepare("SELECT pinned FROM device_data WHERE device_id = ? LIMIT 1");
$stmt->bind_param('s', $device_id);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

$currentPinned = (int)($row['pinned'] ?? 0);
$wantUnpin = $currentPinned === 1; // toggling will unpin if currently pinned

// Only require OTP if the user is UNPINNING
if ($wantUnpin) {
    if (!preg_match('/^\d{6}$/', $code)) {
        echo json_encode(['success'=>false, 'error'=>'OTP required to unpin']);
        exit;
    }

    $g = new PHPGangsta_GoogleAuthenticator();
    $secret = getEnvVar('GA_SECRET');

    $valid = (!empty($secret) && $g->verifyCode($secret, $code, 2)); // 2 * 30s tolerance
    if (!$valid) {
        echo json_encode(['success'=>false, 'error'=>'Invalid 2FA code']);
        exit;
    }
}

// Toggle pinned state
$newPinned = $currentPinned === 1 ? 0 : 1;
$up = $conn->prepare("UPDATE device_data SET pinned = ? WHERE device_id = ?");
$up->bind_param('is', $newPinned, $device_id);
$ok = $up->execute();
$up->close();

if ($ok) {
    require_once __DIR__ . '/ws_helper.php';
    broadcastWsEvent('pin_toggled', $device_id, ['pinned' => $newPinned]);
    echo json_encode(['success'=>true, 'pinned'=>$newPinned]);
} else {
    echo json_encode(['success'=>false, 'error'=>'DB update failed']);
}
exit;
