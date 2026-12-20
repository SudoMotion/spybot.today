<?php
header('Content-Type: application/json');
require_once __DIR__ . "/db.php";
require_once __DIR__ . '/session_check.php';
requireAdminSession($conn);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(["status" => "error", "message" => "Invalid request"]);
    exit;
}

$devices = $_POST['devices'] ?? '';
$hours   = intval($_POST['hours'] ?? 0);

if (empty($devices) || $hours <= 0) {
    echo json_encode(["status" => "error", "message" => "Missing fields"]);
    exit;
}

// Clean device list
$devices = str_replace(' ', '', $devices);

// Generate secure token
$token = bin2hex(random_bytes(32));
$expiry = date("Y-m-d H:i:s", time() + ($hours * 3600));
$issued = date("Y-m-d H:i:s");

// Insert into DB
$stmt = $conn->prepare("
    INSERT INTO auth_tokens (token, assigned_devices, expiry, issued_at)
    VALUES (?, ?, ?, ?)
");
$stmt->bind_param("ssss", $token, $devices, $expiry, $issued);
$stmt->execute();

if ($stmt->affected_rows > 0) {
    echo json_encode([
        "status" => "success",
        "token" => $token,
        "login_url" => "https://child.spybot.world/?t=".$token,
        "expiry" => $expiry
    ]);
} else {
    echo json_encode(["status" => "error", "message" => "Failed to generate token"]);
}
?>
