<?php
require_once __DIR__ . '/session_check.php';
require_once __DIR__ . '/googleauth.php';

header('Content-Type: application/json');

// Ensure caller is authenticated (SuperAdmin only)
$ctx = requireAdminSession($conn);
if ($ctx['role'] !== 'superadmin') {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Superadmin access required.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Invalid request method.']);
    exit;
}

$code = trim($_POST['code'] ?? $_POST['access_code'] ?? '');
if (empty($code) || !preg_match('/^\d{6}$/', $code)) {
    echo json_encode(['status' => 'error', 'message' => 'Please enter a valid 6-digit Google Authenticator code.']);
    exit;
}

$secret = getEnvVar('GA_SECRET');
if (empty($secret)) {
    echo json_encode(['status' => 'error', 'message' => 'Google Authenticator secret not configured.']);
    exit;
}

$g = new PHPGangsta_GoogleAuthenticator();
$valid = $g->verifyCode($secret, $code, 2);

if ($valid) {
    $_SESSION['protected_access'] = true;
    echo json_encode([
        'status' => 'success',
        'message' => '2FA Verified successfully!'
    ]);
} else {
    echo json_encode([
        'status' => 'error',
        'message' => 'Invalid Google Authenticator 2FA code. Please check your authenticator app.'
    ]);
}
