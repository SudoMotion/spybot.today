<?php
require_once '../include/session_check.php';

header('Content-Type: application/json');
$auth = getAuthRoleAndContext($conn);
if (empty($auth['is_superadmin'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Access Denied: SuperAdmin 2FA authorization required to delete SMS.']);
    exit;
}
require_once '../include/googleauth.php';
require_once '../include/db.php';
require_once '../include/logger.php';

$g = new PHPGangsta_GoogleAuthenticator();
$secret = getEnvVar('GA_SECRET');

$code = $_POST['code'] ?? '';
$smsId = $_POST['sms_id'] ?? '';

if (empty($secret) || !$g->verifyCode($secret, $code, 2)) {
    addLog($conn, 'delete_sms_failed', "Invalid 2FA for sms_id=$smsId");
    echo json_encode(['success' => false, 'error' => 'Invalid 2FA code']);
    exit;
}

if (!$smsId) {
    addLog($conn, 'delete_sms_failed', "Missing SMS ID");
    echo json_encode(['success' => false, 'error' => 'Missing SMS ID']);
    exit;
}
try {
    $stmt = $conn->prepare("DELETE FROM sms_data WHERE id = ?");
    $stmt->bind_param("i", $smsId);
    $stmt->execute();
    $stmt->close();
addLog($conn, 'delete_sms', "Deleted sms_id=$smsId");
    echo json_encode(['success' => true]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
