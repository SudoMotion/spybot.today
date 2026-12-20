<?php
require_once 'include/db.php';
require_once 'include/session_check.php';

if (!validateSession($conn)) {
  header("Location: /");
  exit;
}
if (empty($_SESSION['protected_access']) || $_SESSION['protected_access'] !== true) {
  header("Location: protected?redirect=sessions");
  exit;
}
date_default_timezone_set('Asia/Kolkata');

// Pagination setup
$limit = 20;
$page = isset($_GET['page']) ? (int) $_GET['page'] : 1;
if ($page < 1)
  $page = 1;
$offset = ($page - 1) * $limit;

// Count total sessions
$countRes = $conn->query("SELECT COUNT(*) AS cnt FROM sessions WHERE user_type != 'universal'");
$total = $countRes->fetch_assoc()['cnt'];
$totalPages = ceil($total / $limit);

// Fetch sessions with active first, then by created_at
$stmt = $conn->prepare("SELECT * FROM sessions 
                        WHERE user_type != 'universal' 
                        ORDER BY active DESC, created_at DESC 
                        LIMIT ? OFFSET ?");
$stmt->bind_param("ii", $limit, $offset);
$stmt->execute();
$sessions = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$currentSession = $_COOKIE['PHPSESSID'] ?? '';
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark" data-layout-mode="detached" data-menu-color="dark">

<head>
  <?php
  $title = "Sessions";
  include "partials/title-meta.php";
  ?>
  <?php include "partials/head-css.php"; ?>
</head>

<body>
  <div class="wrapper">
    <?php include "partials/topbar.php"; ?>
    <?php $title = "Sessions";
    include "partials/sidenav.php"; ?>

    <div class="page-content p-4">
      <div class="card border shadow-sm">
        <div class="card-body">
          <h5 class="fw-semibold text-uppercase mb-3">
            <i class="ti ti-users text-primary me-2"></i> Sessions
          </h5>

          <div class="table-responsive">
            <table class="table align-middle table-hover mb-0">
              <thead class="table-light text-uppercase">
                <tr>
                  <th style="width:50px;">#</th>
                  <th>User Type</th>
                  <th>IP</th>
                  <th>Agent</th>
                  <th>Created At</th>
                  <th>Status</th>
                  <th class="text-center">Action</th>
                </tr>
              </thead>
              <tbody>
                <?php $no = $offset + 1; ?>
                <?php
                function parseUserAgent($ua)
                {
                  $ua = $ua ?? "";

                  $deviceType = "Unknown";
                  $os = "Unknown OS";
                  $browser = "Unknown Browser";

                  // Detect OS & device type
                  if (stripos($ua, "Windows") !== false) {
                    $os = "Windows";
                    $deviceType = "Desktop";
                  } elseif (stripos($ua, "Linux") !== false) {
                    $os = "Linux";
                    $deviceType = "Desktop";
                  } elseif (stripos($ua, "Mac OS") !== false || stripos($ua, "Macintosh") !== false) {
                    $os = "macOS";
                    $deviceType = "Desktop";
                  } elseif (stripos($ua, "Android") !== false) {
                    $os = "Android";
                    $deviceType = "Mobile";
                  } elseif (stripos($ua, "iPhone") !== false) {
                    $os = "iOS";
                    $deviceType = "Mobile";
                  } elseif (stripos($ua, "iPad") !== false) {
                    $os = "iOS";
                    $deviceType = "Tablet";
                  }

                  // Detect Browser
                  if (preg_match('/Chrome\/([\d\.]+)/i', $ua, $m)) {
                    $browser = "Chrome " . $m[1];
                  } elseif (preg_match('/Firefox\/([\d\.]+)/i', $ua, $m)) {
                    $browser = "Firefox " . $m[1];
                  } elseif (preg_match('/Edg\/([\d\.]+)/i', $ua, $m)) {
                    $browser = "Edge " . $m[1];
                  } elseif (preg_match('/Safari\/([\d\.]+)/i', $ua, $m) && stripos($ua, "Chrome") === false) {
                    $browser = "Safari " . $m[1];
                  }

                  return [$browser, $os, $deviceType];
                }

                foreach ($sessions as $s):
                  $isCurrent = ($s['token'] === $currentSession);
                  ?>
                  <tr class="<?= $isCurrent ? 'table-warning' : '' ?>">
                    <td><?= $no++ ?></td>
                    <td class="fw-semibold text-uppercase">
                      <?php if (strtolower($s['user_type']) === 'admin'): ?>
                        <i class="ti ti-shield text-danger me-1"></i>
                      <?php elseif (strtolower($s['user_type']) === 'staff'): ?>
                        <i class="ti ti-user-check text-primary me-1"></i>
                      <?php else: ?>
                        <i class="ti ti-user text-secondary me-1"></i>
                      <?php endif; ?>
                      <?= htmlspecialchars($s['user_type']) ?>
                      <?php if ($isCurrent): ?>
                        <span class="badge bg-info ms-2">Current</span>
                      <?php endif; ?>
                    </td>

                    <td><i class="ti ti-world text-muted me-1"></i>127.0.0.1</td>

                    <?php list($browser, $os, $deviceType) = parseUserAgent($s['agent']); ?>
                    <td>
                      <i
                        class="ti <?= $deviceType === 'Mobile' ? 'ti-device-mobile' : ($deviceType === 'Tablet' ? 'ti-device-tablet' : 'ti-device-laptop') ?> text-muted me-1"></i>
                      <?= htmlspecialchars($browser) ?>
                      <span class="badge bg-light text-dark ms-2"><?= htmlspecialchars($os) ?></span>
                      <span class="badge bg-secondary ms-2"><?= $deviceType ?></span>
                    </td>

                    <td><i
                        class="ti ti-clock text-muted me-1"></i><?= date("d M Y • h:i A", strtotime($s['created_at'])) ?>
                    </td>

                    <td>
                      <?= $s['active']
                        ? "<span class='badge bg-success px-3 py-1'>Active</span>"
                        : "<span class='badge bg-danger px-3 py-1'>Inactive</span>" ?>
                    </td>

                    <td class="text-center">
                      <?php if ($s['active']): ?>
                        <button class="btn btn-outline-warning btn-sm me-2 revoke-btn"
                          data-token="<?= htmlspecialchars($s['token']) ?>" title="Logout User">
                          <i class="ti ti-logout"></i>
                        </button>
                        <button class="btn btn-outline-danger btn-sm delete-btn"
                          data-token="<?= htmlspecialchars($s['token']) ?>" title="Delete Session">
                          <i class="ti ti-trash"></i>
                        </button>
                      <?php else: ?>
                        <button class="btn btn-outline-danger btn-sm delete-btn"
                          data-token="<?= htmlspecialchars($s['token']) ?>" title="Delete Session">
                          <i class="ti ti-trash"></i>
                        </button>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
                <?php if (empty($sessions)): ?>
                  <tr>
                    <td colspan="7" class="text-center text-muted py-4">No sessions found.</td>
                  </tr>
                <?php endif; ?>
              </tbody>
            </table>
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
            <a href="?page=<?= $page - 1 ?>" class="btn btn-sm btn-light me-1">
              <i class="ti ti-chevron-left"></i> Prev
            </a>
          <?php endif; ?>
          <span class="mx-2"><strong><?= $page ?></strong> / <?= $totalPages ?></span>
          <?php if ($page < $totalPages): ?>
            <a href="?page=<?= $page + 1 ?>" class="btn btn-sm btn-light ms-1">
              Next <i class="ti ti-chevron-right"></i>
            </a>
          <?php endif; ?>
        </div>
      </div>

    </div>
  </div>
  <?php include "partials/footer-scripts.php"; ?>
  <script>
    document.querySelectorAll('.revoke-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        const token = btn.dataset.token;

        Swal.fire({
          title: 'Revoke Session',
          text: 'Enter your 6-digit Google Authenticator code to confirm:',
          input: 'text',
          inputAttributes: {
            maxlength: 6,
            autocapitalize: 'off',
            autocorrect: 'off',
            inputmode: 'numeric',
            placeholder: '● ● ● ● ● ●',
            style: 'text-align: center; letter-spacing: 0.4rem; font-size: 1.4rem; font-weight: 700;'
          },
          showCancelButton: true,
          confirmButtonText: 'Revoke',
          confirmButtonColor: '#d33',
          preConfirm: (code) => {
            if (!/^\d{6}$/.test(code)) {
              Swal.showValidationMessage('Please enter a valid 6-digit code');
              return false;
            }
            return fetch("include/revoke_session.php", {
              method: "POST",
              headers: { "Content-Type": "application/x-www-form-urlencoded" },
              body: `token=${encodeURIComponent(token)}&code=${encodeURIComponent(code)}&action=revoke`
            })
              .then(r => r.json())
              .then(res => {
                if (!res.success) throw new Error(res.message || 'Failed');
                return res;
              })
              .catch(err => {
                Swal.showValidationMessage("Error: " + err.message);
              });
          }
        }).then(result => {
          if (result.isConfirmed) {
            Swal.fire("Revoked!", "Session has been logged out.", "success")
              .then(() => location.reload());
          }
        });
      });
    }); 
    document.querySelectorAll('.delete-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        const token = btn.dataset.token;

        Swal.fire({
          title: 'Delete Session',
          text: 'This will permanently remove the session record. Enter your 6-digit Google Authenticator code to confirm:',
          icon: 'warning',
          input: 'text',
          inputAttributes: {
            maxlength: 6,
            autocapitalize: 'off',
            autocorrect: 'off',
            inputmode: 'numeric',
            placeholder: '● ● ● ● ● ●',
            style: 'text-align: center; letter-spacing: 0.4rem; font-size: 1.4rem; font-weight: 700;'
          },
          showCancelButton: true,
          confirmButtonText: 'Delete',
          confirmButtonColor: '#d33',
          preConfirm: (code) => {
            code = (code || '').trim();
            if (!/^\d{6}$/.test(code)) {
              Swal.showValidationMessage('Enter a valid 6-digit code');
              return false;
            }
            return fetch("include/revoke_session.php", {
              method: "POST",
              headers: { "Content-Type": "application/x-www-form-urlencoded" },
              body: `token=${encodeURIComponent(token)}&code=${encodeURIComponent(code)}&action=delete`
            })
              .then(r => r.json())
              .then(res => {
                if (!res.success) throw new Error(res.message || 'Delete failed');
                return res;
              })
              .catch(err => {
                Swal.showValidationMessage("Error: " + err.message);
              });
          }
        }).then(result => {
          if (result.isConfirmed) {
            Swal.fire("Deleted!", "Session removed successfully.", "success")
              .then(() => location.reload());
          }
        });
      });
    });
  </script>
</body>

</html>