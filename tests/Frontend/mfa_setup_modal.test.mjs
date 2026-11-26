import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const modalSource = fs.readFileSync(path.resolve(__dirname, '../../public/js/mfa-setup-modal.js'), 'utf8');
const qrSource = fs.readFileSync(path.resolve(__dirname, '../../public/vendor/qrcode/qrcode.min.js'), 'utf8');

function loadScriptsInContext() {
    const context = {
        module: undefined,
        exports: undefined,
        console,
        setTimeout,
        clearTimeout,
    };
    context.globalThis = context;
    context.window = context;
    context.self = context;
    vm.createContext(context);
    vm.runInContext(qrSource, context);
    vm.runInContext(modalSource, context);
    return {
        MfaModal: context.MyBatchoyMfaModal,
        qrLib: context.qrcode,
    };
}

const { MfaModal, qrLib } = loadScriptsInContext();

/**
 * Minimal lightweight DOM element mock supporting classList, attributes, children, and listeners.
 */
class FakeElement {
    constructor(tagName, id = null, attrs = {}) {
        this.tagName = tagName.toUpperCase();
        this.id = id;
        this.attributes = {};
        if (id) {
            this.attributes.id = id;
        }
        Object.entries(attrs).forEach(([k, v]) => {
            this.attributes[k] = String(v);
        });
        this.children = [];
        this.parentNode = null;
        this.listeners = {};
        this.style = {};
        this.value = '';
        this.checked = false;
        this.disabled = Boolean(attrs.disabled);
        this._text = '';
        this._classes = new Set(String(attrs.class || '').split(/\s+/).filter(Boolean));
        this.classList = {
            add: (...names) => names.forEach((n) => this._classes.add(n)),
            remove: (...names) => names.forEach((n) => this._classes.delete(n)),
            toggle: (name, force) => {
                if (force === undefined) {
                    if (this._classes.has(name)) {
                        this._classes.delete(name);
                    } else {
                        this._classes.add(name);
                    }
                    return;
                }
                if (force) {
                    this._classes.add(name);
                } else {
                    this._classes.delete(name);
                }
            },
            contains: (name) => this._classes.has(name),
        };
    }

    set className(val) {
        this._classes = new Set(String(val || '').split(/\s+/).filter(Boolean));
    }

    get className() {
        return Array.from(this._classes).join(' ');
    }

    set textContent(val) {
        this._text = String(val ?? '');
        this.children = [];
    }

    get textContent() {
        if (this.children.length === 0) {
            return this._text;
        }
        return this._text + this.children.map((c) => c.textContent).join('');
    }

    get firstChild() {
        return this.children[0] || null;
    }

    setAttribute(name, value) {
        this.attributes[name] = String(value);
        if (name === 'id') {
            this.id = String(value);
        }
        if (name === 'disabled') {
            this.disabled = true;
        }
    }

    getAttribute(name) {
        return Object.prototype.hasOwnProperty.call(this.attributes, name) ? this.attributes[name] : null;
    }

    appendChild(child) {
        child.parentNode = this;
        this.children.push(child);
        return child;
    }

    removeChild(child) {
        const idx = this.children.indexOf(child);
        if (idx !== -1) {
            this.children.splice(idx, 1);
            child.parentNode = null;
        }
        return child;
    }

    addEventListener(type, fn) {
        if (!this.listeners[type]) {
            this.listeners[type] = [];
        }
        this.listeners[type].push(fn);
    }

    async trigger(type, event = { preventDefault() {} }) {
        const list = this.listeners[type] || [];
        for (const fn of list) {
            await fn(event);
        }
    }

    focus() {}
    select() {}

    _matches(selector) {
        if (selector.startsWith('#')) {
            return this.id === selector.slice(1);
        }
        const attrMatch = selector.match(/^\[([^\]=]+)(?:="([^"]*)")?\]$/);
        if (attrMatch) {
            const [, attrName, attrVal] = attrMatch;
            if (!Object.prototype.hasOwnProperty.call(this.attributes, attrName)) {
                return false;
            }
            return attrVal === undefined ? true : this.attributes[attrName] === attrVal;
        }
        return false;
    }

    querySelector(selector) {
        return this.querySelectorAll(selector)[0] || null;
    }

    querySelectorAll(selector) {
        const found = [];
        for (const child of this.children) {
            if (child._matches(selector)) {
                found.push(child);
            }
            found.push(...child.querySelectorAll(selector));
        }
        return found;
    }
}

function buildModalHarness({ mandatory = false, fetchImpl, clipboardImpl, printImpl } = {}) {
    const doc = new FakeElement('html');
    const head = doc.appendChild(new FakeElement('head'));
    const csrfMeta = head.appendChild(new FakeElement('meta', null, { name: 'csrf-token', content: 'test-csrf-token' }));
    const body = doc.appendChild(new FakeElement('body'));
    doc.body = body;
    doc.createElement = (tag) => new FakeElement(tag);
    doc.createElementNS = (_ns, tag) => new FakeElement(tag);

    const modalEl = body.appendChild(new FakeElement('div', 'mfaSetupModal', {
        'data-mandatory': mandatory ? 'true' : 'false',
        'data-start-url': '/profile/mfa/start',
        'data-verify-url': '/profile/mfa/verify',
        'data-confirm-url': '/profile/mfa/confirm',
        'data-cancel-url': '/profile/mfa/cancel',
    }));

    const closeBtn = modalEl.appendChild(new FakeElement('button', null, { 'data-mfa-close-btn': '' }));
    const cancelBtn = modalEl.appendChild(new FakeElement('button', null, { 'data-mfa-cancel-btn': '' }));
    const alertBox = modalEl.appendChild(new FakeElement('div', null, { 'data-mfa-alert': '', class: 'alert d-none' }));
    const mandatoryNote = modalEl.appendChild(new FakeElement('div', null, { 'data-mfa-mandatory-note': '', class: 'd-none' }));

    const step1Badge = modalEl.appendChild(new FakeElement('div', null, { 'data-mfa-step-indicator': '1' }));
    const step2Badge = modalEl.appendChild(new FakeElement('div', null, { 'data-mfa-step-indicator': '2' }));
    const step3Badge = modalEl.appendChild(new FakeElement('div', null, { 'data-mfa-step-indicator': '3' }));

    const step1Panel = modalEl.appendChild(new FakeElement('div', null, { 'data-mfa-step-panel': '1' }));
    const qrContainer = step1Panel.appendChild(new FakeElement('div', 'mfa-qr-container'));
    const manualKeyEl = step1Panel.appendChild(new FakeElement('code', 'mfa-manual-key'));
    const copyKeyBtn = step1Panel.appendChild(new FakeElement('button', 'mfa-copy-key-btn'));
    const keyCopyStatus = step1Panel.appendChild(new FakeElement('div', 'mfa-key-copy-status'));
    const toStep2Btn = step1Panel.appendChild(new FakeElement('button', 'mfa-to-step2-btn'));

    const step2Panel = modalEl.appendChild(new FakeElement('div', null, { 'data-mfa-step-panel': '2', class: 'd-none' }));
    const verifyForm = step2Panel.appendChild(new FakeElement('form', 'mfa-verify-form'));
    const verifyCodeInput = verifyForm.appendChild(new FakeElement('input', 'mfa-verify-code'));
    const backStep1Btn = verifyForm.appendChild(new FakeElement('button', 'mfa-back-step1-btn'));
    const verifySubmitBtn = verifyForm.appendChild(new FakeElement('button', 'mfa-verify-submit-btn'));

    const step3Panel = modalEl.appendChild(new FakeElement('div', null, { 'data-mfa-step-panel': '3', class: 'd-none' }));
    const backupListEl = step3Panel.appendChild(new FakeElement('div', 'mfa-backup-codes-list'));
    const copyBackupBtn = step3Panel.appendChild(new FakeElement('button', 'mfa-copy-backup-btn'));
    const printBackupBtn = step3Panel.appendChild(new FakeElement('button', 'mfa-print-backup-btn'));
    const ackStatusEl = step3Panel.appendChild(new FakeElement('div', 'mfa-ack-status', { class: 'small d-none' }));
    const discardBox = step3Panel.appendChild(new FakeElement('div', 'mfa-discard-confirm', { class: 'd-none' }));
    const discardYesBtn = discardBox.appendChild(new FakeElement('button', 'mfa-discard-confirm-yes'));
    const discardNoBtn = discardBox.appendChild(new FakeElement('button', 'mfa-discard-confirm-no'));
    const continueBtn = step3Panel.appendChild(new FakeElement('button', 'mfa-continue-btn', { disabled: 'true' }));

    const printSheetEl = body.appendChild(new FakeElement('div', 'mfa-print-sheet'));

    let modalVisible = false;
    let completionPayload = null;

    const win = {
        print: printImpl,
        location: { reload: () => {} },
    };

    const controller = MfaModal.createMfaSetupController({
        document: doc,
        window: win,
        navigator: clipboardImpl ? { clipboard: clipboardImpl } : {},
        qrcode: qrLib,
        fetch: fetchImpl,
        modalEl,
        csrfToken: csrfMeta.getAttribute('content'),
        modalAdapter: {
            show() { modalVisible = true; },
            hide() { modalVisible = false; },
        },
        onComplete(payload) {
            completionPayload = payload;
        },
    });

    return {
        controller,
        doc,
        win,
        isModalVisible: () => modalVisible,
        getCompletionPayload: () => completionPayload,
        els: {
            closeBtn,
            cancelBtn,
            alertBox,
            mandatoryNote,
            step1Badge,
            step2Badge,
            step3Badge,
            step1Panel,
            step2Panel,
            step3Panel,
            qrContainer,
            manualKeyEl,
            copyKeyBtn,
            keyCopyStatus,
            toStep2Btn,
            verifyForm,
            verifyCodeInput,
            backStep1Btn,
            verifySubmitBtn,
            backupListEl,
            copyBackupBtn,
            printBackupBtn,
            ackStatusEl,
            discardBox,
            discardYesBtn,
            discardNoBtn,
            continueBtn,
            printSheetEl,
        },
    };
}

function defaultFetchMock({ confirmShouldFail = false, verifyShouldFail = false, mandatory = false } = {}) {
    const calls = [];
    const fetchFn = async (url, init) => {
        const body = init && init.body ? JSON.parse(init.body) : {};
        calls.push({ url, body });

        if (url.endsWith('/start')) {
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    enrollment_id: 'enr-123',
                    setup_key: 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP',
                    otpauth_uri: 'otpauth://totp/MyBatchoy:owner?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP&issuer=MyBatchoy',
                    account: 'owner',
                    mandatory,
                }),
            };
        }

        if (url.endsWith('/verify')) {
            if (verifyShouldFail) {
                return {
                    ok: false,
                    status: 422,
                    json: async () => ({
                        message: 'Invalid code',
                        errors: { code: ['Invalid or expired 6-digit authenticator code.'] },
                    }),
                };
            }
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    enrollment_id: 'enr-123',
                    backup_codes: ['AAAA-1111', 'BBBB-2222', 'CCCC-3333', 'DDDD-4444'],
                    mfa_enabled: false,
                }),
            };
        }

        if (url.endsWith('/confirm')) {
            if (confirmShouldFail) {
                return {
                    ok: false,
                    status: 500,
                    json: async () => ({ message: 'Temporary database lock failure.' }),
                };
            }
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    message: 'Multi-factor authentication is now enabled.',
                    mfa_enabled: true,
                    backup_codes_remaining: 4,
                }),
            };
        }

        return {
            ok: true,
            status: 200,
            json: async () => ({ message: 'Cancelled' }),
        };
    };

    return { fetchFn, calls };
}

test('Step 1 renders SVG QR code and manual key; copying setup key never enables Continue', async () => {
    const { fetchFn } = defaultFetchMock();
    let copiedTexts = [];
    const harness = buildModalHarness({
        fetchImpl: fetchFn,
        clipboardImpl: {
            async writeText(text) {
                copiedTexts.push(text);
            },
        },
        printImpl: () => true,
    });

    const started = await harness.controller.open();
    assert.equal(started, true);
    assert.equal(harness.isModalVisible(), true);
    assert.equal(harness.controller.getState().step, 1);
    assert.equal(harness.els.manualKeyEl.textContent, 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP');
    assert.equal(harness.els.qrContainer.children.length, 1);
    assert.equal(harness.els.qrContainer.children[0].tagName, 'SVG');

    await harness.controller.copyManualKey();
    assert.deepEqual(copiedTexts, ['JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP']);
    assert.equal(harness.controller.getState().ackMethod, null);
    assert.equal(harness.els.continueBtn.disabled, true);
});

test('Step 2 blocks malformed codes and stays on Step 2 when backend rejects code', async () => {
    const { fetchFn } = defaultFetchMock({ verifyShouldFail: true });
    const harness = buildModalHarness({
        fetchImpl: fetchFn,
        clipboardImpl: { async writeText() {} },
        printImpl: () => true,
    });

    await harness.controller.open();
    harness.controller.goToStep(2);
    assert.equal(harness.controller.getState().step, 2);

    const badFormatOk = await harness.controller.submitVerifyCode('abc');
    assert.equal(badFormatOk, false);
    assert.equal(harness.controller.getState().step, 2);
    assert.match(harness.els.alertBox.textContent, /6-digit/);

    const rejectedOk = await harness.controller.submitVerifyCode('999999');
    assert.equal(rejectedOk, false);
    assert.equal(harness.controller.getState().step, 2);
    assert.match(harness.els.alertBox.textContent, /Invalid or expired/);
});

test('Step 3 leaves Continue disabled initially and after failed copy or failed print', async () => {
    const { fetchFn, calls } = defaultFetchMock();
    const harness = buildModalHarness({
        fetchImpl: fetchFn,
        clipboardImpl: {
            async writeText() {
                throw new Error('NotAllowedError');
            },
        },
        printImpl: () => {
            throw new Error('Print blocked');
        },
    });

    await harness.controller.open();
    harness.controller.goToStep(2);
    const verified = await harness.controller.submitVerifyCode('123456');
    assert.equal(verified, true);
    assert.equal(harness.controller.getState().step, 3);
    assert.equal(harness.els.backupListEl.children.length, 4);

    // Passive viewing must keep Continue disabled
    assert.equal(harness.controller.getState().ackMethod, null);
    assert.equal(harness.els.continueBtn.disabled, true);

    // Clicking Continue directly does nothing
    const confirmEarly = await harness.controller.submitConfirm();
    assert.equal(confirmEarly, false);
    assert.equal(calls.some((c) => c.url.endsWith('/confirm')), false);

    // Failed clipboard copy must keep Continue disabled
    const copyRes = await harness.controller.copyBackupCodes();
    assert.equal(copyRes, false);
    assert.equal(harness.controller.getState().ackMethod, null);
    assert.equal(harness.els.continueBtn.disabled, true);
    assert.match(harness.els.ackStatusEl.textContent, /Clipboard access failed/i);

    // Failed print dialog must keep Continue disabled
    const printRes = harness.controller.printBackupCodes();
    assert.equal(printRes, false);
    assert.equal(harness.controller.getState().ackMethod, null);
    assert.equal(harness.els.continueBtn.disabled, true);
    assert.match(harness.els.ackStatusEl.textContent, /Print dialog/i);
});

test('Print returning false or missing window.print keeps Continue disabled', async () => {
    const { fetchFn } = defaultFetchMock();
    const harnessFalse = buildModalHarness({
        fetchImpl: fetchFn,
        printImpl: () => false,
    });
    await harnessFalse.controller.open();
    harnessFalse.controller.goToStep(2);
    await harnessFalse.controller.submitVerifyCode('123456');
    assert.equal(harnessFalse.controller.printBackupCodes(), false);
    assert.equal(harnessFalse.els.continueBtn.disabled, true);

    const harnessMissing = buildModalHarness({
        fetchImpl: fetchFn,
        printImpl: undefined,
    });
    await harnessMissing.controller.open();
    harnessMissing.controller.goToStep(2);
    await harnessMissing.controller.submitVerifyCode('123456');
    assert.equal(harnessMissing.controller.printBackupCodes(), false);
    assert.equal(harnessMissing.els.continueBtn.disabled, true);
});

test('Successful clipboard copy enables Continue and failed confirm keeps modal open for retry', async () => {
    let shouldFailConfirm = true;
    const { calls } = defaultFetchMock();
    const baseFetch = defaultFetchMock().fetchFn;

    const harness = buildModalHarness({
        fetchImpl: async (url, init) => {
            if (url.endsWith('/confirm')) {
                const body = JSON.parse(init.body);
                calls.push({ url, body });
                if (shouldFailConfirm) {
                    return {
                        ok: false,
                        status: 500,
                        json: async () => ({ message: 'Server error saving confirmation.' }),
                    };
                }
            }
            return baseFetch(url, init);
        },
        clipboardImpl: {
            async writeText(text) {
                assert.match(text, /AAAA-1111/);
            },
        },
        printImpl: () => true,
    });

    await harness.controller.open();
    harness.controller.goToStep(2);
    await harness.controller.submitVerifyCode('123456');

    const copied = await harness.controller.copyBackupCodes();
    assert.equal(copied, true);
    assert.equal(harness.controller.getState().ackMethod, 'copied');
    assert.equal(harness.els.continueBtn.disabled, false);

    // Confirm fails -> modal stays open and Continue stays enabled for retry
    const failedConfirm = await harness.controller.submitConfirm();
    assert.equal(failedConfirm, false);
    assert.equal(harness.isModalVisible(), true);
    assert.equal(harness.controller.getState().completed, false);
    assert.equal(harness.els.continueBtn.disabled, false);
    assert.match(harness.els.alertBox.textContent, /Server error saving confirmation/);

    // Retry succeeds -> modal closes and invokes completion callback
    shouldFailConfirm = false;
    const retriedConfirm = await harness.controller.submitConfirm();
    assert.equal(retriedConfirm, true);
    assert.equal(harness.isModalVisible(), false);
    assert.equal(harness.controller.getState().completed, true);
    assert.equal(harness.getCompletionPayload().mfa_enabled, true);
});

test('Successful print enables Continue and passes acknowledgment_method=printed to backend', async () => {
    const { fetchFn, calls } = defaultFetchMock();
    let printInvoked = false;
    const harness = buildModalHarness({
        fetchImpl: fetchFn,
        printImpl: () => {
            printInvoked = true;
        },
    });

    await harness.controller.open();
    harness.controller.goToStep(2);
    await harness.controller.submitVerifyCode('123456');

    const printed = harness.controller.printBackupCodes();
    assert.equal(printed, true);
    assert.equal(printInvoked, true);
    assert.equal(harness.controller.getState().ackMethod, 'printed');
    assert.equal(harness.els.continueBtn.disabled, false);
    assert.match(harness.els.printSheetEl.textContent, /DDDD-4444/);

    const confirmed = await harness.controller.submitConfirm();
    assert.equal(confirmed, true);
    const confirmCall = calls.find((c) => c.url.endsWith('/confirm'));
    assert.equal(confirmCall.body.acknowledged, true);
    assert.equal(confirmCall.body.acknowledgment_method, 'printed');
});

test('Optional modal requires discard confirmation on Step 3 and resets state cleanly on reopen', async () => {
    const { fetchFn, calls } = defaultFetchMock();
    const harness = buildModalHarness({
        mandatory: false,
        fetchImpl: fetchFn,
        clipboardImpl: { async writeText() {} },
    });

    await harness.controller.open();
    harness.controller.goToStep(2);
    await harness.controller.submitVerifyCode('123456');
    await harness.controller.copyBackupCodes();
    assert.equal(harness.els.continueBtn.disabled, false);

    // First cancel click asks for confirmation instead of immediately closing
    const firstCancel = await harness.controller.requestCancel(false);
    assert.equal(firstCancel, false);
    assert.equal(harness.isModalVisible(), true);
    assert.equal(harness.els.discardBox.classList.contains('d-none'), false);

    // Confirmed discard cancels server enrollment and resets client state
    const forcedCancel = await harness.controller.requestCancel(true);
    assert.equal(forcedCancel, true);
    assert.equal(harness.isModalVisible(), false);
    assert.equal(calls.some((c) => c.url.endsWith('/cancel')), true);
    assert.equal(harness.controller.getState().ackMethod, null);
    assert.equal(harness.els.continueBtn.disabled, true);
});

test('Mandatory mode hides dismiss controls and blocks cancel calls', async () => {
    const { fetchFn, calls } = defaultFetchMock({ mandatory: true });
    const harness = buildModalHarness({
        mandatory: true,
        fetchImpl: fetchFn,
    });

    await harness.controller.open();
    assert.equal(harness.els.closeBtn.classList.contains('d-none'), true);
    assert.equal(harness.els.cancelBtn.classList.contains('d-none'), true);

    const canceled = await harness.controller.requestCancel(true);
    assert.equal(canceled, false);
    assert.equal(harness.isModalVisible(), true);
    assert.equal(calls.some((c) => c.url.endsWith('/cancel')), false);
});
