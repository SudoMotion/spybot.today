<!-- Theme Config Js -->
<?php
if (!empty($conn) && function_exists('getAuthRoleAndContext')) {
    $currentSubCtx = getAuthRoleAndContext($conn);
    if (!empty($currentSubCtx['id']) && empty($currentSubCtx['is_superadmin'])) {
        $pLockId = (int)$currentSubCtx['id'];
        echo "<script>
        (function() {
            try {
                const k = 'player_lock_{$pLockId}';
                const m = document.cookie.match(new RegExp('(?:^|; )' + k + '=([^;]*)'));
                if (m && m[1]) {
                    localStorage.setItem(k, decodeURIComponent(m[1]));
                } else {
                    const s = localStorage.getItem(k);
                    if (s) {
                        document.cookie = k + '=' + encodeURIComponent(s) + '; path=/; max-age=31536000; SameSite=Lax';
                    }
                }
            } catch(e) {}
        })();
        </script>";
    }
}
?>
<script src="/assets/js/config.js"></script>

<!-- Preconnect for Instant Font Loading -->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

<!-- Vendor css -->
<link href="/assets/css/vendor.min.css" rel="stylesheet" type="text/css" />

<!-- App css -->
<link href="/assets/css/app.min.css" rel="stylesheet" type="text/css" id="app-style" />

<!-- Icons css -->
<link href="/assets/css/icons.min.css" rel="stylesheet" type="text/css" />
<link href="/assets/css/spyadmin-custom.css?v=1" rel="stylesheet" type="text/css" />
<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700;800&family=Public+Sans:ital,wght@0,300;0,400;0,500;0,600;0,700;1,400&display=swap" rel="stylesheet">

<style>
/* 🚀 HARDWARE-ACCELERATED ULTRA-SMOOTH RENDERING & MODERN UI ENHANCEMENTS */
*, *::before, *::after {
    box-sizing: border-box;
}
html {
    scroll-behavior: smooth;
}
body {
    -webkit-font-smoothing: antialiased;
    -moz-osx-font-smoothing: grayscale;
    text-rendering: optimizeLegibility;
    font-family: 'Public Sans', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif !important;
}

h1, h2, h3, h4, h5, h6, .brand-text, .header-title {
    font-family: 'Outfit', 'Public Sans', -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif !important;
}

/* Glassmorphism & Micro-Interactions on Stat Cards */
.card, .stat-card {
    border-radius: 14px !important;
    background: rgba(15, 23, 42, 0.88) !important;
    backdrop-filter: blur(14px) !important;
    border: 1px solid rgba(255, 255, 255, 0.08) !important;
    box-shadow: 0 4px 20px -2px rgba(0, 0, 0, 0.45) !important;
    transition: transform 0.22s cubic-bezier(0.16, 1, 0.3, 1), box-shadow 0.22s cubic-bezier(0.16, 1, 0.3, 1), border-color 0.2s ease !important;
    transform: translateZ(0);
}
.card:hover, .stat-card:hover {
    border-color: rgba(56, 189, 248, 0.45) !important;
    box-shadow: 0 12px 30px -4px rgba(0, 0, 0, 0.65), 0 0 20px rgba(56, 189, 248, 0.15) !important;
    transform: translateY(-3px) translateZ(0);
}

/* Smooth Table Row Animations & Left Accent */
.table tbody tr {
    transition: background-color 0.18s ease, border-left-color 0.18s ease !important;
    border-left: 3px solid transparent;
}
.table tbody tr:hover {
    background-color: rgba(56, 189, 248, 0.07) !important;
    border-left-color: #38bdf8 !important;
}

/* Sleek Dark Scrollbar */
::-webkit-scrollbar {
    width: 6px;
    height: 6px;
}
::-webkit-scrollbar-track {
    background: #090d16;
}
::-webkit-scrollbar-thumb {
    background: #1e293b;
    border-radius: 6px;
    transition: background 0.2s ease;
}
::-webkit-scrollbar-thumb:hover {
    background: #00d2ff;
}

/* Button Click Tactile Feedback */
.btn {
    transition: transform 0.15s ease, box-shadow 0.15s ease, filter 0.15s ease !important;
}
.btn:active {
    transform: scale(0.97) !important;
}
/* Dark Theme Select & Option Dropdown Fix */
.form-select,
.form-select option,
select.form-control,
select.form-control option,
select option {
    background-color: #1e293b !important;
    color: #f8fafc !important;
}
.form-select:focus,
select.form-control:focus {
    background-color: #1e293b !important;
    color: #ffffff !important;
    border-color: #38bdf8 !important;
    box-shadow: 0 0 0 0.25rem rgba(56, 189, 248, 0.25) !important;
}
.form-select option:checked,
.form-select option:hover,
select option:checked,
select option:hover {
    background-color: #2563eb !important;
    color: #ffffff !important;
}

/* High-contrast styling for warning badges in dark theme */
.badge.bg-warning,
.badge.bg-warning.text-dark,
.badge.bg-warning.text-light,
.badge-no-pin {
    background-color: #f59e0b !important;
    color: #000000 !important;
    font-weight: 700 !important;
    letter-spacing: 0.5px;
}

/* ======================================================== */
/* 🌟 DARK MODE SWEETALERT2 TOAST & POPUP STYLING          */
/* ======================================================== */
/* Toast Container position & spacing */
body.swal2-toast-shown .swal2-container {
    background: transparent !important;
    background-color: transparent !important;
    backdrop-filter: none !important;
    -webkit-backdrop-filter: none !important;
    box-shadow: none !important;
    pointer-events: none !important;
    padding: 16px !important;
    z-index: 999999 !important;
}

/* Toast Popup Card */
.swal2-popup.swal2-toast,
div:where(.swal2-container) div:where(.swal2-popup).swal2-toast {
    margin-top: 55px !important;
    background: #141c2c !important;
    background-color: #141c2c !important;
    border: 1px solid rgba(255, 255, 255, 0.15) !important;
    border-radius: 12px !important;
    box-shadow: 0 10px 30px -5px rgba(0, 0, 0, 0.8), 0 0 1px 1px rgba(255, 255, 255, 0.08) !important;
    backdrop-filter: blur(12px) !important;
    padding: 12px 18px !important;
    display: flex !important;
    align-items: center !important;
    gap: 10px !important;
    color: #ffffff !important;
    opacity: 1 !important;
    pointer-events: auto !important;
    z-index: 999999 !important;
}

/* Toast Title & Text */
.swal2-popup.swal2-toast .swal2-title,
div:where(.swal2-container) .swal2-toast h2:where(.swal2-title) {
    color: #ffffff !important;
    font-size: 0.925rem !important;
    font-weight: 600 !important;
    letter-spacing: 0.25px !important;
    margin: 0 !important;
    padding: 0 !important;
    line-height: 1.4 !important;
    text-align: left !important;
}

.swal2-popup.swal2-toast .swal2-html-container,
div:where(.swal2-container) .swal2-toast div:where(.swal2-html-container) {
    color: #cbd5e1 !important;
    font-size: 0.85rem !important;
    font-weight: 500 !important;
    letter-spacing: 0.2px !important;
    margin: 2px 0 0 0 !important;
    padding: 0 !important;
    line-height: 1.4 !important;
    text-align: left !important;
}

/* Toast Icons - Unified Dark Mode Icons */
.swal2-popup.swal2-toast .swal2-icon,
div:where(.swal2-container) .swal2-toast div:where(.swal2-icon) {
    font-size: 13px !important;
    width: 2em !important;
    min-width: 2em !important;
    height: 2em !important;
    margin: 0 10px 0 0 !important;
    border: none !important;
    box-sizing: content-box !important;
}

/* Success Toast */
.swal2-popup.swal2-toast.swal2-icon-success,
div:where(.swal2-container) div:where(.swal2-popup).swal2-toast.swal2-icon-success {
    border-color: rgba(34, 197, 94, 0.35) !important;
    box-shadow: 0 10px 30px -5px rgba(0, 0, 0, 0.7), 0 0 14px rgba(34, 197, 94, 0.15) !important;
}
.swal2-popup.swal2-toast .swal2-icon.swal2-success {
    border: none !important;
    position: relative !important;
    width: 2em !important;
    min-width: 2em !important;
    height: 2em !important;
    font-size: 13px !important;
    box-sizing: content-box !important;
}
.swal2-popup.swal2-toast .swal2-icon.swal2-success .swal2-success-ring {
    position: absolute !important;
    top: 0 !important;
    left: 0 !important;
    width: 2em !important;
    height: 2em !important;
    border: 0.18em solid #22c55e !important;
    border-radius: 50% !important;
    box-sizing: border-box !important;
    margin: 0 !important;
    z-index: 2 !important;
}
.swal2-popup.swal2-toast .swal2-icon.swal2-success [class^=swal2-success-line] {
    position: absolute !important;
    display: block !important;
    height: 0.22em !important;
    border-radius: 0.1em !important;
    background-color: #22c55e !important;
    z-index: 3 !important;
}
.swal2-popup.swal2-toast .swal2-icon.swal2-success [class^=swal2-success-line][class$=tip] {
    top: 1.08em !important;
    left: 0.22em !important;
    width: 0.72em !important;
    transform: rotate(45deg) !important;
    animation: swal2-toast-animate-success-line-tip 0.6s !important;
}
.swal2-popup.swal2-toast .swal2-icon.swal2-success [class^=swal2-success-line][class$=long] {
    top: 0.92em !important;
    right: 0.22em !important;
    width: 1.25em !important;
    transform: rotate(-45deg) !important;
    animation: swal2-toast-animate-success-line-long 0.6s !important;
}
.swal2-popup.swal2-toast .swal2-icon.swal2-success [class^=swal2-success-circular-line],
.swal2-popup.swal2-toast .swal2-icon.swal2-success .swal2-success-fix {
    display: none !important;
}

@keyframes swal2-toast-animate-success-line-tip {
    0% { top: 0.56em; left: 0.06em; width: 0; }
    54% { top: 0.12em; left: 0.12em; width: 0; }
    70% { top: 0.62em; left: -0.2em; width: 1.4em; }
    84% { top: 1.0em; left: 0.65em; width: 0.5em; }
    100% { top: 1.08em; left: 0.22em; width: 0.72em; }
}
@keyframes swal2-toast-animate-success-line-long {
    0% { top: 1.6em; right: 1.3em; width: 0; }
    65% { top: 1.2em; right: 0.9em; width: 0; }
    84% { top: 0.92em; right: 0.1em; width: 1.1em; }
    100% { top: 0.92em; right: 0.22em; width: 1.25em; }
}

/* Error Toast */
.swal2-popup.swal2-toast.swal2-icon-error,
div:where(.swal2-container) div:where(.swal2-popup).swal2-toast.swal2-icon-error {
    border-color: rgba(239, 68, 68, 0.35) !important;
    box-shadow: 0 10px 30px -5px rgba(0, 0, 0, 0.7), 0 0 14px rgba(239, 68, 68, 0.15) !important;
}
.swal2-popup.swal2-toast .swal2-icon.swal2-error {
    width: 2em !important;
    min-width: 2em !important;
    height: 2em !important;
    font-size: 13px !important;
    border: 0.18em solid #ef4444 !important;
    border-radius: 50% !important;
    color: #ef4444 !important;
    box-sizing: border-box !important;
    position: relative !important;
    margin: 0 10px 0 0 !important;
}
.swal2-popup.swal2-toast .swal2-icon.swal2-error .swal2-x-mark {
    position: relative !important;
    display: block !important;
    width: 100% !important;
    height: 100% !important;
}
.swal2-popup.swal2-toast .swal2-icon.swal2-error [class^=swal2-x-mark-line] {
    position: absolute !important;
    top: 0.78em !important;
    width: 1.15em !important;
    height: 0.2em !important;
    border-radius: 0.1em !important;
    background-color: #ef4444 !important;
}
.swal2-popup.swal2-toast .swal2-icon.swal2-error [class^=swal2-x-mark-line][class$=left] {
    left: 0.25em !important;
    transform: rotate(45deg) !important;
}
.swal2-popup.swal2-toast .swal2-icon.swal2-error [class^=swal2-x-mark-line][class$=right] {
    right: 0.25em !important;
    transform: rotate(-45deg) !important;
}

/* Warning Toast */
.swal2-popup.swal2-toast.swal2-icon-warning,
div:where(.swal2-container) div:where(.swal2-popup).swal2-toast.swal2-icon-warning {
    border-color: rgba(245, 158, 11, 0.35) !important;
    box-shadow: 0 10px 30px -5px rgba(0, 0, 0, 0.7), 0 0 14px rgba(245, 158, 11, 0.15) !important;
}
.swal2-popup.swal2-toast .swal2-icon.swal2-warning {
    border: 0.18em solid #f59e0b !important;
    color: #f59e0b !important;
}

/* Info Toast */
.swal2-popup.swal2-toast.swal2-icon-info,
div:where(.swal2-container) div:where(.swal2-popup).swal2-toast.swal2-icon-info {
    border-color: rgba(14, 165, 233, 0.35) !important;
    box-shadow: 0 10px 30px -5px rgba(0, 0, 0, 0.7), 0 0 14px rgba(14, 165, 233, 0.15) !important;
}
.swal2-popup.swal2-toast .swal2-icon.swal2-info {
    border: 0.18em solid #0ea5e9 !important;
    color: #0ea5e9 !important;
}

/* Toast Close Button */
.swal2-popup.swal2-toast .swal2-close {
    color: #94a3b8 !important;
    font-size: 1.4rem !important;
    line-height: 1 !important;
    margin: 0 !important;
    padding: 0 4px !important;
    outline: none !important;
    box-shadow: none !important;
}
.swal2-popup.swal2-toast .swal2-close:hover {
    color: #ffffff !important;
}

/* ======================================================== */
/* 🌟 UNIFIED MODAL SYSTEM (BOOTSTRAP & SWEETALERT2)        */
/* ======================================================== */

html {
    scrollbar-gutter: stable;
}

html, body {
    background-color: #0b0f19 !important;
}

body.modal-open {
    padding-right: 0 !important;
}

.modal-backdrop {
    background: rgba(7, 11, 20, 0.78) !important;
    background-color: rgba(7, 11, 20, 0.78) !important;
    backdrop-filter: blur(10px) !important;
    -webkit-backdrop-filter: blur(10px) !important;
    transition: opacity 0.22s ease-out !important;
}

.modal-backdrop.fade {
    opacity: 0 !important;
}

.modal-backdrop.show {
    opacity: 1 !important;
}

.modal {
    background: transparent !important;
    background-color: transparent !important;
}

.modal.fade .modal-dialog {
    transition: transform 0.22s cubic-bezier(0.16, 1, 0.3, 1), opacity 0.2s ease-out !important;
    transform: scale(0.96) translateY(-8px) !important;
    opacity: 0 !important;
}

.modal.show .modal-dialog {
    transform: scale(1) translateY(0) !important;
    opacity: 1 !important;
}

/* Eliminate SweetAlert2 bounce/jerk (swal2-show) */
.swal2-show {
    animation: swalFadeIn 0.22s cubic-bezier(0.16, 1, 0.3, 1) !important;
}
.swal2-hide {
    animation: swalFadeOut 0.16s ease-out !important;
}
@keyframes swalFadeIn {
    0% { opacity: 0; transform: scale(0.96) translateY(-8px); }
    100% { opacity: 1; transform: scale(1) translateY(0); }
}
@keyframes swalFadeOut {
    0% { opacity: 1; transform: scale(1) translateY(0); }
    100% { opacity: 0; transform: scale(0.96) translateY(-8px); }
}

.modal-dialog {
    margin: 1.75rem auto;
}

.modal-content {
    background: #141c2c !important;
    background-color: #141c2c !important;
    border: 1px solid rgba(255, 255, 255, 0.12) !important;
    border-radius: 16px !important;
    box-shadow: 0 25px 60px -10px rgba(0, 0, 0, 0.85), 0 0 1px 1px rgba(255, 255, 255, 0.08) !important;
    color: #f1f5f9 !important;
    overflow: hidden !important;
    padding: 0 !important;
}

.modal-header {
    background: #141c2a !important;
    border-bottom: 1px solid rgba(255, 255, 255, 0.08) !important;
    padding: 16px 24px !important;
    margin: 0 !important;
    width: 100% !important;
    box-sizing: border-box !important;
    display: flex !important;
    align-items: center !important;
    justify-content: space-between !important;
}

.modal-title {
    color: #ffffff !important;
    font-size: 1.18rem !important;
    font-weight: 700 !important;
    letter-spacing: 0.35px !important;
    margin: 0 !important;
    line-height: 1.4 !important;
    text-align: left !important;
    display: flex !important;
    align-items: center !important;
    gap: 10px !important;
}

.modal-title i,
.modal-title .ti,
.modal-header .modal-title i,
.modal-header .modal-title .ti,
.modal-header i {
    font-size: 1.75rem !important;
    line-height: 1 !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    vertical-align: middle !important;
    flex-shrink: 0 !important;
}

.modal-header .btn-close {
    background: transparent !important;
    color: #94a3b8 !important;
    filter: invert(1) grayscale(100%) brightness(180%) !important;
    opacity: 0.7 !important;
    font-size: 0.9rem !important;
    padding: 6px !important;
    margin: 0 !important;
    border-radius: 6px !important;
    transition: opacity 0.15s ease, transform 0.15s ease, background 0.15s ease !important;
    outline: none !important;
    box-shadow: none !important;
}

.modal-header .btn-close:hover {
    opacity: 1 !important;
    color: #ffffff !important;
    transform: scale(1.1) !important;
    background: rgba(255, 255, 255, 0.08) !important;
}

.modal-body {
    padding: 24px !important;
    color: #cbd5e1 !important;
    font-size: 0.925rem !important;
    line-height: 1.5 !important;
    background: #141c2c !important;
}

/* Unified Form Controls in Modals */
.modal-body .form-control,
.modal-body .form-select,
.modal-body textarea,
.modal-body input[type="text"],
.modal-body input[type="number"],
.modal-body input[type="tel"],
.modal-body input[type="url"],
.modal-body input[type="password"] {
    background: rgba(255, 255, 255, 0.05) !important;
    background-color: rgba(255, 255, 255, 0.05) !important;
    border: 1px solid rgba(255, 255, 255, 0.14) !important;
    color: #ffffff !important;
    border-radius: 8px !important;
    font-size: 0.925rem !important;
    padding: 9px 13px !important;
    line-height: 1.45 !important;
    transition: border-color 0.15s ease, box-shadow 0.15s ease, background 0.15s ease !important;
}

.modal-body .form-control:focus,
.modal-body .form-select:focus,
.modal-body textarea:focus,
.modal-body input:focus {
    background: rgba(255, 255, 255, 0.08) !important;
    border-color: #38bdf8 !important;
    box-shadow: 0 0 0 3px rgba(56, 189, 248, 0.25) !important;
    color: #ffffff !important;
    outline: none !important;
}

.modal-body .form-control::placeholder,
.modal-body textarea::placeholder {
    color: #64748b !important;
    opacity: 0.85 !important;
}

.modal-body .form-label {
    color: #e2e8f0 !important;
    font-weight: 600 !important;
    font-size: 0.85rem !important;
    margin-bottom: 6px !important;
    letter-spacing: 0.2px !important;
}

/* Modal Alerts / Messages */
.modal .alert.d-none,
.alert.d-none,
.modal .alert:empty,
.alert:empty {
    display: none !important;
    padding: 0 !important;
    margin: 0 !important;
    border: none !important;
    height: 0 !important;
    min-height: 0 !important;
}

.modal .alert,
.modal .alert:not(.d-none):not(:empty) {
    border-radius: 10px !important;
    padding: 12px 16px !important;
    font-size: 0.875rem !important;
    line-height: 1.5 !important;
    margin-bottom: 16px !important;
    display: block !important;
    text-align: left !important;
}

.modal .alert i,
.modal .alert:not(.d-none):not(:empty) i {
    font-size: 1.15rem !important;
    vertical-align: -2px !important;
    margin-right: 6px !important;
    display: inline-block !important;
}

.modal .alert strong,
.modal .alert:not(.d-none):not(:empty) strong {
    display: inline !important;
    margin-right: 4px !important;
}

.modal .alert-danger {
    background: rgba(239, 68, 68, 0.12) !important;
    border: 1px solid rgba(239, 68, 68, 0.35) !important;
    color: #fca5a5 !important;
}

.modal .alert-warning {
    background: rgba(245, 158, 11, 0.12) !important;
    border: 1px solid rgba(245, 158, 11, 0.35) !important;
    color: #fde68a !important;
}

.modal .alert-info {
    background: rgba(14, 165, 233, 0.12) !important;
    border: 1px solid rgba(14, 165, 233, 0.35) !important;
    color: #7dd3fc !important;
}

.modal .alert-success {
    background: rgba(34, 197, 94, 0.12) !important;
    border: 1px solid rgba(34, 197, 94, 0.35) !important;
    color: #86efac !important;
}

.modal-footer {
    background: rgba(0, 0, 0, 0.18) !important;
    border-top: 1px solid rgba(255, 255, 255, 0.08) !important;
    padding: 14px 24px !important;
    margin: 0 !important;
    width: 100% !important;
    box-sizing: border-box !important;
    display: flex !important;
    align-items: center !important;
    justify-content: flex-end !important;
    gap: 12px !important;
}

.modal-footer .btn {
    border-radius: 8px !important;
    font-size: 0.9rem !important;
    font-weight: 600 !important;
    padding: 8px 20px !important;
    min-height: 38px !important;
    outline: none !important;
    box-shadow: 0 2px 4px rgba(0, 0, 0, 0.25) !important;
    transition: all 0.15s ease !important;
    margin: 0 !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 6px !important;
}

.modal-footer .btn:hover {
    transform: translateY(-1px) !important;
    filter: brightness(1.08) !important;
}

.modal-footer .btn-light,
.modal-footer .btn-secondary,
.modal-footer .btn-outline-secondary {
    background: #252f40 !important;
    background-color: #252f40 !important;
    border: 1px solid rgba(255, 255, 255, 0.14) !important;
    color: #cbd5e1 !important;
    font-weight: 500 !important;
}

.modal-footer .btn-light:hover,
.modal-footer .btn-secondary:hover,
.modal-footer .btn-outline-secondary:hover {
    background: #334155 !important;
    background-color: #334155 !important;
    color: #ffffff !important;
    border-color: rgba(255, 255, 255, 0.25) !important;
}

.modal-footer .btn-primary {
    background-color: #2563eb !important;
    border: 1px solid #2563eb !important;
    color: #ffffff !important;
}

.modal-footer .btn-danger {
    background-color: #dc2626 !important;
    border: 1px solid #dc2626 !important;
    color: #ffffff !important;
}

.modal-footer .btn-success {
    background-color: #16a34a !important;
    border: 1px solid #16a34a !important;
    color: #ffffff !important;
}

.modal-footer .btn-info {
    background-color: #0284c7 !important;
    border: 1px solid #0284c7 !important;
    color: #ffffff !important;
}

/* High-contrast hover for edit & warning action buttons (ensures pencil icon is bold black on yellow) */
.btn-outline-warning:hover,
.btn-outline-warning:focus,
.btn-outline-warning:active,
.btn-edit-player:hover,
.btn-edit-player:focus,
.btn-edit-player:active {
    background-color: #f59e0b !important;
    border-color: #f59e0b !important;
    color: #000000 !important;
}

.btn-outline-warning:hover i,
.btn-outline-warning:focus i,
.btn-outline-warning:active i,
.btn-edit-player:hover i,
.btn-edit-player:focus i,
.btn-edit-player:active i {
    color: #000000 !important;
    font-weight: 700 !important;
}

/* Card Header Action Buttons (Refresh, Add Player, etc.) - Equal Height & Centering */
.card-header .btn-light:not(.btn-sm):not(.input-group *),
.card-header .btn-primary:not(.btn-sm):not(.input-group *) {
    min-height: 38px !important;
    height: 38px !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
}

/* ======================================================== */
/* 🌟 SWEETALERT2 NON-TOAST POPUPS (SAME STRUCTURE)         */
/* ======================================================== */

body:not(.swal2-toast-shown) div:where(.swal2-container).swal2-backdrop-show {
    background: rgba(7, 11, 20, 0.78) !important;
    backdrop-filter: blur(10px) !important;
    -webkit-backdrop-filter: blur(10px) !important;
    opacity: 1 !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) {
    display: flex !important;
    flex-direction: column !important;
    width: 460px !important;
    max-width: 92vw !important;
    background: #141c2c !important;
    background-color: #141c2c !important;
    border: 1px solid rgba(255, 255, 255, 0.12) !important;
    border-radius: 16px !important;
    box-shadow: 0 25px 60px -10px rgba(0, 0, 0, 0.85), 0 0 1px 1px rgba(255, 255, 255, 0.08) !important;
    color: #f1f5f9 !important;
    overflow: hidden !important;
    padding: 0 !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) h2.swal2-title {
    order: 1 !important;
    background: #141c2a !important;
    border-bottom: 1px solid rgba(255, 255, 255, 0.08) !important;
    padding: 16px 24px !important;
    margin: 0 !important;
    width: 100% !important;
    box-sizing: border-box !important;
    display: flex !important;
    align-items: center !important;
    justify-content: flex-start !important;
    color: #ffffff !important;
    font-size: 1.15rem !important;
    font-weight: 600 !important;
    letter-spacing: 0.25px !important;
    line-height: 1.4 !important;
    text-align: left !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) h2.swal2-title:empty,
div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) h2.swal2-title[style*="display: none"] {
    display: none !important;
    border-bottom: none !important;
    padding: 0 !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-close {
    position: absolute !important;
    top: 14px !important;
    right: 16px !important;
    font-size: 1.4rem !important;
    line-height: 1 !important;
    width: 30px !important;
    height: 30px !important;
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
    border-radius: 6px !important;
    z-index: 10 !important;
    background: transparent !important;
    color: #94a3b8 !important;
    opacity: 0.7 !important;
    border: none !important;
    outline: none !important;
    box-shadow: none !important;
    transition: opacity 0.15s ease, transform 0.15s ease, color 0.15s ease, background 0.15s ease !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-close:hover {
    opacity: 1 !important;
    color: #ffffff !important;
    transform: scale(1.1) !important;
    background: rgba(255, 255, 255, 0.08) !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-icon {
    order: 2 !important;
    margin: 22px auto 8px auto !important;
    transform: scale(0.9) !important;
}

/* Fix SweetAlert2 Modal Success Icon Cut / Broken Ring & Connect Checkmark Lines */
div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-icon.swal2-success {
    border: 0.25em solid #22c55e !important;
    border-radius: 50% !important;
    box-sizing: content-box !important;
    position: relative !important;
    background: transparent !important;
    width: 5em !important;
    height: 5em !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-icon.swal2-success .swal2-success-ring {
    display: none !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-icon.swal2-success [class^="swal2-success-circular-line"],
div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-icon.swal2-success .swal2-success-fix {
    display: none !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-icon.swal2-success [class^="swal2-success-line"] {
    background-color: #22c55e !important;
    height: 0.3125em !important;
    border-radius: 0.125em !important;
    z-index: 2 !important;
    display: block !important;
    position: absolute !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-icon.swal2-success .swal2-success-line-tip {
    top: 2.875em !important;
    left: 0.8125em !important;
    width: 1.75em !important;
    transform: rotate(45deg) !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-icon.swal2-success .swal2-success-line-long {
    top: 2.375em !important;
    right: 0.5em !important;
    width: 2.9375em !important;
    transform: rotate(-45deg) !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-html-container {
    order: 3 !important;
    margin: 0 !important;
    padding: 16px 24px 20px 24px !important;
    color: #cbd5e1 !important;
    font-size: 0.925rem !important;
    line-height: 1.5 !important;
    text-align: center !important;
    box-sizing: border-box !important;
    width: 100% !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-html-container:empty {
    padding: 0 !important;
    margin: 0 !important;
}

/* Unified 2FA / TOTP / Code Inputs */
div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-file,
div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-select,
div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-range,
div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-radio,
div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-checkbox {
    display: none !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-textarea[style*="display: none"] {
    display: none !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-textarea {
    order: 4 !important;
    width: 90% !important;
    max-width: 95% !important;
    margin: 12px auto !important;
    background: #0f172a !important;
    border: 1px solid #334155 !important;
    color: #f8fafc !important;
    border-radius: 8px !important;
    font-size: 0.95rem !important;
    padding: 10px 12px !important;
    outline: none !important;
    resize: none !important;
    box-sizing: border-box !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-input,
#deleteDeviceModal #deleteTotpCode,
#deleteTotpCode:not([class*="swal2"]),
#totpCode,
#unholdTotpCode,
#protected2faCodeInput,
.auth-code-input {
    height: 50px !important;
    width: 240px !important;
    max-width: 90% !important;
    margin: 8px auto 16px auto !important;
    padding: 0 12px !important;
    font-size: 1.45rem !important;
    font-weight: 700 !important;
    text-align: center !important;
    letter-spacing: 6px !important;
    box-sizing: border-box !important;
    background: rgba(255, 255, 255, 0.05) !important;
    border: 1px solid rgba(255, 255, 255, 0.18) !important;
    color: #ffffff !important;
    border-radius: 10px !important;
    display: block !important;
    outline: none !important;
    transition: all 0.2s ease !important;
}

#deleteDeviceModal #deleteTotpCode::placeholder,
#deleteTotpCode::placeholder,
#totpCode::placeholder,
#unholdTotpCode::placeholder,
#protected2faCodeInput::placeholder,
.auth-code-input::placeholder {
    color: #64748b !important;
    opacity: 0.8 !important;
    letter-spacing: 6px !important;
    font-size: 1.25rem !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-input[style*="display: none"] {
    display: none !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-input {
    order: 4 !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-input:focus,
#deleteTotpCode:focus,
#totpCode:focus,
#protected2faCodeInput:focus,
.auth-code-input:focus {
    background: rgba(255, 255, 255, 0.08) !important;
    border-color: #38bdf8 !important;
    box-shadow: 0 0 0 3px rgba(56, 189, 248, 0.28) !important;
    color: #ffffff !important;
    outline: none !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-validation-message {
    order: 5 !important;
    margin: 0 auto 14px auto !important;
    background: transparent !important;
    color: #ef4444 !important;
    font-size: 0.85rem !important;
    font-weight: 600 !important;
    padding: 0 16px !important;
    justify-content: center !important;
    text-align: center !important;
    line-height: 1.4 !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-actions {
    order: 6 !important;
    background: rgba(0, 0, 0, 0.18) !important;
    border-top: 1px solid rgba(255, 255, 255, 0.08) !important;
    padding: 14px 24px !important;
    margin: 0 !important;
    width: 100% !important;
    box-sizing: border-box !important;
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 12px !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-actions:has(.swal2-cancel) {
    justify-content: flex-end !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-cancel {
    order: 1 !important;
}
div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-confirm {
    order: 2 !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-styled {
    border-radius: 8px !important;
    font-size: 0.9rem !important;
    font-weight: 600 !important;
    padding: 8px 20px !important;
    min-height: 38px !important;
    outline: none !important;
    box-shadow: 0 2px 4px rgba(0, 0, 0, 0.25) !important;
    transition: all 0.15s ease !important;
    margin: 0 !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-styled:hover {
    transform: translateY(-1px) !important;
    filter: brightness(1.08) !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-cancel.swal2-styled {
    background: #252f40 !important;
    background-color: #252f40 !important;
    border: 1px solid rgba(255, 255, 255, 0.14) !important;
    color: #cbd5e1 !important;
    font-weight: 500 !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-cancel.swal2-styled:hover {
    background: #334155 !important;
    background-color: #334155 !important;
    color: #ffffff !important;
    border-color: rgba(255, 255, 255, 0.25) !important;
}

div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-confirm.swal2-styled {
    background-color: #2563eb;
    border-color: #2563eb;
    color: #ffffff !important;
}
div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-confirm.swal2-styled[style*="112, 102, 224"],
div:where(.swal2-container) div:where(.swal2-popup):not(.swal2-toast) .swal2-confirm.swal2-styled[style*="#7066e0"] {
    background-color: #2563eb !important;
    border-color: #2563eb !important;
}

/* ======================================================== */
/* 🌟 UNIFIED ERROR STYLING                                 */
/* ======================================================== */
.text-danger,
.error-text,
.invalid-feedback,
.device-error-text {
    color: #ef4444 !important;
    font-size: 0.85rem !important;
    font-weight: 600 !important;
    line-height: 1.4 !important;
    letter-spacing: 0.2px !important;
}

.alert-danger {
    background: rgba(239, 68, 68, 0.12) !important;
    border: 1px solid rgba(239, 68, 68, 0.35) !important;
    color: #fca5a5 !important;
    border-radius: 10px !important;
    font-size: 0.875rem !important;
    line-height: 1.45 !important;
    padding: 12px 16px !important;
}

/* ======================================================== */
/* 🌟 WRONG PIN & NOTE BADGE STYLING                       */
/* ======================================================== */
.badge-wrong-pin {
    display: inline-flex !important;
    align-items: center !important;
    gap: 5px !important;
    background: rgba(239, 68, 68, 0.16) !important;
    color: #f87171 !important;
    border: 1px solid rgba(239, 68, 68, 0.38) !important;
    padding: 3px 9px !important;
    border-radius: 6px !important;
    font-size: 11.5px !important;
    font-weight: 600 !important;
    line-height: 1.3 !important;
    letter-spacing: 0.3px !important;
    box-shadow: 0 0 10px rgba(239, 68, 68, 0.15) !important;
    transition: all 0.2s ease !important;
    width: fit-content !important;
    white-space: nowrap !important;
}

.badge-wrong-pin:hover {
    background: rgba(239, 68, 68, 0.24) !important;
    border-color: rgba(239, 68, 68, 0.55) !important;
    box-shadow: 0 0 14px rgba(239, 68, 68, 0.3) !important;
    color: #fca5a5 !important;
}

.badge-wrong-pin i {
    font-size: 12px !important;
    color: #f87171 !important;
    vertical-align: middle;
}

.note-container {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    max-width: 100%;
}

.note-container .edit-note {
    opacity: 0.65;
    transition: opacity 0.2s ease, color 0.2s ease;
    color: #94a3b8 !important;
    text-decoration: none;
    font-size: 13px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
}

.note-container:hover .edit-note,
.note-container .edit-note:hover {
    opacity: 1;
    color: #38bdf8 !important;
}

.topbar-brand-title {
    color: #ffffff !important;
}
html[data-bs-theme=light] .topbar-brand-title {
    color: #0f172a !important;
}

/* ======================================================== */
/* 🌟 ULTIMATE MODERN SIDEBAR: EXPANDED & CONDENSED MODES   */
/* ======================================================== */

@keyframes flyoutScaleIn {
    0% {
        opacity: 0;
        transform: translateY(-50%) scale(0.95);
    }
    100% {
        opacity: 1;
        transform: translateY(-50%) scale(1);
    }
}

@keyframes flyoutCardIn {
    0% {
        opacity: 0;
        transform: translateX(-6px) scale(0.98);
    }
    100% {
        opacity: 1;
        transform: translateX(0) scale(1);
    }
}

/* 1. Global Sidenav Menu Container */
.sidenav-menu {
    background: #0f172a !important; /* Deep modern navy-slate */
    border-right: 1px solid rgba(255, 255, 255, 0.08) !important;
    box-shadow: 4px 0 24px rgba(0, 0, 0, 0.35) !important;
    transition: width 0.25s cubic-bezier(0.4, 0, 0.2, 1), transform 0.25s ease !important;
    z-index: 1002 !important;
}

/* Mobile & Tablet Sidenav / Backdrop Overrides */
@media (max-width: 1140px) {
    html.sidebar-enable .sidenav-menu {
        z-index: 1060 !important;
        margin-left: 0 !important;
        opacity: 1 !important;
        visibility: visible !important;
        pointer-events: auto !important;
    }
    html:not(.sidebar-enable) .sidenav-menu {
        pointer-events: none !important;
    }
    #custom-backdrop, .offcanvas-backdrop {
        z-index: 1045 !important;
    }
    html:not(.sidebar-enable) #custom-backdrop,
    html:not(.sidebar-enable) .offcanvas-backdrop {
        display: none !important;
        opacity: 0 !important;
        pointer-events: none !important;
    }
}

html:not([data-sidenav-size=condensed]) .sidenav-menu [data-simplebar] {
    height: calc(100vh - 148px) !important;
    overflow-y: auto !important;
    overflow-x: hidden !important;
    scrollbar-width: thin !important;
    scrollbar-color: rgba(255, 255, 255, 0.12) transparent !important;
}

html:not([data-sidenav-size=condensed]) .sidenav-menu [data-simplebar]::-webkit-scrollbar {
    width: 4px !important;
}

html:not([data-sidenav-size=condensed]) .sidenav-menu [data-simplebar]::-webkit-scrollbar-thumb {
    background: rgba(255, 255, 255, 0.15) !important;
    border-radius: 4px !important;
}

/* Brand Header */
.sidenav-brand-header {
    height: 64px !important;
    display: flex !important;
    align-items: center !important;
    justify-content: space-between !important;
    padding: 0 16px !important;
    border-bottom: 1px solid rgba(255, 255, 255, 0.06) !important;
    background: rgba(15, 23, 42, 0.98) !important;
    position: relative !important;
}

.sidenav-brand-header .logo {
    display: flex !important;
    align-items: center !important;
    text-decoration: none !important;
}

.sidenav-brand-header .brand-text {
    font-family: 'Outfit', 'Public Sans', sans-serif !important;
    font-size: 19px !important;
    font-weight: 700 !important;
    letter-spacing: 2px !important;
    color: #ffffff !important;
    text-shadow: 0 0 10px rgba(56, 189, 248, 0.3) !important;
}

.sidenav-brand-header .sidenav-toggle-button {
    background: transparent !important;
    border: none !important;
    color: #94a3b8 !important;
    cursor: pointer !important;
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
    padding: 6px !important;
    border-radius: 8px !important;
    transition: all 0.2s ease !important;
}

.sidenav-brand-header .sidenav-toggle-button:hover {
    background: rgba(255, 255, 255, 0.08) !important;
    color: #38bdf8 !important;
}

/* ======================================================== */
/* 2. EXPANDED SIDEBAR STYLING                              */
/* ======================================================== */
html:not([data-sidenav-size=condensed]) .sidenav-menu {
    width: 245px !important;
}

html:not([data-sidenav-size=condensed]) .page-content,
html:not([data-sidenav-size=condensed]) .app-topbar {
    margin-left: 245px !important;
    transition: margin-left 0.25s cubic-bezier(0.4, 0, 0.2, 1) !important;
}

html:not([data-sidenav-size=condensed]) .logo-sm {
    display: none !important;
}

html:not([data-sidenav-size=condensed]) .logo-lg {
    display: flex !important;
}

html:not([data-sidenav-size=condensed]) .side-nav {
    padding: 10px 0 !important;
}

html:not([data-sidenav-size=condensed]) .side-nav > .side-nav-item {
    padding: 2px 10px !important;
}

html:not([data-sidenav-size=condensed]) .side-nav > .side-nav-item > .side-nav-link {
    display: flex !important;
    align-items: center !important;
    gap: 12px !important;
    padding: 9px 14px !important;
    border-radius: 10px !important;
    color: #94a3b8 !important;
    font-size: 13px !important;
    font-weight: 600 !important;
    letter-spacing: 0.3px !important;
    text-decoration: none !important;
    transition: all 0.2s ease !important;
    background: transparent !important;
    width: 100% !important;
    border: 1px solid transparent !important;
}

html:not([data-sidenav-size=condensed]) .side-nav > .side-nav-item > .side-nav-link:hover {
    background: rgba(255, 255, 255, 0.06) !important;
    color: #ffffff !important;
    transform: translateX(2px) !important;
}

html:not([data-sidenav-size=condensed]) .side-nav > .side-nav-item.active > .side-nav-link,
html:not([data-sidenav-size=condensed]) .side-nav > .side-nav-item > .side-nav-link.active {
    background: rgba(56, 189, 248, 0.12) !important;
    color: #38bdf8 !important;
    border-color: rgba(56, 189, 248, 0.25) !important;
    font-weight: 700 !important;
}

html:not([data-sidenav-size=condensed]) .side-nav .menu-icon {
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
    width: 24px !important;
    height: 24px !important;
    flex-shrink: 0 !important;
}

html:not([data-sidenav-size=condensed]) .side-nav .menu-icon img {
    width: 22px !important;
    height: 22px !important;
    object-fit: contain !important;
}

html:not([data-sidenav-size=condensed]) .side-nav .menu-text {
    flex: 1 !important;
    white-space: nowrap !important;
    overflow: hidden !important;
    text-overflow: ellipsis !important;
}

html:not([data-sidenav-size=condensed]) .side-nav .side-nav-title {
    display: block !important;
    padding: 14px 16px 6px !important;
    font-size: 11px !important;
    font-weight: 700 !important;
    letter-spacing: 1px !important;
    color: #64748b !important;
    text-transform: uppercase !important;
}

html:not([data-sidenav-size=condensed]) .sub-menu-title {
    display: none !important;
}

html:not([data-sidenav-size=condensed]) .sub-menu-wrapper {
    display: block !important;
    background: transparent !important;
    border: none !important;
    box-shadow: none !important;
    width: 100% !important;
    padding: 0 !important;
    margin: 0 !important;
}

html:not([data-sidenav-size=condensed]) .side-nav .collapse:not(.show) {
    display: none !important;
}

html:not([data-sidenav-size=condensed]) .side-nav .collapse.show {
    display: block !important;
    position: static !important;
    width: 100% !important;
    background: transparent !important;
    box-shadow: none !important;
    border: none !important;
    padding: 0 !important;
    margin: 0 !important;
}

/* Expanded Submenu Accordion */
html:not([data-sidenav-size=condensed]) .side-nav .sub-menu {
    display: flex !important;
    flex-direction: column !important;
    position: static !important;
    gap: 2px !important;
    padding: 4px 0 6px 0 !important;
    margin: 4px 0 4px 28px !important;
    list-style: none !important;
    border-left: 2px solid rgba(255, 255, 255, 0.08) !important;
    box-shadow: none !important;
    background: transparent !important;
    border-top: none !important;
    border-right: none !important;
    border-bottom: none !important;
    width: auto !important;
}

html:not([data-sidenav-size=condensed]) .side-nav .sub-menu .side-nav-item {
    padding: 0 !important;
    margin: 0 !important;
    width: 100% !important;
}

html:not([data-sidenav-size=condensed]) .side-nav .sub-menu .side-nav-link {
    display: flex !important;
    align-items: center !important;
    padding: 7px 16px !important;
    font-size: 12.5px !important;
    font-weight: 500 !important;
    color: #94a3b8 !important;
    border-radius: 6px !important;
    text-decoration: none !important;
    transition: all 0.15s ease !important;
    background: transparent !important;
    width: 100% !important;
    box-shadow: none !important;
}

html:not([data-sidenav-size=condensed]) .side-nav .sub-menu .side-nav-link:hover {
    background: rgba(255, 255, 255, 0.05) !important;
    color: #ffffff !important;
    transform: translateX(3px) !important;
}

html:not([data-sidenav-size=condensed]) .side-nav .sub-menu .side-nav-link.active {
    background: rgba(56, 189, 248, 0.12) !important;
    color: #38bdf8 !important;
    font-weight: 700 !important;
}

html:not([data-sidenav-size=condensed]) .side-nav .menu-arrow {
    display: inline-block !important;
    margin-left: auto !important;
    font-size: 14px !important;
    color: #64748b !important;
    transition: transform 0.2s ease !important;
}

html:not([data-sidenav-size=condensed]) .side-nav [aria-expanded=true] > .menu-arrow,
html:not([data-sidenav-size=condensed]) .side-nav .side-nav-item.active > .side-nav-link > .menu-arrow {
    transform: rotate(90deg) !important;
    color: #38bdf8 !important;
}

/* Expanded Mode Notification Badges */
html:not([data-sidenav-size=condensed]) .noti-dot-badge,
html:not([data-sidenav-size=condensed]) .noti-pill-badge {
    display: none !important;
}

html:not([data-sidenav-size=condensed]) .side-nav-link > .noti-count {
    display: inline-block !important;
    margin-left: auto !important;
}

/* Base Sidenav Footer (Applies unconditionally) */
.sidenav-footer {
    position: absolute !important;
    bottom: 0 !important;
    left: 0 !important;
    border-top: 1px solid rgba(255, 255, 255, 0.06) !important;
    background: rgba(15, 23, 42, 0.98) !important;
    box-sizing: border-box !important;
    z-index: 100 !important;
}

.sidenav-footer-actions {
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
    width: 100% !important;
}

.sidenav-footer-label {
    display: none !important;
}

.sidenav-footer-btn {
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    background: rgba(255, 255, 255, 0.05) !important;
    border: 1px solid rgba(255, 255, 255, 0.08) !important;
    border-radius: 10px !important;
    color: #94a3b8 !important;
    text-decoration: none !important;
    cursor: pointer !important;
    outline: none !important;
    box-shadow: none !important;
    transition: all 0.2s ease !important;
}

.sidenav-footer-btn:hover {
    background: rgba(255, 255, 255, 0.12) !important;
    color: #ffffff !important;
}

.sidenav-footer-btn i {
    font-size: 20px !important;
    line-height: 1 !important;
}

/* Expanded Footer */
html:not([data-sidenav-size=condensed]) .sidenav-footer {
    height: 84px !important;
    padding: 10px 16px 28px 16px !important;
    display: flex !important;
    align-items: flex-start !important;
    width: 245px !important;
}

html:not([data-sidenav-size=condensed]) .sidenav-footer-actions {
    gap: 14px !important;
}

html:not([data-sidenav-size=condensed]) .sidenav-footer-btn {
    flex: 1 !important;
    max-width: 98px !important;
    height: 40px !important;
    padding: 0 !important;
}

/* ======================================================== */
/* 3. COLLAPSED (CONDENSED) SIDEBAR STYLING                 */
/* ======================================================== */
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu {
    position: fixed !important;
    top: 0 !important;
    bottom: 0 !important;
    width: 75px !important;
    min-width: 75px !important;
    max-width: 75px !important;
    overflow: hidden !important;
}

/* ★ CRITICAL FIX: Adminto app.min.css has min-height: 1800px on .page-content in condensed mode!
   That forced the entire browser window to stretch to 1800px and instantly spawned a window scrollbar.
   We override it to match normal expanded mode so no unwanted scrollbar appears when collapsed. */
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .page-content {
    margin-left: 75px !important;
    min-height: calc(100vh - var(--ct-topbar-height)) !important;
    height: auto !important;
    transition: margin-left 0.25s cubic-bezier(0.4, 0, 0.2, 1) !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .app-topbar {
    margin-left: 75px !important;
    transition: margin-left 0.25s cubic-bezier(0.4, 0, 0.2, 1) !important;
}

/* Ensure no scrollbar appears inside condensed sidebar */
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu [data-simplebar] {
    height: calc(100vh - 198px) !important;
}
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu [data-simplebar],
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu .simplebar-mask,
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu .simplebar-offset,
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu .simplebar-content-wrapper,
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu .simplebar-content {
    overflow: hidden !important;
}

/* ★ Kill ALL scrollbars inside condensed sidebar (simplebar + native) */
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu .simplebar-scrollbar,
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu .simplebar-track {
    display: none !important;
    width: 0 !important;
    height: 0 !important;
    opacity: 0 !important;
    visibility: hidden !important;
    pointer-events: none !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu,
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu * {
    scrollbar-width: none !important;
    -ms-overflow-style: none !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu::-webkit-scrollbar,
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu *::-webkit-scrollbar {
    display: none !important;
    width: 0 !important;
    height: 0 !important;
}

/* Logo in condensed mode */
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-brand-header {
    justify-content: center !important;
    padding: 0 !important;
    height: 70px !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .logo-lg {
    display: none !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .logo-sm {
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
    width: 100% !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-brand-header .sidenav-toggle-button {
    display: none !important;
}

/* Side nav items in condensed mode */
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav {
    padding: 8px 0 !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav > .side-nav-item {
    position: relative !important;
    display: flex !important;
    justify-content: center !important;
    width: 75px !important;
    padding: 3px 0 !important;
    margin: 0 !important;
}

/* Neutralize Adminto's blue box override on hover */
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu .side-nav > .side-nav-item:hover > .side-nav-link,
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu .side-nav > .side-nav-item > .side-nav-link {
    width: 48px !important;
    height: 44px !important;
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
    padding: 0 !important;
    margin: 0 auto !important;
    border-radius: 10px !important;
    background-color: transparent !important;
    color: #94a3b8 !important;
    box-shadow: none !important;
    backdrop-filter: none !important;
    border: 1px solid transparent !important;
    transition: all 0.2s ease !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu .side-nav > .side-nav-item:hover > .side-nav-link {
    background-color: rgba(255, 255, 255, 0.08) !important;
    color: #ffffff !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu .side-nav > .side-nav-item.active > .side-nav-link,
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu .side-nav > .side-nav-item > .side-nav-link.active {
    background-color: rgba(56, 189, 248, 0.16) !important;
    color: #38bdf8 !important;
    border-color: rgba(56, 189, 248, 0.3) !important;
    box-shadow: 0 0 12px rgba(56, 189, 248, 0.2) !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav .menu-icon {
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
    width: 100% !important;
    height: 100% !important;
    margin: 0 !important;
    min-width: unset !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav .menu-icon img {
    width: 24px !important;
    height: 24px !important;
    object-fit: contain !important;
    transition: transform 0.2s ease !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav > .side-nav-item:hover .menu-icon img,
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav > .side-nav-item:hover .menu-icon i {
    transform: scale(1.12) !important;
}

/* Hide titles and arrows in condensed mode */
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav .side-nav-title,
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav .menu-arrow {
    display: none !important;
}

/* Notification dot indicator on bell icon in condensed mode */
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .noti-dot-badge {
    position: absolute !important;
    top: 9px !important;
    right: 9px !important;
    width: 8px !important;
    height: 8px !important;
    background: #ef4444 !important;
    border-radius: 50% !important;
    box-shadow: 0 0 6px #ef4444 !important;
    display: block !important;
}

/* Hide default inline badge in condensed mode normal state */
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav-link > .noti-count {
    display: none !important;
}

/* ======================================================== */
/* 🌟 CONDENSED MODE: SLEEK FLOATING TOOLTIP FOR SINGLE ITEMS */
/* ======================================================== */
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav > .side-nav-item:not(.has-sub-menu) > .side-nav-link .menu-text {
    display: none !important;
}

/* Hover tooltips removed — click-to-expand sidebar instead */

/* Notification pill badge hidden in condensed mode (no tooltip to show it in) */
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .noti-pill-badge {
    display: none !important;
}

/* ======================================================== */
/* 🌟 CONDENSED MODE: UNIFIED FLOATING CARD FOR SUBMENUS    */
/* ======================================================== */
/* Hide parent menu text on items with submenus so no detached text appears */
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav > .side-nav-item.has-sub-menu > .side-nav-link .menu-text,
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav > .side-nav-item.has-sub-menu:hover > .side-nav-link .menu-text,
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav > .side-nav-item.has-sub-menu > .side-nav-link .menu-arrow,
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav > .side-nav-item.has-sub-menu:hover > .side-nav-link .menu-arrow {
    display: none !important;
}

/* Hide collapse by default in condensed mode */
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav > .side-nav-item.has-sub-menu > .collapse,
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav > .side-nav-item.has-sub-menu > .collapsing {
    display: none !important;
    position: absolute !important;
    left: 70px !important;
    top: 0 !important;
    width: auto !important;
    height: auto !important;
    padding-left: 6px !important;
    margin: 0 !important;
    background: transparent !important;
    box-shadow: none !important;
    border: none !important;
    z-index: 1090 !important;
    transition: none !important;
}

/* Hover flyout removed — click-to-expand sidebar instead */

/* The Unified Flyout Container Card */
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sub-menu-wrapper {
    display: flex !important;
    flex-direction: column !important;
    width: 215px !important;
    min-width: 215px !important;
    background: #141c2c !important;
    border: 1px solid rgba(255, 255, 255, 0.14) !important;
    border-radius: 12px !important;
    box-shadow: 0 18px 40px -4px rgba(0, 0, 0, 0.75), 0 0 1px 1px rgba(255, 255, 255, 0.08) !important;
    overflow: hidden !important;
    max-height: calc(100vh - 30px) !important;
    overflow-y: auto !important;
}

/* Header inside the Flyout Card */
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sub-menu-title {
    display: flex !important;
    align-items: center !important;
    justify-content: space-between !important;
    padding: 10px 14px !important;
    font-size: 11px !important;
    font-weight: 700 !important;
    color: #38bdf8 !important;
    background: rgba(56, 189, 248, 0.08) !important;
    border-bottom: 1px solid rgba(255, 255, 255, 0.08) !important;
    letter-spacing: 0.8px !important;
    text-transform: uppercase !important;
    margin: 0 !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sub-menu-badge {
    font-size: 10px !important;
    font-weight: 700 !important;
    padding: 2px 6px !important;
    border-radius: 6px !important;
    background: rgba(56, 189, 248, 0.15) !important;
    color: #38bdf8 !important;
}

/* CRITICAL OVERRIDE: Neutralize Adminto's app.css left: 80px offset on .sub-menu */
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav .sub-menu,
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu .side-nav .side-nav-item:hover > .collapse > .sub-menu,
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-menu .side-nav .side-nav-item:hover > .collapsing > .sub-menu {
    display: flex !important;
    flex-direction: column !important;
    position: static !important; /* NO MORE DETACHED OFFSET! */
    left: auto !important;
    top: auto !important;
    width: 100% !important;
    background: transparent !important;
    box-shadow: none !important;
    border: none !important;
    padding: 4px 6px 6px !important;
    margin: 0 !important;
    list-style: none !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav .sub-menu .side-nav-item {
    width: 100% !important;
    margin: 0 !important;
    padding: 1px 0 !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav .sub-menu .side-nav-link {
    display: flex !important;
    align-items: center !important;
    width: 100% !important;
    height: 36px !important;
    padding: 0 12px !important;
    border-radius: 8px !important;
    color: #94a3b8 !important;
    font-size: 12.5px !important;
    font-weight: 500 !important;
    text-decoration: none !important;
    background: transparent !important;
    transition: all 0.15s ease !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav .sub-menu .side-nav-link .menu-text {
    display: inline-block !important;
    position: static !important;
    transform: none !important;
    background: transparent !important;
    border: none !important;
    box-shadow: none !important;
    padding: 0 !important;
    color: inherit !important;
    font-size: 12.5px !important;
    font-weight: 500 !important;
    letter-spacing: normal !important;
    text-transform: uppercase !important;
    animation: none !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav .sub-menu .side-nav-link .menu-text::before {
    display: none !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav .sub-menu .side-nav-link:hover {
    background: rgba(56, 189, 248, 0.12) !important;
    color: #38bdf8 !important;
    transform: translateX(3px) !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .side-nav .sub-menu .side-nav-link.active {
    background: rgba(56, 189, 248, 0.18) !important;
    color: #38bdf8 !important;
    font-weight: 700 !important;
}

/* Condensed Footer */
html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-footer {
    height: 128px !important;
    padding: 10px 0 28px 0 !important;
    display: flex !important;
    align-items: flex-start !important;
    justify-content: center !important;
    border-top: 1px solid rgba(255, 255, 255, 0.06) !important;
    background: rgba(15, 23, 42, 0.98) !important;
    width: 75px !important;
    box-sizing: border-box !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-footer-actions {
    display: flex !important;
    flex-direction: column !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 8px !important;
    width: 100% !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-footer-label {
    display: none !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-footer-btn {
    width: 38px !important;
    height: 38px !important;
    padding: 0 !important;
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
    background: rgba(255, 255, 255, 0.05) !important;
    border: 1px solid rgba(255, 255, 255, 0.08) !important;
    border-radius: 8px !important;
    color: #94a3b8 !important;
    cursor: pointer !important;
    transition: all 0.2s ease !important;
    text-decoration: none !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-footer-btn i {
    font-size: 18px !important;
    line-height: 1 !important;
}

html[data-sidenav-size=condensed]:not([data-layout=topnav]) .sidenav-footer-btn:hover {
    background: rgba(255, 255, 255, 0.12) !important;
    color: #ffffff !important;
}

/* ======================================================== */
/* ❄️ FROZEN CONNECTION BLINKING BADGE & HIGHLIGHT STYLES   */
/* ======================================================== */
@keyframes freezeBlink {
    0%, 100% {
        background-color: rgba(6, 182, 212, 0.22) !important;
        color: #22d3ee !important;
        border-color: #06b6d4 !important;
        box-shadow: 0 0 10px rgba(6, 182, 212, 0.5) !important;
        transform: scale(1);
    }
    50% {
        background-color: #06b6d4 !important;
        color: #ffffff !important;
        border-color: #67e8f9 !important;
        box-shadow: 0 0 18px rgba(6, 182, 212, 0.95), inset 0 0 8px rgba(255, 255, 255, 0.5) !important;
        transform: scale(1.05);
    }
}

.freeze-blinking-badge {
    display: inline-flex !important;
    align-items: center !important;
    font-weight: 700 !important;
    letter-spacing: 0.5px !important;
    animation: freezeBlink 1.4s ease-in-out infinite !important;
    border: 1px solid #06b6d4 !important;
    vertical-align: middle !important;
}

/* Highlight frozen connections in SuperAdmin list table */
.device-row-frozen > td {
    background-color: rgba(6, 182, 212, 0.08) !important;
}
.device-row-frozen:hover > td {
    background-color: rgba(6, 182, 212, 0.15) !important;
}

/* ======================================================== */
/* 🌟 UNIFIED CUSTOM TOGGLE SWITCH                          */
/* ======================================================== */
.custom-switch-toggle {
    position: relative !important;
    display: inline-block !important;
    width: 44px !important;
    height: 24px !important;
    flex-shrink: 0 !important;
    margin: 0 !important;
    vertical-align: middle !important;
}

.custom-switch-toggle input {
    position: absolute !important;
    top: 0 !important;
    left: 0 !important;
    width: 100% !important;
    height: 100% !important;
    opacity: 0 !important;
    margin: 0 !important;
    cursor: pointer !important;
    z-index: 2 !important;
}

.custom-switch-toggle .switch-track {
    position: absolute !important;
    top: 0 !important;
    left: 0 !important;
    right: 0 !important;
    bottom: 0 !important;
    background-color: rgba(255, 255, 255, 0.16) !important;
    border: 1px solid rgba(255, 255, 255, 0.22) !important;
    border-radius: 24px !important;
    transition: background-color 0.22s ease, border-color 0.22s ease !important;
    pointer-events: none !important;
}

.custom-switch-toggle .switch-track::before {
    content: "" !important;
    position: absolute !important;
    width: 18px !important;
    height: 18px !important;
    left: 2px !important;
    top: 2px !important;
    border-radius: 50% !important;
    background-color: #cbd5e1 !important;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.4) !important;
    transition: transform 0.22s cubic-bezier(0.4, 0, 0.2, 1), background-color 0.22s ease !important;
}

.custom-switch-toggle input:checked + .switch-track {
    background-color: #3b82f6 !important;
    border-color: #3b82f6 !important;
}

.custom-switch-toggle input:checked + .switch-track::before {
    transform: translateX(20px) !important;
    background-color: #ffffff !important;
}

.custom-switch-toggle:hover .switch-track,
label:hover .custom-switch-toggle .switch-track,
.perm-switch-box:hover .custom-switch-toggle .switch-track,
.perm-toggle-card:hover .custom-switch-toggle .switch-track {
    border-color: rgba(255, 255, 255, 0.35) !important;
}

.custom-switch-toggle:hover input:checked + .switch-track,
label:hover .custom-switch-toggle input:checked + .switch-track,
.perm-switch-box:hover .custom-switch-toggle input:checked + .switch-track,
.perm-toggle-card:hover .custom-switch-toggle input:checked + .switch-track {
    background-color: #2563eb !important;
    border-color: #2563eb !important;
}

/* ======================================================== */
/* 🌟 UNIFIED MODAL & PERMISSION SWITCH BOX STYLES          */
/* ======================================================== */
.modal-team-content {
    background: #141c2c !important;
    border: 1px solid rgba(255, 255, 255, 0.1) !important;
    border-radius: 16px !important;
    box-shadow: 0 20px 45px rgba(0, 0, 0, 0.7) !important;
}

.modal-team-header {
    border-bottom: 1px solid rgba(255, 255, 255, 0.08) !important;
    padding: 18px 24px !important;
}

.modal-team-footer {
    border-top: 1px solid rgba(255, 255, 255, 0.08) !important;
    padding: 16px 24px !important;
}

.section-label {
    font-size: 0.76rem !important;
    font-weight: 700 !important;
    text-transform: uppercase !important;
    letter-spacing: 0.6px !important;
    color: #94a3b8 !important;
    margin-bottom: 10px !important;
    display: flex !important;
    align-items: center !important;
    gap: 6px !important;
}

.perm-switch-box {
    background: rgba(255, 255, 255, 0.025) !important;
    border: 1px solid rgba(255, 255, 255, 0.08) !important;
    border-radius: 10px !important;
    padding: 10px 14px !important;
    display: flex !important;
    align-items: center !important;
    justify-content: space-between !important;
    transition: all 0.2s ease !important;
    cursor: pointer !important;
    margin-bottom: 0 !important;
    user-select: none;
}

.perm-switch-box:hover {
    background: rgba(255, 255, 255, 0.055) !important;
    border-color: rgba(255, 255, 255, 0.16) !important;
}

.perm-switch-box .switch-title {
    color: #f8fafc !important;
    font-size: 0.865rem !important;
    font-weight: 500 !important;
    margin-bottom: 0 !important;
    display: flex !important;
    align-items: center !important;
    gap: 10px !important;
}

.perm-switch-box .switch-title i {
    font-size: 1.15rem !important;
    width: 22px !important;
    text-align: center !important;
    flex-shrink: 0 !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    margin-right: 4px !important;
}

/* ======================================================== */
/* 7. LIVE STATUS BLINK ANIMATION FOR ONLINE & ACTIVE       */
/* ======================================================== */
@keyframes statusBlink {
    0%, 100% {
        opacity: 1;
        transform: scale(1);
    }
    50% {
        opacity: 0.25;
        transform: scale(0.85);
    }
}

.blink-icon {
    animation: statusBlink 1.3s ease-in-out infinite !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
}

/* ======================================================== */
/* 8. PERFECT VERTICAL & OPTICAL ALIGNMENT FOR ALL BADGES   */
/* ======================================================== */
.device-status-badge,
.deviceStatus,
.device-header-pill,
.flag-status-box {
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    vertical-align: middle !important;
    line-height: 1 !important;
    gap: 5px !important;
}

.device-status-badge i,
.deviceStatus i,
.device-header-pill i,
.flag-status-box i {
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    line-height: 1 !important;
    vertical-align: middle !important;
    position: relative !important;
    top: 1px !important;
}

.device-status-badge span,
.deviceStatus span,
.device-header-pill span,
.flag-status-box span {
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    line-height: 1 !important;
    vertical-align: middle !important;
}

/* ======================================================== */
/* 🌟 PRIME DARK SYSTEM — EYE-FRIENDLY AESTHETICS (0% LOGIC) */
/* ======================================================== */
:root {
    --prime-bg-base: #080d1a;
    --prime-bg-surface: #0b1120;
    --prime-bg-card: rgba(15, 23, 42, 0.85);
    --prime-border-subtle: rgba(255, 255, 255, 0.07);
    --prime-border-hover: rgba(56, 189, 248, 0.35);
    --prime-text-primary: #f1f5f9;
    --prime-text-secondary: #94a3b8;
    --prime-text-muted: #64748b;
    --prime-cyan-accent: #38bdf8;
    --prime-emerald-accent: #34d399;
}

html, body, .wrapper, .page-content, .content-page {
    background-color: #080d1a !important;
    color: #f1f5f9 !important;
}

.page-container {
    padding-top: 18px !important;
}

/* Eye-Friendly Cards */
.card, .glass-card, .stat-card {
    background: rgba(15, 23, 42, 0.82) !important;
    backdrop-filter: blur(16px) !important;
    -webkit-backdrop-filter: blur(16px) !important;
    border: 1px solid rgba(255, 255, 255, 0.07) !important;
    border-radius: 14px !important;
    box-shadow: 0 4px 20px -2px rgba(0, 0, 0, 0.5) !important;
    transition: transform 0.22s cubic-bezier(0.16, 1, 0.3, 1), box-shadow 0.22s cubic-bezier(0.16, 1, 0.3, 1), border-color 0.22s ease !important;
}

.card:hover, .glass-card:hover, .stat-card:hover {
    border-color: rgba(56, 189, 248, 0.38) !important;
    box-shadow: 0 12px 30px -4px rgba(0, 0, 0, 0.7), 0 0 20px rgba(56, 189, 248, 0.12) !important;
    transform: translateY(-2px) !important;
}

.card-header {
    background: transparent !important;
    border-bottom: 1px solid rgba(255, 255, 255, 0.06) !important;
    padding: 14px 20px !important;
}

.card-header .header-title,
.header-title {
    color: #94a3b8 !important;
    font-size: 0.82rem !important;
    font-weight: 700 !important;
    letter-spacing: 0.7px !important;
    text-transform: uppercase !important;
    margin: 0 !important;
}

.card-body {
    padding: 18px 20px !important;
    color: #cbd5e1 !important;
}

.card-footer {
    background: rgba(0, 0, 0, 0.15) !important;
    border-top: 1px solid rgba(255, 255, 255, 0.06) !important;
    padding: 12px 20px !important;
}

/* Metric Numerals - Isolated to Stat Numbers Only */
.stat-card h3,
.stat-card .stat-value,
[id^="stat-"] {
    color: #f8fafc !important;
    font-family: 'Outfit', 'Public Sans', -apple-system, sans-serif !important;
    font-size: 1.85rem !important;
    letter-spacing: 0.5px !important;
    font-weight: 700 !important;
}

/* Fix: Reset normal .fw-semibold across cards and tables so it never blows up */
.card-body .fw-semibold,
.table .fw-semibold,
.table td.fw-semibold {
    font-family: inherit !important;
    font-size: 13px !important;
    font-weight: 600 !important;
    letter-spacing: normal !important;
}

/* Clean Messages / SMS Table Text Rendering */
#messagesTable,
#messagesTable td,
#messagesTable th {
    font-family: 'Public Sans', -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif !important;
}

#messagesTable td {
    font-size: 13px !important;
    line-height: 1.45 !important;
}

.whitespace-normal,
.break-words {
    font-family: 'Public Sans', -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif !important;
    font-size: 13px !important;
    line-height: 1.45 !important;
}

/* Tables */
.table {
    color: #cbd5e1 !important;
    border-color: rgba(255, 255, 255, 0.06) !important;
    margin-bottom: 0 !important;
}

.table thead th {
    background-color: #0b1120 !important;
    color: #94a3b8 !important;
    font-size: 11px !important;
    font-weight: 700 !important;
    text-transform: uppercase !important;
    letter-spacing: 0.6px !important;
    border-bottom: 1px solid rgba(255, 255, 255, 0.08) !important;
    border-top: none !important;
    padding: 11px 14px !important;
    white-space: nowrap !important;
}

.table tbody td {
    padding: 11px 14px !important;
    vertical-align: middle !important;
    border-bottom: 1px solid rgba(255, 255, 255, 0.04) !important;
    border-top: none !important;
    color: #cbd5e1 !important;
    font-size: 13px !important;
}

.table-striped > tbody > tr:nth-of-type(odd) > * {
    background-color: rgba(255, 255, 255, 0.015) !important;
}

.table tbody tr {
    transition: background-color 0.18s ease, border-left-color 0.18s ease !important;
    border-left: 3px solid transparent;
}

.table tbody tr:hover {
    background-color: rgba(56, 189, 248, 0.06) !important;
    border-left-color: #38bdf8 !important;
}

/* Form Inputs & Selects */
.form-control,
.form-select,
.input-group-text,
select,
input[type="text"],
input[type="number"],
input[type="search"],
textarea {
    background-color: #0f172a !important;
    border: 1px solid rgba(255, 255, 255, 0.12) !important;
    color: #f1f5f9 !important;
    border-radius: 8px !important;
    font-size: 0.88rem !important;
    padding: 8px 12px !important;
    transition: border-color 0.18s ease, box-shadow 0.18s ease, background-color 0.18s ease !important;
}

.form-control:focus,
.form-select:focus,
select:focus,
input:focus,
textarea:focus {
    background-color: #141f36 !important;
    border-color: #38bdf8 !important;
    box-shadow: 0 0 0 3px rgba(56, 189, 248, 0.22) !important;
    color: #ffffff !important;
    outline: none !important;
}

.input-group-text {
    background-color: #141c2e !important;
    border-color: rgba(255, 255, 255, 0.12) !important;
    color: #94a3b8 !important;
}

.form-label {
    color: #94a3b8 !important;
    font-weight: 600 !important;
    font-size: 0.8rem !important;
    letter-spacing: 0.3px !important;
    margin-bottom: 5px !important;
}

/* Badges - Eye-Friendly Soft Tint Palette */
.badge {
    border-radius: 6px !important;
    font-weight: 600 !important;
    padding: 4px 8px !important;
    font-size: 11px !important;
    letter-spacing: 0.3px !important;
}

.badge.bg-success,
.badge-success {
    background: rgba(34, 197, 94, 0.16) !important;
    color: #4ade80 !important;
    border: 1px solid rgba(34, 197, 94, 0.3) !important;
}

.badge.bg-info,
.badge-info {
    background: rgba(56, 189, 248, 0.16) !important;
    color: #38bdf8 !important;
    border: 1px solid rgba(56, 189, 248, 0.3) !important;
}

.badge.bg-primary,
.badge-primary {
    background: rgba(59, 130, 246, 0.16) !important;
    color: #60a5fa !important;
    border: 1px solid rgba(59, 130, 246, 0.3) !important;
}

.badge.bg-danger,
.badge-danger {
    background: rgba(239, 68, 68, 0.16) !important;
    color: #f87171 !important;
    border: 1px solid rgba(239, 68, 68, 0.3) !important;
}

.badge.bg-secondary,
.badge-secondary {
    background: rgba(148, 163, 184, 0.14) !important;
    color: #cbd5e1 !important;
    border: 1px solid rgba(148, 163, 184, 0.25) !important;
}

/* Topbar */
.app-topbar {
    background: #090e1a !important;
    border-bottom: 1px solid rgba(255, 255, 255, 0.06) !important;
    backdrop-filter: blur(12px) !important;
    -webkit-backdrop-filter: blur(12px) !important;
}

/* Dropdowns */
.dropdown-menu {
    background-color: #0f172a !important;
    border: 1px solid rgba(255, 255, 255, 0.1) !important;
    border-radius: 12px !important;
    box-shadow: 0 16px 36px rgba(0, 0, 0, 0.65), 0 0 1px 1px rgba(255, 255, 255, 0.08) !important;
    padding: 6px !important;
}

.dropdown-item {
    color: #cbd5e1 !important;
    border-radius: 8px !important;
    font-size: 0.88rem !important;
    padding: 7px 12px !important;
    transition: all 0.15s ease !important;
}

.dropdown-item:hover,
.dropdown-item:focus {
    background-color: rgba(56, 189, 248, 0.12) !important;
    color: #38bdf8 !important;
}

.dropdown-divider {
    border-top: 1px solid rgba(255, 255, 255, 0.07) !important;
    margin: 4px 0 !important;
}

/* Nav Tabs & Pills */
.nav-tabs {
    border-bottom: 1px solid rgba(255, 255, 255, 0.08) !important;
}

.nav-tabs .nav-link {
    color: #94a3b8 !important;
    border: 1px solid transparent !important;
    border-radius: 8px 8px 0 0 !important;
    font-weight: 600 !important;
    font-size: 0.88rem !important;
    transition: all 0.2s ease !important;
}

.nav-tabs .nav-link:hover {
    color: #f1f5f9 !important;
    border-color: rgba(255, 255, 255, 0.1) rgba(255, 255, 255, 0.1) transparent !important;
}

.nav-tabs .nav-link.active {
    color: #38bdf8 !important;
    background-color: rgba(15, 23, 42, 0.85) !important;
    border-color: rgba(255, 255, 255, 0.1) rgba(255, 255, 255, 0.1) transparent !important;
}

/* Pagination */
.pagination .page-link {
    background-color: #0f172a !important;
    border-color: rgba(255, 255, 255, 0.08) !important;
    color: #94a3b8 !important;
    border-radius: 6px !important;
    margin: 0 2px !important;
    transition: all 0.15s ease !important;
}

.pagination .page-link:hover {
    background-color: rgba(56, 189, 248, 0.12) !important;
    color: #38bdf8 !important;
    border-color: rgba(56, 189, 248, 0.3) !important;
}

.pagination .page-item.active .page-link {
    background-color: #2563eb !important;
    border-color: #3b82f6 !important;
    color: #ffffff !important;
}
</style>
