/**
 * Landing Domains & APK Manager - Live Interactive Frontend
 * Handles real-time domain addition, deletion, editing, status toggling,
 * accurate stat counter synchronization, and background live polling.
 */

// -------------------------------------------------------------
// 🛠 Helpers: Sanitization, DOM Builder & Stat Counters
// -------------------------------------------------------------
function escapeHtml(str) {
    if (!str) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function updateStatCounters(deltaTotal = 0, deltaActive = 0) {
    const totalEl = document.getElementById('statTotalDomains');
    const activeEl = document.getElementById('statActiveDomains');
    if (totalEl && deltaTotal !== 0) {
        let current = parseInt(totalEl.textContent.replace(/,/g, '')) || 0;
        totalEl.textContent = (Math.max(0, current + deltaTotal)).toLocaleString();
    }
    if (activeEl && deltaActive !== 0) {
        let current = parseInt(activeEl.textContent.replace(/,/g, '')) || 0;
        activeEl.textContent = (Math.max(0, current + deltaActive)).toLocaleString();
    }
}

function createDomainRowHtml(d) {
    const isAct = parseInt(d.status) === 1;
    const badgeStyle = isAct 
        ? 'background: rgba(16, 185, 129, 0.15); color: #10b981; border: 1px solid rgba(16,185,129,0.3);' 
        : 'background: rgba(239, 68, 68, 0.15); color: #ef4444; border: 1px solid rgba(239,68,68,0.3);';
    const badgeText = isAct ? 'ACTIVE' : 'DISABLED';
    const escDomain = escapeHtml(d.domain_name);
    const escRedirect = escapeHtml(d.redirect_url);
    const escNote = escapeHtml(d.note || '');

    return `
    <tr id="row-domain-${d.id}">
        <td>
            <div class="d-flex align-items-center gap-2">
                <i class="ti ti-world text-primary" style="font-size: 1.15rem;"></i>
                <a href="https://${escDomain}" target="_blank" class="fw-bold text-white text-decoration-none hover-link domain-name-link-${d.id}">
                    <span class="domain-name-text-${d.id}">${escDomain}</span>
                    <i class="ti ti-external-link text-muted ms-1" style="font-size: 0.85rem;"></i>
                </a>
            </div>
        </td>
        <td>
            <div class="d-flex align-items-center gap-2">
                <span class="custom-switch-toggle">
                    <input class="toggle-status-btn" 
                           type="checkbox" 
                           data-id="${d.id}"
                           ${isAct ? 'checked' : ''}>
                    <span class="switch-track"></span>
                </span>
                <span class="badge rounded-pill status-badge-${d.id}" 
                      style="${badgeStyle}">
                    ${badgeText}
                </span>
            </div>
        </td>
        <td>
            <span class="text-muted font-monospace redirect-url-${d.id}" style="font-size: 0.82rem;">
                ${escRedirect}
            </span>
        </td>
        <td class="text-center">
            <span class="badge bg-dark-subtle text-info border border-info-subtle px-2 py-1 views-count-${d.id}">
                <i class="ti ti-eye me-1"></i>${(parseInt(d.total_views) || 0).toLocaleString()}
            </span>
        </td>
        <td class="text-center">
            <span class="badge bg-dark-subtle text-danger border border-danger-subtle px-2 py-1 downloads-count-${d.id}">
                <i class="ti ti-download me-1"></i>${(parseInt(d.total_downloads) || 0).toLocaleString()}
            </span>
        </td>
        <td>
            <span class="text-muted note-${d.id}" style="font-size: 0.82rem;">
                ${escNote || '-'}
            </span>
        </td>
        <td class="text-end">
            <div class="btn-group btn-group-sm">
                <button type="button" 
                        class="btn btn-outline-secondary edit-domain-btn" 
                        data-id="${d.id}"
                        data-domain="${escDomain}"
                        data-redirect="${escRedirect}"
                        data-status="${d.status}"
                        data-note="${escNote}"
                        title="Edit Domain Settings">
                    <i class="ti ti-edit"></i>
                </button>
                <button type="button" 
                        class="btn btn-outline-danger delete-domain-btn" 
                        data-id="${d.id}"
                        data-domain="${escDomain}"
                        title="Delete Domain">
                    <i class="ti ti-trash"></i>
                </button>
            </div>
        </td>
    </tr>
    `;
}

// -------------------------------------------------------------
// 1. Delegated Status Toggle Switch (No reload, immediate counter)
// -------------------------------------------------------------
document.addEventListener('change', async function(e) {
    const sw = e.target.closest('.toggle-status-btn');
    if (!sw) return;

    const id = sw.getAttribute('data-id');
    const isChecked = sw.checked ? 1 : 0;
    const badge = document.querySelector(`.status-badge-${id}`);

    // Update active domain counter immediately
    updateStatCounters(0, isChecked ? 1 : -1);

    try {
        const fd = new FormData();
        fd.append('action', 'toggle_status');
        fd.append('id', id);
        fd.append('status', isChecked);

        const res = await fetch('domains', { method: 'POST', body: fd });
        const data = await res.json();

        if (data.status === 'success') {
            if (badge) {
                if (isChecked) {
                    badge.textContent = 'ACTIVE';
                    badge.style = 'background: rgba(16, 185, 129, 0.15); color: #10b981; border: 1px solid rgba(16,185,129,0.3);';
                } else {
                    badge.textContent = 'DISABLED';
                    badge.style = 'background: rgba(239, 68, 68, 0.15); color: #ef4444; border: 1px solid rgba(239,68,68,0.3);';
                }
            }

            // Sync edit button attribute
            const editBtn = document.querySelector(`.edit-domain-btn[data-id="${id}"]`);
            if (editBtn) {
                editBtn.setAttribute('data-status', isChecked ? '1' : '0');
            }

            if (window.Swal) {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: isChecked ? 'success' : 'warning',
                    title: isChecked ? 'Domain is now ACTIVE' : 'Domain is now DISABLED',
                    showConfirmButton: false,
                    timer: 2000,
                    background: '#141c2c',
                    color: '#fff',
                    backdrop: false
                });
            }
        } else {
            // Revert state & counter
            sw.checked = !isChecked;
            updateStatCounters(0, isChecked ? -1 : 1);
            alert('Failed to update status: ' + (data.message || 'Error'));
        }
    } catch (err) {
        console.error(err);
        sw.checked = !isChecked;
        updateStatCounters(0, isChecked ? -1 : 1);
        alert('Network error');
    }
});

// -------------------------------------------------------------
// 2. Add New Domain (Smooth insertion, no reload, immediate counter)
// -------------------------------------------------------------
async function handleAddDomain(e) {
    if (e && e.preventDefault) e.preventDefault();
    const form = document.getElementById('addDomainForm');
    if (!form) return;
    const fd = new FormData(form);
    const btn = document.getElementById('btnAddDomainSubmit');
    const originalText = btn ? btn.innerHTML : 'Save Domain';
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Adding...';
    }

    try {
        const res = await fetch('domains', { method: 'POST', body: fd });
        const data = await res.json();
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = originalText;
        }

        if (data.status === 'success' && data.domain) {
            // 1. Hide modal without screen flash
            const addModalEl = document.getElementById('addDomainModal');
            const addModalInstance = bootstrap.Modal.getInstance(addModalEl) || new bootstrap.Modal(addModalEl);
            addModalInstance.hide();

            // 2. Reset form
            form.reset();
            const redirectInput = document.getElementById('addRedirectUrl');
            if (redirectInput) redirectInput.value = 'https://google.com';

            // 3. Remove "No domains added yet" row if present
            const noRow = document.getElementById('noDomainsRow');
            if (noRow) noRow.remove();

            // 4. Smoothly prepend new row to table
            const tbody = document.getElementById('domainsTableBody');
            if (tbody) {
                const newRowHtml = createDomainRowHtml(data.domain);
                tbody.insertAdjacentHTML('afterbegin', newRowHtml);
            }

            // 5. Instantly update stat counters
            const isAct = parseInt(data.domain.status) === 1 ? 1 : 0;
            updateStatCounters(1, isAct);

            // 6. Show clean toast notification (NO page reload)
            if (window.Swal) {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: 'Domain added successfully!',
                    showConfirmButton: false,
                    timer: 2000,
                    background: '#141c2c',
                    color: '#fff',
                    backdrop: false
                });
            }
        } else {
            alert(data.message || 'Error adding domain');
        }
    } catch (err) {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = originalText;
        }
        alert('Network error: ' + err.message);
    }
}

// -------------------------------------------------------------
// 3. Delegated Edit Domain Modal Trigger
// -------------------------------------------------------------
document.addEventListener('click', function(e) {
    const btn = e.target.closest('.edit-domain-btn');
    if (!btn) return;

    const id = btn.getAttribute('data-id');
    const sw = document.querySelector(`.toggle-status-btn[data-id="${id}"]`);
    const currentStatus = sw ? (sw.checked ? '1' : '0') : btn.getAttribute('data-status');

    document.getElementById('editDomainId').value = id;
    document.getElementById('editDomainNameDisplay').value = btn.getAttribute('data-domain');
    document.getElementById('editRedirectUrl').value = btn.getAttribute('data-redirect');
    document.getElementById('editStatus').value = currentStatus;
    document.getElementById('editNote').value = btn.getAttribute('data-note') || '';

    const editModalEl = document.getElementById('editDomainModal');
    const editModalInstance = bootstrap.Modal.getInstance(editModalEl) || new bootstrap.Modal(editModalEl);
    editModalInstance.show();
});

// -------------------------------------------------------------
// 4. Submit Edit Domain (Live in-place update, no reload)
// -------------------------------------------------------------
async function handleEditDomain(e) {
    if (e && e.preventDefault) e.preventDefault();
    const form = document.getElementById('editDomainForm');
    if (!form) return;
    const fd = new FormData(form);
    const btn = document.getElementById('btnEditDomainSubmit');
    const originalText = btn ? btn.innerHTML : 'Update Domain';
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Saving...';
    }

    const id = fd.get('id');
    const sw = document.querySelector(`.toggle-status-btn[data-id="${id}"]`);
    const oldStatus = sw ? (sw.checked ? 1 : 0) : null;

    try {
        const res = await fetch('domains', { method: 'POST', body: fd });
        const data = await res.json();
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = originalText;
        }

        if (data.status === 'success') {
            const domainName = data.domain_name || fd.get('domain_name');
            const redirectUrl = fd.get('redirect_url');
            const newStatus = parseInt(fd.get('status')) || 0;
            const note = fd.get('note') || '';

            // Update table row in-place without page reload
            const domainLinkEl = document.querySelector(`.domain-name-link-${id}`);
            if (domainLinkEl) domainLinkEl.href = `https://${domainName}`;

            const domainTextEl = document.querySelector(`.domain-name-text-${id}`);
            if (domainTextEl) domainTextEl.textContent = domainName;

            const redirectEl = document.querySelector(`.redirect-url-${id}`);
            if (redirectEl) redirectEl.textContent = redirectUrl;

            const noteEl = document.querySelector(`.note-${id}`);
            if (noteEl) noteEl.textContent = note || '-';

            if (sw) sw.checked = (newStatus === 1);

            const badge = document.querySelector(`.status-badge-${id}`);
            if (badge) {
                if (newStatus === 1) {
                    badge.textContent = 'ACTIVE';
                    badge.style = 'background: rgba(16, 185, 129, 0.15); color: #10b981; border: 1px solid rgba(16,185,129,0.3);';
                } else {
                    badge.textContent = 'DISABLED';
                    badge.style = 'background: rgba(239, 68, 68, 0.15); color: #ef4444; border: 1px solid rgba(239,68,68,0.3);';
                }
            }

            const editBtn = document.querySelector(`.edit-domain-btn[data-id="${id}"]`);
            if (editBtn) {
                editBtn.setAttribute('data-domain', domainName);
                editBtn.setAttribute('data-redirect', redirectUrl);
                editBtn.setAttribute('data-status', String(newStatus));
                editBtn.setAttribute('data-note', note);
            }

            // If status changed in edit modal, immediately sync active domain counter
            if (oldStatus !== null && oldStatus !== newStatus) {
                updateStatCounters(0, newStatus === 1 ? 1 : -1);
            }

            // Close modal smoothly
            const editModalEl = document.getElementById('editDomainModal');
            const editModalInstance = bootstrap.Modal.getInstance(editModalEl) || new bootstrap.Modal(editModalEl);
            editModalInstance.hide();

            // Toast feedback
            if (window.Swal) {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'success',
                    title: 'Domain updated successfully!',
                    showConfirmButton: false,
                    timer: 2000,
                    background: '#141c2c',
                    color: '#fff',
                    backdrop: false
                });
            }
        } else {
            alert(data.message || 'Error updating domain');
        }
    } catch (err) {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = originalText;
        }
        alert('Network error: ' + err.message);
    }
}

// -------------------------------------------------------------
// 5. Delegated Delete Domain (Mandatory 6-digit Google Authenticator code)
// -------------------------------------------------------------
document.addEventListener('click', async function(e) {
    const btn = e.target.closest('.delete-domain-btn');
    if (!btn) return;

    const id = btn.getAttribute('data-id');
    const domainName = btn.getAttribute('data-domain');

    const sw = document.querySelector(`.toggle-status-btn[data-id="${id}"]`);
    const wasActive = sw ? sw.checked : false;

    if (!window.Swal) {
        const code = prompt(`Enter your 6-digit Google Authenticator code to delete ${domainName}:`);
        if (!code || !/^\d{6}$/.test(code.trim())) {
            alert('A valid 6-digit Google Authenticator code is mandatory');
            return;
        }
        try {
            const fd = new FormData();
            fd.append('action', 'delete_domain');
            fd.append('id', id);
            fd.append('code', code.trim());
            const res = await fetch('domains', { method: 'POST', body: fd });
            const data = await res.json();
            if (data.status === 'success') {
                document.getElementById(`row-domain-${id}`)?.remove();
                updateStatCounters(-1, wasActive ? -1 : 0);
            } else {
                alert(data.message || 'Delete failed');
            }
        } catch (err) {
            alert('Network error: ' + err.message);
        }
        return;
    }

    const { value: code, isConfirmed } = await Swal.fire({
        title: 'Delete Domain?',
        html: `
            <div class="text-center">
                <p class="text-muted mb-3" style="font-size: 0.95rem;">
                    Are you sure you want to remove <b class="text-white">${escapeHtml(domainName)}</b> from management?
                </p>
                <p class="text-muted mb-2" style="font-size: 0.92rem;">
                    Enter your 6-digit <b>Google Authenticator</b> code to confirm deletion:
                </p>
            </div>
        `,
        icon: 'warning',
        input: 'text',
        inputAttributes: {
            maxlength: '6',
            inputmode: 'numeric',
            pattern: '\\d{6}',
            autocomplete: 'one-time-code',
            placeholder: '● ● ● ● ● ●',
            style: 'text-align: center; letter-spacing: 0.4rem; font-size: 1.4rem; font-weight: 700;'
        },
        showCancelButton: true,
        showCloseButton: true,
        confirmButtonText: 'Yes, Delete',
        confirmButtonColor: '#ef4444',
        cancelButtonText: 'Cancel',
        focusConfirm: false,
        didOpen: () => {
            const input = Swal.getInput();
            if (input) {
                input.value = '';
                input.addEventListener('input', function() {
                    this.value = this.value.replace(/[^0-9]/g, '').slice(0, 6);
                });
                input.focus();
            }
        },
        showLoaderOnConfirm: true,
        preConfirm: async (codeVal) => {
            const clean = (codeVal || '').trim();
            if (!clean) {
                Swal.showValidationMessage('Google Authenticator code is mandatory');
                return false;
            }
            if (!/^\d{6}$/.test(clean)) {
                Swal.showValidationMessage('Enter a valid 6-digit code');
                return false;
            }

            try {
                const fd = new FormData();
                fd.append('action', 'delete_domain');
                fd.append('id', id);
                fd.append('code', clean);

                const res = await fetch('domains', { method: 'POST', body: fd });
                const data = await res.json();

                if (data.status !== 'success') {
                    Swal.showValidationMessage(data.message || 'Invalid Google Authenticator code');
                    return false;
                }
                return data;
            } catch (err) {
                Swal.showValidationMessage('Network error: ' + err.message);
                return false;
            }
        }
    });

    if (isConfirmed && code) {
        // Smoothly remove row from table without reload
        const row = document.getElementById(`row-domain-${id}`);
        if (row) row.remove();

        // Update stat counters immediately
        updateStatCounters(-1, wasActive ? -1 : 0);

        // If no domain rows left, display empty state
        const tbody = document.getElementById('domainsTableBody');
        if (tbody && tbody.querySelectorAll('tr[id^="row-domain-"]').length === 0) {
            tbody.innerHTML = `
                <tr id="noDomainsRow">
                    <td colspan="7" class="text-center py-5 text-muted">
                        <i class="ti ti-world-off fs-1 d-block mb-2 opacity-50"></i>
                        No domains added yet. Click <strong>Add New Domain</strong> or visit any connected domain to auto-register!
                    </td>
                </tr>
            `;
        }

        Swal.fire({
            toast: true,
            position: 'top-end',
            icon: 'success',
            title: 'Domain deleted successfully',
            timer: 2000,
            showConfirmButton: false,
            background: '#141c2c',
            color: '#fff',
            backdrop: false
        });
    }
});

// -------------------------------------------------------------
// 6. Live Sync Background Poller (5s interval, no page reload)
// -------------------------------------------------------------
let isSyncing = false;
async function syncLiveStats() {
    if (isSyncing) return;
    isSyncing = true;
    try {
        const res = await fetch('domains?action=get_live_stats');
        if (!res.ok) return;
        const data = await res.json();
        if (data && data.status === 'success') {
            // Update Top 4 Stat Cards
            const totalDomEl = document.getElementById('statTotalDomains');
            const activeDomEl = document.getElementById('statActiveDomains');
            const totalViewsEl = document.getElementById('statTotalViews');
            const totalDownEl = document.getElementById('statTotalDownloads');

            if (totalDomEl && data.totalDomains !== undefined) {
                totalDomEl.textContent = Number(data.totalDomains).toLocaleString();
            }
            if (activeDomEl && data.activeDomains !== undefined) {
                activeDomEl.textContent = Number(data.activeDomains).toLocaleString();
            }
            if (totalViewsEl && data.totalViews !== undefined) {
                totalViewsEl.textContent = Number(data.totalViews).toLocaleString();
            }
            if (totalDownEl && data.totalDownloads !== undefined) {
                totalDownEl.textContent = Number(data.totalDownloads).toLocaleString();
            }

            // Update Views & Downloads for individual domain rows
            if (Array.isArray(data.items)) {
                data.items.forEach(item => {
                    const viewsEl = document.querySelector(`.views-count-${item.id}`);
                    if (viewsEl) {
                        viewsEl.innerHTML = `<i class="ti ti-eye me-1"></i>${Number(item.views || 0).toLocaleString()}`;
                    }

                    const downEl = document.querySelector(`.downloads-count-${item.id}`);
                    if (downEl) {
                        downEl.innerHTML = `<i class="ti ti-download me-1"></i>${Number(item.downloads || 0).toLocaleString()}`;
                    }
                });
            }
        }
    } catch (e) {
        // Silently ignore background poll errors
    } finally {
        isSyncing = false;
    }
}

// Start live sync interval every 5 seconds
setInterval(syncLiveStats, 5000);
