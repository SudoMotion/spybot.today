<!-- Modal: SuperAdmin Per-Connection Button Permissions Control -->
<div class="modal fade" id="modalConnectionPermissions" tabindex="-1" style="z-index: 1060;" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-lg">
    <div class="modal-content modal-team-content">
      <div class="modal-header modal-team-header d-flex justify-content-between align-items-center">
        <div>
          <h5 class="modal-title text-white fw-bold d-flex align-items-center gap-2 mb-1">
            <i class="ti ti-adjustments-alt text-primary fs-20"></i>
            <span>Player Permissions</span>
          </h5>
          <div class="d-flex align-items-center flex-wrap gap-2 mt-1">
            <span style="color: #94a3b8; font-size: 12px; font-weight: 500;">Player:</span>
            <span class="badge bg-info-subtle text-info border border-info-subtle px-2 py-0.5 fw-bold" style="font-size: 11px;" id="mdlPermsPlayerName">-</span>
            <span class="text-secondary mx-0.5">•</span>
            <span style="color: #94a3b8; font-size: 12px; font-weight: 500;">Device:</span>
            <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-2 py-0.5 fw-bold font-monospace" style="font-size: 11px;" id="mdlPermsDeviceId">-</span>
          </div>
        </div>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
      </div>

      <div class="modal-body p-4">
        <!-- Quick actions toolbar -->
        <div class="d-flex justify-content-end align-items-center mb-3 pb-2 border-bottom border-secondary border-opacity-25">
          <div class="d-flex gap-2">
            <button type="button" class="btn btn-xs btn-outline-success d-inline-flex align-items-center px-2.5 py-1" style="gap: 7px;" onclick="toggleAllPermSwitches(true)">
              <i class="ti ti-checks fs-14"></i> <span>Enable All</span>
            </button>
            <button type="button" class="btn btn-xs btn-outline-danger d-inline-flex align-items-center px-2.5 py-1" style="gap: 7px;" onclick="toggleAllPermSwitches(false)">
              <i class="ti ti-x fs-14"></i> <span>Disable All</span>
            </button>
          </div>
        </div>

        <!-- Toggles Container -->
        <div id="mdlPermsContainer">
          <div class="text-center py-4 text-secondary">
            <div class="spinner-border spinner-border-sm text-primary mb-2" role="status"></div>
            <div>Loading button controls...</div>
          </div>
        </div>
      </div>

      <div class="modal-footer modal-team-footer d-flex justify-content-end gap-2">
        <button type="button" class="btn btn-secondary px-3" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-primary px-4 fw-semibold d-inline-flex align-items-center" style="gap: 5px;" id="btnSavePlayerPerms" onclick="saveDevicePlayerPermissions()">
          <i class="ti ti-check fs-15"></i> <span>Save Changes</span>
        </button>
      </div>
    </div>
  </div>
</div>

<style>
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
  letter-spacing: 0.7px !important;
  color: #cbd5e1 !important;
  margin-bottom: 10px !important;
  display: flex !important;
  align-items: center !important;
  gap: 8px !important;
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
.perm-switch-box .switch-title i.perm-icon {
  font-size: 1.15rem !important;
  width: 22px !important;
  text-align: center !important;
  flex-shrink: 0 !important;
  display: inline-flex !important;
  align-items: center !important;
  justify-content: center !important;
  margin-right: 6px !important;
}
.perm-switch-box .switch-title .perm-label-text {
  color: #f1f5f9 !important;
  font-size: 0.865rem !important;
  font-weight: 500 !important;
  letter-spacing: 0.2px !important;
}
</style>

<script>
let currentPermsTokenId = null;
let currentPermsDeviceId = null;

function openConnectionPermissionsModal(tokenId, playerName, deviceId, numericId) {
  currentPermsTokenId = tokenId;
  currentPermsDeviceId = deviceId;
  
  const pNameEl = document.getElementById('mdlPermsPlayerName');
  const dIdEl = document.getElementById('mdlPermsDeviceId');
  if (pNameEl) pNameEl.textContent = playerName || ('Player #' + tokenId);
  if (dIdEl) {
    // Only display numeric ID (#10284) if available, otherwise deviceId
    dIdEl.textContent = numericId ? ('#' + numericId) : deviceId;
  }

  const container = document.getElementById('mdlPermsContainer');
  if (container) {
    container.innerHTML = '<div class="text-center py-4 text-secondary"><div class="spinner-border spinner-border-sm text-primary mb-2" role="status"></div><div>Loading button controls...</div></div>';
  }

  const modalEl = document.getElementById('modalConnectionPermissions');
  if (modalEl) {
    const bsModal = bootstrap.Modal.getOrCreateInstance(modalEl);
    bsModal.show();
  }

  fetch(`api/player_connection_perms.php?token_id=${tokenId}&device_id=${encodeURIComponent(deviceId)}`)
    .then(r => r.json())
    .then(res => {
      if (res.status === 'success') {
        renderConnectionPermissionsToggles(res.definitions, res.permissions);
      } else {
        if (container) {
          container.innerHTML = `<div class="alert alert-danger py-2 mb-0">${res.message || 'Failed to load permissions'}</div>`;
        }
      }
    })
    .catch(err => {
      if (container) {
        container.innerHTML = `<div class="alert alert-danger py-2 mb-0">Error: ${err.message}</div>`;
      }
    });
}

function renderConnectionPermissionsToggles(defs, perms) {
  const container = document.getElementById('mdlPermsContainer');
  if (!container) return;

  const leftItems = [];
  const rightItems = [];

  for (const [key, meta] of Object.entries(defs)) {
    const isChecked = !!perms[key];
    const colorClass = meta.color ? (meta.color.startsWith('text-') ? meta.color : `text-${meta.color}`) : 'text-info';
    const iconName = meta.icon ? (meta.icon.startsWith('ti-') ? meta.icon : `ti-${meta.icon}`) : 'ti-circle-check';

    const itemHtml = `
      <label class="perm-switch-box w-100" for="chk_perm_${key}">
        <span class="switch-title">
          <i class="ti ${iconName} ${colorClass} perm-icon"></i>
          <span class="perm-label-text">${meta.label}</span>
        </span>
        <span class="custom-switch-toggle">
          <input class="perm-toggle-input" type="checkbox" id="chk_perm_${key}" data-key="${key}" ${isChecked ? 'checked' : ''}>
          <span class="switch-track"></span>
        </span>
      </label>
    `;

    if (meta.group === 'left' || meta.group === 'device') {
      leftItems.push(itemHtml);
    } else {
      rightItems.push(itemHtml);
    }
  }

  // Fallback if groups are not set
  if (leftItems.length === 0 && rightItems.length > 0) {
    const half = Math.ceil(rightItems.length / 2);
    leftItems.push(...rightItems.splice(0, half));
  }

  const html = `
    <div class="row g-3">
      <!-- Left Column: Device Controls -->
      <div class="col-md-6">
        <div class="section-label">
          <i class="ti ti-device-mobile text-info"></i>
          <span>Device Controls</span>
        </div>
        <div class="d-flex flex-column gap-2">
          ${leftItems.join('')}
        </div>
      </div>

      <!-- Right Column: Actions Permissions -->
      <div class="col-md-6">
        <div class="section-label">
          <i class="ti ti-shield-check text-warning"></i>
          <span>Actions Permissions</span>
        </div>
        <div class="d-flex flex-column gap-2">
          ${rightItems.join('')}
        </div>
      </div>
    </div>
  `;
  container.innerHTML = html;
}

function toggleAllPermSwitches(enabled) {
  document.querySelectorAll('.perm-toggle-input').forEach(chk => {
    chk.checked = !!enabled;
  });
}

function saveDevicePlayerPermissions() {
  if (!currentPermsTokenId || !currentPermsDeviceId) return;
  const btn = document.getElementById('btnSavePlayerPerms');
  if (btn) {
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Saving...';
  }

  const perms = {};
  document.querySelectorAll('.perm-toggle-input').forEach(chk => {
    const k = chk.getAttribute('data-key');
    perms[k] = chk.checked;
  });

  fetch('api/player_connection_perms.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      token_id: currentPermsTokenId,
      device_id: currentPermsDeviceId,
      permissions: perms
    })
  })
  .then(r => r.json())
  .then(data => {
    if (btn) {
      btn.disabled = false;
      btn.innerHTML = '<i class="ti ti-check fs-15"></i> <span>Save Changes</span>';
    }
    if (data.status === 'success') {
      const modalEl = document.getElementById('modalConnectionPermissions');
      if (modalEl) {
        bootstrap.Modal.getInstance(modalEl)?.hide();
      }
      const msg = data.message || 'Button permissions for this connection updated successfully.';
      if (typeof showSpyToast === 'function') {
        showSpyToast(msg, 'success');
      } else if (typeof showToast === 'function') {
        showToast(msg, 'success');
      } else if (typeof Swal !== 'undefined') {
        Swal.fire({
          toast: true,
          position: 'top-end',
          icon: 'success',
          title: msg,
          showConfirmButton: false,
          timer: 2000,
          timerProgressBar: true,
          background: '#141c2c',
          color: '#fff'
        });
      }
    } else {
      const errMsg = data.message || 'Failed to save permissions';
      if (typeof showSpyToast === 'function') {
        showSpyToast(errMsg, 'error');
      } else if (typeof showToast === 'function') {
        showToast(errMsg, 'error');
      } else if (typeof Swal !== 'undefined') {
        Swal.fire({
          toast: true,
          position: 'top-end',
          icon: 'error',
          title: errMsg,
          showConfirmButton: false,
          timer: 2500,
          timerProgressBar: true,
          background: '#141c2c',
          color: '#fff'
        });
      }
    }
  })
  .catch(err => {
    if (btn) {
      btn.disabled = false;
      btn.innerHTML = '<i class="ti ti-check fs-15"></i> <span>Save Changes</span>';
    }
    const errText = 'Request failed: ' + (err.message || 'Network error');
    if (typeof showSpyToast === 'function') {
      showSpyToast(errText, 'error');
    } else if (typeof showToast === 'function') {
      showToast(errText, 'error');
    } else if (typeof Swal !== 'undefined') {
      Swal.fire({
        toast: true,
        position: 'top-end',
        icon: 'error',
        title: errText,
        showConfirmButton: false,
        timer: 2500,
        timerProgressBar: true,
        background: '#141c2c',
        color: '#fff'
      });
    }
  });
}
</script>
