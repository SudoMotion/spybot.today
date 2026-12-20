<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/logger.php';
require_once __DIR__ . '/googleauth.php';
require_once __DIR__ . '/session_check.php';

ini_set('display_errors', 1);

if (!validateSession($conn)) {
    session_destroy();
    setcookie("PHPSESSID", "", time() - 3600, "/");
    header("Location: /");
    exit;
}

$g = new PHPGangsta_GoogleAuthenticator();
$secret = getEnvVar('GA_SECRET');

// Inputs
$token = $_POST['token'] ?? '';
$code  = $_POST['code'] ?? '';
$action = $_POST['action'] ?? 'revoke'; // revoke = deactivate, delete = remove row

if (!$token || !$code) {
    addLog($conn, 'removed_session_failed', "Failed action ($action) for token=$token (missing params)");
    die("Missing token or code");
}

if (empty($secret) || !$g->verifyCode($secret, $code, 2)) {
    addLog($conn, 'removed_session_failed', "Failed action ($action) for token=$token (Invalid 2FA)");
    echo json_encode(['success' => false, 'message' => 'Invalid 2FA code']);
    exit;
}

// Determine SQL based on action
if ($action === 'delete') {
    $stmt = $conn->prepare("DELETE FROM sessions WHERE token=? AND user_type!='universal'");
    $stmt->bind_param("s", $token);
    $stmt->execute();
    $stmt->close();

    addLog($conn, 'deleted_session', "Deleted session token=$token");
    echo json_encode(['success' => true, 'message' => 'Session Deleted']);
} else {
    $stmt = $conn->prepare("UPDATE sessions SET active=0 WHERE token=? AND user_type!='universal'");
    $stmt->bind_param("s", $token);
    $stmt->execute();
    $stmt->close();

    addLog($conn, 'removed_session', "Revoked session token=$token");
    echo json_encode(['success' => true, 'message' => 'Session Revoked']);
}
exit;
