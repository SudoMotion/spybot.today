<?php
session_start();
require_once 'include/db.php';

$token = session_id();

if (!empty($token)) {
    $stmt = $conn->prepare("UPDATE sessions SET active=0 WHERE token=?");
    $stmt->bind_param("s", $token);
    $stmt->execute();
    $stmt->close();
}

$_SESSION = [];

if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}

session_destroy();
setcookie("child_auth", "", time() - 3600, "/");
header("Location: /");
exit;
