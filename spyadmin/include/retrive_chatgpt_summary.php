<?php
/**
 * Secure trigger for openai_summary.php
 * -------------------------------------
 * - Verifies Google Authenticator (TOTP) code.
 * - Directly generates financial summary using local cron/openai_summary.php.
 * - Returns JSON response.
 */

require_once __DIR__ . "/../include/db.php";
require_once __DIR__ . "/../include/googleauth.php";
require_once __DIR__ . "/../cron/openai_summary.php";

header('Content-Type: application/json');
ini_set('display_errors', 0);
error_reporting(0);

$device_id = trim($_POST['id'] ?? ''); 
$auth_code = trim($_POST['code'] ?? '');

if (empty($device_id)) {
    echo json_encode(["status" => "error", "message" => "Missing device ID."]);
    exit;
}

// ✅ Google Auth Verification
$google_secret = getEnvVar('GA_SECRET');
$ga = new PHPGangsta_GoogleAuthenticator();

if (empty($google_secret) || !$ga->verifyCode($google_secret, $auth_code, 2)) {
    echo json_encode(["status" => "error", "message" => "Invalid Google Authenticator code."]);
    exit;
}

// ✅ Generate financial summary directly on local server (no external URL)
$result = runOpenAiSummary($conn, $device_id);
echo json_encode($result);
?>
