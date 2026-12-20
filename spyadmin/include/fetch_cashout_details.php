<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/session_check.php';
requireAdminSession($conn);

$device_id = $_GET['device_id'] ?? '';
if ($device_id === '') {
  echo '<p class="text-center text-danger">INVALID DEVICE</p>';
  exit;
}

$stmt = $conn->prepare("SELECT cashout_id, amount, created_at FROM cashouts WHERE device_id = ? ORDER BY created_at DESC");
$stmt->bind_param('s', $device_id);
$stmt->execute();
$res = $stmt->get_result();

if ($res->num_rows === 0) {
  echo '<p class="text-center py-3">NO CASHOUTS FOUND</p>';
} else {
  echo '<table class="table table-sm table-bordered align-middle text-uppercase">';
  echo '<thead class="table-light"><tr><th>CASHOUT ID</th><th class="text-end">AMOUNT</th><th>CREATED AT</th></tr></thead><tbody>';
  while ($r = $res->fetch_assoc()) {
    echo '<tr>';
    echo '<td>' . htmlspecialchars($r['cashout_id']) . '</td>';
    echo '<td class="text-end fw-semibold">' . number_format((float)$r['amount'], 2) . '</td>';
    echo '<td class="text-muted small">' . htmlspecialchars($r['created_at']) . '</td>';
    echo '</tr>';
  }
  echo '</tbody></table>';
}
$stmt->close();
?>
