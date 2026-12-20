<?php
// Sites/APIs to check
$currentHost = $_SERVER['HTTP_HOST'] ?? 'spybot.today';
$proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') ? 'https' : 'http';
$tunnelUrl = (strpos($currentHost, 'localhost') !== false || strpos($currentHost, '127.0.0.1') !== false)
  ? 'https://spybot.today'
  : ($proto . '://' . $currentHost);

$sites = [
  "Landing (Fans)" => "https://vibematch.fans",
  "Landing (Link)" => "https://vibematch.link",
  "Admin Panel"    => $tunnelUrl . "/",
  "API Gateway"    => $tunnelUrl . "/api.php"
];

// Timeout for curl (seconds)
$timeout = 10;

// Function to check site and SSL
function checkSite($url, $timeout)
{
  $ch = curl_init($url);
  curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
  curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
  curl_setopt($ch, CURLOPT_NOBODY, true);
  curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
  curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);  // check SSL cert validity
  curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
  curl_exec($ch);
  $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $err = curl_errno($ch);
  $sslVerify = ($err === 0);
  if (PHP_VERSION_ID < 80000 && is_resource($ch)) {
    @curl_close($ch);
  }

  if ($err) {
    return ["status" => false, "ssl" => false];
  }
  return [
    "status" => ($httpCode > 0 && $httpCode < 500),
    "ssl" => $sslVerify
  ];
}
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark" data-layout-mode="detached" data-menu-color="dark">

<head>
  <meta charset="UTF-8">
  <title>S P Y B O T</title>
  <style>
    body {
      font-family: 'Segoe UI', Tahoma, sans-serif;
      background: #0d1117;
      color: #eee;
      text-align: center;
      padding: 40px;
    }

    h1 {
      margin-bottom: 20px;
      color: #58a6ff;
    }

    table {
      margin: auto;
      border-collapse: collapse;
      width: 75%;
      background: #161b22;
      border-radius: 10px;
      overflow: hidden;
      box-shadow: 0 0 20px rgba(0, 0, 0, 0.5);
    }

    th,
    td {
      padding: 16px;
      border-bottom: 1px solid #30363d;
    }

    th {
      background: #21262d;
      color: #bbb;
      text-transform: uppercase;
      font-size: 13px;
      letter-spacing: 1px;
    }

    td {
      font-size: 15px;
    }

    td.online {
      color: #4CAF50;
      font-weight: bold;
    }

    td.offline {
      color: #F44336;
      font-weight: bold;
    }

    td.ssl-ok {
      color: #4CAF50;
    }

    td.ssl-bad {
      color: #F39C12;
    }

    .status-dot {
      height: 12px;
      width: 12px;
      border-radius: 50%;
      display: inline-block;
      margin-right: 6px;
    }

    .dot-online {
      background: #4CAF50;
    }

    .dot-offline {
      background: #F44336;
    }
  </style>
  <meta http-equiv="refresh" content="60"> <!-- auto-refresh every 60s -->
</head>

<body>
  <h1>🌐 Server Status</h1>
  <table>
    <tr>
      <th>Website / API</th>
      <th>Status</th>
      <th>SSL</th>
    </tr>
    <?php foreach ($sites as $name => $url):
      $result = checkSite($url, $timeout);
      ?>
      <tr>
        <td><?= htmlspecialchars($name) ?></td>
        <td class="<?= $result['status'] ? 'online' : 'offline' ?>">
          <span class="status-dot <?= $result['status'] ? 'dot-online' : 'dot-offline' ?>"></span>
          <?= $result['status'] ? "Online" : "Offline" ?>
        </td>
        <td class="<?= $result['ssl'] ? 'ssl-ok' : 'ssl-bad' ?>">
          <?= $result['ssl'] ? "Valid 🔒" : "Invalid ⚠️" ?>
        </td>
      </tr>
    <?php endforeach; ?>
  </table>
  <p style="margin-top:20px; font-size:12px; color:#666;">Last updated: <?= date("Y-m-d H:i:s") ?></p>
</body>

</html>