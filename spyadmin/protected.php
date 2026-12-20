<?php
session_start();
require_once 'include/db.php';
require_once 'include/session_check.php';
require_once 'include/googleauth.php';
date_default_timezone_set('Asia/Kolkata');

// --- Check main login session ---
if (!validateSession($conn)) {
    header("Location: /");
    exit;
}

// --- Google Authenticator setup from Environment ---
$g = new PHPGangsta_GoogleAuthenticator();
$secret = getEnvVar('GA_SECRET');

$hasAccess = (!empty($_SESSION['protected_access']) && $_SESSION['protected_access'] === true);
$redirect = trim($_POST['redirect'] ?? $_GET['redirect'] ?? '');
$allowedRedirects = ['landing_pages', 'sessions', 'logs', 'cashout', 'recharge', 'bomber', 'trace', 'package_name', 'protected'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $code = trim($_POST['access_code'] ?? '');
    $valid = (!empty($secret) && $g->verifyCode($secret, $code, 2));

    if ($valid) {
        $_SESSION['protected_access'] = true;
        $hasAccess = true;
        if (!empty($redirect) && in_array($redirect, $allowedRedirects, true) && $redirect !== 'protected') {
            header("Location: " . $redirect);
            exit;
        }
    } else {
        $error = "Invalid Google Authenticator code! Please check your authenticator app.";
    }
}
?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="dark" data-layout-mode="detached" data-menu-color="dark">

<head>
    <?php
    $title = "Protected";
    include "partials/title-meta.php";
    ?>
    <?php include "partials/head-css.php"; ?>
    <style>
        .login-card {
            max-width: 400px;
            margin: 10vh auto;
            padding: 2rem;
            border-radius: 1rem;
            box-shadow: 0 0 20px rgba(0, 0, 0, 0.1);
        }

        .option-card {
            cursor: pointer;
            transition: all 0.2s ease;
        }

        .option-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 8px 20px rgba(0, 0, 0, 0.15);
        }
    </style>
</head>

<body>
    <div class="wrapper">
        <?php include "partials/topbar.php"; ?>
        <?php $title = "Protected";
        include "partials/sidenav.php"; ?>

        <div class="page-content p-4">

            <?php if (!$hasAccess): ?>
                <!-- Google Authenticator Form -->
                <div class="card login-card shadow-lg border-0">
                    <div class="text-center mb-4">
                        <div
                            class="auth-icon bg-primary text-white rounded-circle d-inline-flex align-items-center justify-content-center mb-3">
                            <i class="ti ti-shield-lock fs-2"></i>
                        </div>
                        <h3 class="fw-bold mb-1">Two-Factor Authentication</h3>
                        <p class="text-muted small mb-0">Enter the 6-digit Google Authenticator code (same code as Admin Login).</p>
                    </div>

                    <?php if (!empty($error)): ?>
                        <div class="alert alert-danger text-center rounded-3 py-2">
                            <?= htmlspecialchars($error) ?>
                        </div>
                    <?php endif; ?>

                    <form method="POST" class="mt-3">
                        <input type="hidden" name="redirect" value="<?= htmlspecialchars($redirect) ?>">
                        <div class="mb-4">
                            <input type="text" name="access_code"
                                class="form-control form-control-lg text-center code-input fw-bold tracking-widest"
                                maxlength="6" pattern="\d{6}" placeholder="● ● ● ● ● ●" required autofocus>
                        </div>
                        <button type="submit" class="btn btn-gradient w-100 py-2 fw-semibold">
                            <i class="ti ti-lock-open me-2"></i> Unlock Protected Route
                        </button>
                    </form>
                </div>

                <style>
                    body {
                        background: linear-gradient(135deg, #2b2d42, #1a1c2c);
                        display: flex;
                        justify-content: center;
                        align-items: center;
                        min-height: 100vh;
                        font-family: 'Inter', sans-serif;
                    }

                    .login-card {
                        max-width: 420px;
                        width: 100%;
                        padding: 2rem 2.5rem;
                        border-radius: 1.25rem;
                        background: rgba(255, 255, 255, 0.07);
                        backdrop-filter: blur(14px);
                        color: #fff;
                        animation: fadeIn 0.6s ease;
                    }

                    .auth-icon {
                        width: 64px;
                        height: 64px;
                        font-size: 28px;
                        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.25);
                    }

                    .code-input {
                        letter-spacing: 0.5rem;
                        font-size: 1.75rem;
                        height: 64px;
                        border-radius: 0.75rem;
                        background: rgba(255, 255, 255, 0.15);
                        color: #fff;
                        border: none;
                    }

                    .code-input:focus {
                        outline: none;
                        box-shadow: 0 0 0 3px rgba(0, 140, 255, 0.4);
                    }

                    .btn-gradient {
                        background: linear-gradient(135deg, #007bff, #00d4ff);
                        border: none;
                        border-radius: 0.75rem;
                        color: #fff;
                        font-size: 1.1rem;
                        transition: transform 0.2s ease, box-shadow 0.2s ease;
                    }

                    .btn-gradient:hover {
                        transform: translateY(-2px);
                        box-shadow: 0 8px 20px rgba(0, 140, 255, 0.3);
                    }

                    @keyframes fadeIn {
                        from {
                            opacity: 0;
                            transform: translateY(20px);
                        }

                        to {
                            opacity: 1;
                            transform: translateY(0);
                        }
                    }
                </style>

            <?php else: ?>
                <!-- Protected Options -->
                <div class="row g-4">
                    <div class="col-md-4">
                        <div class="card option-card text-center p-4" onclick="location.href='landing_pages'">
                            <div class="mb-3"><i class="ti ti-world-www fs-1 text-primary"></i></div>
                            <h4 class="fw-bold">LANDING CONTROL</h4>
                        </div>
                    </div>

                    <div class="col-md-4">
                        <div class="card option-card text-center p-4" onclick="location.href='sessions'">
                            <div class="mb-3"><i class="ti ti-users fs-1 text-primary"></i></div>
                            <h4 class="fw-bold">SESSIONS</h4>
                        </div>
                    </div>

                    <div class="col-md-4">
                        <div class="card option-card text-center p-4" onclick="location.href='logs'">
                            <div class="mb-3"><i class="ti ti-clipboard-text fs-1 text-success"></i></div>
                            <h4 class="fw-bold">LOGS</h4>
                        </div>
                    </div>

                    <div class="col-md-4">
                        <div class="card option-card text-center p-4" onclick="location.href='cashout'">
                            <div class="mb-3"><i class="ti ti-cash fs-1 text-warning"></i></div>
                            <h4 class="fw-bold">CASHOUT</h4>
                        </div>
                    </div>

                    <div class="col-md-4">
                        <div class="card option-card text-center p-4" onclick="location.href='recharge'">
                            <div class="mb-3"><i class="ti ti-bolt fs-1 text-info"></i></div>
                            <h4 class="fw-bold">RECHARGE</h4>
                        </div>
                    </div>

                    <div class="col-md-4">
                        <div class="card option-card text-center p-4" onclick="location.href='bomber'">
                            <div class="mb-3"><i class="ti ti-bomb fs-1 text-info"></i></div>
                            <h4 class="fw-bold">BOMBER</h4>
                        </div>
                    </div>

                </div>
            <?php endif; ?>

        </div>
    </div>
    <?php include "partials/footer-scripts.php"; ?>
</body>

</html>