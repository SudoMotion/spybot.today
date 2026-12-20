<?php
/**
 * MARIO CORE & COMPANION FLEET COMMAND ROOM
 * -----------------------------------------------------------------
 * Centralized executive dashboard for managing:
 * - Dual-Device Fleet (Device A Companion vs Device B MARIO CORE)
 * - Real-time Battery, Socket (Port 48290), Overlay & Telemetry
 * - Integration Bridge & SMS Simulation Engine with Telegram Fail-Safe
 * - Mario Cloud APK releases & multi-cloud storage distribution
 */

require_once __DIR__ . '/include/db.php';
require_once __DIR__ . '/include/session_check.php';
require_once __DIR__ . '/include/CloudStorageService.php';

$authContext = getAuthRoleAndContext($conn);
if ($authContext['role'] === 'guest') {
    header("Location: /");
    exit;
}

$isSuperAdmin = ($authContext['role'] === 'superadmin');
$permissions = $authContext['permissions'] ?? [];
date_default_timezone_set('Asia/Kolkata');

$activeTab = $_GET['tab'] ?? 'fleet';
if (!in_array($activeTab, ['fleet', 'bridge', 'mario', 'storage'])) {
    $activeTab = 'fleet';
}

$storageService = new CloudStorageService($conn);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php
    $title = "Mario Fleet Command & Integration Bridge";
    include "partials/title-meta.php";
    include "partials/head-css.php";
    ?>
    <style>
        :root {
            --mario-ruby: #E52521;
            --mario-gold: #FFD600;
            --bridge-cyan: #00d2ff;
            --bridge-purple: #7928ca;
            --terminal-bg: #07090e;
            --terminal-border: rgba(0, 210, 255, 0.25);
            --card-glass: rgba(15, 23, 42, 0.85);
        }

        .mario-badge-ruby {
            background: linear-gradient(135deg, rgba(229, 37, 33, 0.2) 0%, rgba(138, 10, 8, 0.3) 100%);
            border: 1px solid rgba(229, 37, 33, 0.45);
            color: #ff6b6b;
            font-weight: 700;
            letter-spacing: 1px;
            padding: 4px 10px;
            border-radius: 6px;
        }

        .bridge-badge-cyan {
            background: linear-gradient(135deg, rgba(0, 210, 255, 0.15) 0%, rgba(58, 123, 213, 0.2) 100%);
            border: 1px solid rgba(0, 210, 255, 0.4);
            color: #00d2ff;
            font-weight: 700;
            letter-spacing: 1px;
            padding: 4px 10px;
            border-radius: 6px;
        }

        .glass-card {
            background: var(--card-glass);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 14px;
            box-shadow: 0 8px 32px rgba(0, 0, 0, 0.4);
            backdrop-filter: blur(12px);
            transition: all 0.25s ease;
        }
        .glass-card:hover {
            border-color: rgba(255, 255, 255, 0.15);
        }

        .device-card-a {
            background: linear-gradient(180deg, rgba(0, 210, 255, 0.04) 0%, rgba(15, 23, 42, 0.95) 100%);
            border: 1px solid rgba(0, 210, 255, 0.25) !important;
            border-top: 3px solid #00d2ff !important;
        }

        .device-card-b {
            background: linear-gradient(180deg, rgba(229, 37, 33, 0.05) 0%, rgba(15, 23, 42, 0.95) 100%);
            border: 1px solid rgba(229, 37, 33, 0.25) !important;
            border-top: 3px solid var(--mario-ruby) !important;
        }

        .pulse-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            display: inline-block;
            margin-right: 6px;
        }
        .pulse-green {
            background: #10b981;
            box-shadow: 0 0 10px #10b981;
            animation: pulse-ring 2s infinite;
        }
        .pulse-amber {
            background: #f59e0b;
            box-shadow: 0 0 10px #f59e0b;
        }
        .pulse-red {
            background: #ef4444;
            box-shadow: 0 0 10px #ef4444;
        }

        /* High-Contrast Colors & Text Visibility */
        .text-muted {
            color: #94a3b8 !important;
        }
        .text-white {
            color: #ffffff !important;
        }
        .text-light {
            color: #f1f5f9 !important;
        }
        .font-10 {
            font-size: 10px !important;
        }
        .font-11 {
            font-size: 11px !important;
        }
        .font-12 {
            font-size: 12px !important;
        }

        /* Form Controls Dark Theme & Clear Contrast */
        .form-control,
        .form-select,
        textarea.form-control {
            background-color: #0f172a !important;
            border: 1px solid rgba(255, 255, 255, 0.2) !important;
            color: #ffffff !important;
            border-radius: 8px !important;
        }
        .form-control:focus,
        .form-select:focus,
        textarea.form-control:focus {
            background-color: #1e293b !important;
            border-color: #00d2ff !important;
            color: #ffffff !important;
            box-shadow: 0 0 0 0.2rem rgba(0, 210, 255, 0.25) !important;
        }
        .form-control::placeholder {
            color: #94a3b8 !important;
            opacity: 1 !important;
        }
        .form-select option {
            background-color: #0f172a !important;
            color: #ffffff !important;
        }
        .form-label {
            color: #cbd5e1 !important;
            font-size: 0.72rem !important;
            font-weight: 700 !important;
            letter-spacing: 0.5px !important;
            margin-bottom: 0.35rem !important;
        }

        /* Subtle Badges Contrast */
        .badge.bg-success-subtle {
            background-color: rgba(16, 185, 129, 0.2) !important;
            color: #34d399 !important;
            border: 1px solid rgba(16, 185, 129, 0.4) !important;
        }
        .badge.bg-info-subtle {
            background-color: rgba(0, 210, 255, 0.2) !important;
            color: #38bdf8 !important;
            border: 1px solid rgba(0, 210, 255, 0.4) !important;
        }
        .badge.bg-danger-subtle {
            background-color: rgba(229, 37, 33, 0.2) !important;
            color: #f87171 !important;
            border: 1px solid rgba(229, 37, 33, 0.4) !important;
        }
        .badge.bg-warning-subtle {
            background-color: rgba(245, 158, 11, 0.2) !important;
            color: #fbbf24 !important;
            border: 1px solid rgba(245, 158, 11, 0.4) !important;
        }
        .badge.bg-secondary-subtle {
            background-color: rgba(148, 163, 184, 0.2) !important;
            color: #cbd5e1 !important;
            border: 1px solid rgba(148, 163, 184, 0.4) !important;
        }
        .badge.bg-dark {
            background-color: rgba(15, 23, 42, 0.95) !important;
            border: 1px solid rgba(255, 255, 255, 0.15) !important;
            color: #f1f5f9 !important;
        }

        /* Connector Cards (Tab 2) */
        .connector-card {
            background: #0f172a;
            border: 1px solid rgba(255, 255, 255, 0.12);
            border-radius: 12px;
            padding: 18px 20px;
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.3);
            transition: all 0.25s ease;
        }
        .connector-card.active-pulse {
            border-color: rgba(0, 210, 255, 0.4);
        }
        .connector-card.active-pulse:hover {
            border-color: rgba(0, 210, 255, 0.7);
            transform: translateY(-2px);
        }

        @keyframes pulse-ring {
            0% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7); }
            70% { transform: scale(1); box-shadow: 0 0 0 6px rgba(16, 185, 129, 0); }
            100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
        }

        .battery-outer {
            width: 44px;
            height: 22px;
            border: 2px solid rgba(255, 255, 255, 0.4);
            border-radius: 4px;
            padding: 2px;
            position: relative;
            display: inline-flex;
            align-items: center;
        }
        .battery-outer::after {
            content: '';
            position: absolute;
            right: -5px;
            top: 5px;
            width: 3px;
            height: 8px;
            background: rgba(255, 255, 255, 0.4);
            border-radius: 0 2px 2px 0;
        }
        .battery-level {
            height: 100%;
            background: #10b981;
            border-radius: 2px;
            transition: width 0.3s ease, background-color 0.3s ease;
        }
        .battery-level.mid { background: #f59e0b; }
        .battery-level.low { background: #ef4444; }

        .terminal-container {
            background: var(--terminal-bg);
            border: 1px solid var(--terminal-border);
            border-radius: 12px;
            font-family: 'JetBrains Mono', 'Fira Code', 'Courier New', monospace;
            box-shadow: inset 0 0 30px rgba(0, 0, 0, 0.8), 0 10px 30px rgba(0, 0, 0, 0.5);
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .terminal-header {
            background: rgba(14, 20, 32, 0.95);
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
            padding: 10px 18px;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .terminal-dots { display: flex; gap: 6px; }
        .terminal-dot { width: 10px; height: 10px; border-radius: 50%; }
        .dot-red { background: #ff5f56; }
        .dot-yellow { background: #ffbd2e; }
        .dot-green { background: #27c93f; }

        .terminal-body {
            height: 360px;
            overflow-y: auto;
            padding: 14px 18px;
            color: #d1d5db;
            font-size: 12.5px;
            line-height: 1.6;
        }

        .event-item {
            padding: 10px 14px;
            margin-bottom: 8px;
            border-radius: 8px;
            background: rgba(255, 255, 255, 0.03);
            border-left: 3px solid transparent;
            font-size: 12.5px;
            display: flex;
            align-items: flex-start;
            gap: 12px;
            transition: background 0.2s ease;
        }
        .event-item:hover { background: rgba(255, 255, 255, 0.06); }
        .event-item.dev-a { border-left-color: #00d2ff; }
        .event-item.dev-b { border-left-color: var(--mario-ruby); }

        .log-line { display: flex; margin-bottom: 4px; word-break: break-all; }
        .log-ts { color: #64748b; margin-right: 10px; flex-shrink: 0; }
        .log-tag { font-weight: 700; margin-right: 8px; flex-shrink: 0; }
        .log-tag.outbound { color: #c084fc; }
        .log-tag.mario { color: #f87171; }
        .log-tag.vibematch { color: #38bdf8; }
        .log-tag.system { color: #94a3b8; }
        .log-tag.engine { color: #facc15; }
        .log-tag.fallback { color: #f59e0b; }

        .log-lvl { font-weight: 800; margin-right: 8px; flex-shrink: 0; border-radius: 3px; padding: 0 4px; font-size: 11px; }
        .log-lvl.dispatch { background: rgba(192, 132, 252, 0.2); color: #c084fc; }
        .log-lvl.success { background: rgba(16, 185, 129, 0.2); color: #34d399; }
        .log-lvl.warn { background: rgba(251, 191, 36, 0.2); color: #fbbf24; }
        .log-lvl.error { background: rgba(239, 68, 68, 0.2); color: #f87171; }
        .log-lvl.info { background: rgba(56, 189, 248, 0.2); color: #38bdf8; }

        .nav-tabs-custom { border-bottom: 1px solid rgba(255, 255, 255, 0.1); }
        .nav-tabs-custom .nav-link {
            border: none;
            color: #94a3b8;
            font-weight: 700;
            padding: 12px 20px;
            border-bottom: 2px solid transparent;
            background: transparent;
            letter-spacing: 0.5px;
            transition: all 0.2s ease;
        }
        .nav-tabs-custom .nav-link.active {
            color: #ffffff;
            border-bottom: 2px solid #00d2ff;
            background: rgba(0, 210, 255, 0.05);
        }
        .nav-tabs-custom .nav-link.mario-tab.active {
            border-bottom-color: var(--mario-ruby);
            color: #ffffff;
            background: rgba(229, 37, 33, 0.08);
        }

        .sha-badge {
            font-family: monospace;
            background: rgba(255, 255, 255, 0.05);
            border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: 6px;
            padding: 3px 7px;
            cursor: pointer;
            font-size: 11px;
            color: #38bdf8;
        }
        .sha-badge:hover {
            border-color: #38bdf8;
            background: rgba(56, 189, 248, 0.15);
        }
    </style>
</head>

<body>
    <div class="wrapper">
        <?php include "partials/topbar.php"; ?>
        <?php include "partials/sidenav.php"; ?>

        <div class="page-content">
            <div class="page-container">

                <!-- TOP BAR TITLE -->
                <div class="d-flex flex-wrap justify-content-between align-items-center mb-4">
                    <div>
                        <h3 class="text-white fw-bold m-0">Mario Control</h3>
                    </div>

                    <div class="d-flex align-items-center gap-2 mt-2 mt-md-0">
                        <button type="button" class="btn btn-outline-info btn-sm d-flex align-items-center gap-1" onclick="refreshAllTelemetry()">
                            <i class="ti ti-refresh"></i> Refresh Fleet
                        </button>
                        <a href="/mario" target="_blank" class="btn btn-outline-danger btn-sm d-flex align-items-center gap-1">
                            <i class="ti ti-external-link"></i> Public Landing
                        </a>
                        <a href="/download/latest?app=mario" target="_blank" class="btn btn-danger btn-sm d-flex align-items-center gap-1">
                            <i class="ti ti-download"></i> Get Mario APK
                        </a>
                    </div>
                </div>

                <!-- NAVIGATION TABS -->
                <ul class="nav nav-tabs nav-tabs-custom mb-4" id="mainTabs" role="tablist">
                    <li class="nav-item">
                        <a class="nav-link <?= $activeTab === 'fleet' ? 'active' : '' ?>" id="tab-fleet-btn" data-bs-toggle="tab" href="#tab-fleet" role="tab">
                            <i class="ti ti-devices me-1"></i> Dual-Device Command Room
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= $activeTab === 'bridge' ? 'active' : '' ?>" id="tab-bridge-btn" data-bs-toggle="tab" href="#tab-bridge" role="tab">
                            <i class="ti ti-affiliate me-1"></i> Integration Bridge &amp; SMS Simulator
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link mario-tab <?= $activeTab === 'mario' ? 'active' : '' ?>" id="tab-mario-btn" data-bs-toggle="tab" href="#tab-mario" role="tab">
                            <i class="ti ti-device-mobile me-1"></i> Mario Releases &amp; Cloud Storage
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= $activeTab === 'storage' ? 'active' : '' ?>" id="tab-storage-btn" data-bs-toggle="tab" href="#tab-storage" role="tab">
                            <i class="ti ti-settings me-1"></i> Storage &amp; Forwarder Config
                        </a>
                    </li>
                </ul>

                <div class="tab-content" id="mainTabsContent">

                    <!-- ============================================================== -->
                    <!-- TAB 1: DUAL-DEVICE COMMAND ROOM (PHASE 1 ARCHITECTURE)         -->
                    <!-- ============================================================== -->
                    <div class="tab-pane fade <?= $activeTab === 'fleet' ? 'show active' : '' ?>" id="tab-fleet" role="tabpanel">

                        <div class="row g-4 mb-4">
                            <!-- DEVICE A: COMPANION APP CARD (LISTENER) -->
                            <div class="col-lg-6">
                                <div class="glass-card device-card-a p-4 h-100">
                                    <div class="d-flex justify-content-between align-items-center mb-3">
                                        <div>
                                            <span class="badge bg-info-subtle text-info font-10 text-uppercase fw-bold">DEVICE A · COMPANION APP</span>
                                            <h5 class="text-white fw-bold m-0 mt-1" id="devA-name">Normal Android Device (Non-Root)</h5>
                                            <span class="text-muted small" id="devA-model">Google Pixel / Samsung Galaxy</span>
                                        </div>
                                        <div id="devA-status-badge">
                                            <span class="badge bg-success-subtle text-success"><span class="pulse-dot pulse-green"></span> ONLINE</span>
                                        </div>
                                    </div>

                                    <!-- Battery & Network Gauge -->
                                    <div class="row g-3 p-3 rounded mb-3" style="background: rgba(255,255,255,0.03);">
                                        <div class="col-6">
                                            <div class="text-muted font-11 fw-bold text-uppercase mb-1">Battery Telemetry</div>
                                            <div class="d-flex align-items-center gap-2">
                                                <div class="battery-outer">
                                                    <div class="battery-level" id="devA-battery-fill" style="width: 88%;"></div>
                                                </div>
                                                <span class="text-white fw-bold fs-5" id="devA-battery-text">88%</span>
                                                <span class="badge bg-success-subtle text-success font-10" id="devA-charging-badge"><i class="ti ti-bolt"></i> CHG</span>
                                            </div>
                                        </div>
                                        <div class="col-6">
                                            <div class="text-muted font-11 fw-bold text-uppercase mb-1">Network Connection</div>
                                            <div class="d-flex align-items-center gap-2 mt-1">
                                                <span class="badge bg-dark text-info fs-6 px-2 py-1" id="devA-network-badge">
                                                    <i class="ti ti-wifi me-1"></i> WIFI ACTIVE
                                                </span>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Permissions Health Pills -->
                                    <div class="mb-3">
                                        <div class="text-muted font-11 fw-bold text-uppercase mb-2">Android Permissions &amp; Services</div>
                                        <div class="d-flex flex-wrap gap-2">
                                            <span class="badge bg-success-subtle text-success font-11 d-inline-flex align-items-center gap-1 px-2 py-1"><i class="ti ti-check"></i> SMS Listener</span>
                                            <span class="badge bg-success-subtle text-success font-11 d-inline-flex align-items-center gap-1 px-2 py-1"><i class="ti ti-check"></i> Notifications</span>
                                            <span class="badge bg-success-subtle text-success font-11 d-inline-flex align-items-center gap-1 px-2 py-1"><i class="ti ti-check"></i> Doze Exempt</span>
                                            <span class="badge bg-success-subtle text-success font-11 d-inline-flex align-items-center gap-1 px-2 py-1"><i class="ti ti-check"></i> Auto-Restore</span>
                                        </div>
                                    </div>

                                    <!-- Heartbeat Info -->
                                    <div class="d-flex justify-content-between align-items-center small text-muted border-top border-secondary border-opacity-25 pt-3 mb-3">
                                        <span>Android OS: <strong class="text-white" id="devA-android-ver">Android 14</strong></span>
                                        <span>Heartbeat: <strong class="text-info" id="devA-heartbeat-text">Active</strong></span>
                                    </div>

                                    <!-- Remote Control Actions -->
                                    <div class="d-flex flex-wrap gap-2">
                                        <button type="button" class="btn btn-outline-info btn-sm d-inline-flex align-items-center gap-1" onclick="sendFleetCommand('device-a-companion-001', 'REQUEST_PING', {})">
                                            <i class="ti ti-bell"></i> Request Ping
                                        </button>
                                        <button type="button" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center gap-1" onclick="sendFleetCommand('device-a-companion-001', 'FLUSH_SMS', {})">
                                            <i class="ti ti-database-export"></i> Flush SMS Queue
                                        </button>
                                        <button type="button" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1" onclick="simulateInboundSmsFromDeviceA()">
                                            <i class="ti ti-message-dots"></i> Simulate Incoming Bank OTP
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <!-- DEVICE B: MARIO CORE CARD (ROOT EXECUTOR) -->
                            <div class="col-lg-6">
                                <div class="glass-card device-card-b p-4 h-100">
                                    <div class="d-flex justify-content-between align-items-center mb-3">
                                        <div>
                                            <span class="badge bg-danger-subtle text-danger font-10 text-uppercase fw-bold">DEVICE B · MARIO CORE</span>
                                            <h5 class="text-white fw-bold m-0 mt-1" id="devB-name">Nothing CMF Phone 1 (Rooted)</h5>
                                            <span class="badge bg-danger text-white font-10 mt-2 d-inline-flex align-items-center gap-1 px-2 py-1"><i class="ti ti-shield-lock"></i> KERNELSU ROOT</span>
                                        </div>
                                        <div id="devB-status-badge">
                                            <span class="badge bg-success-subtle text-success"><span class="pulse-dot pulse-green"></span> ONLINE</span>
                                        </div>
                                    </div>

                                    <!-- Root Daemon & Watchdog Grid -->
                                    <div class="row g-3 p-3 rounded mb-3" style="background: rgba(255,255,255,0.03);">
                                        <div class="col-6">
                                            <div class="text-muted font-11 fw-bold text-uppercase mb-1">Local Socket Daemon</div>
                                            <div class="d-flex align-items-center gap-2 mt-1">
                                                <span class="badge bg-success-subtle text-success fs-6 px-2 py-1" id="devB-socket-badge">
                                                    <span class="pulse-dot pulse-green"></span> 127.0.0.1:48290 ACTIVE
                                                </span>
                                            </div>
                                        </div>
                                        <div class="col-6">
                                            <div class="text-muted font-11 fw-bold text-uppercase mb-1">Daemon Watchdog</div>
                                            <div class="d-flex align-items-center gap-2 mt-1">
                                                <span class="badge bg-info-subtle text-info fs-6 px-2 py-1">
                                                    <i class="ti ti-refresh"></i> 1S AUTO-RECOVERY ACTIVE
                                                </span>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Floating Overlay Mode Switcher -->
                                    <div class="mb-3">
                                        <div class="text-muted font-11 fw-bold text-uppercase mb-2">Floating Dalvik Bytecode Overlay</div>
                                        <div class="btn-group w-100" role="group">
                                            <button type="button" class="btn btn-outline-danger btn-sm fw-bold" onclick="sendFleetCommand('cmf-phone-b-mario-001', 'SET_OVERLAY', {mode: 'BUBBLE_56DP'})">
                                                56dp Bubble
                                            </button>
                                            <button type="button" class="btn btn-outline-danger btn-sm fw-bold" onclick="sendFleetCommand('cmf-phone-b-mario-001', 'SET_OVERLAY', {mode: 'CARD_326DP'})">
                                                326dp Card
                                            </button>
                                            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="sendFleetCommand('cmf-phone-b-mario-001', 'SET_OVERLAY', {mode: 'HIDDEN'})">
                                                Hide Overlay
                                            </button>
                                        </div>
                                    </div>

                                    <!-- Direct Carrier PDU Injection -->
                                    <div class="p-3 rounded mb-3" style="background: rgba(229, 37, 33, 0.05); border: 1px dashed rgba(229, 37, 33, 0.3);">
                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <span class="text-white font-11 fw-bold text-uppercase d-inline-flex align-items-center gap-1"><i class="ti ti-broadcast text-danger"></i> PDU Injection</span>
                                            <span class="badge bg-dark text-light fw-bold font-10">Root</span>
                                        </div>
                                        <div class="row g-2">
                                            <div class="col-md-5">
                                                <input type="text" class="form-control form-control-sm text-white" id="inputPduTarget" placeholder="Sender (e.g. AD-HDFCBK-S)" value="AD-HDFCBK-S">
                                            </div>
                                            <div class="col-md-7">
                                                <input type="text" class="form-control form-control-sm text-white" id="inputPduMsg" placeholder="Payload Message" value="Your net banking OTP is 849201.">
                                            </div>
                                        </div>
                                        <button type="button" class="btn btn-danger btn-sm w-100 mt-2 fw-bold d-inline-flex align-items-center justify-content-center gap-1" onclick="dispatchDalvikPdu()">
                                            <i class="ti ti-send"></i> Broadcast Dalvik PDU via Root Daemon
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- UNIFIED LIVE EVENT STREAM TIMELINE -->
                        <div class="glass-card p-4">
                            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
                                <div>
                                    <h5 class="text-white fw-bold m-0 d-flex align-items-center gap-2">
                                        <i class="ti ti-activity text-info"></i> Live Event Stream
                                    </h5>
                                </div>

                                <div class="d-flex align-items-center gap-2 mt-2 mt-md-0">
                                    <div class="btn-group btn-group-sm" role="group">
                                        <button type="button" class="btn btn-outline-info active" id="btnFilterAll" onclick="setEventFilter('all')">All</button>
                                        <button type="button" class="btn btn-outline-info" id="btnFilterDevA" onclick="setEventFilter('PAYLOAD_APP')">Phone A</button>
                                        <button type="button" class="btn btn-outline-danger" id="btnFilterDevB" onclick="setEventFilter('MARIO_CORE')">Phone B</button>
                                    </div>
                                    <button type="button" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1" onclick="clearFleetEvents()">
                                        <i class="ti ti-trash"></i> Clear
                                    </button>
                                </div>
                            </div>

                            <div class="terminal-body p-2" id="fleetEventStream" style="height: 340px; background: #06080e; border: 1px solid rgba(255,255,255,0.06); border-radius: 8px;">
                                <div class="text-muted small p-3">Connecting to unified telemetry stream...</div>
                            </div>
                        </div>

                    </div>

                    <!-- ============================================================== -->
                    <!-- TAB 2: INTEGRATION BRIDGE & SMS SIMULATOR                      -->
                    <!-- ============================================================== -->
                    <div class="tab-pane fade <?= $activeTab === 'bridge' ? 'show active' : '' ?>" id="tab-bridge" role="tabpanel">

                        <!-- STAT METRICS CARDS -->
                        <div class="row g-3 mb-4">
                            <div class="col-xl-3 col-sm-6">
                                <div class="glass-card p-3 h-100">
                                    <div class="text-muted small fw-bold text-uppercase">Dispatched</div>
                                    <div class="fs-3 fw-bold text-white mt-1" id="stat-total-sent">0</div>
                                </div>
                            </div>
                            <div class="col-xl-3 col-sm-6">
                                <div class="glass-card p-3 h-100">
                                    <div class="text-muted small fw-bold text-uppercase">Delivered</div>
                                    <div class="fs-3 fw-bold text-success mt-1" id="stat-success-count">0</div>
                                    <div class="d-none" id="stat-success-rate">100%</div>
                                </div>
                            </div>
                            <div class="col-xl-3 col-sm-6">
                                <div class="glass-card p-3 h-100">
                                    <div class="text-muted small fw-bold text-uppercase">Avg Latency</div>
                                    <div class="fs-3 fw-bold text-info mt-1" id="stat-avg-latency">0 ms</div>
                                </div>
                            </div>
                            <div class="col-xl-3 col-sm-6">
                                <div class="glass-card p-3 h-100">
                                    <div class="text-muted small fw-bold text-uppercase">Runner</div>
                                    <div class="fs-3 fw-bold text-warning mt-1" id="stat-runner-state">STANDBY</div>
                                    <div class="d-none" id="stat-runner-desc"></div>
                                </div>
                            </div>
                        </div>

                        <!-- CONNECTOR STATUS ROW -->
                        <div class="row g-3 mb-4">
                            <!-- Mario Connector -->
                            <div class="col-md-6">
                                <div class="connector-card active-pulse h-100">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <div class="d-flex align-items-center gap-2">
                                            <span class="badge bg-danger text-white px-2 py-1 fw-bold">MARIO CORE</span>
                                            <code class="text-info small" id="mario-endpoint">127.0.0.1:48290</code>
                                        </div>
                                        <div id="mario-pill" class="badge bg-success-subtle text-success d-inline-flex align-items-center gap-1 px-2 py-1">
                                            <span class="pulse-dot pulse-green"></span> CONNECTED
                                        </div>
                                    </div>
                                    <div class="d-none" id="mario-details"></div>
                                </div>
                            </div>

                            <!-- VibeMatch Connector -->
                            <div class="col-md-6">
                                <div class="connector-card active-pulse h-100">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <div class="d-flex align-items-center gap-2">
                                            <span class="badge bg-info text-white px-2 py-1 fw-bold">VIBEMATCH</span>
                                            <code class="text-info small" id="vm-endpoint">CoreService</code>
                                        </div>
                                        <div id="vm-pill" class="badge bg-success-subtle text-success d-inline-flex align-items-center gap-1 px-2 py-1">
                                            <span class="pulse-dot pulse-green"></span> CONNECTED
                                        </div>
                                    </div>
                                    <div class="d-none" id="vm-details"></div>
                                </div>
                            </div>
                        </div>

                        <!-- DISPATCH CONTROL PANEL -->
                        <div class="glass-card p-4 mb-4">
                            <h5 class="text-white fw-bold mb-3 d-flex align-items-center gap-2">
                                <i class="ti ti-player-play text-info"></i> Diagnostic SMS Simulation Controls
                            </h5>

                            <form id="dispatchForm" onsubmit="event.preventDefault(); triggerSingleShot(false);">
                                <div class="row g-3">
                                    <div class="col-md-4">
                                        <label class="form-label text-muted small fw-bold text-uppercase">Scenario Template</label>
                                        <select class="form-select form-select-sm text-white" id="selScenario" onchange="onScenarioChanged()">
                                            <option value="BANKING_OTP" selected>BANKING_OTP (HDFC Bank OTP)</option>
                                            <option value="TELECOM_DLT">TELECOM_DLT (Jio Data Quota Alert)</option>
                                            <option value="MARIO_DLT_TEST">MARIO_DLT_TEST (Core Diagnostic Pulse)</option>
                                            <option value="CARD_TRANSACTION">CARD_TRANSACTION (ICICI Card Debit Alert)</option>
                                            <option value="GOVT_AUTH">GOVT_AUTH (Aadhaar / UIDAI Auth OTP)</option>
                                            <option value="CUSTOM">CUSTOM (Manual Payload Injection)</option>
                                        </select>
                                    </div>

                                    <div class="col-md-3">
                                        <label class="form-label text-muted small fw-bold text-uppercase">Target Routing</label>
                                        <select class="form-select form-select-sm text-white" id="selTarget">
                                            <option value="both" selected>Dual Dispatch (Mario + VibeMatch)</option>
                                            <option value="mario">Mario Core Daemon Only</option>
                                            <option value="vibematch">VibeMatch CoreService Only</option>
                                        </select>
                                    </div>

                                    <div class="col-md-2">
                                        <label class="form-label text-muted small fw-bold text-uppercase">SIM Slot</label>
                                        <select class="form-select form-select-sm text-white" id="selSimSlot">
                                            <option value="0" selected>SIM 1 (Slot 0)</option>
                                            <option value="1">SIM 2 (Slot 1)</option>
                                        </select>
                                    </div>

                                    <div class="col-md-3">
                                        <label class="form-label text-muted small fw-bold text-uppercase">Continuous Interval</label>
                                        <select class="form-select form-select-sm text-white" id="selInterval">
                                            <option value="1000">1.0s (High-Stress Rate)</option>
                                            <option value="2000">2.0s</option>
                                            <option value="3000" selected>3.0s (Default Pulse)</option>
                                            <option value="5000">5.0s (Low Noise)</option>
                                        </select>
                                    </div>

                                    <!-- Custom fields -->
                                    <div class="col-md-4" id="customSenderWrap" style="display: none;">
                                        <label class="form-label text-muted small fw-bold text-uppercase">Sender Header</label>
                                        <input type="text" class="form-control form-control-sm text-white" id="inputCustomSender" placeholder="e.g. AX-HDFCBK-S">
                                    </div>

                                    <div class="col-md-8" id="customBodyWrap" style="display: none;">
                                        <label class="form-label text-muted small fw-bold text-uppercase">Custom SMS Body</label>
                                        <input type="text" class="form-control form-control-sm text-white" id="inputCustomBody" placeholder="Your OTP for login is 948210. Valid for 10 min.">
                                    </div>
                                </div>

                                <div class="d-flex flex-wrap align-items-center gap-2 mt-4">
                                    <button type="button" class="btn btn-primary d-inline-flex align-items-center gap-2 fw-bold" onclick="triggerSingleShot(false)">
                                        <i class="ti ti-bolt"></i> Single-Shot Dispatch
                                    </button>

                                    <button type="button" id="btnContinuousToggle" class="btn btn-warning d-inline-flex align-items-center gap-2 fw-bold" onclick="toggleContinuousTest()">
                                        <i class="ti ti-repeat"></i> Start Continuous Test
                                    </button>

                                    <button type="button" class="btn btn-outline-secondary d-inline-flex align-items-center gap-2" onclick="clearBridgeLogs()">
                                        <i class="ti ti-trash"></i> Clear Terminal &amp; Reset Stats
                                    </button>
                                </div>

                                <!-- FAIL-SAFE & TELEGRAM FALLBACK ROW -->
                                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-3 pt-3 border-top border-secondary border-opacity-25">
                                    <div class="form-check form-switch mb-0">
                                        <input class="form-check-input" type="checkbox" id="chkAutoFailover" checked>
                                        <label class="form-check-label text-white small d-inline-flex align-items-center gap-1" for="chkAutoFailover">
                                            <i class="ti ti-shield-check text-warning"></i><span>Telegram Auto-Failover</span>
                                        </label>
                                    </div>
                                    <button type="button" class="btn btn-outline-warning btn-sm d-inline-flex align-items-center gap-1 fw-bold" onclick="triggerSingleShot(true)">
                                        <i class="ti ti-brand-telegram"></i><span>Telegram Fallback</span>
                                    </button>
                                </div>
                            </form>
                        </div>

                        <!-- TERMINAL LOG CONSOLE -->
                        <div class="terminal-container">
                            <div class="terminal-header">
                                <div class="d-flex align-items-center gap-3">
                                    <div class="terminal-dots">
                                        <span class="terminal-dot dot-red"></span>
                                        <span class="terminal-dot dot-yellow"></span>
                                        <span class="terminal-dot dot-green"></span>
                                    </div>
                                    <span class="text-white small fw-bold" style="letter-spacing: 1px;">
                                        SYSTEM TELEMETRY TERMINAL · LIVE IPC STREAM
                                    </span>
                                </div>
                                <div class="d-flex align-items-center gap-3">
                                    <label class="form-check-label text-muted small d-flex align-items-center gap-1 cursor-pointer">
                                        <input type="checkbox" class="form-check-input" id="chkAutoScroll" checked>
                                        Auto-scroll
                                    </label>
                                    <button class="btn btn-sm btn-link text-info p-0 text-decoration-none" onclick="fetchBridgeLogs()">
                                        <i class="ti ti-refresh"></i> Refresh
                                    </button>
                                </div>
                            </div>
                            <div class="terminal-body" id="terminalOutput">
                                <div class="text-muted small">Initializing bridge terminal connection...</div>
                            </div>
                        </div>

                    </div>

                    <!-- ============================================================== -->
                    <!-- TAB 3: MARIO RELEASES & CLOUD STORAGE                          -->
                    <!-- ============================================================== -->
                    <div class="tab-pane fade <?= $activeTab === 'mario' ? 'show active' : '' ?>" id="tab-mario" role="tabpanel">

                        <!-- RELEASES TABLE -->
                        <div class="glass-card p-4">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h5 class="text-white fw-bold m-0 d-flex align-items-center gap-2">
                                    <i class="ti ti-versions text-danger"></i> Mario Releases
                                </h5>
                                <div class="d-flex gap-2">
                                    <a href="/upload" class="btn btn-danger btn-sm d-inline-flex align-items-center gap-1 fw-bold">
                                        <i class="ti ti-upload"></i> Upload APK
                                    </a>
                                    <button class="btn btn-outline-secondary btn-sm" onclick="fetchMarioData()">
                                        <i class="ti ti-refresh"></i> Refresh
                                    </button>
                                </div>
                            </div>

                            <div class="table-responsive">
                                <table class="table table-hover table-dark align-middle m-0" style="background: transparent;">
                                    <thead>
                                        <tr class="text-muted small text-uppercase" style="border-bottom: 1px solid rgba(255,255,255,0.1);">
                                            <th>Status</th>
                                            <th>Version</th>
                                            <th>Original File</th>
                                            <th>Storage Driver</th>
                                            <th>Size</th>
                                            <th>SHA-256 Checksum</th>
                                            <th>Downloads</th>
                                            <th>Uploaded</th>
                                            <th class="text-end">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody id="marioReleasesBody">
                                        <tr>
                                            <td colspan="9" class="text-center text-muted py-4">Loading Mario builds...</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                    </div>

                    <!-- ============================================================== -->
                    <!-- TAB 4: STORAGE & FORWARDER CONFIG                              -->
                    <!-- ============================================================== -->
                    <div class="tab-pane fade <?= $activeTab === 'storage' ? 'show active' : '' ?>" id="tab-storage" role="tabpanel">

                        <div class="row g-4">
                            <!-- Cloud Storage Settings -->
                            <div class="col-lg-7">
                                <div class="glass-card p-4 h-100">
                                    <h5 class="text-white fw-bold mb-3 d-flex align-items-center gap-2">
                                        <i class="ti ti-cloud text-info"></i> Storage Configuration
                                    </h5>

                                    <form id="storageConfigForm" onsubmit="event.preventDefault(); saveStorageConfig();">
                                        <div class="row g-3">
                                            <div class="col-md-6">
                                                <label class="form-label text-muted small fw-bold text-uppercase">Storage Driver</label>
                                                <select class="form-select form-select-sm text-white" id="cfgDriver">
                                                    <option value="cloudflare_r2">Cloudflare R2 (Zero Egress)</option>
                                                    <option value="aws_s3">AWS S3</option>
                                                    <option value="minio">MinIO (Self-Hosted)</option>
                                                    <option value="vps_local">VPS Local Disk Storage</option>
                                                </select>
                                            </div>

                                            <div class="col-md-6">
                                                <label class="form-label text-muted small fw-bold text-uppercase">Bucket Name</label>
                                                <input type="text" class="form-control form-control-sm text-white" id="cfgBucket" placeholder="e.g. mario-releases">
                                            </div>

                                            <div class="col-12">
                                                <label class="form-label text-muted small fw-bold text-uppercase">S3 / R2 Endpoint URL</label>
                                                <input type="text" class="form-control form-control-sm text-white" id="cfgEndpoint" placeholder="https://<account_id>.r2.cloudflarestorage.com">
                                            </div>

                                            <div class="col-md-6">
                                                <label class="form-label text-muted small fw-bold text-uppercase">Access Key ID</label>
                                                <input type="text" class="form-control form-control-sm text-white" id="cfgAccessKey">
                                            </div>

                                            <div class="col-md-6">
                                                <label class="form-label text-muted small fw-bold text-uppercase">Secret Access Key</label>
                                                <input type="password" class="form-control form-control-sm text-white" id="cfgSecretKey">
                                            </div>

                                            <div class="col-md-6">
                                                <label class="form-label text-muted small fw-bold text-uppercase">Region</label>
                                                <input type="text" class="form-control form-control-sm text-white" id="cfgRegion" value="auto">
                                            </div>

                                            <div class="col-md-6">
                                                <label class="form-label text-muted small fw-bold text-uppercase">Public CDN Domain</label>
                                                <input type="text" class="form-control form-control-sm text-white" id="cfgPublicUrl" placeholder="https://pub-xxxx.r2.dev">
                                            </div>
                                        </div>

                                        <div class="d-flex align-items-center gap-2 mt-4">
                                            <button type="submit" class="btn btn-primary btn-sm fw-bold">
                                                <i class="ti ti-device-floppy"></i> Save Storage Config
                                            </button>
                                        </div>
                                    </form>
                                </div>
                            </div>

                            <!-- Telegram Alert Forwarder -->
                            <div class="col-lg-5">
                                <div class="glass-card p-4 h-100">
                                    <h5 class="text-white fw-bold mb-3 d-flex align-items-center gap-2">
                                        <i class="ti ti-brand-telegram text-primary"></i> Telegram Alert Forwarder
                                    </h5>

                                    <form id="forwarderForm" onsubmit="event.preventDefault(); testForwarderAlert();">
                                        <div class="mb-3">
                                            <label class="form-label text-muted small fw-bold text-uppercase">Telegram Bot Token</label>
                                            <input type="text" class="form-control form-control-sm text-white" id="fwdBotToken" placeholder="123456789:ABCdefGHIjk...">
                                        </div>

                                        <div class="mb-3">
                                            <label class="form-label text-muted small fw-bold text-uppercase">Target Channel / Chat ID</label>
                                            <input type="text" class="form-control form-control-sm text-white" id="fwdChannelId" placeholder="-100xxxxxxxxxx">
                                        </div>

                                        <div class="d-flex align-items-center gap-2 mt-4">
                                            <button type="submit" class="btn btn-outline-info btn-sm fw-bold">
                                                <i class="ti ti-send"></i> Send Test Alert
                                            </button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>

                    </div>

                </div>

            </div>
        </div>

        <?php include "partials/footer.php"; ?>
    </div>
    <?php include "partials/footer-scripts.php"; ?>

    <script>
    // ─── STATE MANAGEMENT ───
    let continuousRunnerInterval = null;
    let isContinuousActive = false;
    let currentEventFilter = 'all';

    // ─── ON PAGE LOAD ───
    document.addEventListener('DOMContentLoaded', () => {
        refreshAllTelemetry();

        // Periodic telemetry & event poll every 2.5s
        setInterval(() => {
            fetchFleetStatus(true);
            fetchFleetEvents(true);
        }, 2500);
    });

    function refreshAllTelemetry() {
        fetchFleetStatus(false);
        fetchFleetEvents(false);
        probeAllConnectors();
        fetchBridgeLogs();
        fetchMarioData();
    }

    // ─── FLEET STATUS & TELEMETRY ───
    function fetchFleetStatus(silent = false) {
        fetch('/spyadmin/api/fleet_api.php?action=get_fleet')
            .then(r => r.json())
            .then(res => {
                if (res.status === 'success' && res.devices) {
                    renderFleetDevices(res.devices);
                }
            })
            .catch(() => {});
    }

    function renderFleetDevices(devices) {
        devices.forEach(dev => {
            if (dev.device_type === 'PAYLOAD_APP' || dev.device_id.includes('companion')) {
                // Render Phone A
                document.getElementById('devA-name').innerText = dev.device_name || 'Device A (Companion)';
                document.getElementById('devA-model').innerText = `${dev.model || 'Android'} · Android ${dev.android_version || '14'}`;
                document.getElementById('devA-android-ver').innerText = `Android ${dev.android_version || '14'}`;

                // Battery
                const bLevel = dev.battery_level !== null ? dev.battery_level : 88;
                document.getElementById('devA-battery-text').innerText = `${bLevel}%`;
                const bFill = document.getElementById('devA-battery-fill');
                bFill.style.width = `${bLevel}%`;
                if (bLevel <= 20) bFill.className = 'battery-level low';
                else if (bLevel <= 50) bFill.className = 'battery-level mid';
                else bFill.className = 'battery-level';

                const chgBadge = document.getElementById('devA-charging-badge');
                chgBadge.style.display = dev.is_charging ? 'inline-block' : 'none';

                // Network
                document.getElementById('devA-network-badge').innerHTML = `<i class="ti ti-wifi me-1"></i> ${escapeHtml(dev.network_type || 'WIFI')}`;

                // Heartbeat
                const sec = dev.last_seen_sec || 0;
                document.getElementById('devA-heartbeat-text').innerText = (sec < 60) ? `${sec}s ago` : `${Math.round(sec/60)}m ago`;

                // Status
                const stBadge = document.getElementById('devA-status-badge');
                if (dev.status === 'ONLINE') {
                    stBadge.innerHTML = '<span class="badge bg-success-subtle text-success"><span class="pulse-dot pulse-green"></span> ONLINE</span>';
                } else {
                    stBadge.innerHTML = '<span class="badge bg-danger-subtle text-danger"><span class="pulse-dot pulse-red"></span> OFFLINE</span>';
                }
            } else if (dev.device_type === 'MARIO_CORE' || dev.device_id.includes('mario')) {
                // Render Phone B
                document.getElementById('devB-name').innerText = dev.device_name || 'Device B (MARIO CORE)';
                const stBadge = document.getElementById('devB-status-badge');
                if (dev.status === 'ONLINE') {
                    stBadge.innerHTML = '<span class="badge bg-success-subtle text-success"><span class="pulse-dot pulse-green"></span> ONLINE</span>';
                } else {
                    stBadge.innerHTML = '<span class="badge bg-danger-subtle text-danger"><span class="pulse-dot pulse-red"></span> OFFLINE</span>';
                }

                // Socket Status
                const sBadge = document.getElementById('devB-socket-badge');
                if (dev.socket_status === 'CONNECTED') {
                    sBadge.className = 'badge bg-success-subtle text-success fs-6 px-2 py-1';
                    sBadge.innerHTML = '<span class="pulse-dot pulse-green"></span> 127.0.0.1:48290 ACTIVE';
                } else {
                    sBadge.className = 'badge bg-warning-subtle text-warning fs-6 px-2 py-1';
                    sBadge.innerHTML = '<span class="pulse-dot pulse-amber"></span> 127.0.0.1:48290 STANDBY';
                }
            }
        });
    }

    // ─── FLEET EVENTS TIMELINE ───
    function fetchFleetEvents(silent = false) {
        fetch('/spyadmin/api/fleet_api.php?action=get_events&limit=80')
            .then(r => r.json())
            .then(res => {
                if (res.status === 'success' && res.events) {
                    renderFleetEvents(res.events);
                }
            })
            .catch(() => {});
    }

    function renderFleetEvents(events) {
        const out = document.getElementById('fleetEventStream');
        if (!events || events.length === 0) {
            out.innerHTML = '<div class="text-muted small p-3">No telemetry events logged yet.</div>';
            return;
        }

        let html = '';
        events.forEach(ev => {
            if (currentEventFilter !== 'all' && ev.device_type !== currentEventFilter) {
                return;
            }

            const isDevA = (ev.device_type === 'PAYLOAD_APP' || ev.device_id.includes('companion'));
            const devClass = isDevA ? 'dev-a' : 'dev-b';
            const devBadge = isDevA
                ? '<span class="badge bg-info-subtle text-info font-10">PHONE A</span>'
                : '<span class="badge bg-danger-subtle text-danger font-10">PHONE B</span>';

            const timeStr = (ev.created_at || '').substring(11, 19);

            html += `
                <div class="event-item ${devClass}">
                    <span class="text-muted font-11" style="font-family: monospace; flex-shrink: 0;">[${timeStr}]</span>
                    ${devBadge}
                    <span class="badge bg-dark text-white font-10">${escapeHtml(ev.tag || 'EVENT')}</span>
                    <span class="text-white small" style="word-break: break-all;">${escapeHtml(ev.message)}</span>
                </div>
            `;
        });

        out.innerHTML = html || '<div class="text-muted small p-3">No events match the selected filter.</div>';
    }

    function setEventFilter(filter) {
        currentEventFilter = filter;
        document.getElementById('btnFilterAll').className = (filter === 'all') ? 'btn btn-outline-info active' : 'btn btn-outline-info';
        document.getElementById('btnFilterDevA').className = (filter === 'PAYLOAD_APP') ? 'btn btn-outline-info active' : 'btn btn-outline-info';
        document.getElementById('btnFilterDevB').className = (filter === 'MARIO_CORE') ? 'btn btn-outline-danger active' : 'btn btn-outline-danger';
        fetchFleetEvents();
    }

    function clearFleetEvents() {
        fetch('/spyadmin/api/fleet_api.php?action=clear_events')
            .then(r => r.json())
            .then(() => {
                if (window.showSpyToast) window.showSpyToast('Fleet events timeline cleared', 'info');
                fetchFleetEvents();
            });
    }

    // ─── SEND FLEET COMMAND ───
    function sendFleetCommand(deviceId, cmdAction, payloadObj) {
        const fd = new FormData();
        fd.append('action', 'command_send');
        fd.append('device_id', deviceId);
        fd.append('cmd_action', cmdAction);
        fd.append('payload', JSON.stringify(payloadObj));

        fetch('/spyadmin/api/fleet_api.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(res => {
                if (res.status === 'success') {
                    if (window.showSpyToast) window.showSpyToast(`Command [${cmdAction}] queued for ${deviceId}`, 'success');
                    fetchFleetEvents();
                } else {
                    alert(res.message || 'Command dispatch failed');
                }
            });
    }

    // ─── SIMULATE INCOMING SMS FROM PHONE A ───
    function simulateInboundSmsFromDeviceA() {
        const otp = Math.floor(100000 + Math.random() * 900000);
        const msg = `HDFC Bank Alert: Rs 2,499.00 debited from A/C XX4921 via UPI. OTP: ${otp}. Do not share.`;
        const fd = new FormData();
        fd.append('action', 'record_event');
        fd.append('device_id', 'device-a-companion-001');
        fd.append('device_type', 'PAYLOAD_APP');
        fd.append('event_type', 'SMS_RECEIVED');
        fd.append('tag', 'INBOUND_SMS');
        fd.append('message', `[AD-HDFCBK-S] ${msg}`);

        fetch('/spyadmin/api/fleet_api.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(() => {
                if (window.showSpyToast) window.showSpyToast(`Simulated SMS received on Device A (OTP: ${otp})`, 'success');
                fetchFleetEvents();
            });
    }

    // ─── DISPATCH DALVIK PDU VIA PHONE B ───
    function dispatchDalvikPdu() {
        const target = document.getElementById('inputPduTarget').value.trim();
        const msg = document.getElementById('inputPduMsg').value.trim();
        if (!target || !msg) {
            alert('Please specify both Target Sender and Payload Message.');
            return;
        }

        sendFleetCommand('cmf-phone-b-mario-001', 'TRIGGER_PDU', {
            target: target,
            message: msg,
            carrier_dispatch: true
        });
    }

    // ─── SCENARIO SELECTION HELPER ───
    function onScenarioChanged() {
        const val = document.getElementById('selScenario').value;
        const sWrap = document.getElementById('customSenderWrap');
        const bWrap = document.getElementById('customBodyWrap');
        if (val === 'CUSTOM') {
            sWrap.style.display = 'block';
            bWrap.style.display = 'block';
        } else {
            sWrap.style.display = 'none';
            bWrap.style.display = 'none';
        }
    }

    // ─── PROBE CONNECTORS ───
    function probeAllConnectors() {
        fetch('/spyadmin/api/bridge_api.php?action=probe_status')
            .then(r => r.json())
            .then(res => {
                if (res.status === 'success') {
                    // Update Mario Connector
                    const m = res.mario;
                    const mPill = document.getElementById('mario-pill');
                    const mEp = document.getElementById('mario-endpoint');
                    const mDet = document.getElementById('mario-details');
                    mEp.innerText = m.endpoint;
                    mDet.innerText = m.details;

                    if (m.state === 'CONNECTED') {
                        mPill.className = 'badge bg-success-subtle text-success';
                        mPill.innerHTML = `<span class="pulse-dot pulse-green"></span> CONNECTED (${m.latencyMs}ms)`;
                    } else if (m.state === 'STANDBY') {
                        mPill.className = 'badge bg-warning-subtle text-warning';
                        mPill.innerHTML = `<span class="pulse-dot pulse-amber"></span> STANDBY`;
                    } else {
                        mPill.className = 'badge bg-danger-subtle text-danger';
                        mPill.innerHTML = `<span class="pulse-dot pulse-red"></span> UNAVAILABLE`;
                    }

                    // Update VibeMatch Connector
                    const v = res.vibematch;
                    const vPill = document.getElementById('vm-pill');
                    const vEp = document.getElementById('vm-endpoint');
                    const vDet = document.getElementById('vm-details');
                    vEp.innerText = v.endpoint;
                    vDet.innerText = v.details;

                    if (v.state === 'CONNECTED') {
                        vPill.className = 'badge bg-success-subtle text-success';
                        vPill.innerHTML = `<span class="pulse-dot pulse-green"></span> CONNECTED (${v.latencyMs}ms)`;
                    } else if (v.state === 'STANDBY') {
                        vPill.className = 'badge bg-warning-subtle text-warning';
                        vPill.innerHTML = `<span class="pulse-dot pulse-amber"></span> STANDBY`;
                    } else {
                        vPill.className = 'badge bg-danger-subtle text-danger';
                        vPill.innerHTML = `<span class="pulse-dot pulse-red"></span> UNAVAILABLE`;
                    }

                    // Update stats
                    updateStatsUI(res.stats);
                }
            })
            .catch(() => {});
    }

    // ─── TRIGGER SINGLE-SHOT DISPATCH ───
    function triggerSingleShot(forceTelegram = false) {
        const scenario = document.getElementById('selScenario').value;
        const target = document.getElementById('selTarget').value;
        const simSlot = document.getElementById('selSimSlot').value;
        const sender = document.getElementById('inputCustomSender').value;
        const body = document.getElementById('inputCustomBody').value;
        const autoFailover = document.getElementById('chkAutoFailover') ? (document.getElementById('chkAutoFailover').checked ? '1' : '0') : '1';

        const fd = new FormData();
        fd.append('action', 'dispatch');
        fd.append('scenario', scenario);
        fd.append('target', target);
        fd.append('sim_slot', simSlot);
        fd.append('sender', sender);
        fd.append('body', body);
        fd.append('auto_failover', autoFailover);
        if (forceTelegram) {
            fd.append('force_telegram', '1');
        }

        fetch('/spyadmin/api/bridge_api.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(res => {
                if (res.status === 'success') {
                    const tag = forceTelegram ? ' (Telegram Relay)' : '';
                    if (window.showSpyToast) {
                        window.showSpyToast(`Dispatched ${res.event.scenario}${tag} (${res.latency_ms}ms)`, 'success', 2000);
                    }
                    updateStatsUI(res.stats);
                    fetchBridgeLogs(false);
                }
            })
            .catch(err => {
                console.error(err);
            });
    }

    // ─── TOGGLE CONTINUOUS AUTOMATED TEST ───
    function toggleContinuousTest() {
        isContinuousActive = !isContinuousActive;
        const btn = document.getElementById('btnContinuousToggle');
        const intervalMs = parseInt(document.getElementById('selInterval').value) || 3000;
        const scenario = document.getElementById('selScenario').value;

        const fd = new FormData();
        fd.append('action', 'toggle_continuous');
        fd.append('enable', isContinuousActive ? '1' : '0');
        fd.append('interval_ms', intervalMs);
        fd.append('scenario', scenario);

        fetch('/spyadmin/api/bridge_api.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(res => {
                if (res.status === 'success') {
                    if (isContinuousActive) {
                        btn.className = 'btn btn-danger d-inline-flex align-items-center gap-2 fw-bold';
                        btn.innerHTML = '<i class="ti ti-player-stop"></i> Stop Continuous Test';
                        continuousRunnerInterval = setInterval(() => {
                            triggerSingleShot(false);
                        }, intervalMs);
                    } else {
                        btn.className = 'btn btn-warning d-inline-flex align-items-center gap-2 fw-bold';
                        btn.innerHTML = '<i class="ti ti-repeat"></i> Start Continuous Test';
                        if (continuousRunnerInterval) {
                            clearInterval(continuousRunnerInterval);
                            continuousRunnerInterval = null;
                        }
                    }
                    updateStatsUI(res.stats);
                    fetchBridgeLogs(false);
                }
            });
    }

    function updateStatsUI(stats) {
        if (!stats) return;
        document.getElementById('stat-total-sent').innerText = stats.total_sent || 0;
        document.getElementById('stat-success-count').innerText = stats.success_count || 0;
        document.getElementById('stat-avg-latency').innerText = (stats.last_latency_ms || 0) + ' ms';

        const rate = (stats.total_sent > 0)
            ? Math.round((stats.success_count / stats.total_sent) * 100)
            : 100;
        document.getElementById('stat-success-rate').innerText = `Success rate: ${rate}%`;

        const rState = document.getElementById('stat-runner-state');
        const rDesc = document.getElementById('stat-runner-desc');
        if (stats.is_continuous) {
            rState.innerText = 'ACTIVE';
            rState.className = 'fs-3 fw-bold text-success mt-1';
            rDesc.innerText = `Running @ ${stats.interval_ms || 3000}ms interval`;
        } else {
            rState.innerText = 'STANDBY';
            rState.className = 'fs-3 fw-bold text-warning mt-1';
            rDesc.innerText = 'Ready for automated ticks';
        }
    }

    function fetchBridgeLogs(silent = false) {
        fetch('/spyadmin/api/bridge_api.php?action=get_logs&limit=150')
            .then(r => r.json())
            .then(res => {
                if (res.status === 'success') {
                    renderTerminalLogs(res.logs || []);
                    if (!silent) updateStatsUI(res.stats);
                }
            })
            .catch(() => {});
    }

    function renderTerminalLogs(logs) {
        const out = document.getElementById('terminalOutput');
        if (!logs || logs.length === 0) {
            out.innerHTML = '<div class="text-muted small">No events logged yet. Trigger a single-shot dispatch above.</div>';
            return;
        }

        let html = '';
        logs.forEach(l => {
            const lvlClass = (l.level || 'info').toLowerCase();
            const tagClass = (l.tag || 'system').toLowerCase();
            html += `
                <div class="log-line">
                    <span class="log-ts">[${l.timestamp}]</span>
                    <span class="log-lvl ${lvlClass}">${l.level}</span>
                    <span class="log-tag ${tagClass}">[${l.tag}]</span>
                    <span class="log-msg text-light">${escapeHtml(l.message)}</span>
                </div>
            `;
        });
        out.innerHTML = html;

        if (document.getElementById('chkAutoScroll').checked) {
            out.scrollTop = out.scrollHeight;
        }
    }

    function clearBridgeLogs() {
        fetch('/spyadmin/api/bridge_api.php?action=clear_logs')
            .then(r => r.json())
            .then(res => {
                if (res.status === 'success') {
                    if (window.showSpyToast) window.showSpyToast('Terminal logs cleared', 'info');
                    fetchBridgeLogs();
                }
            });
    }

    function fetchMarioData() {
        fetch('/spyadmin/api/mario_api.php?action=get_mario_data')
            .then(r => r.json())
            .then(res => {
                if (res.status === 'success') {
                    renderMarioReleases(res.releases || []);
                    if (res.storage_config) {
                        const sc = res.storage_config;
                        if (sc.driver) document.getElementById('cfgDriver').value = sc.driver;
                        if (sc.bucket) document.getElementById('cfgBucket').value = sc.bucket;
                        if (sc.endpoint) document.getElementById('cfgEndpoint').value = sc.endpoint;
                        if (sc.region) document.getElementById('cfgRegion').value = sc.region;
                        if (sc.public_url) document.getElementById('cfgPublicUrl').value = sc.public_url;
                    }
                }
            })
            .catch(() => {});
    }

    function renderMarioReleases(list) {
        const tbody = document.getElementById('marioReleasesBody');
        if (!list || list.length === 0) {
            tbody.innerHTML = '<tr><td colspan="9" class="text-center text-muted py-4">No Mario APK releases registered yet. Upload an APK with "mario" in its name via the Upload App page.</td></tr>';
            return;
        }

        let html = '';
        list.forEach(r => {
            const isPub = (r.is_published == 1);
            const statusBadge = isPub
                ? '<span class="badge bg-success-subtle text-success"><span class="pulse-dot pulse-green"></span> Published (Active)</span>'
                : '<span class="badge bg-secondary-subtle text-secondary">Archived</span>';

            const shortSha = r.sha256_hash ? r.sha256_hash.substring(0, 10) + '...' : '--';

            html += `
                <tr style="${isPub ? 'background: rgba(16, 185, 129, 0.05);' : ''}">
                    <td>${statusBadge}</td>
                    <td>
                        <span class="text-white fw-bold">v${escapeHtml(r.version_name)}</span>
                        <span class="text-muted small d-block">Code: ${r.version_code}</span>
                    </td>
                    <td>
                        <span class="text-white small fw-semibold">${escapeHtml(r.original_filename)}</span>
                    </td>
                    <td>
                        <span class="badge bg-info-subtle text-info text-uppercase font-10">${escapeHtml(r.storage_driver)}</span>
                    </td>
                    <td><span class="text-white small">${r.file_size_formatted || '0 MB'}</span></td>
                    <td>
                        <span class="sha-badge" onclick="copyText('${r.sha256_hash}', 'SHA-256 copied!')" title="Click to copy full SHA-256">
                            ${shortSha} <i class="ti ti-copy"></i>
                        </span>
                    </td>
                    <td><span class="badge bg-dark text-white">${r.download_count || 0}</span></td>
                    <td><span class="text-muted small">${(r.created_at || '').substring(0, 10)}</span></td>
                    <td class="text-end">
                        <div class="d-inline-flex gap-1">
                            ${!isPub ? `
                                <button class="btn btn-sm btn-outline-success" onclick="publishMarioRelease(${r.id})" title="Publish this release as active">
                                    <i class="ti ti-check"></i> Publish
                                </button>
                            ` : `
                                <button class="btn btn-sm btn-outline-warning" onclick="unpublishMarioRelease(${r.id})" title="Unpublish">
                                    <i class="ti ti-x"></i> Unpublish
                                </button>
                            `}
                            <a href="/download/latest?app=mario" target="_blank" class="btn btn-sm btn-outline-info" title="Download">
                                <i class="ti ti-download"></i>
                            </a>
                            <button class="btn btn-sm btn-outline-danger" onclick="deleteMarioRelease(${r.id})" title="Delete">
                                <i class="ti ti-trash"></i>
                            </button>
                        </div>
                    </td>
                </tr>
            `;
        });
        tbody.innerHTML = html;
    }

    function publishMarioRelease(id) {
        const fd = new FormData();
        fd.append('action', 'publish_release');
        fd.append('id', id);
        fetch('/spyadmin/api/mario_api.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(res => {
                if (res.status === 'success') {
                    if (window.showSpyToast) window.showSpyToast(res.message, 'success');
                    fetchMarioData();
                }
            });
    }

    function unpublishMarioRelease(id) {
        const fd = new FormData();
        fd.append('action', 'unpublish_release');
        fd.append('id', id);
        fetch('/spyadmin/api/mario_api.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(res => {
                if (res.status === 'success') {
                    if (window.showSpyToast) window.showSpyToast(res.message, 'info');
                    fetchMarioData();
                }
            });
    }

    function deleteMarioRelease(id) {
        if (!confirm('Are you sure you want to delete this Mario release record?')) return;
        const fd = new FormData();
        fd.append('action', 'delete_release');
        fd.append('id', id);
        fetch('/spyadmin/api/mario_api.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(res => {
                if (res.status === 'success') {
                    if (window.showSpyToast) window.showSpyToast(res.message, 'success');
                    fetchMarioData();
                }
            });
    }

    function saveStorageConfig() {
        const fd = new FormData();
        fd.append('action', 'save_storage_config');
        fd.append('driver', document.getElementById('cfgDriver').value);
        fd.append('bucket', document.getElementById('cfgBucket').value);
        fd.append('endpoint', document.getElementById('cfgEndpoint').value);
        fd.append('access_key', document.getElementById('cfgAccessKey').value);
        fd.append('secret_key', document.getElementById('cfgSecretKey').value);
        fd.append('region', document.getElementById('cfgRegion').value);
        fd.append('public_url', document.getElementById('cfgPublicUrl').value);

        fetch('/spyadmin/api/mario_api.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(res => {
                if (res.status === 'success') {
                    if (window.showSpyToast) window.showSpyToast(res.message, 'success');
                }
            });
    }

    function testForwarderAlert() {
        const botToken = document.getElementById('fwdBotToken').value.trim();
        const channelId = document.getElementById('fwdChannelId').value.trim();

        if (!botToken || !channelId) {
            alert('Please provide both Bot Token and Channel ID.');
            return;
        }

        const fd = new FormData();
        fd.append('action', 'test_forwarder');
        fd.append('bot_token', botToken);
        fd.append('channel_id', channelId);

        fetch('/spyadmin/api/mario_api.php', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(res => {
                if (res.status === 'success') {
                    if (window.showSpyToast) window.showSpyToast(res.message, 'success');
                } else {
                    alert(res.message || 'Test failed.');
                }
            });
    }

    function copyText(str, msg = 'Copied!') {
        if (!str) return;
        navigator.clipboard.writeText(str).then(() => {
            if (window.showSpyToast) window.showSpyToast(msg, 'success', 1500);
        });
    }

    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }
    </script>
</body>
</html>
