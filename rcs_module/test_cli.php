<?php
/**
 * Standalone Automated Test Suite for RCS Module (Phase 2 Verification)
 * Usage: php test_cli.php
 */

require_once __DIR__ . '/RcsCore.php';

use RcsModule\RcsCore;
use RcsModule\Config;

echo "========================================================\n";
echo "       RCS STANDALONE MODULE AUTOMATED TEST SUITE        \n";
echo "========================================================\n\n";

$passCount = 0;
$failCount = 0;

function assertTest(string $testName, bool $condition, string $details = '') {
    global $passCount, $failCount;
    if ($condition) {
        $passCount++;
        echo "  [PASS] {$testName}\n";
        if ($details) echo "         -> {$details}\n";
    } else {
        $failCount++;
        echo "  [FAIL] {$testName}\n";
        if ($details) echo "         -> {$details}\n";
    }
}

// ----------------------------------------------------
// TEST 1: Phone Number Normalization
// ----------------------------------------------------
echo "[1] Testing Phone Number Normalization...\n";
$norm1 = RcsCore::normalizePhone('9876543210', '+91');
assertTest("10-digit number adds country code", $norm1['success'] && $norm1['e164'] === '+919876543210', $norm1['e164'] ?? '');

$norm2 = RcsCore::normalizePhone('+91 98765-43210', '+91');
assertTest("Phone with symbols/spaces cleaned", $norm2['success'] && $norm2['e164'] === '+919876543210', $norm2['e164'] ?? '');

$norm3 = RcsCore::normalizePhone('09876543210', '+91');
assertTest("Leading zero stripped in 11-digit number", $norm3['success'] && $norm3['e164'] === '+919876543210', $norm3['e164'] ?? '');

$norm4 = RcsCore::normalizePhone('123', '+91');
assertTest("Invalid short number rejected", !$norm4['success'], $norm4['error'] ?? '');

// ----------------------------------------------------
// TEST 2: MockProvider Code Request (Happy Path)
// ----------------------------------------------------
echo "\n[2] Testing MockProvider Code Request (Happy Path)...\n";
$coreMock = new RcsCore('mock');
$req1 = $coreMock->requestCode('9876543210');
assertTest("Code request succeeds", $req1['success'] === true);
assertTest("Session ID generated", !empty($req1['session_id']), $req1['session_id'] ?? '');
assertTest("Mock OTP provided for test", $req1['mock_otp'] === '123456');

// ----------------------------------------------------
// TEST 3: MockProvider Code Verification (Invalid Code)
// ----------------------------------------------------
echo "\n[3] Testing Verification with Incorrect Code...\n";
$verWrong = $coreMock->verifyCode('9876543210', '000000');
assertTest("Incorrect OTP rejected", $verWrong['success'] === false);
assertTest("Appropriate error code returned", ($verWrong['error'] ?? '') === 'INCORRECT_CODE', $verWrong['message'] ?? '');

// ----------------------------------------------------
// TEST 4: MockProvider Code Verification (Valid Code)
// ----------------------------------------------------
echo "\n[4] Testing Verification with Correct Code...\n";
$verCorrect = $coreMock->verifyCode('9876543210', '123456');
assertTest("Correct OTP accepted", $verCorrect['success'] === true);
assertTest("Deactivated flag is true", ($verCorrect['deactivated'] ?? false) === true);

// ----------------------------------------------------
// TEST 5: MockProvider Simulated Rate Limiting
// ----------------------------------------------------
echo "\n[5] Testing Rate Limit Simulation...\n";
$rateLimitReq = $coreMock->requestCode('9999999999');
assertTest("Rate-limited number triggers error", $rateLimitReq['success'] === false);
assertTest("Rate limit error identified", ($rateLimitReq['error'] ?? '') === 'RATE_LIMIT_EXCEEDED', $rateLimitReq['message'] ?? '');

// ----------------------------------------------------
// TEST 6: MockProvider Unregistered Number Simulation
// ----------------------------------------------------
echo "\n[6] Testing Unregistered RCS Number Simulation...\n";
$unregReq = $coreMock->requestCode('0000000000');
assertTest("Unregistered number triggers error", $unregReq['success'] === false);
assertTest("Not registered error identified", ($unregReq['error'] ?? '') === 'NOT_RCS_REGISTERED', $unregReq['message'] ?? '');

// ----------------------------------------------------
// TEST 7: Google Live Portal Provider reCAPTCHA Check
// ----------------------------------------------------
echo "\n[7] Testing Google Portal Provider Prerequisites Check...\n";
$coreGoogle = new RcsCore('google');
$googleReqNoToken = $coreGoogle->requestCode('9876543299');
assertTest("Google Portal requires reCAPTCHA token", $googleReqNoToken['success'] === false);
assertTest("RECAPTCHA_REQUIRED error returned", ($googleReqNoToken['error'] ?? '') === 'RECAPTCHA_REQUIRED');
assertTest("Site key matches Google Messages Portal", ($googleReqNoToken['site_key'] ?? '') === Config::GOOGLE_RECAPTCHA_SITE_KEY, Config::GOOGLE_RECAPTCHA_SITE_KEY);

// ----------------------------------------------------
// TEST 8: State & History Persistence Check
// ----------------------------------------------------
echo "\n[8] Testing Local Activity & Session Logging...\n";
$history = $coreMock->getHistory(10);
assertTest("History log contains records", count($history) > 0, "Found " . count($history) . " logged entries");
$lastSession = $coreMock->getSessionState('9876543210');
assertTest("Session recorded state", ($lastSession['status'] ?? '') === 'DEACTIVATED', $lastSession['status'] ?? '');

// ----------------------------------------------------
// SUMMARY
// ----------------------------------------------------
echo "\n========================================================\n";
echo "TEST RESULTS: {$passCount} PASSED, {$failCount} FAILED\n";
echo "========================================================\n";

if ($failCount > 0) {
    exit(1);
} else {
    echo "All standalone tests verified successfully!\n";
    exit(0);
}
