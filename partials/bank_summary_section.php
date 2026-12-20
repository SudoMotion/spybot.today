<?php
/**
 * 🏦 BANK & FINANCIAL SUMMARY - Premium Intelligence Report View
 * -------------------------------------------------------------------------
 * Matches the exact design and structure from the Financial Intelligence Report:
 * - 📊 Overall Bank Summary Table
 * - 🏦 Bank Overview Summary (Cards, Credits, Debits, Balances, A/c, IFSC)
 * - 💳 Linked Cards (Debit & Credit with OTP logs, Outstanding, Min Due)
 * - 📁 Loan Summary (EMI, Outstanding, Due Dates)
 * - 📈 Investments & FD Summary (SIP, FD, Demat, Crypto)
 * - 💼 Wallets (Paytm, Amazon Pay, PhonePe)
 * - 💸 UPI Transactions & Analytics (VPA handles, Ratio, Contacts, Mix %)
 * - ⚖️ FASTag & Challans
 * - 💳 Payment Behaviour & Mode Analysis
 */

$bankSummaryDeviceId = $bankSummaryDeviceId ?? ($deviceId ?? ($deviceData['device_id'] ?? ($device['device_id'] ?? ($_GET['device_id'] ?? ''))));

require_once __DIR__ . '/../include/finance_summary_engine.php';

$financeData = null;
try {
    if (!empty($bankSummaryDeviceId) && !empty($conn)) {
        $financeData = runFinanceAnalysis($conn, $bankSummaryDeviceId);
    }
} catch (Throwable $e) {
    error_log("bank_summary_section failed: " . $e->getMessage());
    $financeData = null;
}

if (!function_exists('safeFinStr')) {
    function safeFinStr($val, $default = '') {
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

<div class="financial-dashboard-wrapper mb-4">
  <?php if (!$financeData): ?>
    <!-- EMPTY STATE -->
    <div class="card border-0 shadow-sm text-center py-5" style="background:#0f172a; border:1px dashed rgba(255,255,255,0.15) !important; border-radius:14px;">
      <div class="card-body">
        <div class="rounded-circle d-inline-flex align-items-center justify-content-center p-3 mb-3" style="background:rgba(56, 189, 248, 0.1);">
          <i class="ti ti-receipt-off text-info fs-1"></i>
        </div>
        <h5 class="fw-bold mb-2 text-white">No Financial Activity Detected</h5>
        <p class="mb-0 text-muted" style="font-size:14px;">No bank balance, UPI transactions, or loan records were found in SMS messages for this device.</p>
      </div>
    </div>
  <?php else: ?>

    <style>
      .fin-card {
        background: rgba(15, 23, 42, 0.6);
        border: 1px solid rgba(255, 255, 255, 0.08) !important;
        border-radius: 10px;
        margin-bottom: 20px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.2);
      }
      .fin-card-header {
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
      .fin-card-body {
        padding: 16px;
        color: #cbd5f5;
        font-size: 0.875rem;
      }
      .fin-list {
        list-style: none;
        padding-left: 0;
        margin-bottom: 0;
      }
      .fin-list > li {
        margin-bottom: 12px;
        line-height: 1.6;
      }
      .fin-sublist {
        list-style: disc;
        padding-left: 20px;
        margin-top: 6px;
      }
      .fin-sublist > li {
        margin-bottom: 6px;
        color: #cbd5f5;
        font-size: 0.84rem;
      }
      .fin-val-tag {
        font-family: monospace;
        color: #38bdf8;
        font-weight: 600;
      }
      .fin-badge-green {
        background: rgba(34, 197, 94, 0.15);
        color: #22c55e;
        border: 1px solid rgba(34, 197, 94, 0.3);
        padding: 2px 8px;
        border-radius: 4px;
        font-size: 0.75rem;
      }
      .fin-badge-red {
        background: rgba(239, 68, 68, 0.15);
        color: #ef4444;
        border: 1px solid rgba(239, 68, 68, 0.3);
        padding: 2px 8px;
        border-radius: 4px;
        font-size: 0.75rem;
      }
      .fin-badge-warn {
        background: rgba(245, 158, 11, 0.15);
        color: #f59e0b;
        border: 1px solid rgba(245, 158, 11, 0.3);
        padding: 2px 8px;
        border-radius: 4px;
        font-size: 0.75rem;
      }
      .fin-table th {
        background: rgba(255, 255, 255, 0.04) !important;
        border-bottom: 1px solid rgba(255, 255, 255, 0.08) !important;
        color: #94a3b8 !important;
        font-size: 0.75rem !important;
        font-weight: 700 !important;
        letter-spacing: 0.5px !important;
        text-transform: uppercase !important;
        padding: 10px 14px !important;
      }
      .fin-table td {
        border-bottom: 1px solid rgba(255, 255, 255, 0.04) !important;
        padding: 10px 14px !important;
        color: #cbd5f5 !important;
        font-size: 0.84rem !important;
        vertical-align: middle !important;
      }
      .fin-label {
        color: #94a3b8;
        font-weight: 500;
      }
      .fin-value {
        color: #cbd5f5;
        font-weight: 600;
      }
    </style>

    <!-- 1. OVERALL BANK SUMMARY TABLE -->
    <div class="card fin-card">
      <div class="fin-card-header">
        <i class="ti ti-building-bank fs-16 me-1" style="color:#06b6d4;"></i>
        <span>Overall Bank Summary</span>
      </div>
      <div class="card-body p-0">
        <div class="table-responsive">
          <table class="table fin-table mb-0">
            <thead>
              <tr>
                <th><i class="ti ti-building-bank me-1 text-info"></i> Bank Name</th>
                <th class="text-end"><i class="ti ti-arrow-up-right me-1 text-danger"></i> Total Debit (₹)</th>
                <th class="text-end"><i class="ti ti-arrow-down-left me-1 text-success"></i> Total Credit (₹)</th>
                <th class="text-end"><i class="ti ti-wallet me-1 text-info"></i> Last Balance (₹)</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($financeData['accounts'] as $acc): ?>
                <tr>
                  <td class="fw-bold text-white">
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                      <span><i class="ti ti-building me-1 text-primary"></i> <?= htmlspecialchars($acc['bank']) ?></span>
                      <?php if (!empty($acc['acc_last4'])): ?>
                        <span class="badge bg-dark border border-secondary text-light font-monospace">•••• <?= htmlspecialchars($acc['acc_last4']) ?></span>
                      <?php endif; ?>
                      <?php if (!empty($acc['sim_list'])): ?>
                        <?php foreach ($acc['sim_list'] as $sNum): ?>
                          <span class="badge" style="background:<?= $sNum == 1 ? '#2563eb' : '#f59e0b' ?>; color:<?= $sNum == 1 ? '#ffffff' : '#000000' ?> !important; font-weight:700; font-size:0.72rem; padding:2px 7px; border-radius:4px;">
                            <i class="ti ti-simcard me-1"></i>SIM <?= $sNum ?>
                          </span>
                        <?php endforeach; ?>
                      <?php endif; ?>
                    </div>
                  </td>
                  <td class="text-end font-monospace text-danger fw-semibold">
                    <?= $acc['total_debit'] > 0 ? '₹' . number_format($acc['total_debit'], 2) : 'Not Available' ?>
                  </td>
                  <td class="text-end font-monospace text-success fw-semibold">
                    <?= $acc['total_credit'] > 0 ? '₹' . number_format($acc['total_credit'], 2) : 'Not Available' ?>
                  </td>
                  <td class="text-end font-monospace text-info fw-bold">
                    <?= $acc['balance'] !== null ? '₹' . number_format($acc['balance'], 2) : '~0.00' ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
            <tfoot>
              <tr style="background: rgba(255, 255, 255, 0.03);">
                <td colspan="3" class="fw-bold text-white text-uppercase" style="letter-spacing: 0.5px;">
                  💰 Total Balance (All Banks)
                </td>
                <td class="text-end font-monospace text-success fw-bold fs-5">
                  ₹<?= number_format($financeData['total_balance'], 2) ?>
                </td>
              </tr>
            </tfoot>
          </table>
        </div>
      </div>
    </div>

    <!-- 2. TRANSACTIONS & FINANCIAL DATA -->
    <div class="card fin-card">
      <div class="fin-card-header">
        <i class="ti ti-cash fs-16 me-1" style="color:#06b6d4;"></i>
        <span>Transactions & Financial Data</span>
      </div>
      <div class="fin-card-body">
        
        <!-- Bank Overview Summary -->
        <h6 class="text-uppercase fw-semibold mb-3 d-flex align-items-center gap-2" style="color: #38bdf8; font-size: 0.8125rem; letter-spacing: 0.5px;">
          <i class="ti ti-building-bank fs-16" style="color:#06b6d4;"></i> Bank Overview Summary
        </h6>
        <?php if (!empty($financeData['accounts'])): ?>
          <ul class="fin-list mb-4">
            <?php foreach ($financeData['accounts'] as $acc): ?>
              <li class="mb-3 p-3 rounded" style="background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.05);">
                <div class="fw-bold text-white mb-2 d-flex align-items-center gap-2 flex-wrap" style="font-size: 0.95rem;">
                  <span><i class="ti ti-building me-1 text-info"></i> <?= htmlspecialchars($acc['bank']) ?>:</span>
                  <?php if (!empty($acc['sim_list'])): ?>
                    <?php foreach ($acc['sim_list'] as $sNum): ?>
                      <span class="badge" style="background:<?= $sNum == 1 ? '#2563eb' : '#f59e0b' ?>; color:<?= $sNum == 1 ? '#ffffff' : '#000000' ?> !important; font-weight:700; font-size:0.72rem; padding:2px 7px; border-radius:4px;">
                        <i class="ti ti-simcard me-1"></i>SIM <?= $sNum ?>
                      </span>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </div>
                <ul class="fin-sublist">
                  <?php if (!empty($acc['last_credit'])): ?>
                    <li>
                      <span class="text-success fw-medium">Last Credit:</span> <strong class="text-white">₹<?= number_format($acc['last_credit']['amount'], 2) ?></strong> (<?= htmlspecialchars($acc['last_credit']['source']) ?>) on <?= htmlspecialchars($acc['last_credit']['date']) ?>
                    </li>
                  <?php else: ?>
                    <li><span class="text-muted">Last Credit: ❌ (No recent credit SMS)</span></li>
                  <?php endif; ?>

                  <?php if (!empty($acc['last_debit'])): ?>
                    <li>
                      <span class="text-danger fw-medium">Last Debit:</span> <strong class="text-white">₹<?= number_format($acc['last_debit']['amount'], 2) ?></strong> (<?= htmlspecialchars($acc['last_debit']['merchant']) ?>) on <?= htmlspecialchars($acc['last_debit']['date']) ?>
                    </li>
                  <?php else: ?>
                    <li><span class="text-muted">Last Debit: ❌ (No recent debit SMS)</span></li>
                  <?php endif; ?>

                  <li>
                    <span class="text-info fw-medium">Current Balance:</span> <strong class="text-info font-monospace"><?= $acc['balance'] !== null ? '₹' . number_format($acc['balance'], 2) : '<span class="text-muted">Not Available in SMS</span>' ?></strong>
                  </li>

                  <li>
                    <span style="color: #94a3b8; font-weight: 500;">A/c No:</span> <strong style="color: #cbd5f5; font-family: monospace;"><?= htmlspecialchars($acc['account']) ?></strong>
                    <?php if (!empty($acc['ifsc'])): ?>
                      <span style="color: rgba(255,255,255,0.2); margin: 0 6px;">|</span> <span style="color: #94a3b8; font-weight: 500;">IFSC:</span> <strong style="color: #cbd5f5; font-family: monospace;"><?= htmlspecialchars($acc['ifsc']) ?></strong>
                    <?php endif; ?>
                    <?php if (!empty($acc['sim_list'])): ?>
                      <span style="color: rgba(255,255,255,0.2); margin: 0 6px;">|</span>
                      <span style="color: #94a3b8; font-weight: 500;">Linked SIM:</span>
                      <?php foreach ($acc['sim_list'] as $sNum): ?>
                        <span class="badge ms-1" style="background:<?= $sNum == 1 ? '#2563eb' : '#f59e0b' ?>; color:<?= $sNum == 1 ? '#ffffff' : '#000000' ?> !important; font-weight:700; font-size:0.72rem; padding:2px 6px; border-radius:4px;">
                          SIM <?= $sNum ?>
                        </span>
                      <?php endforeach; ?>
                    <?php endif; ?>
                  </li>
                </ul>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php else: ?>
          <div class="p-3 mb-4 rounded text-muted" style="background: rgba(255,255,255,0.02); border: 1px dashed rgba(255,255,255,0.1);">
            ❌ No active bank account transaction SMS detected for this device.
          </div>
        <?php endif; ?>

        <!-- Linked Cards (Debit & Credit) -->
        <h6 class="text-uppercase fw-semibold mb-3 d-flex align-items-center gap-2" style="color: #38bdf8; font-size: 0.8125rem; letter-spacing: 0.5px;">
          <i class="ti ti-credit-card fs-16" style="color:#06b6d4;"></i> Linked Cards (Debit & Credit)
        </h6>
        <div class="row g-3 mb-4">
          <!-- Debit Cards -->
          <div class="col-md-6">
            <div class="p-3 rounded h-100" style="background: rgba(56, 189, 248, 0.05); border: 1px solid rgba(56, 189, 248, 0.15);">
              <div class="fw-bold text-info mb-2 d-flex align-items-center gap-1">
                <span>🟦</span> Debit Cards
              </div>
              <ul class="fin-sublist">
                <?php if (!empty($financeData['debit_cards'])): ?>
                  <?php foreach ($financeData['debit_cards'] as $dc): ?>
                    <li><strong><?= htmlspecialchars($dc['bank']) ?></strong> – <span class="font-monospace"><?= htmlspecialchars($dc['card_mask']) ?></span></li>
                  <?php endforeach; ?>
                <?php else: ?>
                  <li class="text-muted">❌ No debit card SMS detected</li>
                <?php endif; ?>
              </ul>

              <?php if (!empty($financeData['debit_txns'])): ?>
                <div class="mt-2 pt-2 border-top border-secondary">
                  <span class="text-muted small fw-semibold">Recent Card Spends:</span>
                  <?php foreach (array_slice($financeData['debit_txns'], 0, 3) as $dt): ?>
                    <div class="small text-light mt-1">
                      • <?= htmlspecialchars($dt['merchant']) ?>: ₹<?= number_format($dt['amount'], 2) ?>
                      <?= !empty($dt['otp']) ? "<span class='badge bg-warning-subtle text-warning ms-1'>OTP: {$dt['otp']}</span>" : '' ?>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </div>
          </div>

          <!-- Credit Cards -->
          <div class="col-md-6">
            <div class="p-3 rounded h-100" style="background: rgba(244, 63, 94, 0.05); border: 1px solid rgba(244, 63, 94, 0.15);">
              <div class="fw-bold text-danger mb-2 d-flex align-items-center gap-1">
                <span>🟥</span> Credit Card Summary
              </div>
              <ul class="fin-sublist">
                <?php if (!empty($financeData['credit_cards'])): ?>
                  <?php foreach ($financeData['credit_cards'] as $cc): ?>
                    <li><strong><?= htmlspecialchars($cc['bank']) ?></strong> – <span class="font-monospace"><?= htmlspecialchars($cc['card_mask']) ?></span></li>
                    <?php if ($cc['outstanding'] !== null): ?>
                      <li>Outstanding: <strong class="text-danger">₹<?= number_format($cc['outstanding'], 2) ?></strong></li>
                    <?php endif; ?>
                    <?php if ($cc['due_date']): ?>
                      <li>Due Date: <strong><?= htmlspecialchars($cc['due_date']) ?></strong> <?= $cc['min_due'] ? '(Min Due: ₹' . number_format($cc['min_due'], 2) . ')' : '' ?></li>
                    <?php endif; ?>
                    <?php if ($cc['last_payment']): ?>
                      <li>Last Payment: <?= htmlspecialchars($cc['last_payment']) ?></li>
                    <?php endif; ?>
                  <?php endforeach; ?>
                <?php else: ?>
                  <li class="text-muted">❌ No credit card statement SMS detected</li>
                <?php endif; ?>
              </ul>
            </div>
          </div>
        </div>

        <!-- Loans & EMIs -->
        <h6 class="text-uppercase fw-semibold mb-3 d-flex align-items-center gap-2" style="color: #38bdf8; font-size: 0.8125rem; letter-spacing: 0.5px;">
          <i class="ti ti-file-text fs-16" style="color:#06b6d4;"></i> Loan Summary
        </h6>
        <div class="p-3 rounded mb-4" style="background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.05);">
          <?php if (!empty($financeData['loans'])): ?>
            <?php foreach ($financeData['loans'] as $loan): ?>
              <div class="fw-bold text-white mb-2"><i class="ti ti-building me-1 text-info"></i> <?= htmlspecialchars($loan['bank']) ?> (A/c: <?= htmlspecialchars($loan['account']) ?>)</div>
              <ul class="fin-sublist">
                <?php if ($loan['emi']): ?>
                  <li>Monthly EMI: <strong class="text-warning">₹<?= number_format($loan['emi'], 2) ?></strong></li>
                <?php endif; ?>
                <?php if ($loan['next_date']): ?>
                  <li>Next Due Date: <strong><?= htmlspecialchars($loan['next_date']) ?></strong></li>
                <?php endif; ?>
                <?php if ($loan['outstanding']): ?>
                  <li>Loan Outstanding: <strong class="text-danger">₹<?= number_format($loan['outstanding'], 2) ?></strong></li>
                <?php endif; ?>
              </ul>
            <?php endforeach; ?>
          <?php else: ?>
            <span class="text-muted">❌ No active loans or EMI records detected in SMS.</span>
          <?php endif; ?>
        </div>

        <!-- Investments & FD Summary -->
        <h6 class="text-uppercase fw-semibold mb-3 d-flex align-items-center gap-2" style="color: #38bdf8; font-size: 0.8125rem; letter-spacing: 0.5px;">
          <i class="ti ti-chart-line fs-16" style="color:#06b6d4;"></i> Investments & FD Summary
        </h6>
        <div class="p-3 rounded mb-4" style="background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.05);">
          <ul class="fin-sublist">
            <?php if (!empty($financeData['investments']['sip'])): ?>
              <?php foreach ($financeData['investments']['sip'] as $s): ?>
                <li><strong>SIP:</strong> <?= htmlspecialchars($s['fund']) ?> <?= $s['amount'] ? '– ₹' . number_format($s['amount'], 2) : '' ?> <?= $s['folio'] ? '(Folio: ' . htmlspecialchars($s['folio']) . ')' : '' ?></li>
              <?php endforeach; ?>
            <?php else: ?>
              <li><strong>SIP / Mutual Funds:</strong> <span class="text-muted">❌ No active SIP SMS detected</span></li>
            <?php endif; ?>

            <?php if (!empty($financeData['investments']['fd'])): ?>
              <?php foreach ($financeData['investments']['fd'] as $f): ?>
                <li><strong>FD:</strong> <?= htmlspecialchars($f['bank']) ?> <?= $f['amount'] ? '– <strong class="text-success">₹' . number_format($f['amount'], 2) . '</strong>' : '' ?> <?= $f['maturity'] ? '(Maturity: ' . htmlspecialchars($f['maturity']) . ')' : '' ?></li>
              <?php endforeach; ?>
            <?php else: ?>
              <li><strong>Fixed Deposits:</strong> <span class="text-muted">❌ No active FD SMS detected</span></li>
            <?php endif; ?>
            <li><strong>Stocks / Demat:</strong> <span class="text-muted">❌ No trading SMS found</span></li>
            <li><strong>Crypto:</strong> <span class="text-muted">❌ No crypto SMS found</span></li>
          </ul>
        </div>

        <!-- Wallets & Cashback -->
        <h6 class="text-uppercase fw-semibold mb-3 d-flex align-items-center gap-2" style="color: #38bdf8; font-size: 0.8125rem; letter-spacing: 0.5px;">
          <i class="ti ti-wallet fs-16" style="color:#06b6d4;"></i> Wallets & Cashback
        </h6>
        <div class="p-3 rounded mb-4" style="background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.05);">
          <ul class="fin-sublist">
            <?php if ($financeData['wallets']['paytm'] !== null): ?>
              <li><strong>Paytm Wallet Balance:</strong> <strong class="text-success">₹<?= number_format($financeData['wallets']['paytm'], 2) ?></strong></li>
            <?php endif; ?>
            <?php if ($financeData['wallets']['amazon'] !== null): ?>
              <li><strong>Amazon Pay Cashback:</strong> ₹<?= number_format($financeData['wallets']['amazon'], 2) ?> received</li>
            <?php endif; ?>
            <?php if ($financeData['wallets']['paytm'] === null && $financeData['wallets']['amazon'] === null): ?>
              <li class="text-muted">❌ No wallet balance messages detected in SMS</li>
            <?php endif; ?>
          </ul>
        </div>

        <!-- UPI Transactions & Usage Analytics -->
        <h6 class="text-uppercase fw-semibold mb-3 d-flex align-items-center gap-2" style="color: #38bdf8; font-size: 0.8125rem; letter-spacing: 0.5px;">
          <i class="ti ti-arrows-exchange fs-16" style="color:#06b6d4;"></i> UPI Transactions & Usage Summary
        </h6>
        <div class="p-3 rounded mb-4" style="background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.05);">
          <div class="row g-3">
            <div class="col-md-6">
              <span class="text-muted small fw-semibold text-uppercase">Recent Transactions:</span>
              <ul class="fin-sublist mt-2">
                <?php if (!empty($financeData['upi_transactions'])): ?>
                  <?php foreach (array_slice($financeData['upi_transactions'], 0, 5) as $ut): ?>
                    <li>
                      <?= $ut['status'] === 'success' ? '✅' : '❌' ?> 
                      <strong>₹<?= number_format($ut['amount'], 2) ?></strong> 
                      <?= $ut['type'] === 'Credit' ? '⬅️' : '➔' ?> 
                      <?= htmlspecialchars($ut['payee']) ?> 
                      <span class="text-muted small">(<?= htmlspecialchars($ut['status']) ?>)</span>
                    </li>
                  <?php endforeach; ?>
                <?php else: ?>
                  <li class="text-muted">❌ No recent UPI transactions detected in SMS</li>
                <?php endif; ?>
              </ul>
            </div>
            <div class="col-md-6 border-start border-secondary">
              <span class="text-muted small fw-semibold text-uppercase">UPI Usage Analytics:</span>
              <ul class="fin-sublist mt-2">
                <li><strong>Most Used App:</strong> <?= $financeData['upi_stats']['most_used_app'] ? '<span class="badge bg-info-subtle text-info">' . htmlspecialchars($financeData['upi_stats']['most_used_app']) . '</span>' : '<span class="text-muted">Not detected</span>' ?></li>
                <li><strong>Linked Bank:</strong> <?= htmlspecialchars($financeData['upi_stats']['linked_bank'] ?? 'Not detected') ?></li>
                <li><strong>Debit vs Credit Ratio:</strong> <?= htmlspecialchars($financeData['upi_stats']['debit_vs_credit'] ?? 'Not enough data') ?></li>
                <li><strong>Frequent Contacts:</strong> <?= (!empty($financeData['upi_stats']['top_contacts']) && is_array($financeData['upi_stats']['top_contacts'])) ? implode(', ', array_map(function($c) { return htmlspecialchars((string)$c); }, $financeData['upi_stats']['top_contacts'])) : '<span class="text-muted">None detected</span>' ?></li>
                <li><strong>Largest Txn:</strong> <?= htmlspecialchars($financeData['upi_stats']['largest_txn'] ?? 'None detected') ?></li>
              </ul>
            </div>
          </div>
        </div>

        <!-- FASTag & Challans -->
        <h6 class="text-uppercase fw-semibold mb-3 d-flex align-items-center gap-2" style="color: #38bdf8; font-size: 0.8125rem; letter-spacing: 0.5px;">
          <i class="ti ti-car fs-16" style="color:#06b6d4;"></i> FASTag & Challans
        </h6>
        <div class="p-3 rounded mb-4" style="background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.05);">
          <ul class="fin-sublist">
            <?php if (!empty($financeData['fastag'])): ?>
              <?php foreach ($financeData['fastag'] as $ft): ?>
                <li>
                  <strong>FASTag Toll:</strong> ₹<?= number_format((float)($ft['amount'] ?? 0), 2) ?> 
                  <?= !empty($ft['vehicle']) ? '(Vehicle: <span class="font-monospace text-warning fw-bold">' . htmlspecialchars($ft['vehicle']) . '</span>)' : '' ?>
                  <span class="text-muted small ms-1">on <?= htmlspecialchars($ft['date']) ?></span>
                </li>
              <?php endforeach; ?>
            <?php else: ?>
              <li><strong>FASTag:</strong> <span class="text-muted">❌ No FASTag deduction SMS detected</span></li>
            <?php endif; ?>
            <li><strong>Traffic Challans:</strong> <span class="text-muted">❌ No traffic challan SMS detected</span></li>
          </ul>
        </div>

        <!-- Payment Behaviour & Mode Analysis -->
        <h6 class="text-uppercase fw-semibold mb-3 d-flex align-items-center gap-2" style="color: #38bdf8; font-size: 0.8125rem; letter-spacing: 0.5px;">
          <i class="ti ti-report-analytics fs-16" style="color:#06b6d4;"></i> Payment Behaviour & Mode Analysis
        </h6>
        <div class="p-3 rounded" style="background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.05);">
          <ul class="fin-sublist">
            <?php if (!empty($financeData['upi_transactions'])): ?>
              <li>• Active UPI user with regular digital transactions recorded in SMS.</li>
            <?php endif; ?>
            <?php if (!empty($financeData['credit_cards'])): ?>
              <li>• Uses credit cards for online shopping and card transactions.</li>
            <?php endif; ?>
            <?php if (!empty($financeData['loans'])): ?>
              <li>• Has active loan / EMI obligations recorded.</li>
            <?php endif; ?>
            <?php if (empty($financeData['upi_transactions']) && empty($financeData['credit_cards']) && empty($financeData['loans'])): ?>
              <li class="text-muted">• Limited financial transaction messages available in SMS history to analyze spending behavior.</li>
            <?php endif; ?>
          </ul>
        </div>

      </div>
    </div>

  <?php endif; ?>
</div>
