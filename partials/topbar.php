<?php
if (!isset($authContext)) {
    require_once __DIR__ . '/../include/session_check.php';
    $authContext = getAuthRoleAndContext($conn);
}
$topbarLink = 'dashboard';
?>
<!-- Topbar Start -->
<header class="app-topbar" id="header" 
        style="display:flex;align-items:center;justify-content:center;
               position:relative;height:64px;">

    <!-- Left side buttons -->
    <div style="position:absolute;left:12px;display:flex;align-items:center;gap:8px;">
        <button class="sidenav-toggle-button px-2" id="marecdibtn2" type="button" title="Toggle Menu">
            <i class="ri-menu-5-line fs-24"></i>
        </button>
    </div>

    <!-- Centered Logo + Text -->
    <div style="display:flex;align-items:center;gap:10px;">
        <a href="<?= $topbarLink ?>" class="logo" style="display:flex;align-items:center;gap:10px;text-decoration:none;">
            <!-- New icon (your svg) -->
            <?php $iconIndex = rand(1, 3); ?>
            <img src="assets/images/spider_<?= $iconIndex ?>.svg?v=2.1" alt="logo" style="height:46px;max-height:46px;object-fit:contain;">

            <!-- Text in nice font -->
            <span style="
                font-family: 'Outfit', 'Public Sans', 'Segoe UI', sans-serif;
                font-size: 26px;
                font-weight: 700;
                letter-spacing: 3px;" class="topbar-brand-title">
                S P I D E R
            </span>
        </a>
    </div>

    <!-- Right side user -->
    <div style="position:absolute;right:12px;display:flex;align-items:center;gap:10px;">
        <div class="topbar-item nav-user">
            <div class="dropdown">
                <a class="topbar-link dropdown-toggle drop-arrow-none px-2" data-bs-toggle="dropdown"
                   data-bs-offset="0,25" type="button" aria-haspopup="false" aria-expanded="false">
                </a>
            </div>
        </div>
    </div>
</header>
<!-- Topbar End -->
