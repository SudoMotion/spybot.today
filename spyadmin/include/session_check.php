<?php
if (session_status() === PHP_SESSION_NONE) {
    $lifetime = 604800; // 7 days
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
               (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) ||
               (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') ||
               (isset($_SERVER['HTTP_CF_VISITOR']) && str_contains($_SERVER['HTTP_CF_VISITOR'], 'https')) ||
               (!empty($_SERVER['HTTP_HOST']) && !str_starts_with($_SERVER['HTTP_HOST'], 'localhost') && !str_starts_with($_SERVER['HTTP_HOST'], '127.0.0.1'));
    @session_set_cookie_params([
        'lifetime' => $lifetime,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    session_start();
    // Release session file lock immediately so parallel page loads and AJAX requests are never blocked
    session_write_close();
}
require_once __DIR__ . '/db.php';

function validateSession($conn) {
    // 🔹 Automatic SuperAdmin access for local development / testing
    $isLocal = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'])
        || str_contains($_SERVER['HTTP_HOST'] ?? '', 'localhost');
    if ($isLocal) {
        return true;
    }

    $sessionId = $_COOKIE['PHPSESSID'] ?? session_id();
    if (!empty($sessionId)) {
        $stmt = $conn->prepare("SELECT * FROM sessions WHERE token=? AND active=1 LIMIT 1");
        if (!$stmt) return false;
        $stmt->bind_param("s", $sessionId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($row && strtotime($row['expires_at']) > time()) {
            return true;
        }
    }
    return false;
}

/**
 * Enforce admin session requirement on API / AJAX / backend endpoints (SuperAdmin or Sub-Admin)
 */
function requireAdminSession($conn) {
    $ctx = getAuthRoleAndContext($conn);
    if ($ctx['role'] === 'guest') {
        if (!headers_sent()) {
            http_response_code(401);
            header('Content-Type: application/json');
        }
        echo json_encode(['status' => 'error', 'message' => 'Unauthorized: Valid admin session required']);
        exit;
    }
    return $ctx;
}

/**
 * Resolves current user role: 'superadmin', 'subadmin', or 'guest'.
 * Seamlessly authenticates SuperAdmins via 2FA session and SubAdmins via token / cookie.
 */
function getAuthRoleAndContext($conn) {
    static $resolved = null;
    if ($resolved !== null) return $resolved;

    require_once __DIR__ . '/child_auth_helper.php';

    // 0. If explicit player token passed in URL (?t=), always resolve via player token FIRST!
    // This ensures device locking is strictly bound to the 1st browser/device, even if SuperAdmin session exists.
    if (!empty($_GET['t']) && is_string($_GET['t'])) {
        $childContext = getChildAuthContext($conn);
        if ($childContext) {
            $resolved = [
                'role'                => 'subadmin',
                'is_superadmin'       => false,
                'name'                => $childContext['name'] ?? 'Sub-Admin',
                'permissions'         => $childContext['permissions'] ?? getDefaultChildPermissions(),
                'assigned_ids'        => $childContext['assigned_ids'] ?? [],
                'assigned_device_ids' => $childContext['assigned_device_ids'] ?? [],
                'token'               => $childContext['token'] ?? '',
                'id'                  => $childContext['id'] ?? 0
            ];
            return $resolved;
        }
    }

    // 1. Check SuperAdmin session
    if (validateSession($conn)) {
        $resolved = [
            'role'          => 'superadmin',
            'is_superadmin' => true,
            'name'          => 'SuperAdmin',
            'permissions'   => null,
            'assigned_ids'  => []
        ];
        return $resolved;
    }

    // 2. Check Sub-Admin Token session (cookie / header)
    $childContext = getChildAuthContext($conn);
    if ($childContext) {
        $resolved = [
            'role'                => 'subadmin',
            'is_superadmin'       => false,
            'name'                => $childContext['name'] ?? 'Sub-Admin',
            'permissions'         => $childContext['permissions'] ?? getDefaultChildPermissions(),
            'assigned_ids'        => $childContext['assigned_ids'] ?? [],
            'assigned_device_ids' => $childContext['assigned_device_ids'] ?? [],
            'token'               => $childContext['token'] ?? '',
            'id'                  => $childContext['id'] ?? 0
        ];
        return $resolved;
    }

    $resolved = [
        'role'          => 'guest',
        'is_superadmin' => false,
        'name'          => 'Guest',
        'permissions'   => null,
        'assigned_ids'  => []
    ];
    return $resolved;
}

/**
 * Enforce strict SuperAdmin session (denies Sub-Admins and guests)
 */
function requireSuperAdminSession($conn) {
    $ctx = getAuthRoleAndContext($conn);
    if (empty($ctx['is_superadmin'])) {
        if (!empty($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json')) {
            if (!headers_sent()) {
                http_response_code(403);
                header('Content-Type: application/json');
            }
            echo json_encode(['status' => 'error', 'message' => 'Access Denied: SuperAdmin privileges required.']);
            exit;
        }
        header("Location: /");
        exit;
    }
    return $ctx;
}