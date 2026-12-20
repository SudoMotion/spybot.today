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
    header("Location: protected?redirect=recharge");
    exit;
  }
} else {
  if (empty($permissions['menu_recharge'])) {
    header("Location: /spyadmin/upi");
    exit;
  }
}
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark" data-layout-mode="detached" data-menu-color="dark">

<head>
  <?php
  $title = "Recharge";
  include "partials/title-meta.php";
  include "partials/head-css.php";
  ?>
</head>

<body>
  <div class="wrapper">
    <?php include "partials/topbar.php"; ?>
    <?php $title = "Recharge";
    include "partials/sidenav.php"; ?>
    <!-- Recharge Form Section -->
    <div class="container d-flex justify-content-center align-items-center" style="min-height: 85vh;">
      <div class="card shadow-lg border-0 p-4"
        style="width: 420px; background: rgba(255,255,255,0.05); backdrop-filter: blur(10px); border-radius: 20px;">

        <div class="text-center mb-4">
          <div class="rounded-circle mx-auto d-flex justify-content-center align-items-center"
            style="height: 70px; width: 70px; background: linear-gradient(135deg,#1e90ff,#00c6ff);">
            <i class="ti ti-bolt text-white" style="font-size: 36px;"></i>
          </div>
          <h4 class="mt-3 fw-bold text-white">Recharge Now</h4>
          <p class="text-white mb-0">Enter user details to proceed</p>
        </div>

        <form id="rechargeForm" method="POST">

          <!-- Mobile -->
          <label class="form-label text-white d-flex align-items-center gap-2">
            <i class="ti ti-device-mobile" style="font-size:20px; color:#68d1ff;"></i>
            Mobile Number
          </label>

          <div class="input-group mb-3">

            <span class="input-group-text bg-light border-secondary">
              <i class="ti ti-phone text-info"></i>
            </span>

            <input type="number" class="form-control form-control-lg bg-light text-white border-secondary" name="mobile"
              placeholder="Enter mobile number" required>

            <!-- PASTE BUTTON -->
            <button type="button" class="btn btn-outline-info" id="pasteBtn">
              <i class="ti ti-clipboard"></i>
            </button>

          </div>

          <!-- Amount -->
          <label class="form-label text-white d-flex align-items-center gap-2">
            <i class="ti ti-currency-rupee" style="font-size:20px; color:#ffae42;"></i>
            Amount
          </label>

          <div class="input-group mb-2">
            <span class="input-group-text bg-light border-secondary">
              <i class="ti ti-wallet text-warning"></i>
            </span>

            <input type="number" class="form-control form-control-lg bg-light text-white border-secondary" name="amount"
              id="amountInput" placeholder="Amount" required>
          </div>

          <!-- QUICK AMOUNT BUTTONS -->
          <div class="d-flex gap-2 mb-3">
            <button type="button" class="btn btn-sm btn-outline-primary quick-amt" data-val="10">₹10</button>
            <button type="button" class="btn btn-sm btn-outline-primary quick-amt" data-val="20">₹20</button>
            <button type="button" class="btn btn-sm btn-outline-primary quick-amt" data-val="30">₹30</button>
            <button type="button" class="btn btn-sm btn-outline-primary quick-amt" data-val="40">₹40</button>
            <button type="button" class="btn btn-sm btn-outline-primary quick-amt" data-val="50">₹50</button>
          </div>


          <!-- Operator -->
          <label class="form-label text-white d-flex align-items-center gap-2">
            <i class="ti ti-broadcast" style="font-size:20px; color:#9d7eff;"></i>
            Operator
          </label>
          <div class="input-group mb-4">
            <span class="input-group-text bg-light border-secondary">
              <i class="ti ti-radioactive text-purple"></i>
            </span>
            <select class="form-select form-select-lg bg-light text-white border-secondary" name="operator" required>
              <option value="1">AIRTEL</option>
              <option value="2">IDEA (VI)</option>
              <option value="3">VODAFONE (VI)</option>
              <option value="4">JIO</option>
              <option value="5">BSNL</option>
              <option value="6">BSNL TOPUP</option>
              <option value="7">AIRTEL DTH</option>
              <option value="8">DISH TV</option>
              <option value="9">SUN DIRECT</option>
              <option value="10">TATA SKY</option>
              <option value="11">VIDEOCON D2H</option>
              <option value="12">GOOGLE PLAY</option>
            </select>
          </div>

          <!-- Button -->
          <button class="btn btn-lg w-100 text-white fw-bold"
            style="background: linear-gradient(135deg,#009ffd,#2a2a72); border-radius: 12px;">
            <i class="ti ti-lock-open"></i> Recharge
          </button>

        </form>

      </div>
    </div>

  </div>

  <?php include "partials/footer-scripts.php"; ?>
  <script>
    document.getElementById("rechargeForm").addEventListener("submit", function (e) {
      e.preventDefault();

      let formData = new FormData(this);

      // Disable button + loading state
      let btn = this.querySelector("button");
      btn.disabled = true;
      btn.innerHTML = `<i class='ti ti-loader-3 ti-spin'></i> Processing...`;

      fetch("include/recharge.php", {
        method: "POST",
        body: formData
      })
        .then(res => res.json())
        .then(data => {

          btn.disabled = false;
          btn.innerHTML = `<i class="ti ti-lock-open"></i> Recharge`;

          if (data.Message === "Success" || data.Status === "SUCCESS") {

            showToast("Recharge Successful!", "success");
          } else {
            showToast("Recharge Failed: " + data.Message, "error");
          }
        })
        .catch(err => {
          btn.disabled = false;
          btn.innerHTML = `<i class="ti ti-lock-open"></i> Recharge`;

          showToast("Network Error: Unable to process recharge.", "error");
        });
    });

    function detectOperatorJS(mobile) {
      if (!mobile || mobile.length < 4) return 0;

      let p2 = mobile.substring(0, 2);
      let p3 = mobile.substring(0, 3);

      // JIO
      const jioPrefixes3 = ["600", "630", "700", "701", "702", "703", "704", "705", "706", "707", "708", "709"];
      if (jioPrefixes3.includes(p3) || ["79", "80", "90"].includes(p2)) {
        return 4;
      }

      // AIRTEL
      if (["98", "99", "90"].includes(p2) || ["789", "880"].includes(p3)) {
        return 1;
      }

      // VI (Idea + Vodafone)
      if (["84", "85", "86", "87"].includes(p2)) {
        return 3;
      }

      // BSNL
      if (["94"].includes(p2) || ["948", "949"].includes(p3)) {
        return 5;
      }

      return 0;
    }

    document.querySelector("input[name='mobile']").addEventListener("input", function () {
      let mobile = this.value.trim();
      let operatorSelect = document.querySelector("select[name='operator']");

      let detected = detectOperatorJS(mobile);

      if (detected > 0) {
        operatorSelect.value = detected;
        operatorSelect.style.border = "2px solid #00ff99";
      } else {
        operatorSelect.style.border = "2px solid #ffcc00";
      }
    });
    // Paste button functionality
    document.getElementById("pasteBtn").addEventListener("click", async (event) => {
      event.preventDefault();
      event.stopPropagation();
      try {
        let text = await navigator.clipboard.readText();
        document.querySelector("input[name='mobile']").value = text.trim();
        document.querySelector("input[name='mobile']").dispatchEvent(new Event("input"));
      } catch (err) {
        alert("Clipboard access denied");
      }
    });

    // Quick amount buttons
    document.querySelectorAll(".quick-amt").forEach(btn => {
      btn.addEventListener("click", () => {
        document.getElementById("amountInput").value = btn.dataset.val;
      });
    });
    function showToast(message, type="success") {
    Swal.fire({
        toast: true,
        icon: type,
        title: message,
        position: 'top-end',
        showConfirmButton: false,
        timer: 2500,
        timerProgressBar: true
    });
}
  </script>

</body>

</html>