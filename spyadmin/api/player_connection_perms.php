<?php
/**
 * SuperAdmin API: Manage Per-Connection Button Permissions for Players
 */
require_once __DIR__ . '/../include/db.php';
require_once __DIR__ . '/../include/session_check.php';
require_once __DIR__ . '/../include/child_auth_helper.php';

header('Content-Type: application/json');

$auth = getAuthRoleAndContext($conn);
if (empty($auth['is_superadmin'])) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'SuperAdmin privileges required.']);
    exit;
}

ensureAuthTokensSchema($conn);

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $tokenId = intval($_GET['token_id'] ?? 0);
    $deviceId = trim($_GET['device_id'] ?? '');

    if ($tokenId <= 0 || empty($deviceId)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Missing token_id or device_id parameter.']);
        exit;
    }

    // Fetch player name and global permissions
    $stmt = $conn->prepare("SELECT id, name, permissions FROM `auth_tokens` WHERE id = ? LIMIT 1");
    if (!$stmt) {
        echo json_encode(['status' => 'error', 'message' => 'Database error.']);
        exit;
    }
    $stmt->bind_param("i", $tokenId);
    $stmt->execute();
    $tokenRow = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$tokenRow) {
        http_response_code(404);
        echo json_encode(['status' => 'error', 'message' => 'Player not found.']);
        exit;
    }

    $playerGlobalPerms = parseChildPermissions($tokenRow['permissions'] ?? null);
    $effectivePerms = getEffectivePlayerDevicePermissions($conn, $tokenId, $deviceId, $playerGlobalPerms);

    echo json_encode([
        'status' => 'success',
        'token_id' => $tokenId,
        'player_name' => $tokenRow['name'] ?: ('Player #' . $tokenId),
        'device_id' => $deviceId,
        'permissions' => $effectivePerms,
        'definitions' => getConnectionPermissionDefinitions()
    ]);
    exit;
}

if ($method === 'POST') {
    // Parse input (supports JSON or form-encoded)
    $input = [];
    $rawBody = file_get_contents('php://input');
    if (!empty($rawBody)) {
        $json = json_decode($rawBody, true);
        if (is_array($json)) {
            $input = $json;
        }
    }
    if (empty($input)) {
        $input = $_POST;
    }

    $tokenId = intval($input['token_id'] ?? 0);
    $deviceId = trim($input['device_id'] ?? '');
    $perms = $input['permissions'] ?? [];

    if (is_string($perms)) {
        $perms = json_decode($perms, true) ?: [];
    }

    if ($tokenId <= 0 || empty($deviceId)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Missing token_id or device_id.']);
        exit;
    }

    $saved = setPlayerDevicePermissions($conn, $tokenId, $deviceId, $perms);
    if ($saved) {
        $updatedPerms = getEffectivePlayerDevicePermissions($conn, $tokenId, $deviceId);
        require_once __DIR__ . '/../include/ws_helper.php';
        broadcastWsEvent('player_perms_updated', $deviceId, [
            'token_id' => $tokenId,
            'device_id' => $deviceId,
            'permissions' => $updatedPerms
        ]);
        echo json_encode([
            'status' => 'success',
            'message' => 'Button permissions for this connection updated successfully.',
            'permissions' => $updatedPerms
        ]);
    } else {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Failed to save permissions: ' . $conn->error]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['status' => 'error', 'message' => 'Method not allowed.']);
exit;
