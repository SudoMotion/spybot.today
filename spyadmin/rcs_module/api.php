<?php
/**
 * Standalone RCS API Endpoint
 * Handles JSON API requests for RCS code dispatch, verification, and status monitoring.
 */

namespace RcsModule;

error_reporting(0);
ini_set('display_errors', 0);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/RcsCore.php';

// Accept both POST form-data and raw JSON input
$rawInput = file_get_contents('php://input');
$jsonInput = json_decode($rawInput, true) ?: [];
$request = array_merge($_GET, $_POST, $jsonInput);

$action   = trim($request['action'] ?? '');
$phone    = trim($request['phone'] ?? $request['number'] ?? '');
$code     = trim($request['code'] ?? $request['otp'] ?? '');
$provider = trim($request['provider'] ?? Config::DEFAULT_PROVIDER);
$country  = trim($request['country_code'] ?? '+91');

$core = new RcsCore($provider);

switch ($action) {
    case 'normalize':
        $norm = RcsCore::normalizePhone($phone, $country);
        echo json_encode($norm);
        exit;

    case 'request_code':
    case 'send_code':
        if (empty($phone)) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'error' => 'Phone number is required.'
            ]);
            exit;
        }

        $options = [
            'country_code'    => $country,
            'recaptcha_token' => trim($request['recaptcha_token'] ?? '')
        ];

        $res = $core->requestCode($phone, $options);
        if (!$res['success']) {
            http_response_code(400);
        }
        echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;

    case 'verify_code':
    case 'verify':
        if (empty($phone) || empty($code)) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'error' => 'Both phone number and 6-digit verification code are required.'
            ]);
            exit;
        }

        $options = [
            'country_code' => $country,
            'session_id'   => trim($request['session_id'] ?? '')
        ];

        $res = $core->verifyCode($phone, $code, $options);
        if (!$res['success']) {
            http_response_code(400);
        }
        echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;

    case 'auto_catch':
        // Real-time automatic SMS intercept loop: checks if device has received the Google SMS
        $deviceId = trim($request['device_id'] ?? '');
        $autoVerify = !empty($request['auto_verify']);

        $detected = $core->autoCatchOtp($phone, $deviceId);

        if ($detected && !empty($detected['otp'])) {
            $otp = $detected['otp'];
            if ($autoVerify) {
                // Automatically verify code with provider
                $verRes = $core->verifyCode($phone, $otp, ['session_id' => trim($request['session_id'] ?? '')]);
                echo json_encode([
                    'success' => true,
                    'found' => true,
                    'auto_verified' => true,
                    'detected_otp' => $otp,
                    'verification' => $verRes,
                    'sms_info' => $detected
                ], JSON_PRETTY_PRINT);
                exit;
            }

            echo json_encode([
                'success' => true,
                'found' => true,
                'detected_otp' => $otp,
                'sms_info' => $detected
            ], JSON_PRETTY_PRINT);
            exit;
        }

        echo json_encode([
            'success' => true,
            'found' => false,
            'message' => 'Listening for incoming device SMS...'
        ]);
        exit;

    case 'status':
        if (empty($phone)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Phone number required.']);
            exit;
        }

        $session = $core->getSessionState($phone);
        echo json_encode([
            'success' => true,
            'phone' => $phone,
            'session' => $session
        ], JSON_PRETTY_PRINT);
        exit;

    case 'history':
        $history = $core->getHistory(30);
        echo json_encode([
            'success' => true,
            'history' => $history
        ], JSON_PRETTY_PRINT);
        exit;

    case 'prerequisites':
        // Return clear statement of external requirements
        echo json_encode([
            'success' => true,
            'module' => 'RCS Standalone Module',
            'version' => '1.0.0',
            'external_requirements' => [
                'google_gateway' => [
                    'portal_url' => 'https://messages.google.com/disable-chat',
                    'recaptcha_required' => true,
                    'recaptcha_site_key' => Config::GOOGLE_RECAPTCHA_SITE_KEY,
                    'description' => 'Google protects the RCS Deactivation Gateway with reCAPTCHA Enterprise. Automated headless execution requires an external CAPTCHA solver API or client-side browser token passing.'
                ],
                'cellular_fallback' => [
                    'required' => true,
                    'description' => 'Target device must be able to receive cellular GSM SMS containing the 6-digit verification code.'
                ]
            ],
            'providers_available' => [
                'mock' => 'Sandbox Simulator (zero external dependency, instant verification testing)',
                'google' => 'Live Google Messages Deactivation Gateway (messages.google.com)'
            ]
        ], JSON_PRETTY_PRINT);
        exit;

    default:
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Invalid action. Supported actions: request_code, verify_code, status, history, normalize, prerequisites.'
        ]);
        exit;
}
