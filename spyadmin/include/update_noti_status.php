<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/session_check.php';
requireAdminSession($conn);

header('Content-Type: application/json');

$id = intval($_POST['id'] ?? 0);

if ($id > 0) {
    $stmt = $conn->prepare("UPDATE notifications SET noti_status = 1 WHERE id = ?");
    $stmt->bind_param('i', $id);
    $ok = $stmt->execute();
    $stmt->close();
    echo json_encode(['success' => $ok]);
} else {
    echo json_encode(['success' => false]);
}
?>
