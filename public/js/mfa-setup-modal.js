(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        const api = factory();
        root.MyBatchoyMfaModal = api;
        if (typeof document !== 'undefined') {
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', function () {
                    api.mountFromDom();
                });
            } else {
                api.mountFromDom();
            }
        }
    }
}(typeof globalThis !== 'undefined' ? globalThis : this, function () {
    'use strict';

    /**
     * Render a crisp single-path SVG QR code into targetEl using qrcode-generator.
     */
    function renderQrSvg(targetEl, otpauthUri, qrFactory, doc) {
        if (!targetEl || !doc) {
            return false;
        }
        while (targetEl.firstChild) {
            targetEl.removeChild(targetEl.firstChild);
        }
        if (!otpauthUri || typeof qrFactory !== 'function') {
            const fallback = doc.createElement('div');
            fallback.className = 'text-danger small p-2 text-center';
            fallback.textContent = 'QR renderer unavailable. Use the manual setup key below.';
            targetEl.appendChild(fallback);
            return false;
        }

        const qr = qrFactory(0, 'M');
        qr.addData(otpauthUri);
        qr.make();

        const count = qr.getModuleCount();
        const margin = 4;
        const size = count + margin * 2;
        let pathData = '';
        for (let row = 0; row < count; row += 1) {
            for (let col = 0; col < count; col += 1) {
                if (qr.isDark(row, col)) {
                    pathData += 'M' + (col + margin) + ',' + (row + margin) + 'h1v1h-1z';
                }
            }
        }

        const svgNs = 'http://www.w3.org/2000/svg';
        const svg = doc.createElementNS(svgNs, 'svg');
        svg.setAttribute('viewBox', '0 0 ' + size + ' ' + size);
        svg.setAttribute('width', '200');
        svg.setAttribute('height', '200');
        svg.setAttribute('role', 'img');
        svg.setAttribute('aria-label', 'Authenticator QR Code');
        svg.style.display = 'block';
        svg.style.maxWidth = '100%';
        svg.style.height = 'auto';

        const bg = doc.createElementNS(svgNs, 'rect');
        bg.setAttribute('width', String(size));
        bg.setAttribute('height', String(size));
        bg.setAttribute('fill', '#ffffff');
        svg.appendChild(bg);

        const path = doc.createElementNS(svgNs, 'path');
        path.setAttribute('d', pathData);
        path.setAttribute('fill', '#111111');
        svg.appendChild(path);

        targetEl.appendChild(svg);
        return true;
    }

    /**
     * Format backup codes cleanly for clipboard export.
     */
    function formatBackupCodesText(codes, accountLabel) {
        const lines = [
            'MyBatchoy Backup Recovery Codes (Single-Use)',
            accountLabel ? 'Account: ' + accountLabel : null,
            'Store these codes securely. Each code works only once.',
            '',
        ].filter(function (item) {
            return item !== null;
        });

        return lines.concat(codes).join('\n');
    }

    /**
     * Write text to clipboard strictly requiring a verified success signal.
     */
    async function writeToClipboard(text, deps) {
        const nav = deps.navigator;
        const doc = deps.document;

        if (nav && nav.clipboard && typeof nav.clipboard.writeText === 'function') {
            try {
                await nav.clipboard.writeText(text);
                return { ok: true };
            } catch (err) {
                return {
                    ok: false,
                    error: 'Clipboard access failed or was denied by your browser. Try printing your backup codes instead.',
                };
            }
        }

        // Legacy fallback only when modern Clipboard API does not exist (e.g., plain HTTP localhost).
        if (doc && typeof doc.createElement === 'function' && typeof doc.execCommand === 'function' && doc.body) {
            const area = doc.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', 'readonly');
            area.style.position = 'fixed';
            area.style.left = '-9999px';
            area.style.top = '0';
            doc.body.appendChild(area);
            try {
                area.focus();
                area.select();
                const copied = doc.execCommand('copy');
                if (copied === true) {
                    return { ok: true };
                }
            } catch (err) {
                // Fall through to structured error below.
            } finally {
                if (area.parentNode) {
                    area.parentNode.removeChild(area);
                }
            }
        }

        return {
            ok: false,
            error: 'Clipboard access is unavailable in this browser. Use Print Backup Codes instead.',
        };
    }

    /**
     * Populate the dedicated print sheet and invoke browser print verification.
     */
    function openBackupPrintDialog(codes, accountLabel, sheetEl, win, doc) {
        if (!win || typeof win.print !== 'function') {
            return {
                ok: false,
                error: 'Print dialog could not be opened on this device. Use Copy Backup Codes instead.',
            };
        }

        if (sheetEl && doc) {
            while (sheetEl.firstChild) {
                sheetEl.removeChild(sheetEl.firstChild);
            }

            const title = doc.createElement('h2');
            title.textContent = 'MyBatchoy - MFA Backup Recovery Codes';
            sheetEl.appendChild(title);

            if (accountLabel) {
                const acct = doc.createElement('p');
                acct.textContent = 'Account: ' + accountLabel;
                sheetEl.appendChild(acct);
            }

            const warn = doc.createElement('p');
            warn.textContent = 'Each recovery code can only be used once. Store this sheet in a secure physical location.';
            sheetEl.appendChild(warn);

            const list = doc.createElement('ol');
            codes.forEach(function (code) {
                const li = doc.createElement('li');
                li.textContent = code;
                list.appendChild(li);
            });
            sheetEl.appendChild(list);
        }

        try {
            const printResult = win.print();
            if (printResult === false) {
                return {
                    ok: false,
                    error: 'Print dialog could not be opened. Check browser permissions or use Copy Backup Codes.',
                };
            }
            return { ok: true };
        } catch (err) {
            return {
                ok: false,
                error: 'Print dialog was blocked or failed to open. Use Copy Backup Codes instead.',
            };
        }
    }

    /**
     * Populate backup codes safely into a container element using textContent.
     */
    function renderBackupCodesGrid(containerEl, codes, doc) {
        if (!containerEl || !doc) {
            return;
        }
        while (containerEl.firstChild) {
            containerEl.removeChild(containerEl.firstChild);
        }

        codes.forEach(function (code) {
            const cell = doc.createElement('div');
            cell.className = 'mfa-backup-code-chip';
            cell.setAttribute('data-backup-code-item', 'true');
            cell.textContent = code;
            containerEl.appendChild(cell);
        });
    }

    /**
     * Extract user-friendly error message from Laravel JSON validation or error response.
     */
    async function readJsonResponse(response) {
        let payload = null;
        try {
            payload = await response.json();
        } catch (err) {
            payload = null;
        }
        if (response.ok) {
            return { ok: true, data: payload || {} };
        }

        let message = 'Request failed. Please try again.';
        if (payload && payload.errors && typeof payload.errors === 'object') {
            const firstKey = Object.keys(payload.errors)[0];
            if (firstKey && Array.isArray(payload.errors[firstKey]) && payload.errors[firstKey][0]) {
                message = String(payload.errors[firstKey][0]);
            }
        } else if (payload && payload.message) {
            message = String(payload.message);
        }

        return { ok: false, status: response.status, message: message, data: payload || {} };
    }

    /**
     * Controller factory supporting both real browser DOM and headless Node tests.
     */
    function createMfaSetupController(options) {
        const doc = options.document || (typeof document !== 'undefined' ? document : null);
        const win = options.window || (typeof window !== 'undefined' ? window : null);
        const nav = options.navigator || (typeof navigator !== 'undefined' ? navigator : null);
        const fetchFn = options.fetch || (typeof fetch === 'function' ? fetch.bind(win || globalThis) : null);
        const qrFactory = options.qrcode || (win && win.qrcode) || null;
        const modalEl = options.modalEl;

        if (!modalEl || !doc) {
            return null;
        }

        const endpoints = {
            start: options.startUrl || modalEl.getAttribute('data-start-url') || '/profile/mfa/start',
            verify: options.verifyUrl || modalEl.getAttribute('data-verify-url') || '/profile/mfa/verify',
            confirm: options.confirmUrl || modalEl.getAttribute('data-confirm-url') || '/profile/mfa/confirm',
            cancel: options.cancelUrl || modalEl.getAttribute('data-cancel-url') || '/profile/mfa/cancel',
        };

        const els = {
            closeBtn: modalEl.querySelector('[data-mfa-close-btn]'),
            cancelBtn: modalEl.querySelector('[data-mfa-cancel-btn]'),
            alertBox: modalEl.querySelector('[data-mfa-alert]'),
            stepBadges: modalEl.querySelectorAll('[data-mfa-step-indicator]'),
            stepPanels: modalEl.querySelectorAll('[data-mfa-step-panel]'),
            mandatoryNote: modalEl.querySelector('[data-mfa-mandatory-note]'),
            qrContainer: modalEl.querySelector('#mfa-qr-container'),
            manualKeyEl: modalEl.querySelector('#mfa-manual-key'),
            copyKeyBtn: modalEl.querySelector('#mfa-copy-key-btn'),
            keyCopyStatus: modalEl.querySelector('#mfa-key-copy-status'),
            toStep2Btn: modalEl.querySelector('#mfa-to-step2-btn'),
            backToStep1Btn: modalEl.querySelector('#mfa-back-step1-btn'),
            verifyForm: modalEl.querySelector('#mfa-verify-form'),
            verifyCodeInput: modalEl.querySelector('#mfa-verify-code'),
            verifySubmitBtn: modalEl.querySelector('#mfa-verify-submit-btn'),
            backupListEl: modalEl.querySelector('#mfa-backup-codes-list'),
            copyBackupBtn: modalEl.querySelector('#mfa-copy-backup-btn'),
            printBackupBtn: modalEl.querySelector('#mfa-print-backup-btn'),
            ackStatusEl: modalEl.querySelector('#mfa-ack-status'),
            continueBtn: modalEl.querySelector('#mfa-continue-btn'),
            discardConfirmBox: modalEl.querySelector('#mfa-discard-confirm'),
            discardConfirmYesBtn: modalEl.querySelector('#mfa-discard-confirm-yes'),
            discardConfirmNoBtn: modalEl.querySelector('#mfa-discard-confirm-no'),
            printSheetEl: doc.querySelector('#mfa-print-sheet'),
        };

        const state = {
            open: false,
            step: 1,
            mandatory: modalEl.getAttribute('data-mandatory') === 'true',
            enrollmentId: null,
            setupKey: '',
            otpauthUri: '',
            accountLabel: '',
            backupCodes: [],
            ackMethod: null,
            completed: false,
            busy: false,
        };

        const modalAdapter = options.modalAdapter || createBootstrapModalAdapter(modalEl, win);

        function getCsrfToken() {
            if (options.csrfToken) {
                return options.csrfToken;
            }
            const meta = doc.querySelector('meta[name="csrf-token"]');
            if (meta && meta.getAttribute('content')) {
                return meta.getAttribute('content');
            }
            return modalEl.getAttribute('data-csrf-token') || '';
        }

        function setAlert(message, tone) {
            if (!els.alertBox) {
                return;
            }
            if (!message) {
                els.alertBox.textContent = '';
                els.alertBox.className = 'alert d-none mb-3';
                return;
            }
            const cls = tone === 'success'
                ? 'alert alert-success mb-3'
                : (tone === 'warning' ? 'alert alert-warning mb-3' : 'alert alert-danger mb-3');
            els.alertBox.className = cls;
            els.alertBox.textContent = message;
        }

        function setAckStatus(message, tone) {
            if (!els.ackStatusEl) {
                return;
            }
            if (!message) {
                els.ackStatusEl.textContent = '';
                els.ackStatusEl.className = 'small d-none mb-2';
                return;
            }
            els.ackStatusEl.textContent = message;
            els.ackStatusEl.className = tone === 'success'
                ? 'small fw-semibold mb-2 text-success'
                : 'small fw-semibold mb-2 text-danger';
        }

        function updateUiState() {
            // Mandatory setup hides close and cancel actions completely.
            const hideDismiss = state.mandatory && !state.completed;
            if (els.closeBtn) {
                els.closeBtn.classList.toggle('d-none', hideDismiss);
            }
            if (els.cancelBtn) {
                els.cancelBtn.classList.toggle('d-none', hideDismiss);
            }
            if (els.mandatoryNote) {
                els.mandatoryNote.classList.toggle('d-none', !state.mandatory);
            }

            if (els.stepBadges) {
                Array.prototype.forEach.call(els.stepBadges, function (badge) {
                    const badgeStep = Number(badge.getAttribute('data-mfa-step-indicator'));
                    badge.classList.remove('is-active', 'is-complete');
                    if (badgeStep < state.step) {
                        badge.classList.add('is-complete');
                    } else if (badgeStep === state.step) {
                        badge.classList.add('is-active');
                    }
                });
            }

            if (els.stepPanels) {
                Array.prototype.forEach.call(els.stepPanels, function (panel) {
                    const panelStep = Number(panel.getAttribute('data-mfa-step-panel'));
                    panel.classList.toggle('d-none', panelStep !== state.step);
                });
            }

            // Continue remains disabled unless Copy or Print succeeded during Step 3.
            const acknowledged = state.step === 3 && (state.ackMethod === 'copied' || state.ackMethod === 'printed');
            if (els.continueBtn) {
                els.continueBtn.disabled = state.busy || !acknowledged;
                els.continueBtn.setAttribute('aria-disabled', state.busy || !acknowledged ? 'true' : 'false');
                els.continueBtn.textContent = state.busy && state.step === 3 ? 'Completing Setup...' : 'Continue';
            }

            if (els.verifySubmitBtn) {
                els.verifySubmitBtn.disabled = state.busy;
                els.verifySubmitBtn.textContent = state.busy && state.step === 2 ? 'Verifying Code...' : 'Verify Authenticator Code';
            }
        }

        function resetState() {
            state.step = 1;
            state.enrollmentId = null;
            state.setupKey = '';
            state.otpauthUri = '';
            state.accountLabel = '';
            state.backupCodes = [];
            state.ackMethod = null;
            state.completed = false;
            state.busy = false;
            setAlert(null);
            setAckStatus(null);
            if (els.keyCopyStatus) {
                els.keyCopyStatus.textContent = '';
            }
            if (els.manualKeyEl) {
                els.manualKeyEl.textContent = '';
            }
            if (els.qrContainer) {
                while (els.qrContainer.firstChild) {
                    els.qrContainer.removeChild(els.qrContainer.firstChild);
                }
            }
            if (els.backupListEl) {
                while (els.backupListEl.firstChild) {
                    els.backupListEl.removeChild(els.backupListEl.firstChild);
                }
            }
            if (els.verifyCodeInput) {
                els.verifyCodeInput.value = '';
            }
            if (els.discardConfirmBox) {
                els.discardConfirmBox.classList.add('d-none');
            }
            updateUiState();
        }

        async function apiPost(url, body) {
            if (!fetchFn) {
                throw new Error('Network client unavailable.');
            }
            const response = await fetchFn(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(body || {}),
            });
            return readJsonResponse(response);
        }

        async function open() {
            resetState();
            state.open = true;
            state.busy = true;
            updateUiState();
            modalAdapter.show();

            try {
                const res = await apiPost(endpoints.start, {});
                state.busy = false;
                if (!res.ok) {
                    setAlert(res.message, 'danger');
                    updateUiState();
                    return false;
                }

                state.enrollmentId = res.data.enrollment_id || null;
                state.setupKey = res.data.setup_key || '';
                state.otpauthUri = res.data.otpauth_uri || '';
                state.accountLabel = res.data.account || '';
                if (typeof res.data.mandatory === 'boolean') {
                    state.mandatory = state.mandatory || res.data.mandatory;
                }

                if (els.manualKeyEl) {
                    els.manualKeyEl.textContent = state.setupKey;
                }
                renderQrSvg(els.qrContainer, state.otpauthUri, qrFactory, doc);
                updateUiState();
                return true;
            } catch (err) {
                state.busy = false;
                setAlert('Unable to start MFA enrollment. Please check your connection and try again.', 'danger');
                updateUiState();
                return false;
            }
        }

        async function copyManualKey() {
            if (!state.setupKey) {
                return false;
            }
            const result = await writeToClipboard(state.setupKey, { navigator: nav, document: doc });
            if (els.keyCopyStatus) {
                els.keyCopyStatus.textContent = result.ok
                    ? 'Setup key copied to clipboard.'
                    : result.error;
                els.keyCopyStatus.className = result.ok ? 'small text-success mt-2' : 'small text-danger mt-2';
            }
            return result.ok;
        }

        function goToStep(stepNumber) {
            if (stepNumber === 3 && (!Array.isArray(state.backupCodes) || state.backupCodes.length === 0)) {
                return;
            }
            setAlert(null);
            state.step = stepNumber;
            updateUiState();
            if (stepNumber === 2 && els.verifyCodeInput && typeof els.verifyCodeInput.focus === 'function') {
                els.verifyCodeInput.focus();
            }
        }

        async function submitVerifyCode(rawCode) {
            if (state.busy || !state.enrollmentId) {
                return false;
            }
            const code = String(rawCode !== undefined ? rawCode : (els.verifyCodeInput ? els.verifyCodeInput.value : '')).trim();
            if (!/^\d{6}$/.test(code)) {
                setAlert('Enter the 6-digit numeric code from your authenticator app.', 'danger');
                return false;
            }

            state.busy = true;
            setAlert(null);
            updateUiState();

            try {
                const res = await apiPost(endpoints.verify, {
                    enrollment_id: state.enrollmentId,
                    code: code,
                });
                state.busy = false;

                if (!res.ok) {
                    setAlert(res.message, 'danger');
                    updateUiState();
                    return false;
                }

                state.backupCodes = Array.isArray(res.data.backup_codes) ? res.data.backup_codes.slice() : [];
                state.ackMethod = null;
                renderBackupCodesGrid(els.backupListEl, state.backupCodes, doc);
                setAckStatus(null);
                state.step = 3;
                updateUiState();
                return true;
            } catch (err) {
                state.busy = false;
                setAlert('Verification request failed. Please try again.', 'danger');
                updateUiState();
                return false;
            }
        }

        async function copyBackupCodes() {
            if (state.step !== 3 || state.backupCodes.length === 0) {
                return false;
            }
            const text = formatBackupCodesText(state.backupCodes, state.accountLabel);
            const result = await writeToClipboard(text, { navigator: nav, document: doc });
            if (!result.ok) {
                // Failed clipboard operation must never enable Continue.
                setAckStatus(result.error, 'danger');
                updateUiState();
                return false;
            }

            state.ackMethod = 'copied';
            setAckStatus('Backup recovery codes copied to clipboard. You can now click Continue.', 'success');
            updateUiState();
            return true;
        }

        function printBackupCodes() {
            if (state.step !== 3 || state.backupCodes.length === 0) {
                return false;
            }
            const result = openBackupPrintDialog(
                state.backupCodes,
                state.accountLabel,
                els.printSheetEl,
                win,
                doc
            );
            if (!result.ok) {
                // Failed or blocked print must never enable Continue.
                setAckStatus(result.error, 'danger');
                updateUiState();
                return false;
            }

            state.ackMethod = 'printed';
            setAckStatus('Print dialog opened for your backup recovery codes. After printing, click Continue.', 'success');
            updateUiState();
            return true;
        }

        async function submitConfirm() {
            if (state.busy || state.step !== 3) {
                return false;
            }
            if (state.ackMethod !== 'copied' && state.ackMethod !== 'printed') {
                setAckStatus('Copy or print your backup recovery codes first before continuing.', 'danger');
                updateUiState();
                return false;
            }

            state.busy = true;
            setAlert(null);
            updateUiState();

            try {
                const res = await apiPost(endpoints.confirm, {
                    enrollment_id: state.enrollmentId,
                    acknowledged: true,
                    acknowledgment_method: state.ackMethod,
                });
                state.busy = false;

                if (!res.ok) {
                    // Keep the modal open so the user can retry confirmation safely.
                    setAlert(res.message || 'Could not confirm MFA setup. Please retry Continue.', 'danger');
                    updateUiState();
                    return false;
                }

                state.completed = true;
                state.open = false;
                updateUiState();
                modalAdapter.hide();

                if (typeof options.onComplete === 'function') {
                    options.onComplete(res.data);
                } else if (win && win.location && typeof win.location.reload === 'function') {
                    win.location.reload();
                }
                return true;
            } catch (err) {
                state.busy = false;
                // Keep modal open on network failure so Continue can be retried.
                setAlert('Network error while confirming MFA setup. Your modal stayed open so you can click Continue to retry.', 'danger');
                updateUiState();
                return false;
            }
        }

        async function requestCancel(force) {
            if (state.mandatory && !state.completed) {
                setAlert('Multi-factor authentication setup is mandatory for your account and cannot be skipped.', 'warning');
                return false;
            }

            if (state.step === 3 && !state.completed && !force && els.discardConfirmBox) {
                els.discardConfirmBox.classList.remove('d-none');
                return false;
            }

            if (state.enrollmentId && !state.completed) {
                try {
                    await apiPost(endpoints.cancel, { enrollment_id: state.enrollmentId });
                } catch (err) {
                    // Closing still discards unconfirmed client state locally.
                }
            }

            state.open = false;
            resetState();
            modalAdapter.hide();
            return true;
        }

        if (els.copyKeyBtn) {
            els.copyKeyBtn.addEventListener('click', function () {
                copyManualKey();
            });
        }
        if (els.toStep2Btn) {
            els.toStep2Btn.addEventListener('click', function () {
                goToStep(2);
            });
        }
        if (els.backToStep1Btn) {
            els.backToStep1Btn.addEventListener('click', function () {
                goToStep(1);
            });
        }
        if (els.verifyForm) {
            els.verifyForm.addEventListener('submit', function (event) {
                if (event && typeof event.preventDefault === 'function') {
                    event.preventDefault();
                }
                submitVerifyCode();
            });
        }
        if (els.copyBackupBtn) {
            els.copyBackupBtn.addEventListener('click', function () {
                copyBackupCodes();
            });
        }
        if (els.printBackupBtn) {
            els.printBackupBtn.addEventListener('click', function () {
                printBackupCodes();
            });
        }
        if (els.continueBtn) {
            els.continueBtn.addEventListener('click', function () {
                submitConfirm();
            });
        }
        if (els.closeBtn) {
            els.closeBtn.addEventListener('click', function () {
                requestCancel(false);
            });
        }
        if (els.cancelBtn) {
            els.cancelBtn.addEventListener('click', function () {
                requestCancel(false);
            });
        }
        if (els.discardConfirmYesBtn) {
            els.discardConfirmYesBtn.addEventListener('click', function () {
                requestCancel(true);
            });
        }
        if (els.discardConfirmNoBtn && els.discardConfirmBox) {
            els.discardConfirmNoBtn.addEventListener('click', function () {
                els.discardConfirmBox.classList.add('d-none');
            });
        }

        updateUiState();

        return {
            getState: function () {
                return Object.assign({}, state, { backupCodes: state.backupCodes.slice() });
            },
            open: open,
            goToStep: goToStep,
            copyManualKey: copyManualKey,
            submitVerifyCode: submitVerifyCode,
            copyBackupCodes: copyBackupCodes,
            printBackupCodes: printBackupCodes,
            submitConfirm: submitConfirm,
            requestCancel: requestCancel,
        };
    }

    /**
     * Controller for regenerating single-use backup codes with mandatory confirmation & gated Continue.
     */
    function createRegenerateCodesController(options) {
        const doc = options.document || (typeof document !== 'undefined' ? document : null);
        const win = options.window || (typeof window !== 'undefined' ? window : null);
        const nav = options.navigator || (typeof navigator !== 'undefined' ? navigator : null);
        const fetchFn = options.fetch || (typeof fetch === 'function' ? fetch.bind(win || globalThis) : null);
        const modalEl = options.modalEl;

        if (!modalEl || !doc) {
            return null;
        }

        const regenerateUrl = options.regenerateUrl
            || modalEl.getAttribute('data-regenerate-url')
            || '/profile/mfa/backup-codes/regenerate';

        const els = {
            alertBox: modalEl.querySelector('[data-regen-alert]'),
            formPanel: modalEl.querySelector('[data-regen-form-panel]'),
            resultPanel: modalEl.querySelector('[data-regen-result-panel]'),
            form: modalEl.querySelector('#mfa-regenerate-form'),
            passwordInput: modalEl.querySelector('#mfa-regen-password'),
            codeInput: modalEl.querySelector('#mfa-regen-code'),
            confirmCheckbox: modalEl.querySelector('#mfa-regen-confirm-checkbox'),
            submitBtn: modalEl.querySelector('#mfa-regen-submit-btn'),
            codesGrid: modalEl.querySelector('#mfa-regen-codes-list'),
            copyBtn: modalEl.querySelector('#mfa-regen-copy-btn'),
            printBtn: modalEl.querySelector('#mfa-regen-print-btn'),
            ackStatusEl: modalEl.querySelector('#mfa-regen-ack-status'),
            doneBtn: modalEl.querySelector('#mfa-regen-done-btn'),
            closeBtn: modalEl.querySelector('[data-regen-close-btn]'),
            printSheetEl: doc.querySelector('#mfa-print-sheet'),
        };

        const modalAdapter = options.modalAdapter || createBootstrapModalAdapter(modalEl, win);

        const state = {
            generated: false,
            backupCodes: [],
            ackMethod: null,
            busy: false,
        };

        function getCsrfToken() {
            const meta = doc.querySelector('meta[name="csrf-token"]');
            return (meta && meta.getAttribute('content')) || modalEl.getAttribute('data-csrf-token') || '';
        }

        function setAlert(message) {
            if (!els.alertBox) {
                return;
            }
            if (!message) {
                els.alertBox.textContent = '';
                els.alertBox.className = 'alert d-none mb-3';
                return;
            }
            els.alertBox.textContent = message;
            els.alertBox.className = 'alert alert-danger mb-3';
        }

        function syncUi() {
            if (els.formPanel) {
                els.formPanel.classList.toggle('d-none', state.generated);
            }
            if (els.resultPanel) {
                els.resultPanel.classList.toggle('d-none', !state.generated);
            }
            if (els.closeBtn) {
                // Once new codes are shown, force the user to copy/print and click Continue.
                els.closeBtn.classList.toggle('d-none', state.generated);
            }
            if (els.doneBtn) {
                const canClose = state.ackMethod === 'copied' || state.ackMethod === 'printed';
                els.doneBtn.disabled = !canClose;
                els.doneBtn.setAttribute('aria-disabled', canClose ? 'false' : 'true');
            }
            if (els.submitBtn) {
                els.submitBtn.disabled = state.busy;
                els.submitBtn.textContent = state.busy ? 'Generating Codes...' : 'Regenerate Backup Codes';
            }
        }

        function reset() {
            state.generated = false;
            state.backupCodes = [];
            state.ackMethod = null;
            state.busy = false;
            setAlert(null);
            if (els.ackStatusEl) {
                els.ackStatusEl.textContent = '';
                els.ackStatusEl.className = 'small d-none mb-2';
            }
            if (els.passwordInput) {
                els.passwordInput.value = '';
            }
            if (els.codeInput) {
                els.codeInput.value = '';
            }
            if (els.confirmCheckbox) {
                els.confirmCheckbox.checked = false;
            }
            syncUi();
        }

        if (els.form) {
            els.form.addEventListener('submit', async function (event) {
                event.preventDefault();
                if (state.busy) {
                    return;
                }
                if (!els.confirmCheckbox || !els.confirmCheckbox.checked) {
                    setAlert('Confirm that existing unused backup codes will be permanently invalidated.');
                    return;
                }

                state.busy = true;
                setAlert(null);
                syncUi();

                try {
                    const response = await fetchFn(regenerateUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': getCsrfToken(),
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: JSON.stringify({
                            current_password: els.passwordInput ? els.passwordInput.value : '',
                            mfa_code: els.codeInput ? els.codeInput.value.trim() : '',
                            confirm_invalidate: els.confirmCheckbox.checked,
                        }),
                    });

                    const res = await readJsonResponse(response);
                    state.busy = false;
                    if (!res.ok) {
                        setAlert(res.message);
                        syncUi();
                        return;
                    }

                    state.backupCodes = Array.isArray(res.data.backup_codes) ? res.data.backup_codes : [];
                    state.generated = true;
                    state.ackMethod = null;
                    renderBackupCodesGrid(els.codesGrid, state.backupCodes, doc);
                    syncUi();
                } catch (err) {
                    state.busy = false;
                    setAlert('Unable to regenerate backup codes right now. Please try again.');
                    syncUi();
                }
            });
        }

        if (els.copyBtn) {
            els.copyBtn.addEventListener('click', async function () {
                const text = formatBackupCodesText(state.backupCodes, modalEl.getAttribute('data-account') || '');
                const result = await writeToClipboard(text, { navigator: nav, document: doc });
                if (els.ackStatusEl) {
                    els.ackStatusEl.textContent = result.ok
                        ? 'New backup codes copied to clipboard. Click Continue to close.'
                        : result.error;
                    els.ackStatusEl.className = result.ok ? 'small fw-semibold mb-2 text-success' : 'small fw-semibold mb-2 text-danger';
                }
                if (result.ok) {
                    state.ackMethod = 'copied';
                    syncUi();
                }
            });
        }

        if (els.printBtn) {
            els.printBtn.addEventListener('click', function () {
                const result = openBackupPrintDialog(
                    state.backupCodes,
                    modalEl.getAttribute('data-account') || '',
                    els.printSheetEl,
                    win,
                    doc
                );
                if (els.ackStatusEl) {
                    els.ackStatusEl.textContent = result.ok
                        ? 'Print dialog opened for your new backup codes. Click Continue when finished.'
                        : result.error;
                    els.ackStatusEl.className = result.ok ? 'small fw-semibold mb-2 text-success' : 'small fw-semibold mb-2 text-danger';
                }
                if (result.ok) {
                    state.ackMethod = 'printed';
                    syncUi();
                }
            });
        }

        if (els.doneBtn) {
            els.doneBtn.addEventListener('click', function () {
                if (state.ackMethod !== 'copied' && state.ackMethod !== 'printed') {
                    return;
                }
                modalAdapter.hide();
                if (win && win.location && typeof win.location.reload === 'function') {
                    win.location.reload();
                }
            });
        }

        if (els.closeBtn) {
            els.closeBtn.addEventListener('click', function () {
                if (!state.generated) {
                    reset();
                    modalAdapter.hide();
                }
            });
        }

        return {
            open: function () {
                reset();
                modalAdapter.show();
            },
        };
    }

    function createBootstrapModalAdapter(modalEl, win) {
        function getInstance() {
            if (win && win.bootstrap && win.bootstrap.Modal) {
                return win.bootstrap.Modal.getOrCreateInstance(modalEl, {
                    backdrop: 'static',
                    keyboard: false,
                });
            }
            return null;
        }

        return {
            show: function () {
                const inst = getInstance();
                if (inst) {
                    inst.show();
                } else {
                    modalEl.classList.add('show');
                    modalEl.style.display = 'block';
                }
            },
            hide: function () {
                const inst = getInstance();
                if (inst) {
                    inst.hide();
                } else {
                    modalEl.classList.remove('show');
                    modalEl.style.display = 'none';
                }
            },
        };
    }

    /**
     * Auto-wire MFA setup modal and backup code regeneration triggers in browser DOM.
     */
    function mountFromDom() {
        if (typeof document === 'undefined') {
            return;
        }

        const setupModalEl = document.querySelector('#mfaSetupModal');
        if (setupModalEl) {
            const controller = createMfaSetupController({ modalEl: setupModalEl });
            document.querySelectorAll('[data-mfa-setup-trigger]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    controller.open();
                });
            });

            if (setupModalEl.getAttribute('data-auto-open') === 'true') {
                controller.open();
            }
        }

        const regenModalEl = document.querySelector('#mfaRegenerateModal');
        if (regenModalEl) {
            const regenController = createRegenerateCodesController({ modalEl: regenModalEl });
            document.querySelectorAll('[data-mfa-regenerate-trigger]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    regenController.open();
                });
            });
        }
    }

    return {
        createMfaSetupController: createMfaSetupController,
        createRegenerateCodesController: createRegenerateCodesController,
        renderQrSvg: renderQrSvg,
        writeToClipboard: writeToClipboard,
        openBackupPrintDialog: openBackupPrintDialog,
        formatBackupCodesText: formatBackupCodesText,
        mountFromDom: mountFromDom,
    };
}));
