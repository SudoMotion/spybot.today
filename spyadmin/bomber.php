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
        header("Location: protected?redirect=bomber");
        exit;
    }
} else {
    if (empty($permissions['menu_bomber'])) {
        header("Location: /spyadmin/upi");
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark">

<head>
    <?php
    $title = "Bomber";
    include "partials/title-meta.php";
    include "partials/head-css.php";
    ?>
</head>

<body>
<div class="wrapper">
    <?php include "partials/topbar.php"; ?>
    <?php $title = "Bomber"; include "partials/sidenav.php"; ?>

    <!-- FORM CARD -->
    <div class="container d-flex justify-content-center align-items-center" style="min-height:85vh;">
        <div class="card shadow-lg border-0 p-4"
             style="width:420px;background:rgba(255,255,255,0.05);backdrop-filter:blur(10px);border-radius:20px;">

            <div class="text-center mb-4">
                <div class="rounded-circle mx-auto d-flex justify-content-center align-items-center"
                     style="height:70px;width:70px;background:linear-gradient(135deg,#ff0066,#ff9900);">
                    <i class="ti ti-bomb text-white" style="font-size:36px;"></i>
                </div>
                <h4 class="mt-3 fw-bold text-white">Bomber</h4>
                <p class="text-white mb-0">Send SMS / Call / WhatsApp</p>
            </div>

            <form id="bomberForm" method="POST">

                <!-- Number -->
                <label class="form-label text-white d-flex align-items-center gap-2">
                    <i class="ti ti-device-mobile" style="font-size:20px;color:#68d1ff;"></i>
                    Target Number
                </label>

                <div class="input-group mb-3">
                    <span class="input-group-text bg-light border-secondary">
                        <i class="ti ti-phone text-info"></i>
                    </span>
                    <input type="number" class="form-control form-control-lg bg-light text-white border-secondary"
                           name="number" id="bomberNumber" placeholder="Enter number" required>

                    <!-- Paste -->
                    <button type="button" class="btn btn-outline-info" id="pasteBomber">
                        <i class="ti ti-clipboard"></i>
                    </button>
                </div>

                <!-- Type -->
                <label class="form-label text-white d-flex align-items-center gap-2">
                    <i class="ti ti-settings" style="font-size:20px;color:#9d7eff;"></i>
                    Select Type
                </label>

                <div class="input-group mb-3">
                    <span class="input-group-text bg-light border-secondary">
                        <i class="ti ti-switch text-purple"></i>
                    </span>

                    <select class="form-select form-select-lg bg-light text-white border-secondary"
                            name="type" id="bomberType">
                        <option value="mass">ALL (SMS + WhatsApp + Calls)</option>
                        <option value="sms">SMS</option>
                        <option value="call">CALL</option>
                        <option value="ap">WHATSAPP</option>
                    </select>
                </div>

                <!-- BUTTONS -->
                <button type="submit" id="startBomberBtn" class="btn btn-lg w-100 text-white fw-bold mb-2"
                        style="background:linear-gradient(135deg,#ff0066,#ff9900);border-radius:12px;">
                    <i class="ti ti-send"></i> Start Bomber
                </button>
                <button type="button" id="stopBomberBtn" class="btn btn-lg w-100 btn-danger fw-bold d-none"
                        style="border-radius:12px;background:rgba(244,63,94,0.2);border-color:#fb7185;color:#fb7185;">
                    <i class="ti ti-player-pause"></i> Stop Bomber
                </button>
            </form>

        </div>
    </div>
</div>

<?php include "partials/footer-scripts.php"; ?>

<!-- JS -->
<script>
document.getElementById("pasteBomber").addEventListener("click", async (event) => {
    event.preventDefault();
    event.stopPropagation();

    try {
        let text = await navigator.clipboard.readText();
        document.getElementById("bomberNumber").value = text.trim();
    } catch {
        showToast("Clipboard access denied!", "error");
    }
});

const startBtn = document.getElementById("startBomberBtn");
const stopBtn = document.getElementById("stopBomberBtn");

// Form submit (Start Bomber)
document.getElementById("bomberForm").addEventListener("submit", function(e){
    e.preventDefault();

    let formData = new FormData(this);
    formData.append("status", "1");

    startBtn.disabled = true;
    startBtn.innerHTML = `<i class='ti ti-loader-3 ti-spin'></i> Starting...`;

    fetch("include/bomber.php", {
        method: "POST",
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        startBtn.disabled = false;
        startBtn.innerHTML = `<i class="ti ti-send"></i> Start Bomber`;

        if (data.success) {
            startBtn.classList.add("d-none");
            stopBtn.classList.remove("d-none");
            showToast("Bomber Started Successfully!", "success");
        } else {
            showToast(data.error || "Failed to start bomber.", "error");
        }
    })
    .catch(err => {
        startBtn.disabled = false;
        startBtn.innerHTML = `<i class="ti ti-send"></i> Start Bomber`;
        showToast("Network Error: Unable to send request.", "error");
    });
});

// Stop Bomber
stopBtn.addEventListener("click", function() {
    let num = document.getElementById("bomberNumber").value.trim();
    let type = document.getElementById("bomberType").value;

    let formData = new FormData();
    formData.append("number", num);
    formData.append("type", type);
    formData.append("status", "0");

    stopBtn.disabled = true;
    stopBtn.innerHTML = `<i class='ti ti-loader-3 ti-spin'></i> Stopping...`;

    fetch("include/bomber.php", {
        method: "POST",
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        stopBtn.disabled = false;
        stopBtn.innerHTML = `<i class="ti ti-player-pause"></i> Stop Bomber`;

        stopBtn.classList.add("d-none");
        startBtn.classList.remove("d-none");

        if (data.success) {
            showToast("Bomber Stopped Successfully!", "success");
        } else {
            showToast(data.error || "Failed to stop bomber.", "error");
        }
    })
    .catch(() => {
        stopBtn.disabled = false;
        stopBtn.innerHTML = `<i class="ti ti-player-pause"></i> Stop Bomber`;
        showToast("Network Error: Unable to send request.", "error");
    });
});

function showToast(message, type="success") {
    Swal.fire({
        toast: true,
        icon: type === "danger" ? "error" : type,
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
