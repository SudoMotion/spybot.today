<?php
require_once 'include/db.php';
require_once 'include/session_check.php';

if (!validateSession($conn)) {
    header("Location: /");
    exit;
}
if (empty($_SESSION['protected_access']) || $_SESSION['protected_access'] !== true) {
    header("Location: protected?redirect=logs");
    exit;
}
date_default_timezone_set('Asia/Kolkata');
function replaceDeviceIdWithId($conn, $message) {
    if (preg_match('/device_id=([A-Za-z0-9_]+)/', $message, $m)) {
        $deviceId = $m[1];

        $stmt = $conn->prepare("SELECT id FROM device_data WHERE device_id=? LIMIT 1");
        $stmt->bind_param("s", $deviceId);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($res) {
            // Replace the full device_id with its numeric ID
            return str_replace("device_id=".$deviceId, "device_id=".$res['id'], $message);
        }
    }
    return $message;
}
function formatLogType($type) {
    return ucwords(str_replace("_", " ", $type));
}

// Filters
$type = $_GET['type'] ?? '';
// Pagination setup
$limit = 20;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
if ($page < 1) $page = 1;
$offset = ($page - 1) * $limit;

// Count total logs (respecting filter)
if ($type) {
    $like = $type . '%';
    $stmt = $conn->prepare("SELECT COUNT(*) as cnt FROM logs WHERE log_type LIKE ?");
    $stmt->bind_param("s", $like);
    $stmt->execute();
    $total = $stmt->get_result()->fetch_assoc()['cnt'];
    $stmt->close();

    $stmt = $conn->prepare("SELECT * FROM logs WHERE log_type LIKE ? ORDER BY created_at DESC LIMIT ? OFFSET ?");
    $stmt->bind_param("sii", $like, $limit, $offset);
    $stmt->execute();
    $logs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
} else {
    $result = $conn->query("SELECT COUNT(*) as cnt FROM logs");
    $total = $result->fetch_assoc()['cnt'];

    $stmt = $conn->prepare("SELECT * FROM logs ORDER BY created_at DESC LIMIT ? OFFSET ?");
    $stmt->bind_param("ii", $limit, $offset);
    $stmt->execute();
    $logs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

$totalPages = ceil($total / $limit);
// Fetch distinct log types from DB
$typeRes = $conn->query("SELECT DISTINCT log_type FROM logs ORDER BY log_type ASC");
$logTypes = $typeRes->fetch_all(MYSQLI_ASSOC);


?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark" data-layout-mode="detached" data-menu-color="dark">
<head>
    <?php
        $title = "Logs";
        include "partials/title-meta.php";
        ?>
        <?php include "partials/head-css.php"; ?>
</head>
<body>
<div class="wrapper">
  <?php include "partials/topbar.php"; ?>
  <?php $title = "Logs"; include "partials/sidenav.php"; ?>

  <div class="page-content p-4">

<form method="get" class="mb-3 col-2">
  <select name="type" class="form-select form-select-sm" onchange="this.form.submit()">
    <option value="">ALL TYPES</option>
    <?php foreach ($logTypes as $row): ?>
      <option value="<?= htmlspecialchars($row['log_type']) ?>"
        <?= $type == $row['log_type'] ? 'selected' : '' ?>>
        <?= strtoupper(formatLogType($row['log_type'])) ?>
      </option>
    <?php endforeach; ?>
  </select>
</form>

   <div class="card border shadow-sm">
  <div class="card-body">
    <h5 class="fw-semibold text-uppercase mb-3">
      <i class="ti ti-logs text-primary me-2"></i> Logs
    </h5>

    <div class="list-group list-group-flush">
      <?php foreach ($logs as $log): 
        $msg = replaceDeviceIdWithId($conn, $log['message']);
        $time = date("d M Y • h:i A", strtotime($log['created_at']));
        $typeLabel = formatLogType($log['log_type']);

        // Pick icon & color
        switch ($log['log_type']) {
          case 'delete_device':
            $icon = 'ti ti-trash text-danger';
            break;
          case 'note_updated':
            $icon = 'ti ti-edit text-primary';
            break;
          case 'removed_session':
            $icon = 'ti ti-logout text-success';
            break;
          case 'removed_session_failed':
            $icon = 'ti ti-alert-triangle text-warning';
            break;
          default:
            $icon = 'ti ti-info-circle text-secondary';
        }
      ?>
        <div class="list-group-item d-flex align-items-start">
          <div class="me-3">
            <i class="<?= $icon ?> fs-4"></i>
          </div>
          <div class="flex-grow-1">
            <div class="fw-semibold text-uppercase"><?= $typeLabel ?></div>
            <div class="text-muted small mb-1"><?= $time ?></div>
            <div class="text-dark mb-1 text-uppercase">
              <?= htmlspecialchars($msg) ?>
            </div>
            <div class="text-muted small">
              <i class="ti ti-world me-1"></i> <?= htmlspecialchars($log['ip']) ?>
              <!-- <span class="ms-2"><i class="ti ti-key me-1"></i> <?= htmlspecialchars($log['session_token'],0,12) ?></span> -->
            </div>
          </div>
        </div>
      <?php endforeach; ?>
      <?php if (empty($logs)): ?>
        <div class="text-center text-muted py-4">No logs yet.</div>
      <?php endif; ?>
    </div>
  </div>
</div>

<!-- Pagination -->
<div class="d-flex justify-content-between align-items-center mt-3">
  <div class="text-muted small">
    Showing <?= ($offset + 1) ?> - <?= min($offset + $limit, $total) ?> of <?= $total ?>
  </div>
  <div>
    <?php if ($page > 1): ?>
      <a href="?type=<?= urlencode($type) ?>&page=<?= $page - 1 ?>" class="btn btn-sm btn-light me-1">
        <i class="ti ti-chevron-left"></i> Prev
      </a>
    <?php endif; ?>
    <span class="mx-2"><strong><?= $page ?></strong> / <?= $totalPages ?></span>
    <?php if ($page < $totalPages): ?>
      <a href="?type=<?= urlencode($type) ?>&page=<?= $page + 1 ?>" class="btn btn-sm btn-light ms-1">
        Next <i class="ti ti-chevron-right"></i>
      </a>
    <?php endif; ?>
  </div>
</div>

  </div>
</div>
<?php include "partials/footer-scripts.php"; ?>
</body>
</html>
