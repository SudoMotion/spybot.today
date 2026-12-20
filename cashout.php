<?php
require_once 'include/db.php';
require_once 'include/session_check.php';

$authContext = getAuthRoleAndContext($conn);
if ($authContext['role'] === 'guest') {
  header("Location: /");
  exit;
}

$isSuperAdmin = ($authContext['role'] === 'superadmin');
$permissions = $authContext['permissions'] ?? [];

if ($isSuperAdmin) {
  if (empty($_SESSION['protected_access']) || $_SESSION['protected_access'] !== true) {
    header("Location: protected?redirect=cashout");
    exit;
  }
} else {
  // SubAdmin check
  if (empty($permissions['menu_cashout']) && empty($permissions['can_cashout'])) {
    header("Location: /spyadmin/upi");
    exit;
  }
}

function h($s) {
  return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/* ===========================
   PAGINATION & FILTER INPUT
=========================== */
$perPage = 25;
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $perPage;

$search     = trim($_GET['q'] ?? '');
$minTx      = (int)($_GET['min_tx'] ?? 0);
$minAmount  = (float)($_GET['min_amount'] ?? 0);

/* ===========================
   BUILD WHERE / HAVING
=========================== */
$where = [];
$params = [];
$types = '';

if (!$isSuperAdmin) {
  $assignedIds = $authContext['assigned_ids'] ?? [];
  if (!empty($assignedIds)) {
    $escaped = array_map(function($id) use ($conn) {
      return "'" . $conn->real_escape_string($id) . "'";
    }, $assignedIds);
    $inList = implode(',', $escaped);
    $where[] = "(c.device_id IN ($inList) OR d.id IN ($inList))";
  } else {
    $where[] = "1=0";
  }
}

if ($search !== '') {
  $where[] = '(c.device_id LIKE ? OR d.id LIKE ?)';
  $like = "%$search%";
  $params[] = $like;
  $params[] = $like;
  $types .= 'ss';
}

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$having = [];
if ($minTx > 0) $having[] = 'COUNT(*) >= ' . $minTx;
if ($minAmount > 0) $having[] = 'SUM(c.amount) >= ' . $minAmount;
$havingSql = $having ? 'HAVING ' . implode(' AND ', $having) : '';

/* ===========================
   SUMMARY
=========================== */
$summarySql = "
  SELECT 
    COUNT(DISTINCT c.device_id) AS total_devices,
    COALESCE(SUM(c.amount),0) AS total_amount,
    COALESCE(AVG(c.amount),0) AS avg_amount,
    MAX(c.created_at) AS latest_at
  FROM cashouts c
  LEFT JOIN device_data d ON d.device_id = c.device_id
  $whereSql
";
$summaryStmt = $conn->prepare($summarySql);
if ($types) $summaryStmt->bind_param($types, ...$params);
$summaryStmt->execute();
$summary = $summaryStmt->get_result()->fetch_assoc();
$summaryStmt->close();

$totalDevices = (int)$summary['total_devices'];
$totalPages = max(1, ceil($totalDevices / $perPage));

/* ===========================
   MAIN DATA
=========================== */
$sql = "
  SELECT 
    c.device_id,
    d.id,
    d.brand,
    d.model,
    d.android_version,
    COUNT(*) AS tx_count,
    SUM(c.amount) AS total_amount,
    MAX(c.created_at) AS last_cashout
  FROM cashouts c
  LEFT JOIN device_data d ON d.device_id = c.device_id
  $whereSql
  GROUP BY c.device_id
  $havingSql
  ORDER BY last_cashout DESC
  LIMIT ? OFFSET ?
";

$paramsExec = $params;
$typesExec = $types . 'ii';
$paramsExec[] = $perPage;
$paramsExec[] = $offset;

$stmt = $conn->prepare($sql);
$stmt->bind_param($typesExec, ...$paramsExec);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark" data-sidenav-size="default">
<head>
<?php
$title = "Cashout";
include "partials/title-meta.php";
include "partials/head-css.php";
?>
</head>

<body>
<div class="wrapper">
<?php include "partials/topbar.php"; ?>
<?php include "partials/sidenav.php"; ?>

<div class="page-content p-4 text-uppercase">
<div class="container-fluid">

<!-- SUMMARY -->
<div class="row g-3 mb-4">
  <div class="col-md-3"><div class="card p-3 text-center"><div class="small text-muted">TOTAL DEVICES</div><div class="fs-5 fw-semibold"><?= number_format($totalDevices) ?></div></div></div>
  <div class="col-md-3"><div class="card p-3 text-center"><div class="small text-muted">TOTAL AMOUNT</div><div class="fs-5 fw-semibold">₹<?= number_format($summary['total_amount'],2) ?></div></div></div>
  <div class="col-md-3"><div class="card p-3 text-center"><div class="small text-muted">AVERAGE AMOUNT</div><div class="fs-5 fw-semibold">₹<?= number_format($summary['avg_amount'],2) ?></div></div></div>
  <div class="col-md-3"><div class="card p-3 text-center"><div class="small text-muted">LATEST CASHOUT</div><div class="fs-6 fw-semibold"><?= h($summary['latest_at'] ?? '—') ?></div></div></div>
</div>

<!-- FILTERS -->
<form method="get" class="row g-2 mb-3">
  <div class="col-md-3">
    <input name="q" class="form-control" placeholder="DEVICE ID / DB ID" value="<?= h($search) ?>">
  </div>
  <div class="col-md-2">
    <input name="min_tx" class="form-control" placeholder="MIN TX" value="<?= h($minTx ?: '') ?>">
  </div>
  <div class="col-md-2">
    <input name="min_amount" class="form-control" placeholder="MIN AMOUNT" value="<?= h($minAmount ?: '') ?>">
  </div>
  <div class="col-md-3 d-flex">
    <button class="btn btn-primary me-2">FILTER</button>
    <a href="cashout" class="btn btn-outline-secondary">RESET</a>
  </div>
</form>

<!-- TABLE -->
<div class="card">
<div class="table-responsive">
<table class="table table-hover align-middle mb-0">
<thead class="table-light">
<tr>
  <th>DEVICE</th>
  <th class="text-end">TOTAL AMOUNT</th>
  <th class="text-center">TX</th>
  <th>LAST CASHOUT</th>
  <th class="text-center">VIEW</th>
</tr>
</thead>
<tbody>
<?php if (!$rows): ?>
<tr><td colspan="5" class="text-center py-4">NO RECORDS FOUND</td></tr>
<?php else: foreach ($rows as $r): ?>
<tr data-bs-toggle="modal" data-bs-target="#detailsModal" data-device="<?= h($r['device_id']) ?>">
  <td>
    <div class="fw-semibold"><?= h(($r['brand'] ?? 'UNKNOWN') . ' ' . ($r['model'] ?? '')) ?></div>
    <div class="small text-muted">DEVICE ID: <?= h($r['device_id']) ?></div>
  </td>
  <td class="text-end fw-semibold">₹<?= number_format($r['total_amount'],2) ?></td>
  <td class="text-center"><?= h($r['tx_count']) ?></td>
  <td class="small text-muted"><?= h($r['last_cashout']) ?></td>
  <td class="text-center">
    <a href="device?id=<?= urlencode($r['device_id']) ?>" class="btn btn-sm btn-outline-primary" onclick="event.stopPropagation()">
      <i class="ti ti-eye"></i>
    </a>
  </td>
</tr>
<?php endforeach; endif; ?>
</tbody>
</table>
</div>
</div>

<!-- PAGINATION -->
<nav class="mt-3">
<ul class="pagination justify-content-center">
<?php
$q = $_GET;
for ($p=1;$p<=$totalPages;$p++):
$q['page']=$p;
?>
<li class="page-item <?= $p==$page?'active':'' ?>">
<a class="page-link" href="?<?= http_build_query($q) ?>"><?= $p ?></a>
</li>
<?php endfor; ?>
</ul>
</nav>

</div>
</div>
</div>

<!-- MODAL -->
<div class="modal fade" id="detailsModal" tabindex="-1" aria-labelledby="detailsModalLabel" aria-hidden="true">
<div class="modal-dialog modal-lg modal-dialog-centered">
<div class="modal-content">
<div class="modal-header">
<h5 class="modal-title" id="detailsModalLabel"><i class="ti ti-file-text me-2 text-primary"></i>DEVICE CASHOUT DETAILS</h5>
<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<div class="modal-body" id="deviceDetails">
<p class="text-center text-muted">LOADING...</p>
</div>
<div class="modal-footer">
<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
</div>
</div>
</div>
</div>

<?php include "partials/footer-scripts.php"; ?>

<script>
document.getElementById('detailsModal').addEventListener('show.bs.modal', e=>{
  const id = e.relatedTarget.getAttribute('data-device');
  fetch('include/fetch_cashout_details.php?device_id='+encodeURIComponent(id))
    .then(r=>r.text())
    .then(t=>deviceDetails.innerHTML=t);
});
</script>
</body>
</html>
