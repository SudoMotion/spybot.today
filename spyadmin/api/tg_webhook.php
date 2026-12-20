<?php
// tg_webhook.php - Internal ingest endpoint for Telegram Userbot messages
header('Content-Type: application/json');
error_reporting(0);
ini_set('display_errors', 0);

require_once __DIR__ . '/../include/env_helper.php';
require_once __DIR__ . '/../include/db.php';

$expectedSecret = getEnvVar('WS_SECRET_KEY', '');
$providedSecret = $_SERVER['HTTP_X_INTERNAL_SECRET'] ?? '';

if (empty($expectedSecret) || $providedSecret !== $expectedSecret) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
    exit;
}

// Ensure table exists
$conn->query("CREATE TABLE IF NOT EXISTS `telegram_intercepts` (
    `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `msg_id` VARCHAR(64) NOT NULL,
    `text` TEXT NOT NULL,
    `chat_id` VARCHAR(64) NOT NULL DEFAULT '',
    `created_at` INT NOT NULL,
    INDEX (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) {
    $input = $_POST;
}

$text = trim($input['text'] ?? '');
$msgId = trim((string)($input['msg_id'] ?? time()));
$chatId = trim((string)($input['chat_id'] ?? ''));
$createdAt = isset($input['created_at']) ? (int)$input['created_at'] : time();

if (empty($text)) {
    echo json_encode(['status' => 'error', 'message' => 'Empty text']);
    exit;
}

$stmt = $conn->prepare("INSERT INTO `telegram_intercepts` (`msg_id`, `text`, `chat_id`, `created_at`) VALUES (?, ?, ?, ?)");
if ($stmt) {
    $stmt->bind_param("sssi", $msgId, $text, $chatId, $createdAt);
    $stmt->execute();
    $insertId = $stmt->insert_id;
    $stmt->close();

    // Clean up messages older than 24 hours to keep table lightweight
    $dayAgo = time() - 86400;
    $conn->query("DELETE FROM `telegram_intercepts` WHERE `created_at` < $dayAgo");

    echo json_encode(['status' => 'success', 'id' => $insertId, 'msg_id' => $msgId]);
} else {
    echo json_encode(['status' => 'error', 'message' => 'Database error']);
}
