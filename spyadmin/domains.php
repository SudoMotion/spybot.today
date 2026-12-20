<?php
// Forwarding wrapper for merged Landing Control (Tab: Domains)
require_once __DIR__ . '/include/db.php';
require_once __DIR__ . '/include/session_check.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' || isset($_GET['action'])) {
    require __DIR__ . '/landing_pages.php';
    exit;
}

header("Location: /spyadmin/landing_pages?tab=domains");
exit;
