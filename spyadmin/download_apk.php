<?php
require_once __DIR__ . '/include/db.php';
require_once __DIR__ . '/include/child_auth_helper.php';
require_once __DIR__ . '/include/session_check.php';

$isSuperAdmin = false;
$playerId = null;
$playerName = '';

// Check Child Auth (Player login)
$childContext = getChildAuthContext($conn);
if ($childContext) {
    $playerId = (int)$childContext['id'];
    $playerName = $childContext['name'] ?? ('Player ' . $playerId);
} else {
    // Check Super Admin session
    requireAdminSession($conn);
    $isSuperAdmin = true;
    if (!empty($_GET['player_id'])) {
        $pId = (int)$_GET['player_id'];
        $stmt = $conn->prepare("SELECT id, name FROM auth_tokens WHERE id = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("i", $pId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row) {
                $playerId = (int)$row['id'];
                $playerName = $row['name'];
            }
        }
    }
}

// Redirect to /app dispatcher with player_id query
$query = '';
if (!empty($playerId)) {
    $query = '?player_id=' . urlencode((string)$playerId);
}

header('Location: /app' . $query);
exit;
