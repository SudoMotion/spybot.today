<?php
header("Content-Type: application/json");
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/session_check.php";
require_once __DIR__ . "/child_auth_helper.php";

$auth = getAuthRoleAndContext($conn);
$isActive = ($auth['role'] === 'superadmin' || $auth['role'] === 'subadmin');

echo json_encode([
    "active" => $isActive,
    "role"   => $auth['role']
]);
exit;
