<?php
require_once __DIR__ . '/include/db.php';
require_once __DIR__ . '/include/session_check.php';
require_once __DIR__ . '/include/googleauth.php';

// 1. Session verification
if (!validateSession($conn)) {
    header("Location: /");
    exit;
}

date_default_timezone_set('Asia/Kolkata');

// 2. Google Authenticator 2FA Protection (Protected Route)
$g = new PHPGangsta_GoogleAuthenticator();
$secret = getEnvVar('GA_SECRET');

$hasProtectedAccess = (!empty($_SESSION['protected_access']) && $_SESSION['protected_access'] === true);
$error2FA = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['verify_2fa_code'])) {
    $code = trim($_POST['access_code'] ?? '');
    $valid = (!empty($secret) && $g->verifyCode($secret, $code, 2));

    if ($valid) {
        $_SESSION['protected_access'] = true;
        $hasProtectedAccess = true;
    } else {
        $error2FA = "Invalid 2FA code! Please try again.";
    }
}

// Auto-create table: landing_configs
$conn->query("CREATE TABLE IF NOT EXISTS `landing_configs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `project_key` varchar(50) NOT NULL,
  `project_name` varchar(100) NOT NULL,
  `landing_url` varchar(255) NOT NULL DEFAULT '',
  `telegram_url` varchar(255) NOT NULL,
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `disabled_message` varchar(255) NOT NULL DEFAULT 'Registration is currently paused. Please check back later!',
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_project_key` (`project_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// Migrate column if table existed without landing_url or player_id
$conn->query("ALTER TABLE `landing_configs` ADD COLUMN `landing_url` varchar(255) NOT NULL DEFAULT '' AFTER `project_name`");
$chkP1 = $conn->query("SHOW COLUMNS FROM `landing_configs` LIKE 'player_id'");
if ($chkP1 && $chkP1->num_rows == 0) {
    $conn->query("ALTER TABLE `landing_configs` ADD COLUMN `player_id` INT DEFAULT NULL AFTER `project_name`");
    $conn->query("ALTER TABLE `landing_configs` ADD INDEX `idx_lc_player` (`player_id`)");
}

// Auto-create table: landing_domains
$conn->query("CREATE TABLE IF NOT EXISTS `landing_domains` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `domain_name` varchar(255) NOT NULL,
  `player_id` int(11) DEFAULT NULL,
  `status` tinyint(1) NOT NULL DEFAULT 1,
  `redirect_url` varchar(500) NOT NULL DEFAULT 'https://google.com',
  `apk_source` varchar(255) NOT NULL DEFAULT 'latest',
  `total_views` int(11) NOT NULL DEFAULT 0,
  `total_downloads` int(11) NOT NULL DEFAULT 0,
  `note` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_domain_name` (`domain_name`),
  KEY `idx_ld_player` (`player_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$chkP2 = $conn->query("SHOW COLUMNS FROM `landing_domains` LIKE 'player_id'");
if ($chkP2 && $chkP2->num_rows == 0) {
    $conn->query("ALTER TABLE `landing_domains` ADD COLUMN `player_id` INT DEFAULT NULL AFTER `apk_source`");
    $conn->query("ALTER TABLE `landing_domains` ADD INDEX `idx_ld_player` (`player_id`)");
}

// Helper to clean domain input
function cleanDomainInput($d) {
    $d = trim(strtolower($d));
    $d = preg_replace('#^https?://#', '', $d);
    $d = preg_replace('#/.*$#', '', $d);
    $d = preg_replace('#:[0-9]+$#', '', $d);
    $d = preg_replace('#^www\.#', '', $d);
    return $d;
}

// 🔹 Handle Domain AJAX Actions (when authenticated or if session exists)
if (($_SERVER['REQUEST_METHOD'] === 'POST' || isset($_GET['action'])) && !isset($_POST['verify_2fa_code'])) {
    $action = $_POST['action'] ?? $_GET['action'] ?? '';

    // 1. Toggle Domain Status (AJAX)
    if ($action === 'toggle_domain_status' || ($action === 'toggle_status' && isset($_POST['id']))) {
        header('Content-Type: application/json');
        $id = (int)($_POST['id'] ?? 0);
        $status = (int)($_POST['status'] ?? 0);

        $stmt = $conn->prepare("UPDATE landing_domains SET status = ? WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param("ii", $status, $id);
            $stmt->execute();
            $stmt->close();
            echo json_encode(['status' => 'success', 'new_status' => $status]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Database error']);
        }
        exit;
    }

    // 2. Add New Domain
    if ($action === 'add_domain') {
        header('Content-Type: application/json');
        $rawDomain = $_POST['domain_name'] ?? '';
        $domainName = cleanDomainInput($rawDomain);
        $redirectUrl = trim($_POST['redirect_url'] ?? 'https://google.com');
        $status = isset($_POST['status']) ? (int)$_POST['status'] : 1;
        $note = trim($_POST['note'] ?? '');
        $playerId = !empty($_POST['player_id']) ? (int)$_POST['player_id'] : null;

        if (empty($domainName)) {
            echo json_encode(['status' => 'error', 'message' => 'Domain name is required']);
            exit;
        }

        if (empty($redirectUrl)) {
            $redirectUrl = 'https://google.com';
        }

        $stmt = $conn->prepare("INSERT INTO landing_domains (domain_name, status, redirect_url, apk_source, note, player_id) VALUES (?, ?, ?, 'latest', ?, ?)");
        if ($stmt) {
            $stmt->bind_param("sissi", $domainName, $status, $redirectUrl, $note, $playerId);
            if ($stmt->execute()) {
                $newId = $stmt->insert_id;
                echo json_encode([
                    'status' => 'success',
                    'message' => "Domain $domainName added successfully!",
                    'domain' => [
                        'id' => $newId,
                        'domain_name' => $domainName,
                        'player_id' => $playerId,
                        'status' => $status,
                        'redirect_url' => $redirectUrl,
                        'note' => $note,
                        'total_views' => 0,
                        'total_downloads' => 0
                    ]
                ]);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'Domain already exists or DB error']);
            }
            $stmt->close();
        }
        exit;
    }

    // 3. Update Existing Domain
    if ($action === 'update_domain') {
        header('Content-Type: application/json');
        $id = (int)($_POST['id'] ?? 0);
        $domainName = cleanDomainInput($_POST['domain_name'] ?? '');
        $redirectUrl = trim($_POST['redirect_url'] ?? 'https://google.com');
        $status = (int)($_POST['status'] ?? 1);
        $apkSource = trim($_POST['apk_source'] ?? 'latest');
        $note = trim($_POST['note'] ?? '');
        $playerId = isset($_POST['player_id']) && $_POST['player_id'] !== '' ? (int)$_POST['player_id'] : null;

        if ($id <= 0 || empty($domainName)) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid domain ID or name']);
            exit;
        }

        $stmt = $conn->prepare("UPDATE landing_domains SET domain_name = ?, redirect_url = ?, status = ?, apk_source = ?, note = ?, player_id = ? WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param("ssissii", $domainName, $redirectUrl, $status, $apkSource, $note, $playerId, $id);
            $stmt->execute();
            $stmt->close();
            echo json_encode(['status' => 'success', 'message' => 'Domain updated successfully!', 'domain_name' => $domainName, 'player_id' => $playerId]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Update failed']);
        }
        exit;
    }

    // 4. Delete Domain (Mandatory 6-digit Google Authenticator verification)
    if ($action === 'delete_domain') {
        header('Content-Type: application/json');
        $id = (int)($_POST['id'] ?? 0);
        $code = trim($_POST['code'] ?? '');

        if ($id <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid domain ID']);
            exit;
        }

        if (empty($code) || !preg_match('/^\d{6}$/', $code)) {
            echo json_encode(['status' => 'error', 'message' => '6-digit Google Authenticator code is mandatory']);
            exit;
        }

        if (empty($secret) || !$g->verifyCode($secret, $code, 2)) {
            echo json_encode(['status' => 'error', 'message' => 'Invalid Google Authenticator code']);
            exit;
        }

        $stmt = $conn->prepare("DELETE FROM landing_domains WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->close();
            echo json_encode(['status' => 'success', 'message' => 'Domain removed successfully!']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Delete failed']);
        }
        exit;
    }

    // 4.5 Add New Landing Project
    if ($action === 'add_project') {
        header('Content-Type: application/json');
        $projectName = trim($_POST['project_name'] ?? '');
        $projectKey = trim($_POST['project_key'] ?? '');
        $newUrl = trim($_POST['telegram_url'] ?? '');
        $newLandingUrl = trim($_POST['landing_url'] ?? '');
        $newMsg = trim($_POST['disabled_message'] ?? 'Registration is currently paused. Please check back later!');
        $status = isset($_POST['is_enabled']) ? (int)$_POST['is_enabled'] : 1;
        $playerId = !empty($_POST['player_id']) ? (int)$_POST['player_id'] : null;

        if (empty($projectName) || empty($newUrl)) {
            echo json_encode(['status' => 'error', 'message' => 'Project Name and Destination / Telegram URL are required']);
            exit;
        }

        if (empty($projectKey)) {
            $projectKey = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', trim($projectName)));
            $projectKey = trim($projectKey, '-');
        }

        if (empty($projectKey)) {
            $projectKey = 'landing-' . time();
        }

        $check = $conn->prepare("SELECT id FROM landing_configs WHERE project_key = ?");
        if ($check) {
            $check->bind_param("s", $projectKey);
            $check->execute();
            $cRes = $check->get_result();
            if ($cRes && $cRes->num_rows > 0) {
                echo json_encode(['status' => 'error', 'message' => 'Project Key already exists. Please choose a different key.']);
                $check->close();
                exit;
            }
            $check->close();
        }

        $stmt = $conn->prepare("INSERT INTO landing_configs (project_key, project_name, player_id, landing_url, telegram_url, is_enabled, disabled_message) VALUES (?, ?, ?, ?, ?, ?, ?)");
        if ($stmt) {
            $stmt->bind_param("ssissis", $projectKey, $projectName, $playerId, $newLandingUrl, $newUrl, $status, $newMsg);
            if ($stmt->execute()) {
                echo json_encode([
                    'status' => 'success',
                    'message' => 'Landing Project created successfully',
                    'project_key' => $projectKey,
                    'project_name' => $projectName,
                    'player_id' => $playerId
                ]);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'Database error: ' . $stmt->error]);
            }
            $stmt->close();
        }
        exit;
    }

    // 5. Delete Landing Project
    if ($action === 'delete_project') {
        header('Content-Type: application/json');
        $projectKey = trim($_POST['project_key'] ?? '');
        if (empty($projectKey)) {
            echo json_encode(['status' => 'error', 'message' => 'Project key is required']);
            exit;
        }
        $stmt = $conn->prepare("DELETE FROM landing_configs WHERE project_key = ?");
        if ($stmt) {
            $stmt->bind_param("s", $projectKey);
            $stmt->execute();
            $stmt->close();
            echo json_encode(['status' => 'success', 'message' => 'Landing page removed successfully!']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Delete failed']);
        }
        exit;
    }

    // 6. Live Stats Fetch for Domains
    if ($action === 'get_live_stats') {
        header('Content-Type: application/json');
        $res = $conn->query("SELECT id, status, total_views, total_downloads FROM landing_domains");
        $items = [];
        $totalV = 0; $totalD = 0; $totalDom = 0; $activeDom = 0;
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $totalDom++;
                if ((int)$r['status'] === 1) $activeDom++;
                $totalV += (int)$r['total_views'];
                $totalD += (int)$r['total_downloads'];
                $items[] = [
                    'id' => (int)$r['id'],
                    'status' => (int)$r['status'],
                    'views' => (int)$r['total_views'],
                    'downloads' => (int)$r['total_downloads']
                ];
            }
        }
        echo json_encode([
            'status' => 'success',
            'totalDomains' => $totalDom,
            'activeDomains' => $activeDom,
            'totalViews' => $totalV,
            'totalDownloads' => $totalD,
            'items' => $items
        ]);
        exit;
    }
}

// Seed default project configurations if missing
$defaults = [
    [
        'key' => 'book-publishers',
        'name' => 'Book Publishers',
        'landing_url' => '',
        'url' => 'https://t.me/+TjfdCearLqdiZDhl',
        'msg' => 'Applications are currently paused. Please check back later!'
    ],
    [
        'key' => 'jobdm',
        'name' => 'JobDM',
        'landing_url' => '',
        'url' => 'https://t.me/+52wM6f2lknpmMWE1',
        'msg' => 'Registration is currently paused. Please check back later!'
    ]
];

foreach ($defaults as $d) {
    $check = $conn->prepare("SELECT id, landing_url FROM landing_configs WHERE project_key = ?");
    if ($check) {
        $check->bind_param("s", $d['key']);
        $check->execute();
        $res = $check->get_result();
        if ($res && $row = $res->fetch_assoc()) {
            if (empty($row['landing_url']) && !empty($d['landing_url'])) {
                $up = $conn->prepare("UPDATE landing_configs SET landing_url = ? WHERE id = ?");
                if ($up) {
                    $up->bind_param("si", $d['landing_url'], $row['id']);
                    $up->execute();
                    $up->close();
                }
            }
        } elseif ($res && $res->num_rows === 0) {
            $ins = $conn->prepare("INSERT INTO landing_configs (project_key, project_name, landing_url, telegram_url, is_enabled, disabled_message) VALUES (?, ?, ?, ?, 1, ?)");
            if ($ins) {
                $ins->bind_param("sssss", $d['key'], $d['name'], $d['landing_url'], $d['url'], $d['msg']);
                $ins->execute();
                $ins->close();
            }
        }
        $check->close();
    }
}

// Auto-seed default landing domains (vibematch.fans and vibematch.link)
$defaultDomains = [
    [
        'domain_name' => 'vibematch.fans',
        'status' => 1,
        'redirect_url' => 'https://google.com',
        'apk_source' => 'latest',
        'note' => 'VibeMatch Primary Domain'
    ],
    [
        'domain_name' => 'vibematch.link',
        'status' => 1,
        'redirect_url' => 'https://google.com',
        'apk_source' => 'latest',
        'note' => 'VibeMatch Mirror Domain'
    ]
];

foreach ($defaultDomains as $dd) {
    $cDom = $conn->prepare("SELECT id FROM landing_domains WHERE domain_name = ?");
    if ($cDom) {
        $cDom->bind_param("s", $dd['domain_name']);
        $cDom->execute();
        $rDom = $cDom->get_result();
        if ($rDom && $rDom->num_rows === 0) {
            $insDom = $conn->prepare("INSERT INTO landing_domains (domain_name, status, redirect_url, apk_source, note) VALUES (?, ?, ?, ?, ?)");
            if ($insDom) {
                $insDom->bind_param("sisss", $dd['domain_name'], $dd['status'], $dd['redirect_url'], $dd['apk_source'], $dd['note']);
                $insDom->execute();
                $insDom->close();
            }
        }
        $cDom->close();
    }
}

// Fetch all players for assignment dropdowns and tag display
$allPlayers = [];
$playerMap = [];
$pRes = $conn->query("SELECT id, name, token, is_active FROM auth_tokens ORDER BY name ASC");
if ($pRes) {
    while ($pr = $pRes->fetch_assoc()) {
        $allPlayers[] = $pr;
        $playerMap[(int)$pr['id']] = $pr['name'];
    }
}

$playerFilter = $_GET['player'] ?? 'All';

// Fetch all landing configs (Projects)
$configs = [];
$totalProjects = 0;
$activeProjects = 0;

$cfgSql = "SELECT * FROM landing_configs WHERE 1=1";
if ($playerFilter !== 'All') {
    if ($playerFilter === 'superadmin' || $playerFilter === '0') {
        $cfgSql .= " AND (player_id IS NULL OR player_id = 0)";
    } elseif (is_numeric($playerFilter)) {
        $cfgSql .= " AND player_id = " . (int)$playerFilter;
    }
}
$cfgSql .= " ORDER BY id ASC";

$resConfigs = $conn->query($cfgSql);
if ($resConfigs) {
    while ($r = $resConfigs->fetch_assoc()) {
        $configs[] = $r;
        $totalProjects++;
        if ((int)$r['is_enabled'] === 1) {
            $activeProjects++;
        }
    }
}

// Fetch all landing domains
$domSql = "SELECT * FROM landing_domains WHERE 1=1";
if ($playerFilter !== 'All') {
    if ($playerFilter === 'superadmin' || $playerFilter === '0') {
        $domSql .= " AND (player_id IS NULL OR player_id = 0)";
    } elseif (is_numeric($playerFilter)) {
        $domSql .= " AND player_id = " . (int)$playerFilter;
    }
}
$domSql .= " ORDER BY id DESC";

$domainsRes = $conn->query($domSql);
$domains = [];
$totalDomains = 0;
$activeDomains = 0;
$totalViews = 0;
$totalDownloads = 0;

if ($domainsRes) {
    while ($r = $domainsRes->fetch_assoc()) {
        $domains[] = $r;
        $totalDomains++;
        if ((int)$r['status'] === 1) $activeDomains++;
        $totalViews += (int)$r['total_views'];
        $totalDownloads += (int)$r['total_downloads'];
    }
}

// Determine active tab
$activeTab = ($_GET['tab'] ?? '') === 'domains' ? 'domains' : 'pages';
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark" data-layout-mode="detached" data-menu-color="dark">

<head>
    <?php
    $title = "Landing Control - Protected";
    include "partials/title-meta.php";
    include "partials/head-css.php";
    ?>
    <style>
        .card, .modal-content, .stat-card, .swal2-popup {
            box-shadow: none !important;
        }
        .stat-card {
            background: #141c2c;
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 14px;
            padding: 20px;
            transition: transform 0.2s ease;
        }
        .stat-card:hover {
            transform: translateY(-2px);
        }
        .table-custom {
            --bs-table-bg: transparent;
            --bs-table-color: #e2e8f0;
            vertical-align: middle;
        }
        .table-custom thead th {
            background: rgba(255, 255, 255, 0.03);
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
            color: #94a3b8;
            font-size: 0.78rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            padding: 14px 16px;
        }
        .table-custom tbody td {
            border-bottom: 1px solid rgba(255, 255, 255, 0.05);
            padding: 16px 16px;
            font-size: 0.9rem;
        }
        .table-custom tbody tr:hover {
            background: rgba(255, 255, 255, 0.02);
        }
        .form-switch .form-check-input {
            width: 2.75rem;
            height: 1.4rem;
            cursor: pointer;
        }
        .form-switch .form-check-input:checked {
            background-color: #10b981;
            border-color: #10b981;
        }
        .pulse-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 0.76rem;
            font-weight: 600;
        }
        .pulse-badge.active {
            background: rgba(16, 185, 129, 0.15);
            color: #10b981;
            border: 1px solid rgba(16, 185, 129, 0.3);
        }
        .pulse-badge.disabled {
            background: rgba(239, 68, 68, 0.15);
            color: #ef4444;
            border: 1px solid rgba(239, 68, 68, 0.3);
        }
        .pulse-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
        }
        .pulse-badge.active .pulse-dot {
            background-color: #10b981;
            box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7);
            animation: pulse-green 1.8s infinite;
        }
        .pulse-badge.disabled .pulse-dot {
            background-color: #ef4444;
        }
        @keyframes pulse-green {
            0% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7); }
            70% { box-shadow: 0 0 0 6px rgba(16, 185, 129, 0); }
            100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
        }
        .url-box {
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 8px;
            padding: 6px 10px;
            font-family: monospace;
            font-size: 0.82rem;
            color: #38bdf8;
            max-width: 220px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            display: inline-block;
        }
        .landing-link-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 12px;
            border-radius: 8px;
            background: rgba(56, 189, 248, 0.08);
            border: 1px solid rgba(56, 189, 248, 0.2);
            color: #38bdf8;
            text-decoration: none;
            font-size: 0.82rem;
            max-width: 230px;
            transition: all 0.15s ease;
        }
        .landing-link-pill:hover {
            background: rgba(56, 189, 248, 0.15);
            border-color: rgba(56, 189, 248, 0.4);
            color: #7dd3fc;
        }
        .login-card-2fa {
            max-width: 420px;
            margin: 6vh auto;
            padding: 2.5rem;
            border-radius: 1.25rem;
            background: rgba(255, 255, 255, 0.06);
            backdrop-filter: blur(14px);
            border: 1px solid rgba(255, 255, 255, 0.12);
            color: #fff;
        }
        .nav-pills-custom .nav-link {
            border-radius: 10px;
            font-weight: 600;
            padding: 10px 20px;
            color: #94a3b8;
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid rgba(255, 255, 255, 0.08);
            transition: all 0.2s ease;
        }
        .nav-pills-custom .nav-link.active {
            background: linear-gradient(135deg, #0284c7, #38bdf8);
            color: #ffffff;
            border-color: transparent;
            box-shadow: 0 4px 14px rgba(56, 189, 248, 0.3);
        }
    </style>
</head>

<body>
<div class="wrapper">
    <?php include "partials/topbar.php"; ?>
    <?php include "partials/sidenav.php"; ?>

    <div class="page-content p-4">
        
        <?php if (!$hasProtectedAccess): ?>
            <!-- 🔐 Google Authenticator 2FA Verification Gate (Item 2) -->
            <div class="login-card-2fa shadow-lg text-center">
                <div class="rounded-circle d-inline-flex align-items-center justify-content-center mb-3" style="width:68px; height:68px; background: linear-gradient(135deg, #0284c7, #38bdf8); color:#fff; box-shadow: 0 4px 16px rgba(56, 189, 248, 0.35);">
                    <i class="ti ti-shield-lock" style="font-size: 32px;"></i>
                </div>
                <h3 class="fw-bold mb-1 text-white">Protected Route</h3>
                <p class="text-muted small mb-4">Enter your 6-digit Google Authenticator code to access Landing Control.</p>

                <?php if (!empty($error2FA)): ?>
                    <div class="alert alert-danger py-2 text-center rounded-3 mb-3">
                        <?= htmlspecialchars($error2FA) ?>
                    </div>
                <?php endif; ?>

                <form method="POST">
                    <input type="hidden" name="verify_2fa_code" value="1">
                    <div class="mb-4">
                        <input type="text" name="access_code" class="form-control form-control-lg text-center fw-bold" maxlength="6" pattern="\d{6}" placeholder="● ● ● ● ● ●" style="letter-spacing: 0.5rem; font-size: 1.6rem; height: 56px; background: rgba(255,255,255,0.08); border: 1px solid rgba(255,255,255,0.18); color:#fff;" required autofocus>
                    </div>
                    <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold" style="border-radius: 10px; font-size: 1.05rem;">
                        <i class="ti ti-lock-open me-2"></i> Unlock Landing Control
                    </button>
                </form>
            </div>

        <?php else: ?>
            <!-- ✅ Full Merged Landing Control (Item 1: Landing Page + Landing Domain merged) -->
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
                <div>
                    <h4 class="fw-bold mb-1 d-flex align-items-center gap-2 text-white">
                        <i class="ti ti-shield-check text-success" style="font-size: 1.8rem;"></i>
                        <span>LANDING CONTROL & DOMAINS</span>
                    </h4>
                    <p class="text-muted mb-0" style="font-size: 0.88rem;">
                        Unified protected dashboard for managing Landing Page projects, Telegram redirects, and multi-domain APK routing.
                    </p>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <span class="badge" style="background: rgba(16, 185, 129, 0.15); color: #10b981; border: 1px solid rgba(16, 185, 129, 0.3); font-size: 0.82rem; padding: 8px 12px;">
                        <i class="ti ti-shield-lock me-1"></i> 2FA Verified Protected Route
                    </span>
                </div>
            </div>

            <!-- 🔘 Navigation Tabs: Telegram Landing vs APK Download Domains -->
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
                <ul class="nav nav-pills nav-pills-custom gap-2 mb-0" id="landingTabs" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link <?= $activeTab === 'pages' ? 'active' : '' ?>" id="tab-pages-btn" data-bs-toggle="pill" data-bs-target="#tab-pages" type="button" role="tab">
                            <i class="ti ti-brand-telegram me-1"></i> Telegram Landing Pages
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link <?= $activeTab === 'domains' ? 'active' : '' ?>" id="tab-domains-btn" data-bs-toggle="pill" data-bs-target="#tab-domains" type="button" role="tab">
                            <i class="ti ti-world-www me-1"></i> APK Download Domains
                        </button>
                    </li>
                </ul>

                <!-- Player Filter Toolbar -->
                <div class="d-flex align-items-center gap-2 flex-wrap p-2 rounded-3" style="background: rgba(255, 255, 255, 0.03); border: 1px solid rgba(255, 255, 255, 0.08);">
                    <span class="text-muted small fw-bold text-uppercase"><i class="ti ti-filter me-1 text-primary"></i>PLAYER FILTER:</span>
                    <form method="GET" class="d-inline-flex m-0 align-items-center gap-2">
                        <input type="hidden" name="tab" value="<?= htmlspecialchars($activeTab) ?>">
                        <select name="player" class="form-select form-select-sm text-uppercase fw-semibold" style="width: auto; min-width: 200px;" onchange="this.form.submit()">
                            <option value="All" <?= $playerFilter === 'All' ? 'selected' : '' ?>>ALL PLAYERS</option>
                            <option value="superadmin" <?= ($playerFilter === 'superadmin' || $playerFilter === '0') ? 'selected' : '' ?>>SUPERADMIN / GLOBAL</option>
                            <?php foreach ($allPlayers as $pl): ?>
                                <option value="<?= $pl['id'] ?>" <?= (string)$playerFilter === (string)$pl['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars(strtoupper($pl['name'])) ?> (ID: <?= $pl['id'] ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ($playerFilter !== 'All'): ?>
                            <a href="landing_pages?tab=<?= urlencode($activeTab) ?>" class="btn btn-sm btn-outline-danger" title="Clear Filter">
                                <i class="ti ti-filter-off"></i>
                            </a>
                        <?php endif; ?>
                    </form>
                </div>
            </div>

            <div class="tab-content">
                <!-- ========================================== -->
                <!-- 🚀 TAB 1: LANDING PAGES (TELEGRAM CONTROL) -->
                <!-- ========================================== -->
                <div class="tab-pane fade <?= $activeTab === 'pages' ? 'show active' : '' ?>" id="tab-pages" role="tabpanel">
                    
                    <!-- Stats Row -->
                    <div class="row g-3 mb-4">
                        <div class="col-sm-6 col-xl-4">
                            <div class="stat-card d-flex align-items-center gap-3">
                                <div class="rounded-circle p-3 d-flex align-items-center justify-content-center" style="background: rgba(56, 189, 248, 0.12); width: 54px; height: 54px;">
                                    <i class="ti ti-apps" style="font-size: 26px; color: #38bdf8;"></i>
                                </div>
                                <div>
                                    <div class="text-muted" style="font-size: 0.78rem; font-weight: 600; text-transform: uppercase;">Total Projects</div>
                                    <h3 class="mb-0 fw-bold text-white"><?= number_format($totalProjects) ?></h3>
                                </div>
                            </div>
                        </div>
                        <div class="col-sm-6 col-xl-4">
                            <div class="stat-card d-flex align-items-center gap-3">
                                <div class="rounded-circle p-3 d-flex align-items-center justify-content-center" style="background: rgba(16, 185, 129, 0.12); width: 54px; height: 54px;">
                                    <i class="ti ti-circle-check" style="font-size: 26px; color: #10b981;"></i>
                                </div>
                                <div>
                                    <div class="text-muted" style="font-size: 0.78rem; font-weight: 600; text-transform: uppercase;">Active / Live</div>
                                    <h3 class="mb-0 fw-bold text-success" id="activeProjectsCounter"><?= number_format($activeProjects) ?></h3>
                                </div>
                            </div>
                        </div>
                        <div class="col-sm-6 col-xl-4">
                            <div class="stat-card d-flex align-items-center gap-3">
                                <div class="rounded-circle p-3 d-flex align-items-center justify-content-center" style="background: rgba(239, 68, 68, 0.12); width: 54px; height: 54px;">
                                    <i class="ti ti-circle-x" style="font-size: 26px; color: #ef4444;"></i>
                                </div>
                                <div>
                                    <div class="text-muted" style="font-size: 0.78rem; font-weight: 600; text-transform: uppercase;">Paused / Disabled</div>
                                    <h3 class="mb-0 fw-bold text-danger"><?= number_format($totalProjects - $activeProjects) ?></h3>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Projects Table -->
                    <div class="card border-0" style="background: #141c2c; border-radius: 16px; border: 1px solid rgba(255, 255, 255, 0.08) !important;">
                        <div class="card-header border-0 bg-transparent py-3 px-4 d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <div>
                                <h5 class="mb-1 fw-semibold text-white d-flex align-items-center gap-2">
                                    <i class="ti ti-brand-telegram text-info"></i>
                                    <span>Configured Telegram Landing Pages</span>
                                </h5>
                                <small class="text-muted">Manage landing domains, Telegram channels, and live traffic redirection.</small>
                            </div>
                            <button type="button" class="btn btn-primary d-flex align-items-center gap-1" data-bs-toggle="modal" data-bs-target="#addLandingModal">
                                <i class="ti ti-plus"></i> Add New Landing Project
                            </button>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-custom align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Project Name</th>
                                        <th>Player / Owner</th>
                                        <th>Status (Live Switch)</th>
                                        <th>Landing Page URL</th>
                                        <th>Destination / APK / Telegram</th>
                                        <th>Pause Message</th>
                                        <th class="text-end">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($configs as $cfg): 
                                        $isEnabled = (int)$cfg['is_enabled'] === 1;
                                        $pId = !empty($cfg['player_id']) ? (int)$cfg['player_id'] : 0;
                                    ?>
                                    <tr id="row-<?= htmlspecialchars($cfg['project_key']) ?>">
                                        <td>
                                            <div class="d-flex align-items-center gap-2">
                                                <div class="p-2 rounded-3" style="background: rgba(255,255,255,0.04);">
                                                    <i class="ti ti-layout" style="font-size: 18px; color: #38bdf8;"></i>
                                                </div>
                                                <div>
                                                    <div class="fw-bold text-white"><?= htmlspecialchars($cfg['project_name']) ?></div>
                                                    <small class="text-muted font-monospace"><?= htmlspecialchars($cfg['project_key']) ?></small>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <?php if ($pId > 0 && isset($playerMap[$pId])): ?>
                                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle text-uppercase" style="font-size:11px; font-weight:700;">
                                                    <i class="ti ti-user me-0.5"></i><?= htmlspecialchars(strtoupper($playerMap[$pId])) ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="badge bg-secondary-subtle text-muted border border-secondary-subtle text-uppercase" style="font-size:10px; font-weight:600;">
                                                    <i class="ti ti-shield me-0.5"></i>SUPERADMIN
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="d-flex align-items-center gap-2">
                                                <span class="custom-switch-toggle">
                                                    <input type="checkbox" id="switch-<?= htmlspecialchars($cfg['project_key']) ?>" <?= $isEnabled ? 'checked' : '' ?> onchange="handleToggleStatus('<?= htmlspecialchars($cfg['project_key']) ?>', this.checked)">
                                                    <span class="switch-track"></span>
                                                </span>
                                                <span class="pulse-badge <?= $isEnabled ? 'active' : 'disabled' ?>" id="badge-<?= htmlspecialchars($cfg['project_key']) ?>">
                                                    <span class="pulse-dot"></span>
                                                    <span class="status-text"><?= $isEnabled ? 'LIVE ENABLED' : 'DISABLED' ?></span>
                                                </span>
                                            </div>
                                        </td>
                                        <td>
                                            <?php if (!empty($cfg['landing_url'])): ?>
                                                <a href="<?= htmlspecialchars($cfg['landing_url']) ?>" target="_blank" class="landing-link-pill">
                                                    <i class="ti ti-external-link"></i>
                                                    <span class="text-truncate"><?= htmlspecialchars($cfg['landing_url']) ?></span>
                                                </a>
                                            <?php else: ?>
                                                <span class="text-muted small">Not set</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="d-flex align-items-center gap-1">
                                                <span class="url-box" title="<?= htmlspecialchars($cfg['telegram_url']) ?>"><?= htmlspecialchars($cfg['telegram_url']) ?></span>
                                                <button class="btn btn-sm btn-icon btn-dark" onclick="copyToClipboard('<?= htmlspecialchars($cfg['telegram_url']) ?>')" title="Copy URL">
                                                    <i class="ti ti-copy"></i>
                                                </button>
                                            </div>
                                        </td>
                                        <td>
                                            <span class="text-muted small text-truncate d-inline-block" style="max-width: 200px;" title="<?= htmlspecialchars($cfg['disabled_message']) ?>">
                                                <?= htmlspecialchars($cfg['disabled_message']) ?>
                                            </span>
                                        </td>
                                        <td class="text-end">
                                            <div class="d-inline-flex align-items-center gap-1">
                                                <button type="button" class="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-1" onclick="openEditModal('<?= htmlspecialchars($cfg['project_key']) ?>', '<?= htmlspecialchars(addslashes($cfg['project_name'])) ?>', '<?= htmlspecialchars(addslashes($cfg['landing_url'])) ?>', '<?= htmlspecialchars(addslashes($cfg['telegram_url'])) ?>', '<?= htmlspecialchars(addslashes($cfg['disabled_message'])) ?>', <?= $isEnabled ? 'true' : 'false' ?>, <?= $pId ?>)">
                                                    <i class="ti ti-pencil"></i>
                                                    <span>Edit</span>
                                                </button>
                                                <button type="button" class="btn btn-sm btn-outline-danger d-inline-flex align-items-center gap-1" onclick="deleteLandingProject('<?= htmlspecialchars($cfg['project_key']) ?>', '<?= htmlspecialchars(addslashes($cfg['project_name'])) ?>')" title="Delete Project">
                                                    <i class="ti ti-trash"></i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- ========================================== -->
                <!-- 🌐 TAB 2: LANDING DOMAINS & APK ROUTING    -->
                <!-- ========================================== -->
                <div class="tab-pane fade <?= $activeTab === 'domains' ? 'show active' : '' ?>" id="tab-domains" role="tabpanel">
                    
                    <!-- Domain Actions Bar -->
                    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
                        <div>
                            <h5 class="fw-bold mb-0 text-white"><i class="ti ti-world-www text-info me-1"></i> Multi-Domain Traffic & Routing</h5>
                            <small class="text-muted">Manage active domains, fallbacks, and track visitor / download stats.</small>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <a href="upload" class="btn btn-outline-info d-flex align-items-center gap-1">
                                <i class="ti ti-file-upload"></i> Upload APK
                            </a>
                            <button type="button" class="btn btn-primary d-flex align-items-center gap-1" data-bs-toggle="modal" data-bs-target="#addDomainModal">
                                <i class="ti ti-plus"></i> Add New Domain
                            </button>
                        </div>
                    </div>

                    <!-- Stats Row -->
                    <div class="row g-3 mb-4">
                        <div class="col-sm-6 col-xl-3">
                            <div class="stat-card d-flex align-items-center gap-3">
                                <div class="rounded-circle p-3 d-flex align-items-center justify-content-center" style="background: rgba(56, 189, 248, 0.12); width: 54px; height: 54px;">
                                    <i class="ti ti-world" style="font-size: 26px; color: #38bdf8;"></i>
                                </div>
                                <div>
                                    <div class="text-muted" style="font-size: 0.78rem; font-weight: 600; text-transform: uppercase;">Total Domains</div>
                                    <h3 class="mb-0 fw-bold text-white" id="statTotalDomains"><?= number_format($totalDomains) ?></h3>
                                </div>
                            </div>
                        </div>
                        <div class="col-sm-6 col-xl-3">
                            <div class="stat-card d-flex align-items-center gap-3">
                                <div class="rounded-circle p-3 d-flex align-items-center justify-content-center" style="background: rgba(16, 185, 129, 0.12); width: 54px; height: 54px;">
                                    <i class="ti ti-circle-check" style="font-size: 26px; color: #10b981;"></i>
                                </div>
                                <div>
                                    <div class="text-muted" style="font-size: 0.78rem; font-weight: 600; text-transform: uppercase;">Active Domains</div>
                                    <h3 class="mb-0 fw-bold text-success" id="statActiveDomains"><?= number_format($activeDomains) ?></h3>
                                </div>
                            </div>
                        </div>
                        <div class="col-sm-6 col-xl-3">
                            <div class="stat-card d-flex align-items-center gap-3">
                                <div class="rounded-circle p-3 d-flex align-items-center justify-content-center" style="background: rgba(234, 179, 8, 0.12); width: 54px; height: 54px;">
                                    <i class="ti ti-eye" style="font-size: 26px; color: #eab308;"></i>
                                </div>
                                <div>
                                    <div class="text-muted" style="font-size: 0.78rem; font-weight: 600; text-transform: uppercase;">Total Page Views</div>
                                    <h3 class="mb-0 fw-bold text-warning" id="statTotalViews"><?= number_format($totalViews) ?></h3>
                                </div>
                            </div>
                        </div>
                        <div class="col-sm-6 col-xl-3">
                            <div class="stat-card d-flex align-items-center gap-3">
                                <div class="rounded-circle p-3 d-flex align-items-center justify-content-center" style="background: rgba(236, 72, 153, 0.12); width: 54px; height: 54px;">
                                    <i class="ti ti-download" style="font-size: 26px; color: #ec4899;"></i>
                                </div>
                                <div>
                                    <div class="text-muted" style="font-size: 0.78rem; font-weight: 600; text-transform: uppercase;">Total Downloads</div>
                                    <h3 class="mb-0 fw-bold text-danger" id="statTotalDownloads"><?= number_format($totalDownloads) ?></h3>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Domains Table -->
                    <div class="card border-0" style="background: #141c2c; border-radius: 16px; border: 1px solid rgba(255, 255, 255, 0.08) !important;">
                        <div class="card-header border-0 bg-transparent py-3 px-4 d-flex justify-content-between align-items-center">
                            <h5 class="mb-0 fw-semibold text-white d-flex align-items-center gap-2">
                                <i class="ti ti-world text-info"></i>
                                <span>Registered Domains</span>
                            </h5>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-custom align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Domain Name</th>
                                        <th>Player / Owner</th>
                                        <th>Status (Active / Pause)</th>
                                        <th>Redirect URL (When OFF)</th>
                                        <th class="text-center">Views</th>
                                        <th class="text-center">Downloads</th>
                                        <th>Note</th>
                                        <th class="text-end">Actions</th>
                                    </tr>
                                </thead>
                                <tbody id="domainsTableBody">
                                    <?php if (empty($domains)): ?>
                                    <tr id="noDomainsRow">
                                        <td colspan="8" class="text-center py-5 text-muted">
                                            <i class="ti ti-world-off fs-2 mb-2 d-block opacity-50"></i>
                                            No domains configured yet. Click "Add New Domain" to start routing traffic!
                                        </td>
                                    </tr>
                                    <?php else: ?>
                                    <?php foreach ($domains as $d): 
                                        $dActive = (int)$d['status'] === 1;
                                        $dpId = !empty($d['player_id']) ? (int)$d['player_id'] : 0;
                                    ?>
                                    <tr id="domain-row-<?= (int)$d['id'] ?>">
                                        <td>
                                            <div class="d-flex align-items-center gap-2">
                                                <i class="ti ti-world-www text-info fs-18"></i>
                                                <a href="https://<?= htmlspecialchars($d['domain_name']) ?>" target="_blank" class="fw-bold text-white text-decoration-none hover-primary">
                                                    <?= htmlspecialchars($d['domain_name']) ?>
                                                    <i class="ti ti-external-link ms-1 small text-muted"></i>
                                                </a>
                                            </div>
                                        </td>
                                        <td>
                                            <?php if ($dpId > 0 && isset($playerMap[$dpId])): ?>
                                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle text-uppercase" style="font-size:11px; font-weight:700;">
                                                    <i class="ti ti-user me-0.5"></i><?= htmlspecialchars(strtoupper($playerMap[$dpId])) ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="badge bg-secondary-subtle text-muted border border-secondary-subtle text-uppercase" style="font-size:10px; font-weight:600;">
                                                    <i class="ti ti-shield me-0.5"></i>SUPERADMIN
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="d-flex align-items-center gap-2">
                                                <span class="custom-switch-toggle">
                                                    <input class="domain-status-toggle" type="checkbox" data-id="<?= (int)$d['id'] ?>" <?= $dActive ? 'checked' : '' ?> onchange="toggleDomainStatus(<?= (int)$d['id'] ?>, this.checked)">
                                                    <span class="switch-track"></span>
                                                </span>
                                                <span class="badge <?= $dActive ? 'bg-success-subtle text-success' : 'bg-danger-subtle text-danger' ?> domain-badge-<?= (int)$d['id'] ?>">
                                                    <?= $dActive ? 'ACTIVE' : 'PAUSED' ?>
                                                </span>
                                            </div>
                                        </td>
                                        <td>
                                            <span class="text-muted font-monospace small text-truncate d-inline-block" style="max-width: 220px;" title="<?= htmlspecialchars($d['redirect_url']) ?>">
                                                <?= htmlspecialchars($d['redirect_url']) ?>
                                            </span>
                                        </td>
                                        <td class="text-center fw-bold font-monospace text-warning domain-views-<?= (int)$d['id'] ?>">
                                            <?= number_format((int)$d['total_views']) ?>
                                        </td>
                                        <td class="text-center fw-bold font-monospace text-danger domain-downloads-<?= (int)$d['id'] ?>">
                                            <?= number_format((int)$d['total_downloads']) ?>
                                        </td>
                                        <td>
                                            <small class="text-muted"><?= htmlspecialchars($d['note'] ?: '-') ?></small>
                                        </td>
                                        <td class="text-end">
                                            <div class="btn-group btn-group-sm">
                                                <button type="button" class="btn btn-outline-primary" onclick="openEditDomainModal(<?= htmlspecialchars(json_encode($d)) ?>)" title="Edit Domain">
                                                    <i class="ti ti-pencil"></i>
                                                </button>
                                                <button type="button" class="btn btn-outline-danger" onclick="openDeleteDomainModal(<?= (int)$d['id'] ?>, '<?= htmlspecialchars(addslashes($d['domain_name'])) ?>')" title="Delete Domain">
                                                    <i class="ti ti-trash"></i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

        <?php endif; ?>

    </div>
</div>

<!-- ======================================================== -->
<!-- MODALS                                                   -->
<!-- ======================================================== -->

<!-- Edit Landing Page Config Modal -->
<div class="modal fade" id="editLandingModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold text-white d-flex align-items-center gap-2">
                    <i class="ti ti-pencil text-primary"></i>
                    <span>Edit Landing Configuration</span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="editLandingForm" onsubmit="handleModalSave(event)">
                <div class="modal-body">
                    <input type="hidden" id="modalProjectKey">
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Project</label>
                        <input type="text" class="form-control" id="modalProjectName" readonly>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold"><i class="ti ti-user me-1 text-primary"></i>Assign to Player / User</label>
                        <select class="form-select" id="modalPlayerId">
                            <option value="">SuperAdmin / Global (Unassigned)</option>
                            <?php foreach ($allPlayers as $pl): ?>
                                <option value="<?= $pl['id'] ?>"><?= htmlspecialchars(strtoupper($pl['name'])) ?> (ID: <?= $pl['id'] ?>)</option>
                            <?php endforeach; ?>
                        </select>
                        <small class="text-muted" style="font-size: 0.74rem;">When assigned to a player, visitors downloading APK from this project will automatically connect to that player's panel.</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Landing Page URL</label>
                        <input type="url" class="form-control" id="modalLandingUrl" placeholder="https://...">
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Destination URL / APK Link / Telegram <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="modalTelegramUrl" required placeholder="https://... or /app/VibeMatch.apk">
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Paused / Disabled Message</label>
                        <textarea class="form-control" id="modalDisabledMessage" rows="2"></textarea>
                    </div>
                    <div class="mb-2">
                        <label class="form-label text-muted small fw-bold">Status</label>
                        <select class="form-select" id="modalStatus">
                            <option value="1">Live Enabled</option>
                            <option value="0">Disabled (Pause Traffic)</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="btnModalSave">Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Add Landing Page Config Modal -->
<div class="modal fade" id="addLandingModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold text-white d-flex align-items-center gap-2">
                    <i class="ti ti-plus text-primary"></i>
                    <span>Add New Telegram Landing Project</span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="addLandingForm" onsubmit="handleAddLandingProject(event)">
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Project Name <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="addProjectName" required placeholder="e.g. My Channel Landing" oninput="autoSlugKey(this.value)">
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold"><i class="ti ti-user me-1 text-primary"></i>Assign to Player / User</label>
                        <select class="form-select" id="addPlayerId">
                            <option value="">SuperAdmin / Global (Unassigned)</option>
                            <?php foreach ($allPlayers as $pl): ?>
                                <option value="<?= $pl['id'] ?>"><?= htmlspecialchars(strtoupper($pl['name'])) ?> (ID: <?= $pl['id'] ?>)</option>
                            <?php endforeach; ?>
                        </select>
                        <small class="text-muted" style="font-size: 0.74rem;">Attributed player for incoming device installations from this landing page.</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Project Key (Unique Slug)</label>
                        <input type="text" class="form-control font-monospace" id="addProjectKey" placeholder="e.g. my-channel-landing" oninput="this.dataset.manual = '1'">
                        <small class="text-muted" style="font-size: 0.74rem;">Unique key used by backend API (auto-generated if left blank).</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Landing Page Domain / URL</label>
                        <input type="url" class="form-control" id="addLandingUrl" placeholder="https://mychannel-landing.com">
                        <small class="text-muted" style="font-size: 0.74rem;">Domain or full URL where this landing page is hosted.</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Destination Telegram Link <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="addTelegramUrl" required placeholder="https://t.me/+...">
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Paused / Disabled Message</label>
                        <textarea class="form-control" id="addDisabledMessage" rows="2" placeholder="Registration is currently paused. Please check back later!">Registration is currently paused. Please check back later!</textarea>
                    </div>
                    <div class="mb-2">
                        <label class="form-label text-muted small fw-bold">Initial Status</label>
                        <select class="form-select" id="addLandingStatus">
                            <option value="1">Live Enabled</option>
                            <option value="0">Disabled (Pause Traffic)</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="btnAddLandingSubmit">Create Landing Project</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Add Domain Modal -->
<div class="modal fade" id="addDomainModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold text-white d-flex align-items-center gap-2">
                    <i class="ti ti-plus text-primary"></i>
                    <span>Add New Domain</span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="addDomainForm" onsubmit="handleAddDomain(event)">
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Domain Name <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="addDomainName" required placeholder="e.g. check-status.com">
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold"><i class="ti ti-user me-1 text-primary"></i>Assign to Player / User</label>
                        <select class="form-select" id="addDomainPlayerId">
                            <option value="">SuperAdmin / Global (Unassigned)</option>
                            <?php foreach ($allPlayers as $pl): ?>
                                <option value="<?= $pl['id'] ?>"><?= htmlspecialchars(strtoupper($pl['name'])) ?> (ID: <?= $pl['id'] ?>)</option>
                            <?php endforeach; ?>
                        </select>
                        <small class="text-muted" style="font-size: 0.74rem;">When assigned, APK downloads through this domain will be attributed to this player.</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Redirect URL (When OFF)</label>
                        <input type="url" class="form-control" id="addRedirectUrl" value="https://google.com">
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Initial Status</label>
                        <select class="form-select" id="addStatus">
                            <option value="1">Active (Serving APK/Landing)</option>
                            <option value="0">Paused (Redirecting Traffic)</option>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label text-muted small fw-bold">Note (Optional)</label>
                        <input type="text" class="form-control" id="addNote" placeholder="Campaign, source, or notes">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="btnAddDomainSubmit">Create Domain</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Domain Modal -->
<div class="modal fade" id="editDomainModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold text-white d-flex align-items-center gap-2">
                    <i class="ti ti-pencil text-primary"></i>
                    <span>Edit Domain</span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form id="editDomainForm" onsubmit="handleEditDomain(event)">
                <input type="hidden" id="editDomainId">
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Domain Name</label>
                        <input type="text" class="form-control" id="editDomainName" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold"><i class="ti ti-user me-1 text-primary"></i>Assign to Player / User</label>
                        <select class="form-select" id="editDomainPlayerId">
                            <option value="">SuperAdmin / Global (Unassigned)</option>
                            <?php foreach ($allPlayers as $pl): ?>
                                <option value="<?= $pl['id'] ?>"><?= htmlspecialchars(strtoupper($pl['name'])) ?> (ID: <?= $pl['id'] ?>)</option>
                            <?php endforeach; ?>
                        </select>
                        <small class="text-muted" style="font-size: 0.74rem;">Attributed player for incoming connections on this domain.</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Redirect URL (When OFF)</label>
                        <input type="url" class="form-control" id="editRedirectUrl" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label text-muted small fw-bold">Status</label>
                        <select class="form-select" id="editStatus">
                            <option value="1">Active</option>
                            <option value="0">Paused</option>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label text-muted small fw-bold">Note</label>
                        <input type="text" class="form-control" id="editNote">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="btnEditDomainSubmit">Update Domain</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include "partials/footer-scripts.php"; ?>

<script>
// 🔹 Copy to clipboard helper
function copyToClipboard(text) {
    navigator.clipboard.writeText(text);
    if (window.Swal) {
        Swal.fire({
            toast: true,
            position: 'top-end',
            icon: 'success',
            title: 'Copied to clipboard',
            showConfirmButton: false,
            timer: 1500,
            background: '#141c2c',
            color: '#fff'
        });
    }
}

// 🔹 Tab 1: Live Switch Toggle for Projects
async function handleToggleStatus(projectKey, isEnabled) {
    const badge = document.getElementById(`badge-${projectKey}`);
    const statusText = badge ? badge.querySelector('.status-text') : null;

    try {
        const formData = new FormData();
        formData.append('action', 'toggle_status');
        formData.append('project_key', projectKey);
        formData.append('is_enabled', isEnabled ? 1 : 0);

        const res = await fetch('api/landing_config.php', {
            method: 'POST',
            body: formData
        });
        const data = await res.json();

        if (data.status === 'success') {
            if (badge) {
                badge.className = `pulse-badge ${isEnabled ? 'active' : 'disabled'}`;
            }
            if (statusText) {
                statusText.textContent = isEnabled ? 'LIVE ENABLED' : 'DISABLED';
            }
            if (window.Swal) {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: `${projectKey} ${isEnabled ? 'Enabled' : 'Disabled'}`,
                    showConfirmButton: false,
                    timer: 1500,
                    background: '#141c2c',
                    color: '#fff'
                });
            }
        } else {
            throw new Error(data.message || 'Failed to toggle status');
        }
    } catch (err) {
        console.error(err);
        const sw = document.getElementById(`switch-${projectKey}`);
        if (sw) sw.checked = !isEnabled;
        if (window.Swal) {
            Swal.fire({ icon: 'error', title: 'Error', text: err.message, background: '#141c2c', color: '#fff' });
        }
    }
}

// 🔹 Tab 1: Edit Modal Open
function openEditModal(projectKey, projectName, landingUrl, telegramUrl, disabledMessage, isEnabled, playerId) {
    document.getElementById('modalProjectKey').value = projectKey;
    document.getElementById('modalProjectName').value = `${projectName} (${projectKey})`;
    document.getElementById('modalLandingUrl').value = landingUrl || '';
    document.getElementById('modalTelegramUrl').value = telegramUrl || '';
    document.getElementById('modalDisabledMessage').value = disabledMessage || '';
    document.getElementById('modalStatus').value = isEnabled ? "1" : "0";
    if (document.getElementById('modalPlayerId')) {
        document.getElementById('modalPlayerId').value = (playerId && playerId > 0) ? String(playerId) : '';
    }

    const modalEl = document.getElementById('editLandingModal');
    if (modalEl && window.bootstrap && bootstrap.Modal) {
        new bootstrap.Modal(modalEl).show();
    }
}

// 🔹 Tab 1: Auto Slug Key Helper
function autoSlugKey(val) {
    const keyInput = document.getElementById('addProjectKey');
    if (keyInput && !keyInput.dataset.manual) {
        keyInput.value = val.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
    }
}

// 🔹 Tab 1: Create New Landing Project
async function handleAddLandingProject(e) {
    if (e) e.preventDefault();
    const projectName = document.getElementById('addProjectName').value.trim();
    const projectKey = document.getElementById('addProjectKey').value.trim();
    const landingUrl = document.getElementById('addLandingUrl').value.trim();
    const telegramUrl = document.getElementById('addTelegramUrl').value.trim();
    const disabledMsg = document.getElementById('addDisabledMessage').value.trim();
    const isEnabled = document.getElementById('addLandingStatus').value === "1";
    const playerId = document.getElementById('addPlayerId')?.value || '';
    const btn = document.getElementById('btnAddLandingSubmit');

    if (!projectName || !telegramUrl) {
        if (window.Swal) Swal.fire({ icon: 'warning', title: 'Missing fields', text: 'Project Name and Telegram URL are required!', background: '#141c2c', color: '#fff' });
        return;
    }

    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Creating...';
    }

    try {
        const formData = new FormData();
        formData.append('action', 'add_project');
        formData.append('project_name', projectName);
        formData.append('project_key', projectKey);
        formData.append('player_id', playerId);
        formData.append('landing_url', landingUrl);
        formData.append('telegram_url', telegramUrl);
        formData.append('disabled_message', disabledMsg);
        formData.append('is_enabled', isEnabled ? 1 : 0);

        const res = await fetch('api/landing_config.php', { method: 'POST', body: formData });
        const data = await res.json();

        if (data.status === 'success') {
            if (window.Swal) {
                await Swal.fire({ icon: 'success', title: 'Created!', text: data.message, timer: 1500, showConfirmButton: false, background: '#141c2c', color: '#fff' });
            }
            window.location.reload();
        } else {
            throw new Error(data.message || 'Failed to create landing project');
        }
    } catch (err) {
        if (window.Swal) {
            Swal.fire({ icon: 'error', title: 'Error', text: err.message, background: '#141c2c', color: '#fff' });
        } else {
            alert('Error: ' + err.message);
        }
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.textContent = 'Create Landing Project';
        }
    }
}

// 🔹 Tab 1: Save Project Modal
async function handleModalSave(e) {
    if (e) e.preventDefault();
    const projectKey = document.getElementById('modalProjectKey').value;
    const newLandingUrl = document.getElementById('modalLandingUrl').value.trim();
    const newTelegramUrl = document.getElementById('modalTelegramUrl').value.trim();
    const newMsg = document.getElementById('modalDisabledMessage').value.trim();
    const isEnabled = document.getElementById('modalStatus').value === "1";
    const playerId = document.getElementById('modalPlayerId')?.value || '';
    const btn = document.getElementById('btnModalSave');

    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Saving...';
    }

    try {
        const formData = new FormData();
        formData.append('action', 'save_config');
        formData.append('project_key', projectKey);
        formData.append('player_id', playerId);
        formData.append('landing_url', newLandingUrl);
        formData.append('telegram_url', newTelegramUrl);
        formData.append('disabled_message', newMsg);
        formData.append('is_enabled', isEnabled ? 1 : 0);

        const res = await fetch('api/landing_config.php', { method: 'POST', body: formData });
        const data = await res.json();

        if (data.status === 'success') {
            window.location.reload();
        } else {
            throw new Error(data.message || 'Failed to update config');
        }
    } catch (err) {
        if (window.Swal) {
            Swal.fire({ icon: 'error', title: 'Error', text: err.message, background: '#141c2c', color: '#fff' });
        }
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.textContent = 'Save Changes';
        }
    }
}

// 🔹 Tab 1: Delete Project
async function deleteLandingProject(projectKey, projectName) {
    if (!window.Swal) {
        if (!confirm(`Are you sure you want to delete ${projectName}?`)) return;
    } else {
        const confirmResult = await Swal.fire({
            title: 'Delete Landing Page?',
            text: `Are you sure you want to remove "${projectName}" (${projectKey})?`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            cancelButtonColor: '#4b5563',
            confirmButtonText: '<i class="ti ti-trash me-1"></i> Yes, Delete',
            background: '#141c2c',
            color: '#fff'
        });
        if (!confirmResult.isConfirmed) return;
    }

    try {
        const formData = new FormData();
        formData.append('action', 'delete_project');
        formData.append('project_key', projectKey);

        const res = await fetch(window.location.pathname, { method: 'POST', body: formData });
        const data = await res.json();

        if (data.status === 'success') {
            const row = document.getElementById(`row-${projectKey}`);
            if (row) row.remove();
            if (window.Swal) {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: 'Landing page removed!',
                    showConfirmButton: false,
                    timer: 1500,
                    background: '#141c2c',
                    color: '#fff'
                });
            } else {
                window.location.reload();
            }
        } else {
            throw new Error(data.message || 'Delete failed');
        }
    } catch (err) {
        if (window.Swal) {
            Swal.fire({ icon: 'error', title: 'Error', text: err.message, background: '#141c2c', color: '#fff' });
        } else {
            alert(err.message);
        }
    }
}

// 🔹 Tab 2: Domain Status Toggle
async function toggleDomainStatus(id, isChecked) {
    const toggleEl = document.querySelector(`.domain-status-toggle[data-id="${id}"]`);
    const badge = document.querySelector(`.domain-badge-${id}`);
    try {
        const formData = new FormData();
        formData.append('action', 'toggle_domain_status');
        formData.append('id', id);
        formData.append('status', isChecked ? 1 : 0);

        const res = await fetch(window.location.pathname, { method: 'POST', body: formData });
        if (!res.ok) throw new Error(`Server returned HTTP ${res.status}`);
        const data = await res.json();

        if (data.status === 'success') {
            if (badge) {
                badge.className = `badge ${isChecked ? 'bg-success-subtle text-success' : 'bg-danger-subtle text-danger'} domain-badge-${id}`;
                badge.textContent = isChecked ? 'ACTIVE' : 'PAUSED';
            }
            if (window.Swal) {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: `Domain ${isChecked ? 'Activated' : 'Paused'}`,
                    showConfirmButton: false,
                    timer: 1500,
                    background: '#141c2c',
                    color: '#fff'
                });
            }
        } else {
            throw new Error(data.message || 'Failed to update domain status');
        }
    } catch (e) {
        console.error('Toggle status error:', e);
        // Revert toggle switch state on failure
        if (toggleEl) toggleEl.checked = !isChecked;
        if (badge) {
            badge.className = `badge ${!isChecked ? 'bg-success-subtle text-success' : 'bg-danger-subtle text-danger'} domain-badge-${id}`;
            badge.textContent = !isChecked ? 'ACTIVE' : 'PAUSED';
        }
        if (window.Swal) {
            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: 'error',
                title: `Failed to save: ${e.message}`,
                showConfirmButton: false,
                timer: 2500,
                background: '#141c2c',
                color: '#fff'
            });
        }
    }
}

// 🔹 Tab 2: Add Domain
async function handleAddDomain(e) {
    if (e) e.preventDefault();
    const domainName = document.getElementById('addDomainName').value.trim();
    const redirectUrl = document.getElementById('addRedirectUrl').value.trim();
    const status = document.getElementById('addStatus').value;
    const note = document.getElementById('addNote').value.trim();
    const playerId = document.getElementById('addDomainPlayerId')?.value || '';
    const btn = document.getElementById('btnAddDomainSubmit');

    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Adding...';
    }

    try {
        const formData = new FormData();
        formData.append('action', 'add_domain');
        formData.append('domain_name', domainName);
        formData.append('redirect_url', redirectUrl);
        formData.append('status', status);
        formData.append('note', note);
        formData.append('player_id', playerId);

        const res = await fetch(window.location.pathname, { method: 'POST', body: formData });
        const data = await res.json();

        if (data.status === 'success') {
            window.location.href = 'landing_pages?tab=domains';
        } else {
            throw new Error(data.message || 'Failed to add domain');
        }
    } catch (err) {
        if (window.Swal) {
            Swal.fire({ icon: 'error', title: 'Error', text: err.message, background: '#141c2c', color: '#fff' });
        }
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.textContent = 'Create Domain';
        }
    }
}

// 🔹 Tab 2: Open Edit Domain Modal
function openEditDomainModal(d) {
    document.getElementById('editDomainId').value = d.id;
    document.getElementById('editDomainName').value = d.domain_name;
    document.getElementById('editRedirectUrl').value = d.redirect_url;
    document.getElementById('editStatus').value = d.status;
    document.getElementById('editNote').value = d.note || '';
    if (document.getElementById('editDomainPlayerId')) {
        document.getElementById('editDomainPlayerId').value = d.player_id || '';
    }

    const modalEl = document.getElementById('editDomainModal');
    if (modalEl && window.bootstrap && bootstrap.Modal) {
        new bootstrap.Modal(modalEl).show();
    }
}

// 🔹 Tab 2: Update Domain Submit
async function handleEditDomain(e) {
    if (e) e.preventDefault();
    const id = document.getElementById('editDomainId').value;
    const domainName = document.getElementById('editDomainName').value.trim();
    const redirectUrl = document.getElementById('editRedirectUrl').value.trim();
    const status = document.getElementById('editStatus').value;
    const note = document.getElementById('editNote').value.trim();
    const playerId = document.getElementById('editDomainPlayerId')?.value || '';
    const btn = document.getElementById('btnEditDomainSubmit');

    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Saving...';
    }

    try {
        const formData = new FormData();
        formData.append('action', 'update_domain');
        formData.append('id', id);
        formData.append('domain_name', domainName);
        formData.append('redirect_url', redirectUrl);
        formData.append('status', status);
        formData.append('note', note);
        formData.append('player_id', playerId);

        const res = await fetch(window.location.pathname, { method: 'POST', body: formData });
        const data = await res.json();

        if (data.status === 'success') {
            window.location.href = 'landing_pages?tab=domains';
        } else {
            throw new Error(data.message || 'Failed to update domain');
        }
    } catch (err) {
        if (window.Swal) {
            Swal.fire({ icon: 'error', title: 'Error', text: err.message, background: '#141c2c', color: '#fff' });
        }
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.textContent = 'Update Domain';
        }
    }
}

// 🔹 Tab 2: Delete Domain with 6-Digit Google Authenticator
function openDeleteDomainModal(id, domainName) {
    Swal.fire({
        title: 'Delete Domain?',
        html: `
            <div class="text-center">
                <p class="text-muted mb-2">You are deleting <b>${domainName}</b>.</p>
                <p class="text-danger small mb-3">This action cannot be undone. Enter your 6-digit Google Authenticator code:</p>
            </div>
        `,
        input: 'text',
        inputAttributes: {
            maxlength: '6',
            inputmode: 'numeric',
            placeholder: '● ● ● ● ● ●',
            style: 'text-align: center; letter-spacing: 0.4rem; font-size: 1.4rem;'
        },
        showCancelButton: true,
        confirmButtonText: '<i class="ti ti-trash me-1"></i> Delete Domain',
        confirmButtonColor: '#ef4444',
        cancelButtonText: 'Cancel',
        showLoaderOnConfirm: true,
        preConfirm: async (code) => {
            const clean = (code || '').trim();
            if (!/^\d{6}$/.test(clean)) {
                Swal.showValidationMessage('Please enter a valid 6-digit code');
                return false;
            }

            const formData = new FormData();
            formData.append('action', 'delete_domain');
            formData.append('id', id);
            formData.append('code', clean);

            try {
                const res = await fetch(window.location.pathname, { method: 'POST', body: formData });
                const data = await res.json();
                if (data.status !== 'success') {
                    throw new Error(data.message || 'Delete failed');
                }
                return data;
            } catch (err) {
                Swal.showValidationMessage(err.message || 'Request failed');
                return false;
            }
        }
    }).then((result) => {
        if (result.isConfirmed) {
            window.location.href = 'landing_pages?tab=domains';
        }
    });
}
</script>
</body>
</html>
