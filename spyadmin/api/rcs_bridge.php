<?php
header('Content-Type: application/json');

require_once __DIR__ . '/../include/session_check.php';
require_once __DIR__ . '/../include/db.php';
require_once __DIR__ . '/../include/child_auth_helper.php';

$auth = getAuthRoleAndContext($conn);
if ($auth['role'] === 'guest') {
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$deviceId = trim($_GET['device_id'] ?? $_POST['device_id'] ?? '');

if (empty($deviceId)) {
    echo json_encode(['status' => 'error', 'message' => 'Missing device_id']);
    exit;
}

function callRcsWorker($endpoint, $method = 'GET', $data = []) {
    $url = 'http://127.0.0.1:3055' . $endpoint;
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);

    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    }

    $response = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);

    if ($err) {
        return ['status' => 'error', 'message' => 'Worker unavailable: ' . $err];
    }

    $decoded = json_decode($response, true);
    if (!is_array($decoded)) {
        return ['status' => 'error', 'message' => 'Invalid worker response', 'raw' => $response];
    }

    return $decoded;
}

switch ($action) {
    case 'start':
        $phone = trim($_POST['phone_number'] ?? '');
        if (empty($phone)) {
            echo json_encode(['status' => 'error', 'message' => 'Phone number required']);
            exit;
        }

        // Also update db listening state
        $stmt = $conn->prepare("UPDATE `app-command` SET `rcs_auto_disable`=1, `rcs_phone_number`=? WHERE `device-id`=?");
        if ($stmt) {
            $stmt->bind_param("ss", $phone, $deviceId);
            $stmt->execute();
            $stmt->close();
        }

        $res = callRcsWorker('/start', 'POST', ['deviceId' => $deviceId, 'phoneNumber' => $phone]);
        echo json_encode($res);
        break;

    case 'status':
        $res = callRcsWorker('/status?deviceId=' . urlencode($deviceId), 'GET');
        echo json_encode($res);
        break;

    case 'submit_otp':
        $code = trim($_POST['code'] ?? '');
        if (empty($code)) {
            echo json_encode(['status' => 'error', 'message' => 'Code required']);
            exit;
        }
        $res = callRcsWorker('/submit-otp', 'POST', ['deviceId' => $deviceId, 'code' => $code]);
        echo json_encode($res);
        break;

    case 'cancel':
        $res = callRcsWorker('/cancel', 'POST', ['deviceId' => $deviceId]);
        echo json_encode($res);
        break;

    default:
        echo json_encode(['status' => 'error', 'message' => 'Invalid action']);
        break;
}
