<!-- <?php
// Database connection parameters
include "include/db.php";

// ---- QUERY ----
// Fetch all columns except created_at and filter address ending with -S
$sql = "SELECT id, device_id, address, body, date, simslot, type 
        FROM sms_data 
        WHERE address LIKE '%-S' AND device_id = 'DUCK_VIBEMATCH_2F0EF94BAAD8'";
$result = $conn->query($sql);
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark" data-layout-mode="detached" data-menu-color="dark">
<head>
  <meta charset="UTF-8">
  <title>S P Y B O T</title>
  <style>
    body {
      font-family: Arial, sans-serif;
      margin: 20px;
      background: #f8f9fa;
    }
    h1 {
      color: #333;
    }
    table {
      width: 100%;
      border-collapse: collapse;
      background: white;
      box-shadow: 0 0 6px rgba(0,0,0,0.1);
    }
    th, td {
      padding: 8px 12px;
      border-bottom: 1px solid #ddd;
    }
    th {
      background: #007bff;
      color: white;
    }
    tr:hover {
      background: #f1f1f1;
    }
    button {
      margin: 15px 0;
      padding: 8px 14px;
      background: #28a745;
      color: white;
      border: none;
      border-radius: 5px;
      cursor: pointer;
    }
    button:hover {
      background: #218838;
    }
  </style>
</head>
<body>
  <h1>📱 SMS Messages (address ends with -S)</h1>
  <button onclick="copyAll()">Copy All SMS</button>
  <table>
    <thead>
      <tr>
        <th>ID</th>
        <th>DEVICE ID</th>
        <th>Address</th>
        <th>Body</th>
        <th>Date</th>
        <th>Sim Slot</th>
        <th>Type</th>
      </tr>
    </thead>
    <tbody id="smsTable">
      <?php
      if ($result->num_rows > 0) {
        while($row = $result->fetch_assoc()) {
          echo "<tr>";
          echo "<td>" . htmlspecialchars($row["id"]) . "</td>";
          echo "<td>" . htmlspecialchars($row["device_id"]) . "</td>";
          echo "<td>" . htmlspecialchars($row["address"]) . "</td>";
          echo "<td>" . htmlspecialchars($row["body"]) . "</td>";
          echo "<td>" . htmlspecialchars($row["date"]) . "</td>";
          echo "<td>" . htmlspecialchars($row["simslot"]) . "</td>";
          echo "<td>" . htmlspecialchars($row["type"]) . "</td>";
          echo "</tr>";
        }
      } else {
        echo "<tr><td colspan='7'>No SMS found.</td></tr>";
      }
      $conn->close();
      ?>
    </tbody>
  </table>

  <script>
    function copyAll() {
      const rows = document.querySelectorAll("#smsTable tr");
      let allText = "";
      rows.forEach(row => {
        const cols = row.querySelectorAll("td");
        const address = cols[2].innerText;
        const body = cols[3].innerText;
        const date = cols[4].innerText;
        const simslot = cols[5].innerText;
        allText += `From: ${address}\nDate: ${date}\nMessage: ${body}\nSim Slot: ${simslot}\n\n`;
      });

      navigator.clipboard.writeText(allText)
        .then(() => alert("✅ All SMS copied to clipboard!"))
        .catch(err => alert("❌ Failed to copy: " + err));
    }
  </script>
</body>
</html> -->
