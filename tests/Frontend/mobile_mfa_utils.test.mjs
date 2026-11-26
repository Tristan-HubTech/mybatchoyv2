import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';
import {
    canContinueAfterAck,
    copyOrShareBackupCodesWithDeps,
    formatBackupCodesText,
    printOrSaveBackupCodesWithDeps,
} from '../../mobile/src/utils/backupDeliveryCore.ts';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const mobileQrSource = fs.readFileSync(path.resolve(__dirname, '../../mobile/src/vendor/qrcode.js'), 'utf8');

function buildQrViaMobileVendor(uri) {
    const mod = { exports: {} };
    const ctx = {
        module: mod,
        exports: mod.exports,
        console,
    };
    vm.createContext(ctx);
    vm.runInContext(mobileQrSource, ctx);
    const qrFactory = ctx.module.exports;
    qrFactory.stringToBytes = qrFactory.stringToBytesFuncs['UTF-8'];
    const qr = qrFactory(0, 'M');
    qr.addData(uri, 'Byte');
    qr.make();
    const count = qr.getModuleCount();
    const rows = [];
    for (let r = 0; r < count; r += 1) {
        const row = [];
        for (let c = 0; c < count; c += 1) {
            row.push(Boolean(qr.isDark(r, c)));
        }
        rows.push(row);
    }
    return rows;
}

test('Mobile QR vendor generates a valid square TOTP QR matrix', () => {
    const matrix = buildQrViaMobileVendor('otpauth://totp/MyBatchoy:owner?secret=JBSWY3DPEHPK3PXP&issuer=MyBatchoy');
    assert.ok(matrix.length >= 21);
    assert.equal(matrix.length, matrix[0].length);
    assert.equal(matrix[0][0], true);
});

test('canContinueAfterAck enforces Step 3 and confirmed copied or printed state', () => {
    assert.equal(canContinueAfterAck(1, 'copied', false), false);
    assert.equal(canContinueAfterAck(2, 'copied', false), false);
    assert.equal(canContinueAfterAck(3, null, false), false);
    assert.equal(canContinueAfterAck(3, 'copied', true), false);
    assert.equal(canContinueAfterAck(3, 'copied', false), true);
    assert.equal(canContinueAfterAck(3, 'printed', false), true);
});

test('Mobile web clipboard failure keeps delivery unconfirmed and success confirms', async () => {
    const text = formatBackupCodesText(['AAAA-1111', 'BBBB-2222'], 'owner_mfa');
    assert.match(text, /MyBatchoy Backup Recovery Codes/);

    const rejected = await copyOrShareBackupCodesWithDeps(text, {
        platformOs: 'web',
        clipboardWrite: async () => {
            throw new Error('PermissionDenied');
        },
    });
    assert.equal(rejected.ok, false);
    assert.equal(rejected.method, undefined);

    const unavailable = await copyOrShareBackupCodesWithDeps(text, {
        platformOs: 'web',
    });
    assert.equal(unavailable.ok, false);

    let written = '';
    const succeeded = await copyOrShareBackupCodesWithDeps(text, {
        platformOs: 'web',
        clipboardWrite: async (val) => {
            written = val;
        },
    });
    assert.equal(succeeded.ok, true);
    assert.equal(succeeded.method, 'copied');
    assert.match(written, /BBBB-2222/);
});

test('Native Share dismissal stays unconfirmed and sharedAction confirms', async () => {
    const dismissed = await copyOrShareBackupCodesWithDeps('codes', {
        platformOs: 'android',
        shareDismissedAction: 'dismissedAction',
        shareFn: async () => ({ action: 'dismissedAction' }),
    });
    assert.equal(dismissed.ok, false);

    const shared = await copyOrShareBackupCodesWithDeps('codes', {
        platformOs: 'android',
        shareDismissedAction: 'dismissedAction',
        shareFn: async () => ({ action: 'sharedAction' }),
    });
    assert.equal(shared.ok, true);
    assert.equal(shared.method, 'copied');
});

test('Print or native file save fails cleanly when unavailable and confirms when handed off', async () => {
    const webFalse = await printOrSaveBackupCodesWithDeps(['AAAA-1111'], 'owner', {
        platformOs: 'web',
        printFn: () => false,
    });
    assert.equal(webFalse.ok, false);

    const webOk = await printOrSaveBackupCodesWithDeps(['AAAA-1111'], 'owner', {
        platformOs: 'web',
        printFn: () => true,
    });
    assert.equal(webOk.ok, true);
    assert.equal(webOk.method, 'printed');

    const nativeUnavailable = await printOrSaveBackupCodesWithDeps(['AAAA-1111'], 'owner', {
        platformOs: 'ios',
        fileDirectory: '/cache/',
        writeFileFn: async () => {},
        sharingAvailableFn: async () => false,
        shareFileFn: async () => {},
    });
    assert.equal(nativeUnavailable.ok, false);

    let savedContent = '';
    const nativeOk = await printOrSaveBackupCodesWithDeps(['AAAA-1111'], 'owner', {
        platformOs: 'ios',
        fileDirectory: '/cache/',
        writeFileFn: async (_uri, content) => {
            savedContent = content;
        },
        sharingAvailableFn: async () => true,
        shareFileFn: async () => {},
    });
    assert.equal(nativeOk.ok, true);
    assert.equal(nativeOk.method, 'printed');
    assert.match(savedContent, /AAAA-1111/);
});

