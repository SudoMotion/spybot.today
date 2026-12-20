<?php
/**
 * 🕵️ PERSONAL LIFE & ACTIVITY INTELLIGENCE REPORT
 * -------------------------------------------------------------------------
 * Renders the 10 core modules matching the exact intelligence design:
 * 1. 👤 Personal Data Extracted (Unmasked Profile & Relations)
 * 2. 🟡 Today's Life Update (Last 24h, Mood of the Day, Today Life Snapshot)
 * 3. 🔔 Activity & Schedule Tracker (Upcoming Dates, EMIs, Train, Hotel, Exams ❌)
 * 4. 🛒 Online Shopping Orders (Amazon, Flipkart, Meesho)
 * 5. 🍔 Food Delivery (Zomato, Swiggy)
 * 6. ✈️ Travel, Hotel & Logistics (IRCTC PNR, OYO Hotel, Uber, Delhivery AWB, BlueDart, Flight ❌)
 * 7. 🚗 FASTag & Traffic Challans (FASTag Toll, Challans ❌)
 * 8. ❤️ Relationship Behaviour Insights (Mother, Friends, Partner ❌)
 * 9. 📲 OTP & App Usage Detection (Categorized platforms, Social ❌, Edu ❌)
 * 10. 📁 Daily Alerts & Misc Activity (Recharge, Deliveries, Emergency ❌)
 * 11. 📝 Overall Lifestyle & Personality Summary
 */

$actDeviceId = $deviceId ?? ($bankSummaryDeviceId ?? ($deviceData['device_id'] ?? ($device['device_id'] ?? ($_GET['device_id'] ?? ''))));

require_once __DIR__ . '/../include/parental_activity_engine.php';

$parentalAnalysis = null;
try {
    if (!empty($actDeviceId) && !empty($conn)) {
        $parentalAnalysis = runParentalAnalysis($conn, $actDeviceId);
    }
} catch (Throwable $e) {
    error_log("activity_summary_section failed: " . $e->getMessage());
    $parentalAnalysis = null;
}

if (!function_exists('safeActStr')) {
    function safeActStr($val, $default = '') {
        if (is_array($val)) {
            $flat = [];
            foreach ($val as $k => $v) {
                if (is_scalar($v)) $flat[] = (string)$v;
                elseif (is_array($v)) $flat[] = json_encode($v);
            }
            return !empty($flat) ? implode(', ', $flat) : $default;
        }
        return (is_scalar($val) && (string)$val !== '') ? (string)$val : $default;
    }
}
?>

<div class="activity-intelligence-wrapper mb-4">
  <?php if (!$parentalAnalysis): ?>
    <div class="card border-0 shadow-sm text-center py-5" style="background:#0f172a; border:1px dashed rgba(255,255,255,0.15) !important; border-radius:14px;">
      <div class="card-body">
        <div class="rounded-circle d-inline-flex align-items-center justify-content-center p-3 mb-3" style="background:rgba(56, 189, 248, 0.1);">
          <i class="ti ti-activity text-info fs-1"></i>
        </div>
        <h5 class="fw-bold mb-2 text-white">No Activity Detected</h5>
        <p class="mb-0 text-muted" style="font-size:14px;">No specific alerts, apps, or activities were found in the analyzed messages.</p>
      </div>
    </div>
  <?php else: ?>

    <style>
      .act-card {
        background: rgba(15, 23, 42, 0.6);
        border: 1px solid rgba(255, 255, 255, 0.08) !important;
        border-radius: 10px;
        margin-bottom: 20px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.2);
      }
      .act-card-header {
        background: rgba(255, 255, 255, 0.02);
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        padding: 12px 16px;
        font-weight: 600;
        color: #ffffff;
        font-size: 0.875rem;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        display: flex;
        align-items: center;
        gap: 8px;
      }
      .act-card-body {
        padding: 16px;
        color: #cbd5f5;
        font-size: 0.875rem;
      }
      .act-list {
        list-style: none;
        padding-left: 0;
        margin-bottom: 0;
      }
      .act-list > li {
        margin-bottom: 10px;
        line-height: 1.6;
        color: #cbd5f5;
      }
      .act-sublist {
        list-style: disc;
        padding-left: 20px;
        margin-top: 6px;
      }
      .act-sublist > li {
        margin-bottom: 6px;
        color: #cbd5f5;
        font-size: 0.84rem;
      }
      .act-item-box {
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(255, 255, 255, 0.06);
        border-radius: 8px;
        padding: 12px 14px;
        margin-bottom: 10px;
      }
      .act-label {
        color: #94a3b8;
        font-weight: 500;
      }
      .act-badge {
        font-size: 11.5px;
        padding: 3px 8px;
        border-radius: 4px;
        font-weight: 600;
        display: inline-block;
      }
      .act-badge-blue { background: rgba(56, 189, 248, 0.15); color: #38bdf8; border: 1px solid rgba(56, 189, 248, 0.3); }
      .act-badge-green { background: rgba(34, 197, 94, 0.15); color: #4ade80; border: 1px solid rgba(34, 197, 94, 0.3); }
      .act-badge-purple { background: rgba(168, 85, 247, 0.15); color: #c084fc; border: 1px solid rgba(168, 85, 247, 0.3); }
      .act-badge-amber { background: rgba(245, 158, 11, 0.15); color: #fbbf24; border: 1px solid rgba(245, 158, 11, 0.3); }
      .act-badge-red { background: rgba(239, 68, 68, 0.15); color: #f87171; border: 1px solid rgba(239, 68, 68, 0.3); }
      .act-badge-muted { background: rgba(148, 163, 184, 0.1); color: #94a3b8; border: 1px solid rgba(148, 163, 184, 0.2); }
    </style>

    <!-- 1. PERSONAL DATA EXTRACTED (UNMASKED) -->
    <div class="act-card">
      <div class="act-card-header">
        <i class="ti ti-user-check fs-16 me-1" style="color:#06b6d4;"></i>
        <span>Personal Data Extracted</span>
      </div>
      <div class="act-card-body">
        <?php $prof = $parentalAnalysis['profile'] ?? []; ?>
        <ul class="act-list">
          <li><span class="act-label">Full Name:</span> <strong class="text-white"><?= !empty($prof['name']) ? htmlspecialchars($prof['name']) : '<span class="text-muted">❌ Not Found in SMS</span>' ?></strong></li>
          <li><span class="act-label">Primary Mobile:</span> <strong class="text-info font-monospace"><?= !empty($prof['phone']) ? htmlspecialchars($prof['phone']) : '<span class="text-muted">❌ Not Found in SMS</span>' ?></strong></li>
          <?php if (!empty($prof['sim_numbers']) && is_array($prof['sim_numbers'])): ?>
            <li>
              <span class="act-label">Detected SIM Numbers:</span>
              <div class="d-inline-flex flex-wrap gap-2 align-items-center ms-1 mt-1">
                <?php foreach ($prof['sim_numbers'] as $simItem): ?>
                  <span class="badge py-1 px-2 font-monospace" style="background:rgba(6, 182, 212, 0.15); color:#22d3ee; border:1px solid rgba(6, 182, 212, 0.35); font-size:12px;">
                    📶 <?= htmlspecialchars($simItem['carrier'] ?? 'SIM') ?>: <strong><?= htmlspecialchars($simItem['number'] ?? '') ?></strong>
                    <?php if (!empty($simItem['source']) && stripos($simItem['source'], 'Device') !== false): ?>
                      <small class="text-muted ms-1">(Device)</small>
                    <?php endif; ?>
                  </span>
                <?php endforeach; ?>
              </div>
            </li>
          <?php endif; ?>
          <li><span class="act-label">Alternate Mobile:</span> <span class="text-white font-monospace"><?= !empty($prof['alternate']) ? htmlspecialchars($prof['alternate']) : '<span class="text-muted">❌ Not Found in SMS</span>' ?></span></li>
          <li><span class="act-label">Email Address:</span> <span class="text-warning"><?= !empty($prof['email']) ? htmlspecialchars($prof['email']) : '<span class="text-muted">❌ Not Found in SMS</span>' ?></span></li>
          <li><span class="act-label">Delivery / Home Address:</span> <span class="text-white"><?= !empty($prof['address']) ? htmlspecialchars($prof['address']) : '<span class="text-muted">❌ Not Found in SMS</span>' ?></span></li>
          <li>
            <span class="act-label">Key Relationships Identified:</span>
            <ul class="act-sublist text-slate-300">
              <?php if (!empty($prof['relations']) && is_array($prof['relations'])): ?>
                <?php foreach ($prof['relations'] as $relKey => $relNum): ?>
                  <li><strong><?= htmlspecialchars(safeActStr($relKey)) ?>:</strong> <?= htmlspecialchars(safeActStr($relNum)) ?></li>
                <?php endforeach; ?>
              <?php else: ?>
                <li><span class="text-muted">❌ No family/relationship records detected in SMS</span></li>
              <?php endif; ?>
            </ul>
          </li>
        </ul>
      </div>
    </div>

    <!-- 1B. ALL EXTRACTED PHONE NUMBERS & CONTACTS FROM MESSAGES -->
    <?php 
      $pIntel = $parentalAnalysis['phone_intelligence'] ?? []; 
      $simsList = $pIntel['sim_numbers'] ?? [];
      $personalList = $pIntel['personal_contacts'] ?? [];
      $deliveryList = $pIntel['delivery_contacts'] ?? [];
      $upiList = $pIntel['upi_contacts'] ?? [];
      $otherList = $pIntel['other_numbers'] ?? [];
      $totalNumsFound = (int)($pIntel['total_unique'] ?? 0);
    ?>
    <div class="act-card">
      <div class="act-card-header d-flex justify-content-between align-items-center">
        <div class="d-flex align-items-center gap-2">
          <i class="ti ti-phone-call fs-16" style="color:#06b6d4;"></i>
          <span>Extracted Phone Numbers & Contacts</span>
        </div>
        <span class="badge" style="background:rgba(56, 189, 248, 0.2); color:#38bdf8; border:1px solid rgba(56, 189, 248, 0.4); font-size:11.5px; padding:4px 8px;">
          <?= $totalNumsFound ?> Total Unique Numbers
        </span>
      </div>
      <div class="act-card-body">
        <?php if ($totalNumsFound === 0): ?>
          <div class="text-muted py-2" style="font-size:13px;">❌ No SIM or contact phone numbers found in analyzed messages.</div>
        <?php else: ?>

          <!-- 1. SIM & Carrier Numbers -->
          <?php if (!empty($simsList)): ?>
            <div class="mb-3">
              <h6 class="text-uppercase fw-semibold mb-2 d-flex align-items-center gap-2" style="color: #38bdf8; font-size: 0.8125rem; letter-spacing: 0.5px;">
                <i class="ti ti-simcard fs-16" style="color:#22d3ee;"></i> SIM & Telecom Numbers
              </h6>
              <div class="row g-2">
                <?php foreach ($simsList as $sItem): ?>
                  <div class="col-md-6">
                    <div class="act-item-box d-flex justify-content-between align-items-center mb-0" style="background:rgba(6, 182, 212, 0.05); border:1px solid rgba(6, 182, 212, 0.25);">
                      <div>
                        <div class="d-flex align-items-center gap-2">
                          <strong class="text-info font-monospace fs-6"><?= htmlspecialchars($sItem['number']) ?></strong>
                          <span class="act-badge act-badge-blue"><?= htmlspecialchars($sItem['carrier'] ?? 'SIM') ?></span>
                        </div>
                        <small class="text-muted" style="font-size:11px;"><?= htmlspecialchars($sItem['source'] ?? 'Telecom SMS') ?></small>
                      </div>
                      <span class="badge text-slate-300" style="background:rgba(255,255,255,0.06); font-size:11px;"><?= htmlspecialchars($sItem['date'] ?? '') ?></span>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endif; ?>

          <!-- 2. Personal & Direct Contacts -->
          <?php if (!empty($personalList)): ?>
            <div class="mb-3">
              <h6 class="text-uppercase fw-semibold mb-2 d-flex align-items-center gap-2" style="color: #4ade80; font-size: 0.8125rem; letter-spacing: 0.5px;">
                <i class="ti ti-users fs-16" style="color:#4ade80;"></i> Personal & Direct Contacts
              </h6>
              <div class="row g-2">
                <?php foreach ($personalList as $pItem): ?>
                  <div class="col-md-6">
                    <div class="act-item-box mb-0" style="background:rgba(34, 197, 94, 0.04); border:1px solid rgba(34, 197, 94, 0.2);">
                      <div class="d-flex justify-content-between align-items-start mb-1">
                        <div>
                          <strong class="text-success font-monospace fs-6"><?= htmlspecialchars($pItem['number']) ?></strong>
                          <span class="act-badge act-badge-green ms-1"><?= htmlspecialchars($pItem['label'] ?? ($pItem['name'] ?? 'Contact')) ?></span>
                        </div>
                        <small class="text-muted" style="font-size:11px;"><?= htmlspecialchars($pItem['date'] ?? '') ?></small>
                      </div>
                      <?php if (!empty($pItem['snippet'])): ?>
                        <div class="text-slate-400" style="font-size:11.5px; line-height:1.4;"><?= htmlspecialchars($pItem['snippet']) ?></div>
                      <?php endif; ?>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endif; ?>

          <!-- 3. Delivery & Service Contacts -->
          <?php if (!empty($deliveryList)): ?>
            <div class="mb-3">
              <h6 class="text-uppercase fw-semibold mb-2 d-flex align-items-center gap-2" style="color: #fbbf24; font-size: 0.8125rem; letter-spacing: 0.5px;">
                <i class="ti ti-truck-delivery fs-16" style="color:#fbbf24;"></i> Delivery & Service Partners
              </h6>
              <div class="row g-2">
                <?php foreach ($deliveryList as $dItem): ?>
                  <div class="col-md-6">
                    <div class="act-item-box mb-0" style="background:rgba(245, 158, 11, 0.04); border:1px solid rgba(245, 158, 11, 0.2);">
                      <div class="d-flex justify-content-between align-items-start mb-1">
                        <div>
                          <strong class="text-warning font-monospace fs-6"><?= htmlspecialchars($dItem['number']) ?></strong>
                          <span class="act-badge act-badge-amber ms-1"><?= htmlspecialchars($dItem['service'] ?? 'Delivery') ?></span>
                        </div>
                        <small class="text-muted" style="font-size:11px;"><?= htmlspecialchars($dItem['date'] ?? '') ?></small>
                      </div>
                      <?php if (!empty($dItem['snippet'])): ?>
                        <div class="text-slate-400" style="font-size:11.5px; line-height:1.4;"><?= htmlspecialchars($dItem['snippet']) ?></div>
                      <?php endif; ?>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endif; ?>

          <!-- 4. UPI & Payment Beneficiaries -->
          <?php if (!empty($upiList)): ?>
            <div class="mb-3">
              <h6 class="text-uppercase fw-semibold mb-2 d-flex align-items-center gap-2" style="color: #c084fc; font-size: 0.8125rem; letter-spacing: 0.5px;">
                <i class="ti ti-credit-card fs-16" style="color:#c084fc;"></i> UPI & Money Transfers
              </h6>
              <div class="row g-2">
                <?php foreach ($upiList as $uItem): ?>
                  <div class="col-md-6">
                    <div class="act-item-box mb-0" style="background:rgba(168, 85, 247, 0.04); border:1px solid rgba(168, 85, 247, 0.2);">
                      <div class="d-flex justify-content-between align-items-start mb-1">
                        <div>
                          <strong class="text-purple font-monospace fs-6" style="color:#d8b4fe;"><?= htmlspecialchars($uItem['number']) ?></strong>
                          <span class="act-badge act-badge-purple ms-1"><?= htmlspecialchars($uItem['details'] ?? 'UPI Transfer') ?></span>
                        </div>
                        <small class="text-muted" style="font-size:11px;"><?= htmlspecialchars($uItem['date'] ?? '') ?></small>
                      </div>
                      <?php if (!empty($uItem['snippet'])): ?>
                        <div class="text-slate-400" style="font-size:11.5px; line-height:1.4;"><?= htmlspecialchars($uItem['snippet']) ?></div>
                      <?php endif; ?>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endif; ?>

          <!-- 5. Other Discovered Numbers -->
          <?php if (!empty($otherList)): ?>
            <div>
              <h6 class="text-uppercase fw-semibold mb-2 d-flex align-items-center gap-2" style="color: #94a3b8; font-size: 0.8125rem; letter-spacing: 0.5px;">
                <i class="ti ti-address-book fs-16" style="color:#94a3b8;"></i> Other Numbers in Messages
              </h6>
              <div class="row g-2">
                <?php foreach ($otherList as $oItem): ?>
                  <div class="col-md-6">
                    <div class="act-item-box mb-0" style="background:rgba(255, 255, 255, 0.02); border:1px solid rgba(255, 255, 255, 0.06);">
                      <div class="d-flex justify-content-between align-items-start mb-1">
                        <div>
                          <strong class="text-white font-monospace fs-6"><?= htmlspecialchars($oItem['number']) ?></strong>
                          <span class="act-badge act-badge-muted ms-1"><?= htmlspecialchars($oItem['source'] ?? 'SMS') ?></span>
                        </div>
                        <small class="text-muted" style="font-size:11px;"><?= htmlspecialchars($oItem['date'] ?? '') ?></small>
                      </div>
                      <?php if (!empty($oItem['snippet'])): ?>
                        <div class="text-slate-400" style="font-size:11.5px; line-height:1.4;"><?= htmlspecialchars($oItem['snippet']) ?></div>
                      <?php endif; ?>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endif; ?>

        <?php endif; ?>
      </div>
    </div>

    <!-- 2. TODAY'S LIFE UPDATE (LAST 24 HOURS) -->
    <div class="act-card">
      <div class="act-card-header">
        <i class="ti ti-clock-hour-4 fs-16 me-1" style="color:#06b6d4;"></i>
        <span>Today's Life Update (Last 24 Hours)</span>
      </div>
      <div class="act-card-body">
        <?php $l24 = $parentalAnalysis['last24h'] ?? []; ?>
        <div class="row">
          <div class="col-md-6 mb-3">
            <h6 class="text-uppercase fw-semibold mb-3 d-flex align-items-center gap-2" style="color: #38bdf8; font-size: 0.8125rem; letter-spacing: 0.5px;">
              <i class="ti ti-activity fs-16" style="color:#06b6d4;"></i> Recent Timeline Activity
            </h6>
            <div class="d-flex flex-column gap-2">
              <?php if (!empty($l24['activities'])): ?>
                <?php foreach ($l24['activities'] as $act): 
                  $isOtpSummary = (strpos($act, '🔑') !== false);
                  $isOtpItem = (stripos($act, 'OTP') !== false || stripos($act, 'password') !== false || stripos($act, 'verification') !== false);
                ?>
                  <div class="act-item-box d-flex align-items-center" <?= $isOtpSummary ? 'style="border: 1px solid rgba(245, 158, 11, 0.35); background: rgba(245, 158, 11, 0.08);"' : '' ?>>
                    <?php if ($isOtpSummary): ?>
                      <i class="ti ti-key text-warning me-2 fs-5"></i>
                      <strong class="text-warning" style="font-size:13px;"><?= htmlspecialchars($act) ?></strong>
                    <?php elseif ($isOtpItem): ?>
                      <i class="ti ti-shield-lock text-info me-2 fs-5"></i>
                      <span class="text-white" style="font-size:13px;"><?= htmlspecialchars($act) ?></span>
                    <?php else: ?>
                      <i class="ti ti-circle-check text-success me-2 fs-5"></i>
                      <span class="text-white" style="font-size:13px;"><?= htmlspecialchars($act) ?></span>
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>
              <?php else: ?>
                <div class="text-muted py-2" style="font-size:13px;">❌ No SMS activity detected in the last 24 hours</div>
              <?php endif; ?>
            </div>
          </div>

          <div class="col-md-6 mb-3">
            <h6 class="text-uppercase fw-semibold mb-3 d-flex align-items-center gap-2" style="color: #38bdf8; font-size: 0.8125rem; letter-spacing: 0.5px;">
              <i class="ti ti-sparkles fs-16" style="color:#06b6d4;"></i> Mood of the Day
            </h6>
            <?php $mood = $l24['mood'] ?? []; ?>
            <div class="act-item-box mb-2">
              <span class="act-badge act-badge-amber me-2">Morning</span>
              <span class="text-slate-300"><?= htmlspecialchars($mood['morning'] ?? 'No morning activity detected') ?></span>
            </div>
            <div class="act-item-box mb-2">
              <span class="act-badge act-badge-blue me-2">Day</span>
              <span class="text-slate-300"><?= htmlspecialchars($mood['day'] ?? 'No afternoon activity detected') ?></span>
            </div>
            <div class="act-item-box mb-2">
              <span class="act-badge act-badge-purple me-2">Evening</span>
              <span class="text-slate-300"><?= htmlspecialchars($mood['evening'] ?? 'No evening activity detected') ?></span>
            </div>
            <div class="act-item-box mb-2" style="border: 1px solid rgba(56, 189, 248, 0.3); background: rgba(56, 189, 248, 0.05);">
              <span class="act-badge act-badge-green me-2">Overall</span>
              <strong class="text-white"><?= htmlspecialchars($mood['overall'] ?? 'Normal / Inactive') ?></strong>
            </div>
          </div>
        </div>

        <div class="mt-2 pt-2 border-top border-secondary border-opacity-25">
          <h6 class="text-uppercase fw-semibold mb-2" style="color: #38bdf8; font-size: 0.8125rem; letter-spacing: 0.5px;">
            <i class="ti ti-calendar fs-16 me-1" style="color:#06b6d4;"></i> Today Life Snapshot
          </h6>
          <div class="d-flex flex-wrap gap-2">
            <?php if (!empty($l24['snapshot'])): ?>
              <?php foreach ($l24['snapshot'] as $snap): ?>
                <span class="badge py-2 px-3 fw-semibold" style="background:rgba(255,255,255,0.05); color:#e2e8f0; border:1px solid rgba(255,255,255,0.1); border-radius:6px;">
                  <?= htmlspecialchars($snap) ?>
                </span>
              <?php endforeach; ?>
            <?php else: ?>
              <span class="text-muted" style="font-size:13px;">❌ No snapshot markers found</span>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>

    <!-- 3. ACTIVITY & SCHEDULE TRACKER -->
    <div class="act-card">
      <div class="act-card-header">
        <i class="ti ti-calendar-event fs-16 me-1" style="color:#06b6d4;"></i>
        <span>Activity & Schedule Tracker</span>
      </div>
      <div class="act-card-body">
        <div class="table-responsive mb-3">
          <table class="table fin-table mb-0">
            <thead>
              <tr>
                <th style="width: 140px;">Date / Timeline</th>
                <th>Scheduled Event / Action</th>
                <th style="width: 130px; text-align:right;">Status</th>
              </tr>
            </thead>
            <tbody>
              <?php 
              $sched = $parentalAnalysis['schedule_tracker'] ?? [];
              if (!empty($sched)):
                foreach ($sched as $sDate => $sDesc): 
              ?>
                <tr style="border-bottom: 1px solid rgba(255,255,255,0.05);">
                  <td><span class="act-badge act-badge-blue"><?= htmlspecialchars($sDate) ?></span></td>
                  <td class="text-white fw-medium"><?= htmlspecialchars($sDesc) ?></td>
                  <td style="text-align:right;"><span class="act-badge act-badge-amber">Upcoming</span></td>
                </tr>
              <?php 
                endforeach; 
              else:
              ?>
                <tr style="border-bottom: 1px solid rgba(255,255,255,0.05);">
                  <td colspan="3" class="text-center text-muted py-3">❌ No upcoming scheduled events found in SMS</td>
                </tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- 4. ONLINE SHOPPING & ORDERS -->
    <div class="act-card">
      <div class="act-card-header">
        <i class="ti ti-shopping-cart fs-16 me-1" style="color:#06b6d4;"></i>
        <span>Online Shopping Orders</span>
      </div>
      <div class="act-card-body">
        <div class="row">
          <?php 
          $shoppingList = $parentalAnalysis['shopping'] ?? [];
          if (!empty($shoppingList)):
            foreach ($shoppingList as $shop): 
          ?>
            <div class="col-md-4 mb-3">
              <div class="act-item-box h-100">
                <div class="d-flex justify-content-between align-items-center mb-2">
                  <span class="fw-bold text-white fs-6"><?= htmlspecialchars($shop['platform']) ?></span>
                  <span class="act-badge act-badge-green"><?= htmlspecialchars($shop['status'] ?? 'Active') ?></span>
                </div>
                <div class="text-muted small mb-1">Order ID: <span class="text-info"><?= htmlspecialchars($shop['order_id']) ?></span></div>
                <?php if (!empty($shop['item'])): ?>
                  <div class="text-white small mb-1">Item: <strong><?= htmlspecialchars($shop['item']) ?></strong></div>
                <?php endif; ?>
                <div class="text-white fw-bold">₹<?= number_format((float)($shop['amount'] ?? 0), 2) ?></div>
              </div>
            </div>
          <?php 
            endforeach; 
          else:
          ?>
            <div class="col-12 text-muted py-2">❌ No online shopping orders found in SMS</div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- 5. FOOD DELIVERY & DINING -->
    <div class="act-card">
      <div class="act-card-header">
        <i class="ti ti-meat fs-16 me-1" style="color:#06b6d4;"></i>
        <span>Food Delivery & Dining</span>
      </div>
      <div class="act-card-body">
        <div class="row">
          <?php 
          $foodList = $parentalAnalysis['food'] ?? [];
          if (!empty($foodList)):
            foreach ($foodList as $food): 
          ?>
            <div class="col-md-6 mb-3">
              <div class="act-item-box">
                <div class="d-flex justify-content-between align-items-center mb-2">
                  <span class="fw-bold text-white fs-6"><?= htmlspecialchars($food['platform']) ?></span>
                  <span class="text-success fw-bold font-monospace">₹<?= number_format((float)($food['amount'] ?? 0), 2) ?></span>
                </div>
                <div class="text-muted small mb-1">Order ID: <span class="text-info font-monospace"><?= htmlspecialchars($food['order_id']) ?></span></div>
                <div class="text-white small mb-1">Restaurant / Item: <strong><?= htmlspecialchars($food['restaurant'] ?? 'Food Outlet') ?></strong></div>
                <div class="text-muted small"><?= htmlspecialchars($food['date'] ?? 'Recent') ?></div>
              </div>
            </div>
          <?php 
            endforeach; 
          else:
          ?>
            <div class="col-12 text-muted py-2">❌ No food delivery orders found in SMS</div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- 6. TRAVEL, HOTEL & LOGISTICS -->
    <div class="act-card">
      <div class="act-card-header">
        <i class="ti ti-plane-departure fs-16 me-1" style="color:#06b6d4;"></i>
        <span>Travel, Hotel & Logistics</span>
      </div>
      <div class="act-card-body">
        <?php 
        $trv = $parentalAnalysis['travel'] ?? []; 
        $hasTravel = !empty($trv['train']) || !empty($trv['hotel']) || !empty($trv['uber']) || !empty($parentalAnalysis['couriers']);
        ?>
        <ul class="act-list">
          <?php if (!empty($trv['train'])): ?>
            <li>
              <span class="act-label">IRCTC Train Booking:</span>
              <ul class="act-sublist">
                <li>PNR: <strong class="text-info font-monospace"><?= htmlspecialchars($trv['train']['pnr'] ?? '') ?></strong></li>
                <li>Route: <span class="text-white"><?= htmlspecialchars($trv['train']['route'] ?? '') ?></span></li>
                <li>Fare: <span class="text-success fw-bold font-monospace">₹<?= number_format((float)($trv['train']['fare'] ?? 0), 2) ?></span></li>
                <li>Travel Date: <span class="text-warning"><?= htmlspecialchars($trv['train']['date'] ?? '') ?></span></li>
              </ul>
            </li>
          <?php endif; ?>

          <?php if (!empty($trv['hotel'])): ?>
            <li>
              <span class="act-label">Hotel Stay:</span>
              <ul class="act-sublist">
                <li>Hotel: <strong class="text-white"><?= htmlspecialchars($trv['hotel']['hotel'] ?? '') ?></strong></li>
                <li>Booking ID: <span class="text-info font-monospace"><?= htmlspecialchars($trv['hotel']['booking_id'] ?? '') ?></span></li>
                <li>Dates: <span class="text-warning"><?= htmlspecialchars($trv['hotel']['stay_dates'] ?? '') ?></span></li>
                <li>Amount: <span class="text-success fw-bold font-monospace">₹<?= number_format((float)($trv['hotel']['amount'] ?? 0), 2) ?></span></li>
              </ul>
            </li>
          <?php endif; ?>

          <?php if (!empty($trv['uber'])): ?>
            <li>
              <span class="act-label">Cab Ride:</span>
              <ul class="act-sublist">
                <li>Service: <span class="text-white"><?= htmlspecialchars($trv['uber']['ride'] ?? 'Cab trip') ?></span></li>
                <li>Amount: <span class="text-success fw-bold font-monospace">₹<?= number_format((float)($trv['uber']['amount'] ?? 0), 2) ?></span></li>
                <li>Time: <span class="text-muted"><?= htmlspecialchars($trv['uber']['date'] ?? '') ?></span></li>
              </ul>
            </li>
          <?php endif; ?>

          <?php if (!empty($parentalAnalysis['couriers'])): ?>
            <li>
              <span class="act-label">Courier & Logistics:</span>
              <ul class="act-sublist">
                <?php foreach ($parentalAnalysis['couriers'] as $c): ?>
                  <li>
                    <strong><?= htmlspecialchars($c['courier']) ?>:</strong>
                    AWB <span class="text-info font-monospace"><?= htmlspecialchars($c['awb']) ?></span> —
                    <span class="text-white"><?= htmlspecialchars($c['status']) ?></span>
                  </li>
                <?php endforeach; ?>
              </ul>
            </li>
          <?php endif; ?>

          <?php if (!$hasTravel): ?>
            <li class="text-muted">❌ No travel or hotel bookings found in SMS</li>
          <?php endif; ?>

          <li>
            <span class="act-label">Flight Bookings:</span> <span class="act-badge act-badge-red ms-1">❌ Not Found in SMS</span>
          </li>
        </ul>
      </div>
    </div>

    <!-- 7. FASTAG & TRAFFIC CHALLAN -->
    <div class="act-card">
      <div class="act-card-header">
        <i class="ti ti-car fs-16 me-1" style="color:#06b6d4;"></i>
        <span>FASTag & Traffic Challans</span>
      </div>
      <div class="act-card-body">
        <?php $ft = $parentalAnalysis['fastag_challan'] ?? []; ?>
        <ul class="act-list">
          <?php if (!empty($ft['fastag'])): ?>
            <li>
              <span class="act-label">FASTag Toll Deduction:</span>
              <ul class="act-sublist">
                <li>Vehicle: <strong class="text-warning font-monospace"><?= htmlspecialchars($ft['fastag']['vehicle'] ?? '') ?></strong></li>
                <li>Toll Plaza: <span class="text-white"><?= htmlspecialchars($ft['fastag']['toll_plaza'] ?? '') ?></span></li>
                <li>Amount: <span class="text-success fw-bold font-monospace">₹<?= number_format((float)($ft['fastag']['amount'] ?? 0), 2) ?></span></li>
                <li>Status: <span class="text-info"><?= htmlspecialchars($ft['fastag']['status'] ?? 'Deducted') ?></span></li>
              </ul>
            </li>
          <?php else: ?>
            <li>
              <span class="act-label">FASTag Toll Deduction:</span> <span class="act-badge act-badge-muted ms-1">❌ No FASTag deduction SMS detected</span>
            </li>
          <?php endif; ?>
          <li>
            <div class="d-flex align-items-center justify-content-between mb-2">
              <span class="act-label">Traffic Challans:</span>
              <?php if (!empty($ft['challans']) && is_array($ft['challans'])): ?>
                <span class="act-badge act-badge-red"><?= count($ft['challans']) ?> Challan(s) Detected</span>
              <?php endif; ?>
            </div>

            <?php if (!empty($ft['challans']) && is_array($ft['challans'])): ?>
              <div class="d-flex flex-column gap-2 mt-2">
                <?php 
                $shownChallans = array_slice($ft['challans'], 0, 5); 
                foreach ($shownChallans as $ch): 
                  $chVeh = is_array($ch) ? ($ch['vehicle'] ?? 'Vehicle') : 'Vehicle';
                  $chAmt = is_array($ch) ? ($ch['amount'] ?? null) : null;
                  $chDate = is_array($ch) ? ($ch['date'] ?? '') : '';
                  $chUrl = is_array($ch) ? ($ch['url'] ?? null) : null;
                  $chRaw = is_array($ch) ? ($ch['summary'] ?? '') : (string)$ch;
                ?>
                  <div class="act-item-box p-2 mb-1" style="background: rgba(239, 68, 68, 0.05); border: 1px solid rgba(239, 68, 68, 0.25);">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                      <div class="d-flex align-items-center gap-2">
                        <span class="act-badge act-badge-amber font-monospace"><?= htmlspecialchars($chVeh) ?></span>
                        <?php if ($chAmt): ?>
                          <strong class="text-danger font-monospace">₹<?= number_format((float)$chAmt, 2) ?></strong>
                        <?php endif; ?>
                        <?php if ($chDate): ?>
                          <span class="text-muted small"><i class="ti ti-calendar me-1"></i><?= htmlspecialchars($chDate) ?></span>
                        <?php endif; ?>
                      </div>
                      <?php if ($chUrl): ?>
                        <a href="<?= htmlspecialchars($chUrl) ?>" target="_blank" rel="noopener noreferrer" class="act-badge act-badge-blue text-decoration-none">
                          <i class="ti ti-external-link me-1"></i>View Challan
                        </a>
                      <?php endif; ?>
                    </div>
                    <?php if (!empty($chRaw)): ?>
                      <div class="text-slate-300 small mt-1 font-monospace" style="font-size: 11.5px; opacity: 0.85;">
                        <?= htmlspecialchars($chRaw) ?>
                      </div>
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>

                <?php if (count($ft['challans']) > 5): ?>
                  <div class="text-muted small text-end pt-1">
                    +<?= count($ft['challans']) - 5 ?> more challan messages detected in SMS history
                  </div>
                <?php endif; ?>
              </div>
            <?php else: ?>
              <span class="act-badge act-badge-muted ms-1">❌ No pending traffic challans or e-challans detected</span>
            <?php endif; ?>
          </li>
        </ul>
      </div>
    </div>

    <!-- 8. RELATIONSHIP BEHAVIOUR INSIGHTS -->
    <div class="act-card">
      <div class="act-card-header">
        <i class="ti ti-heart-handshake fs-16 me-1" style="color:#06b6d4;"></i>
        <span>Relationship Behaviour Insights</span>
      </div>
      <div class="act-card-body">
        <?php $relIn = $parentalAnalysis['relations_insights'] ?? []; ?>
        <ul class="act-list">
          <li><span class="act-label">Mother:</span> <span class="text-white"><?= htmlspecialchars(safeActStr($relIn['mother'] ?? '', '❌ Not Found in SMS')) ?></span></li>
          <li><span class="act-label">Friends:</span> <span class="text-white"><?= htmlspecialchars(safeActStr($relIn['friends'] ?? '', '❌ Not Found in SMS')) ?></span></li>
          <li><span class="act-label">Partner / Dating:</span> <span class="act-badge act-badge-red ms-1"><?= htmlspecialchars(safeActStr($relIn['partner'] ?? '', '❌ No SMS signals')) ?></span></li>
          <li><span class="act-label">Observed Behaviour:</span> <span class="text-info fw-bold"><?= htmlspecialchars(safeActStr($relIn['behaviour'] ?? '', 'No sufficient data')) ?></span></li>
        </ul>
      </div>
    </div>

    <!-- 9. OTP & APP USAGE DETECTION -->
    <div class="act-card">
      <div class="act-card-header">
        <i class="ti ti-apps fs-16 me-1" style="color:#06b6d4;"></i>
        <span>OTP & App Usage Detection</span>
      </div>
      <div class="act-card-body">
        <?php $appUsage = $parentalAnalysis['app_usage'] ?? []; ?>
        <ul class="act-list">
          <?php foreach ($appUsage as $catName => $catVal): ?>
            <li>
              <span class="act-label"><?= htmlspecialchars($catName) ?>:</span>
              <?php if (is_array($catVal) && !empty($catVal)): ?>
                <div class="d-flex flex-wrap gap-2 mt-1">
                  <?php foreach ($catVal as $ap): ?>
                    <span class="badge py-2 px-3 fw-semibold" style="background:rgba(56, 189, 248, 0.12); color:#7dd3fc; border:1px solid rgba(56, 189, 248, 0.3); border-radius:6px;">
                      <?= htmlspecialchars($ap) ?>
                    </span>
                  <?php endforeach; ?>
                </div>
              <?php elseif (is_string($catVal)): ?>
                <span class="act-badge act-badge-red ms-2"><?= htmlspecialchars($catVal) ?></span>
              <?php else: ?>
                <span class="act-badge act-badge-muted ms-2">❌ None detected</span>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
    </div>

    <!-- 10. DAILY ALERTS & MISC ACTIVITY -->
    <div class="act-card">
      <div class="act-card-header">
        <i class="ti ti-bell-ringing fs-16 me-1" style="color:#06b6d4;"></i>
        <span>Daily Alerts & Misc Activity</span>
      </div>
      <div class="act-card-body">
        <?php $dAlerts = $parentalAnalysis['daily_alerts'] ?? []; ?>
        <ul class="act-list">
          <li><span class="act-label">Mobile Recharge:</span> <span class="text-white"><?= htmlspecialchars($dAlerts['recharge'] ?? '❌ Not Found in SMS') ?></span></li>
          <li><span class="act-label">Delivery Alerts:</span> <span class="text-white"><?= htmlspecialchars($dAlerts['deliveries'] ?? '❌ Not Found in SMS') ?></span></li>
          <li><span class="act-label">Emergency & SOS:</span> <span class="act-badge act-badge-red ms-1"><?= htmlspecialchars($dAlerts['emergency'] ?? '❌ No SOS, critical alerts, or legal notices') ?></span></li>
        </ul>
      </div>
    </div>

    <!-- 11. OVERALL LIFESTYLE & PERSONALITY SUMMARY -->
    <div class="act-card">
      <div class="act-card-header">
        <i class="ti ti-notes fs-16 me-1" style="color:#06b6d4;"></i>
        <span>Overall Lifestyle Summary</span>
      </div>
      <div class="act-card-body">
        <?php $life = $parentalAnalysis['lifestyle_summary'] ?? []; ?>
        <ul class="act-list">
          <li><span class="act-label">Spending Style:</span> <span class="text-white"><?= htmlspecialchars(is_array($life) ? safeActStr($life['spending_style'] ?? '', '❌ Insufficient SMS data') : '❌ Insufficient SMS data') ?></span></li>
          <li><span class="act-label">Daily Flow:</span> <span class="text-white"><?= htmlspecialchars(is_array($life) ? safeActStr($life['daily_flow'] ?? '', '❌ Insufficient SMS data') : '❌ Insufficient SMS data') ?></span></li>
          <li><span class="act-label">Mobility:</span> <span class="text-white"><?= htmlspecialchars(is_array($life) ? safeActStr($life['mobility'] ?? '', '❌ Insufficient SMS data') : '❌ Insufficient SMS data') ?></span></li>
          <li><span class="act-label">Digital Footprint:</span> <span class="text-white"><?= htmlspecialchars(is_array($life) ? safeActStr($life['digital_footprint'] ?? '', '❌ Insufficient SMS data') : '❌ Insufficient SMS data') ?></span></li>
          <li><span class="act-label">Overall Persona:</span> <strong class="text-info"><?= htmlspecialchars(is_string($life) ? $life : (is_array($life) ? safeActStr($life['overall_persona'] ?? '', 'Standard User') : 'Standard User')) ?></strong></li>
        </ul>
      </div>
    </div>

  <?php endif; ?>
</div>