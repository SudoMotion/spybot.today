<?php
// Central API for Landing Page Telegram Configurations (book-publishers & jobdm)
error_reporting(0);
ini_set('display_errors', 0);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: *');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../include/db.php';

// Auto-create table if not exists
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

// Migrate column if table already existed without landing_url
$conn->query("ALTER TABLE `landing_configs` ADD COLUMN `landing_url` varchar(255) NOT NULL DEFAULT '' AFTER `project_name`");

// Seed default configurations if missing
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

$action = $_POST['action'] ?? $_GET['action'] ?? '';
$projectKey = trim($_POST['project_key'] ?? $_GET['project'] ?? $_GET['project_key'] ?? '');

// 🔹 POST ACTIONS (Control from Admin Panel)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 0. Add New Landing Project
    if ($action === 'add_project') {
        $projectName = trim($_POST['project_name'] ?? '');
        $projectKey = trim($_POST['project_key'] ?? '');
        $newUrl = trim($_POST['telegram_url'] ?? '');
        $newLandingUrl = trim($_POST['landing_url'] ?? '');
        $newMsg = trim($_POST['disabled_message'] ?? 'Registration is currently paused. Please check back later!');
        $status = isset($_POST['is_enabled']) ? (int)$_POST['is_enabled'] : 1;

        if (empty($projectName) || empty($newUrl)) {
            echo json_encode(['status' => 'error', 'message' => 'Project Name and Destination/Telegram URL are required']);
            exit;
        }

        if (empty($projectKey)) {
            $projectKey = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', trim($projectName)));
            $projectKey = trim($projectKey, '-');
        }

        if (empty($projectKey)) {
            $projectKey = 'landing-' . time();
        }

        // Check if project_key already exists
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

        $stmt = $conn->prepare("INSERT INTO landing_configs (project_key, project_name, landing_url, telegram_url, is_enabled, disabled_message) VALUES (?, ?, ?, ?, ?, ?)");
        if ($stmt) {
            $stmt->bind_param("ssssis", $projectKey, $projectName, $newLandingUrl, $newUrl, $status, $newMsg);
            if ($stmt->execute()) {
                echo json_encode([
                    'status' => 'success',
                    'message' => 'Landing Project created successfully',
                    'project_key' => $projectKey,
                    'project_name' => $projectName
                ]);
            } else {
                echo json_encode(['status' => 'error', 'message' => 'Database error: ' . $stmt->error]);
            }
            $stmt->close();
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Database prepare failed']);
        }
        exit;
    }

    // 1. Toggle Status
    if ($action === 'toggle_status') {
        $status = isset($_POST['is_enabled']) ? (int)$_POST['is_enabled'] : 0;
        if (empty($projectKey)) {
            echo json_encode(['status' => 'error', 'message' => 'Project key required']);
            exit;
        }
        $stmt = $conn->prepare("UPDATE landing_configs SET is_enabled = ? WHERE project_key = ?");
        if ($stmt) {
            $stmt->bind_param("is", $status, $projectKey);
            $stmt->execute();
            $stmt->close();
            echo json_encode(['status' => 'success', 'project_key' => $projectKey, 'is_enabled' => (bool)$status]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Database error']);
        }
        exit;
    }

    // 2. Update Telegram URL
    if ($action === 'update_link') {
        $newUrl = trim($_POST['telegram_url'] ?? '');
        if (empty($projectKey) || empty($newUrl)) {
            echo json_encode(['status' => 'error', 'message' => 'Project key and valid URL required']);
            exit;
        }
        $stmt = $conn->prepare("UPDATE landing_configs SET telegram_url = ? WHERE project_key = ?");
        if ($stmt) {
            $stmt->bind_param("ss", $newUrl, $projectKey);
            $stmt->execute();
            $stmt->close();
            echo json_encode(['status' => 'success', 'project_key' => $projectKey, 'telegram_url' => $newUrl]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Database error']);
        }
        exit;
    }

    // 3. Update Landing Page Live URL
    if ($action === 'update_landing_url') {
        $newLandingUrl = trim($_POST['landing_url'] ?? '');
        if (empty($projectKey)) {
            echo json_encode(['status' => 'error', 'message' => 'Project key required']);
            exit;
        }
        $stmt = $conn->prepare("UPDATE landing_configs SET landing_url = ? WHERE project_key = ?");
        if ($stmt) {
            $stmt->bind_param("ss", $newLandingUrl, $projectKey);
            $stmt->execute();
            $stmt->close();
            echo json_encode(['status' => 'success', 'project_key' => $projectKey, 'landing_url' => $newLandingUrl]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Database error']);
        }
        exit;
    }

    // 4. Update Disabled Message
    if ($action === 'update_message') {
        $newMsg = trim($_POST['disabled_message'] ?? '');
        if (empty($projectKey) || empty($newMsg)) {
            echo json_encode(['status' => 'error', 'message' => 'Project key and message required']);
            exit;
        }
        $stmt = $conn->prepare("UPDATE landing_configs SET disabled_message = ? WHERE project_key = ?");
        if ($stmt) {
            $stmt->bind_param("ss", $newMsg, $projectKey);
            $stmt->execute();
            $stmt->close();
            echo json_encode(['status' => 'success', 'project_key' => $projectKey, 'disabled_message' => $newMsg]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Database error']);
        }
        exit;
    }

    // 5. Update Full Config (including landing_url)
    if ($action === 'save_config') {
        $newUrl = trim($_POST['telegram_url'] ?? '');
        $newLandingUrl = trim($_POST['landing_url'] ?? '');
        $newMsg = trim($_POST['disabled_message'] ?? '');
        $status = isset($_POST['is_enabled']) ? (int)$_POST['is_enabled'] : 1;

        if (empty($projectKey) || empty($newUrl)) {
            echo json_encode(['status' => 'error', 'message' => 'Project key and Telegram URL are required']);
            exit;
        }
        $stmt = $conn->prepare("UPDATE landing_configs SET landing_url = ?, telegram_url = ?, disabled_message = ?, is_enabled = ? WHERE project_key = ?");
        if ($stmt) {
            $stmt->bind_param("sssis", $newLandingUrl, $newUrl, $newMsg, $status, $projectKey);
            $stmt->execute();
            $stmt->close();
            echo json_encode([
                'status' => 'success',
                'message' => 'Configuration saved successfully',
                'project_key' => $projectKey,
                'landing_url' => $newLandingUrl,
                'telegram_url' => $newUrl,
                'disabled_message' => $newMsg,
                'is_enabled' => (bool)$status
            ]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Database update failed']);
        }
        exit;
    }

    // 6. Delete Landing Project
    if ($action === 'delete_project') {
        if (empty($projectKey)) {
            echo json_encode(['status' => 'error', 'message' => 'Project key required']);
            exit;
        }
        $stmt = $conn->prepare("DELETE FROM landing_configs WHERE project_key = ?");
        if ($stmt) {
            $stmt->bind_param("s", $projectKey);
            $stmt->execute();
            $stmt->close();
            echo json_encode(['status' => 'success', 'message' => 'Project removed successfully']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Database error']);
        }
        exit;
    }
}

// 🔹 GET REQUESTS (Fetched by Frontend or Admin)
$matchedRow = null;

// 1. Try matching by explicit domain param, or Referer / Origin domain
$refHost = trim($_GET['domain'] ?? $_POST['domain'] ?? '');
if (empty($refHost)) {
    if (!empty($_SERVER['HTTP_X_FORWARDED_HOST'])) {
        $refHost = $_SERVER['HTTP_X_FORWARDED_HOST'];
    } else {
        $referer = $_SERVER['HTTP_REFERER'] ?? $_SERVER['HTTP_ORIGIN'] ?? '';
        if (!empty($referer)) {
            $refHost = parse_url($referer, PHP_URL_HOST);
        }
    }
}

if (!empty($refHost)) {
        $likeHost = '%' . $refHost . '%';
        $refStmt = $conn->prepare("SELECT project_key, project_name, landing_url, telegram_url, is_enabled, disabled_message, updated_at FROM landing_configs WHERE landing_url LIKE ? LIMIT 1");
        if ($refStmt) {
            $refStmt->bind_param("s", $likeHost);
            $refStmt->execute();
            $refRes = $refStmt->get_result();
            if ($refRes && $row = $refRes->fetch_assoc()) {
                $matchedRow = $row;
            }
            $refStmt->close();
    }
}

// 2. If not matched by domain, match by projectKey
if (!$matchedRow && !empty($projectKey)) {
    $stmt = $conn->prepare("SELECT project_key, project_name, landing_url, telegram_url, is_enabled, disabled_message, updated_at FROM landing_configs WHERE project_key = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param("s", $projectKey);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($row = $result->fetch_assoc()) {
            $matchedRow = $row;
        }
        $stmt->close();
    }
}

if ($matchedRow) {
    echo json_encode([
        'status' => 'success',
        'project_key' => $matchedRow['project_key'],
        'project_name' => $matchedRow['project_name'],
        'landing_url' => $matchedRow['landing_url'],
        'telegram_url' => $matchedRow['telegram_url'],
        'is_enabled' => (bool)$matchedRow['is_enabled'],
        'disabled_message' => $matchedRow['disabled_message'],
        'updated_at' => $matchedRow['updated_at']
    ]);
    exit;
} elseif (!empty($projectKey)) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Project not found'
    ]);
    exit;
}


// Return all configurations
$res = $conn->query("SELECT project_key, project_name, landing_url, telegram_url, is_enabled, disabled_message, updated_at FROM landing_configs ORDER BY id ASC");
$all = [];
if ($res) {
    while ($row = $res->fetch_assoc()) {
        $all[$row['project_key']] = [
            'project_key' => $row['project_key'],
            'project_name' => $row['project_name'],
            'landing_url' => $row['landing_url'],
            'telegram_url' => $row['telegram_url'],
            'is_enabled' => (bool)$row['is_enabled'],
            'disabled_message' => $row['disabled_message'],
            'updated_at' => $row['updated_at']
        ];
    }
}

echo json_encode([
    'status' => 'success',
    'data' => $all
]);
exit;
