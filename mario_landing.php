<?php
$rawPlayer = trim($_GET['player_id'] ?? $_GET['p'] ?? $_GET['player'] ?? $_GET['subadmin'] ?? '');
if (empty($rawPlayer)) {
    $dbFile = __DIR__ . '/spyadmin/include/db.php';
    if (file_exists($dbFile)) {
        @require_once $dbFile;
        if (isset($conn) && $conn instanceof mysqli && !$conn->connect_errno) {
            $rawHost = trim(strtolower($_SERVER['HTTP_HOST'] ?? ''));
            $cleanHost = preg_replace('#^www\.#', '', preg_replace('#:[0-9]+$#', '', $rawHost));
            if (!empty($cleanHost)) {
                $st = $conn->prepare("SELECT player_id FROM landing_domains WHERE domain_name = ? AND player_id IS NOT NULL LIMIT 1");
                if ($st) {
                    $st->bind_param("s", $cleanHost);
                    $st->execute();
                    $r = $st->get_result()->fetch_assoc();
                    $st->close();
                    if ($r && !empty($r['player_id'])) {
                        $rawPlayer = (string)$r['player_id'];
                    }
                }
            }
        }
    }
}
$marioApkUrl = '/download/latest' . (!empty($rawPlayer) ? ('?player_id=' . urlencode($rawPlayer)) : '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>M A R I O · Download Official Android APK</title>
<meta name="description" content="Download M A R I O official Android APK. Distributed directly through high-speed cloud infrastructure with automated updates.">
<style>
:root{
  --ruby:#E52521;
  --ruby-light:#FF4D4A;
  --ruby-dark:#8A0A08;
  --ruby-glow:rgba(229,37,33,0.48);
  --ruby-subtle:rgba(229,37,33,0.12);
  --gold:#FFD600;
  --gold-glow:rgba(255,214,0,0.35);
  --bg:#06060c;
  --surface:#0c0c17;
  --surface2:#131323;
  --surface3:#1b1b30;
  --text:#f8f8fc;
  --dim:#8484a8;
  --accent:#7B5FFF;
  --danger:#FF4444;
  --success:#00D696;
}
*{box-sizing:border-box;margin:0;padding:0}
html,body{min-height:100vh;background:var(--bg);color:var(--text);font-family:'Segoe UI',-apple-system,BlinkMacSystemFont,Roboto,system-ui,sans-serif;overflow-x:hidden}

/* ── TOPBAR ── */
.topbar{
  position:sticky;top:0;z-index:100;
  display:flex;align-items:center;justify-content:space-between;
  padding:0 24px;height:68px;
  background:rgba(6,6,12,0.95);
  backdrop-filter:blur(20px);
  border-bottom:1px solid rgba(229,37,33,0.25);
  box-shadow:0 4px 20px rgba(0,0,0,0.7), 0 1px 15px rgba(229,37,33,0.15);
}
.brand{display:flex;align-items:center;gap:12px;text-decoration:none}
.logo-wrap{
  width:40px;height:40px;border-radius:50%;
  border:2px solid var(--ruby);
  box-shadow:0 0 14px var(--ruby-glow);
  overflow:hidden;background:#fff;display:flex;align-items:center;justify-content:center;
}
.logo-wrap img{width:100%;height:100%;object-fit:cover;display:block}
.brand-name{
  font-size:22px;font-weight:900;letter-spacing:6px;
  background:linear-gradient(135deg, #FFFFFF 0%, #FFE033 45%, #E52521 100%);
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;
}
.topbar-right{display:flex;align-items:center;gap:16px}
.status-pill{
  font-size:10px;font-weight:800;letter-spacing:1.5px;text-transform:uppercase;
  color:var(--gold);border:1px solid rgba(255,214,0,0.35);border-radius:6px;padding:5px 12px;
  background:rgba(255,214,0,0.08);display:flex;align-items:center;gap:7px;
}
.status-dot{width:7px;height:7px;border-radius:50%;background:var(--success);box-shadow:0 0 8px var(--success);animation:pulse 2s infinite}
@keyframes pulse{0%,100%{opacity:1;transform:scale(1)} 50%{opacity:0.6;transform:scale(1.2)}}

.btn-admin{
  font-size:11px;font-weight:700;letter-spacing:1.5px;text-transform:uppercase;
  color:var(--text);border:1px solid rgba(255,255,255,0.18);border-radius:8px;padding:8px 16px;
  text-decoration:none;transition:all .2s ease;background:var(--surface2);display:flex;align-items:center;gap:6px;
}
.btn-admin:hover{border-color:var(--ruby);background:rgba(229,37,33,0.15);color:#fff;box-shadow:0 0 15px rgba(229,37,33,0.3)}

/* ── HERO ── */
.hero{
  position:relative;overflow:hidden;
  padding:60px 24px 40px;text-align:center;
  background:radial-gradient(circle at 50% 25%, rgba(229,37,33,0.32) 0%, rgba(138,10,8,0.15) 50%, transparent 75%);
}
.hero-glow{
  position:absolute;inset:0;
  background:radial-gradient(circle at 50% 15%, rgba(229,37,33,0.2), transparent 60%);
  pointer-events:none;
}
.hero-center{position:relative;max-width:760px;margin:0 auto;display:flex;flex-direction:column;align-items:center;gap:18px}
.hero-logo{
  width:120px;height:120px;border-radius:50%;
  border:3px solid var(--ruby);
  box-shadow:0 0 0 5px rgba(229,37,33,0.25), 0 0 60px rgba(229,37,33,0.55), 0 20px 60px #000;
  background:#fff;display:flex;align-items:center;justify-content:center;overflow:hidden;
  transition:transform .3s cubic-bezier(0.34, 1.56, 0.64, 1);
}
.hero-logo:hover{transform:scale(1.06)}
.hero-logo img{width:100%;height:100%;object-fit:cover;display:block}

.hero-tag{
  font-size:11px;font-weight:800;letter-spacing:4px;text-transform:uppercase;color:var(--gold);
  border:1px solid rgba(255,214,0,0.3);padding:6px 14px;border-radius:30px;
  background:rgba(255,214,0,0.08);box-shadow:0 0 20px rgba(255,214,0,0.15);
}
.hero-title{
  font-size:52px;font-weight:900;letter-spacing:14px;margin-top:-4px;
  background:linear-gradient(135deg, #FFFFFF 0%, #FFF066 35%, #FF8533 70%, #E52521 100%);
  -webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text;
  filter:drop-shadow(0 4px 20px rgba(229,37,33,0.6));
}
.hero-subtitle{
  font-size:16px;color:#c4c4e0;line-height:1.7;max-width:620px;letter-spacing:0.5px;
}

/* ── PRIMARY DOWNLOAD HUB ── */
.download-section{max-width:820px;margin:0 auto 50px;padding:0 20px}
.dl-card{
  background:linear-gradient(180deg, var(--surface) 0%, #0d0d1c 100%);
  border:1px solid rgba(229,37,33,0.35);border-radius:20px;
  padding:32px 28px;box-shadow:0 12px 50px rgba(0,0,0,0.8), 0 0 30px rgba(229,37,33,0.12);
  position:relative;overflow:hidden;
}
.dl-card::before{
  content:'';position:absolute;top:0;left:0;right:0;height:2px;
  background:linear-gradient(90deg, transparent, #FF4D4A, #FFD600, transparent);
}

.dl-header{
  display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;
  margin-bottom:24px;padding-bottom:16px;border-bottom:1px solid rgba(255,255,255,0.08);
}
.dl-title-group{display:flex;align-items:center;gap:12px}
.dl-badge{
  font-size:10px;font-weight:800;letter-spacing:1.5px;text-transform:uppercase;
  padding:4px 10px;border-radius:6px;background:rgba(0,214,150,0.15);color:var(--success);
  border:1px solid rgba(0,214,150,0.35);display:inline-flex;align-items:center;gap:5px;
}
.dl-title{font-size:18px;font-weight:800;color:#fff;letter-spacing:1px}

/* BIG DOWNLOAD BUTTON */
.btn-dl-large{
  display:flex;align-items:center;justify-content:center;gap:14px;
  width:100%;padding:20px 28px;border-radius:14px;text-decoration:none;
  background:linear-gradient(135deg, #FF4D4A 0%, #E52521 60%, #8A0A08 100%);
  color:#fff;font-size:17px;font-weight:900;letter-spacing:2px;text-transform:uppercase;
  box-shadow:0 8px 30px rgba(229,37,33,0.55), inset 0 1px 0 rgba(255,255,255,0.3);
  transition:all .22s cubic-bezier(0.34, 1.56, 0.64, 1);position:relative;overflow:hidden;
}
.btn-dl-large:hover{
  transform:translateY(-2px);
  box-shadow:0 12px 40px rgba(229,37,33,0.7), inset 0 1px 0 rgba(255,255,255,0.4);
  filter:brightness(1.08);
}
.btn-dl-large:active{transform:translateY(0);box-shadow:0 4px 15px rgba(229,37,33,0.4)}
.btn-dl-large svg{width:26px;height:26px;stroke-width:2.5;filter:drop-shadow(0 2px 4px rgba(0,0,0,0.4))}

.dl-meta-grid{
  display:grid;grid-template-columns:repeat(auto-fit, minmax(170px, 1fr));gap:14px;
  margin-top:24px;
}
.meta-box{
  background:var(--surface2);border:1px solid rgba(255,255,255,0.06);border-radius:10px;
  padding:12px 14px;display:flex;flex-direction:column;gap:4px;
}
.meta-key{font-size:10px;font-weight:700;letter-spacing:1.5px;text-transform:uppercase;color:var(--dim)}
.meta-val{font-size:13px;font-weight:700;color:#fff}
.meta-val.gold{color:var(--gold)}
.meta-val.green{color:var(--success)}

/* PERMANENT AUTO-URL BAR */
.auto-url-bar{
  margin-top:22px;background:#05050c;border:1px solid rgba(255,214,0,0.28);border-radius:12px;
  padding:14px 18px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;
}
.auto-url-info{display:flex;align-items:center;gap:10px}
.auto-url-info svg{width:18px;height:18px;color:var(--gold);flex-shrink:0}
.auto-url-label{font-size:10px;letter-spacing:1.5px;text-transform:uppercase;color:var(--gold);font-weight:800}
.auto-url-val{font-size:13px;font-family:'Courier New',Courier,monospace;color:#fff;font-weight:600;word-break:break-all}
.btn-copy{
  background:rgba(255,214,0,0.12);border:1px solid rgba(255,214,0,0.4);color:var(--gold);
  border-radius:8px;padding:7px 14px;font-size:11px;font-weight:800;letter-spacing:1px;
  text-transform:uppercase;cursor:pointer;transition:all .18s;display:inline-flex;align-items:center;gap:6px;
}
.btn-copy:hover{background:rgba(255,214,0,0.25);transform:translateY(-1px)}

/* SHA-256 INTEGRITY ROW */
.sha-bar{
  margin-top:14px;background:#05050c;border:1px solid rgba(255,255,255,0.08);border-radius:10px;
  padding:12px 16px;display:flex;align-items:center;justify-content:space-between;gap:12px;
  font-family:'Courier New',Courier,monospace;font-size:11px;
}
.sha-text{color:var(--dim);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.sha-text span{color:#38bdf8;font-weight:bold}

/* MOBILE QR SCANNER SECTION */
.mobile-qr-section{
  display:flex;align-items:center;gap:24px;margin-top:24px;padding:20px;
  background:rgba(12,12,23,0.7);border:1px solid rgba(255,255,255,0.08);border-radius:14px;
}
.qr-code-box{
  width:110px;height:110px;background:#fff;border-radius:10px;padding:6px;flex-shrink:0;
  display:flex;align-items:center;justify-content:center;box-shadow:0 4px 16px rgba(0,0,0,0.6);
}
.qr-code-box img{width:100%;height:100%;display:block}
.qr-info h4{font-size:14px;color:#fff;margin-bottom:4px;font-weight:800}
.qr-info p{font-size:12px;color:var(--dim);line-height:1.6}

/* CHANGELOG */
.changelog-box{
  margin-top:24px;background:var(--surface2);border:1px solid rgba(255,255,255,0.06);border-radius:12px;
  padding:16px 20px;
}
.cl-title{font-size:11px;letter-spacing:2px;text-transform:uppercase;color:var(--gold);font-weight:800;margin-bottom:8px}
.cl-body{font-size:12.5px;color:#c0c0d8;line-height:1.7}

/* FEATURES */
.features-section{max-width:820px;margin:0 auto 60px;padding:0 20px}
.sec-heading{font-size:11px;letter-spacing:3px;text-transform:uppercase;color:var(--gold);font-weight:800;margin-bottom:18px;text-align:center}
.features-grid{display:grid;grid-template-columns:repeat(auto-fit, minmax(240px, 1fr));gap:16px}
.feat-card{
  background:var(--surface);border:1px solid rgba(255,255,255,0.08);border-radius:14px;
  padding:20px;box-shadow:0 6px 20px rgba(0,0,0,0.5);transition:transform .2s ease;
}
.feat-card:hover{transform:translateY(-2px);border-color:rgba(229,37,33,0.3)}
.feat-icon{
  width:42px;height:42px;border-radius:10px;display:flex;align-items:center;justify-content:center;
  margin-bottom:14px;border:1px solid rgba(255,255,255,0.1);
}
.icon-ruby{background:rgba(229,37,33,0.15);color:#ff6b6b}
.icon-gold{background:rgba(255,214,0,0.15);color:#facc15}
.icon-green{background:rgba(0,214,150,0.15);color:#34d399}
.feat-card h3{font-size:14px;font-weight:800;color:#fff;margin-bottom:6px}
.feat-card p{font-size:12px;color:var(--dim);line-height:1.65}

/* FOOTER */
.footer{
  border-top:1px solid rgba(255,255,255,0.08);padding:32px 24px;text-align:center;
  background:#040408;font-size:12px;color:var(--dim);line-height:1.8;
}
.footer a{color:var(--gold);text-decoration:none}
.footer a:hover{text-decoration:underline}

/* TOAST */
.toast{
  position:fixed;bottom:28px;left:50%;transform:translateX(-50%) translateY(80px);
  background:var(--surface2);border:1px solid rgba(229,37,33,0.5);border-radius:10px;
  padding:12px 24px;font-size:12px;color:var(--gold);letter-spacing:1px;
  transition:transform .3s ease;z-index:9999;box-shadow:0 10px 30px rgba(0,0,0,0.9);
}
.toast.show{transform:translateX(-50%) translateY(0)}

@media(max-width:640px){
  .hero-title{font-size:38px;letter-spacing:8px}
  .mobile-qr-section{flex-direction:column;text-align:center}
}
</style>
</head>
<body>

<!-- TOPBAR -->
<div class="topbar">
  <a href="/" class="brand">
    <div class="logo-wrap">
      <img src="/logo.png" alt="M A R I O">
    </div>
    <div class="brand-name">S P Y B O T</div>
  </a>

  <div class="topbar-right">
    <div class="status-pill">
      <div class="status-dot"></div>
      <span id="top-status-text">CLOUD DISTRIBUTION ACTIVE</span>
    </div>
    <a href="/upload" class="btn-admin">
      <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
      Admin Portal
    </a>
  </div>
</div>

<!-- HERO -->
<div class="hero">
  <div class="hero-glow"></div>
  <div class="hero-center">
    <div class="hero-logo">
      <img src="/logo.png" alt="M A R I O">
    </div>
    <div class="hero-tag">OFFICIAL ANDROID PACKAGE</div>
    <h1 class="hero-title">S P Y B O T</h1>
    <p class="hero-subtitle">
      Automated cloud storage distribution powered by Cloudflare R2 / AWS S3. Always serving the latest published production build through a single permanent download URL.
    </p>
  </div>
</div>

<!-- PRIMARY DOWNLOAD HUB -->
<div class="download-section">
  <div class="dl-card">
    <div class="dl-header">
      <div class="dl-title-group">
        <div class="dl-badge" id="badge-status">
          <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
          <span id="badge-version-label">OFFICIAL PRODUCTION BUILD</span>
        </div>
      </div>
      <div style="font-size:11px;color:var(--dim);letter-spacing:1px" id="lbl-last-update">
        VERIFIED RELEASE
      </div>
    </div>

    <!-- MAIN ACTION BUTTON -->
    <a id="btn-main-download" href="<?= htmlspecialchars($marioApkUrl) ?>" class="btn-dl-large">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
      <span id="btn-download-text">Download Official APK</span>
    </a>

    <!-- PERMANENT AUTO-URL CALLOUT -->
    <div class="auto-url-bar">
      <div class="auto-url-info">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
        <div>
          <div class="auto-url-label">Permanent Auto-Download URL</div>
          <div class="auto-url-val" id="text-perm-url">https://domain.com/download/latest</div>
        </div>
      </div>
      <button class="btn-copy" onclick="copyPermanentUrl()">📋 Copy URL</button>
    </div>

    <!-- METADATA GRID -->
    <div class="dl-meta-grid">
      <div class="meta-box">
        <span class="meta-key">Active Version</span>
        <span class="meta-val gold" id="val-version">v2.5.0 (Build 25)</span>
      </div>
      <div class="meta-box">
        <span class="meta-key">Package Identifier</span>
        <span class="meta-val" id="val-pkg">com.mario.services</span>
      </div>
      <div class="meta-box">
        <span class="meta-key">File Size</span>
        <span class="meta-val" id="val-size">42.8 MB</span>
      </div>
      <div class="meta-box">
        <span class="meta-key">Total Downloads</span>
        <span class="meta-val green" id="val-downloads">1,420+ Verified</span>
      </div>
      <div class="meta-box">
        <span class="meta-key">Target Platform</span>
        <span class="meta-val" id="val-sdk">Android 8.0+ (API 26+)</span>
      </div>
      <div class="meta-box">
        <span class="meta-key">Cloud Storage</span>
        <span class="meta-val" id="val-storage-provider">Cloudflare R2 / S3</span>
      </div>
    </div>

    <!-- SHA-256 INTEGRITY -->
    <div class="sha-bar">
      <div class="sha-text">
        <span>SHA-256:</span> <span id="val-sha256" style="color:#f8f8fc">Computing checksum verification...</span>
      </div>
      <button class="btn-copy" style="padding:4px 8px;font-size:10px" onclick="copySha256()">Copy Hash</button>
    </div>

    <!-- MOBILE DIRECT SCANNER -->
    <div class="mobile-qr-section">
      <div class="qr-code-box">
        <img id="qr-img" src="" alt="Mobile Download QR">
      </div>
      <div class="qr-info">
        <h4>Scan to Download on Android Device</h4>
        <p>Point your mobile camera at this QR code to download the latest published APK directly to your device via our permanent cloud storage endpoint.</p>
      </div>
    </div>

    <!-- CHANGELOG -->
    <div class="changelog-box" id="box-changelog">
      <div class="cl-title">Release Notes &amp; Changelog</div>
      <div class="cl-body" id="text-changelog">
        Cloud storage distribution verified, SHA-256 binary integrity checked, automated download endpoint active.
      </div>
    </div>
  </div>
</div>

<!-- ARCHITECTURE HIGHLIGHTS -->
<div class="features-section">
  <div class="sec-heading">Cloud Delivery &amp; Security Specifications</div>
  <div class="features-grid">
    <div class="feat-card">
      <div class="feat-icon icon-ruby">
        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
      </div>
      <h3>SHA-256 Verified Clean</h3>
      <p>Every release binary is hashed upon ingestion and checked to prevent tampering, corruption, or unauthorized modification.</p>
    </div>

    <div class="feat-card">
      <div class="feat-icon icon-gold">
        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
      </div>
      <h3>Automated Cloud Delivery</h3>
      <p>High-speed global edge distribution powered by Cloudflare R2 / AWS S3 with zero egress bottlenecks and instant rollback safety.</p>
    </div>

    <div class="feat-card">
      <div class="feat-icon icon-green">
        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
      </div>
      <h3>Zero-Downtime Rollback</h3>
      <p>Previous builds are permanently versioned in private cloud storage, enabling one-click instant rollbacks in the Admin Dashboard.</p>
    </div>
  </div>
</div>

<!-- FOOTER -->
<div class="footer">
  <div>S P Y B O T · Cloud APK Storage &amp; Auto Download System</div>
  <div>Auto-served via Cloud Storage Engine · <a href="/upload">Admin Dashboard</a></div>
</div>

<!-- TOAST -->
<div class="toast" id="toast"></div>

<script>
var activeRelease = null;

function showToast(msg){
  var t = document.getElementById('toast');
  t.textContent = msg;
  t.classList.add('show');
  setTimeout(function(){ t.classList.remove('show'); }, 2200);
}

function updateUrls(){
  var origin = window.location.origin;
  var permUrl = origin + '/download/latest?app=mario';
  document.getElementById('text-perm-url').textContent = permUrl;
  
  var qrUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=200x200&margin=4&data=' + encodeURIComponent(permUrl);
  document.getElementById('qr-img').src = qrUrl;
}

function copyPermanentUrl(){
  var text = document.getElementById('text-perm-url').textContent;
  navigator.clipboard.writeText(text).then(function(){
    showToast('Permanent Download URL Copied!');
  });
}

function copySha256(){
  if (activeRelease && activeRelease.sha256_hash){
    navigator.clipboard.writeText(activeRelease.sha256_hash).then(function(){
      showToast('SHA-256 Hash Copied!');
    });
  }
}

function loadLatestRelease(){
  fetch('/api/apk/latest?app=mario')
    .then(function(res){ return res.json(); })
    .then(function(data){
      if (data.success && data.has_release && data.release){
        activeRelease = data.release;
        var r = data.release;
        
        var btn = document.getElementById('btn-main-download');
        btn.href = r.download_url || '/download/latest?app=mario';
        document.getElementById('btn-download-text').textContent = 'Download APK v' + r.version_name + ' (' + r.file_size_formatted + ')';
        
        document.getElementById('val-version').textContent = 'v' + r.version_name + ' (Build ' + r.version_code + ')';
        document.getElementById('val-pkg').textContent = r.package_name || 'com.mario.services';
        document.getElementById('val-size').textContent = r.file_size_formatted;
        document.getElementById('val-downloads').textContent = (r.download_count || 0).toLocaleString() + ' Downloads';
        document.getElementById('val-sdk').textContent = r.min_sdk || 'Android 8.0+';
        document.getElementById('val-storage-provider').textContent = (r.storage_provider || 'Cloud').toUpperCase() + ' Storage';
        document.getElementById('val-sha256').textContent = r.sha256_hash;
        
        if (r.changelog) {
          document.getElementById('text-changelog').textContent = r.changelog;
        }
        
        if (r.published_at){
          var dt = new Date(r.published_at);
          document.getElementById('lbl-last-update').textContent = 'UPDATED ' + dt.toLocaleDateString();
        }
      } else {
        var btn = document.getElementById('btn-main-download');
        btn.style.opacity = '0.7';
        btn.onclick = function(e){ e.preventDefault(); alert('No release is published yet. Please visit the Admin Dashboard to upload and publish an APK.'); };
        document.getElementById('btn-download-text').textContent = 'Release In Staging · Check Back Soon';
        document.getElementById('val-version').textContent = 'Staging Mode';
        document.getElementById('val-sha256').textContent = 'No active build published';
      }
    })
    .catch(function(err){
      console.error('Failed to load release info:', err);
    });
}

window.addEventListener('DOMContentLoaded', function(){
  updateUrls();
  loadLatestRelease();
});
</script>
</body>
</html>
