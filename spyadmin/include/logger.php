<?php
function addLog($conn, $type, $message) {
    $ip      = $_SERVER['REMOTE_ADDR'] ?? null;
    $agent   = $_SERVER['HTTP_USER_AGENT'] ?? null;
    $token   = $_COOKIE['PHPSESSID'] ?? null;

    $stmt = $conn->prepare("
        INSERT INTO logs (log_type, message, ip, agent, session_token)
        VALUES (?,?,?,?,?)
    ");
    $stmt->bind_param("sssss", $type, $message, $ip, $agent, $token);
    $stmt->execute();
}
