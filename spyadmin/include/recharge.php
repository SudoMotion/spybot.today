<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/session_check.php';
require_once __DIR__ . '/env_helper.php';

requireAdminSession($conn);

header("Content-Type: application/json");

$apikey = getEnvVar('RECHARGE_API_KEY');
if (empty($apikey)) {
    echo json_encode(["status" => "error", "message" => "Recharge API key not configured on server"]);
    exit;
}

// Validate POST
if (!isset($_POST['mobile'], $_POST['operator'], $_POST['amount'])) {
    echo json_encode([
        "status" => "error",
        "message" => "Missing parameters"
    ]);
    exit;
}

$mobile   = $_POST['mobile'];
$operator = $_POST['operator']; 
$amount   = $_POST['amount'];

$pssid = $_COOKIE['PHPSESSID'];

$url = "https://core.thenextgenapi.co.in/api/RechargeWebService/v1/reacharge-api?"
     . "apikey={$apikey}&mobile={$mobile}&amount={$amount}&operator={$operator}";

// CURL request
$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 30);

$response = curl_exec($ch);
curl_close($ch);

/************* SIMPLE LOG **************/
$stmt = $conn->prepare("
    INSERT INTO recharge_logs (user_id, mobile, amount)
    VALUES (?, ?, ?)
");
$stmt->bind_param("ssd", $pssid, $mobile, $amount);
$stmt->execute();
/****************************************/

echo $response;
