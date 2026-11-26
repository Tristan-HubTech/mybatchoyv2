export type BackupAckMethod = 'copied' | 'printed';

export interface DeliveryResult {
  ok: boolean;
  method?: BackupAckMethod;
  message?: string;
  error?: string;
}

export interface DeliveryDeps {
  platformOs: string;
  clipboardWrite?: (text: string) => Promise<void>;
  shareFn?: (payload: { title?: string; message: string }) => Promise<{ action: string }>;
  shareDismissedAction?: string;
  printFn?: () => unknown;
  writeFileFn?: (uri: string, content: string) => Promise<void>;
  sharingAvailableFn?: () => Promise<boolean>;
  shareFileFn?: (uri: string, options: { mimeType: string; dialogTitle: string }) => Promise<void>;
  fileDirectory?: string | null;
}

export function formatBackupCodesText(codes: string[], accountLabel?: string): string {
  const lines = [
    'MyBatchoy Backup Recovery Codes (Single-Use)',
    accountLabel ? `Account: ${accountLabel}` : null,
    'Store these recovery codes securely. Each code can only be used once.',
    '',
    ...codes,
  ].filter((line): line is string => line !== null);

  return lines.join('\n');
}

export function canContinueAfterAck(
  step: number,
  ackMethod: BackupAckMethod | null,
  busy: boolean
): boolean {
  return step === 3 && !busy && (ackMethod === 'copied' || ackMethod === 'printed');
}

/**
 * Copy or share backup codes cleanly and succeed only on confirmed platform delivery.
 */
export async function copyOrShareBackupCodesWithDeps(
  text: string,
  deps: DeliveryDeps
): Promise<DeliveryResult> {
  if (deps.platformOs === 'web') {
    if (!deps.clipboardWrite) {
      return {
        ok: false,
        error: 'Clipboard access is unavailable in this browser. Try Print Backup Codes instead.',
      };
    }

    try {
      await deps.clipboardWrite(text);
      return {
        ok: true,
        method: 'copied',
        message: 'Backup recovery codes copied to clipboard. You can now tap Continue.',
      };
    } catch {
      return {
        ok: false,
        error: 'Clipboard permission failed or was denied. Use Print / Save Codes instead.',
      };
    }
  }

  if (!deps.shareFn) {
    return {
      ok: false,
      error: 'Share sheet unavailable on this device.',
    };
  }

  try {
    const result = await deps.shareFn({
      title: 'MyBatchoy Backup Recovery Codes',
      message: text,
    });
    if (result?.action === deps.shareDismissedAction) {
      return {
        ok: false,
        error: 'Share/copy sheet was dismissed before saving your backup codes. Try again or tap Print / Save Codes.',
      };
    }
    return {
      ok: true,
      method: 'copied',
      message: 'Backup recovery codes exported. You can now tap Continue.',
    };
  } catch {
    return {
      ok: false,
      error: 'Unable to open share/clipboard sheet on this device. Try Save / Print Codes instead.',
    };
  }
}

/**
 * Open system print dialog on Web or save/share a backup file on native mobile.
 */
export async function printOrSaveBackupCodesWithDeps(
  codes: string[],
  accountLabel: string | undefined,
  deps: DeliveryDeps
): Promise<DeliveryResult> {
  const formattedText = formatBackupCodesText(codes, accountLabel);

  if (deps.platformOs === 'web') {
    if (!deps.printFn) {
      return {
        ok: false,
        error: 'Print dialog is unavailable in this browser. Use Copy Backup Codes instead.',
      };
    }

    let cleanupPrintSheet: (() => void) | null = null;
    if (typeof document !== 'undefined' && document.body) {
      const sheet = document.createElement('div');
      sheet.id = 'eb-mobile-print-sheet';
      const title = document.createElement('h2');
      title.textContent = 'MyBatchoy - MFA Backup Recovery Codes';
      sheet.appendChild(title);
      if (accountLabel) {
        const acct = document.createElement('p');
        acct.textContent = `Account: ${accountLabel}`;
        sheet.appendChild(acct);
      }
      const warn = document.createElement('p');
      warn.textContent = 'Each backup code can only be used once.';
      sheet.appendChild(warn);
      const list = document.createElement('ol');
      codes.forEach((code) => {
        const item = document.createElement('li');
        item.textContent = code;
        list.appendChild(item);
      });
      sheet.appendChild(list);

      const styleEl = document.createElement('style');
      styleEl.textContent =
        '#eb-mobile-print-sheet{display:none;}@media print{body *{visibility:hidden !important;}#eb-mobile-print-sheet,#eb-mobile-print-sheet *{visibility:visible !important;}#eb-mobile-print-sheet{display:block !important;position:fixed;inset:0;background:#fff;color:#111;padding:24px;z-index:99999;}}';
      document.body.appendChild(styleEl);
      document.body.appendChild(sheet);
      cleanupPrintSheet = () => {
        sheet.remove();
        styleEl.remove();
      };
    }

    try {
      const res = deps.printFn();
      if (res === false) {
        return {
          ok: false,
          error: 'Print dialog could not be opened. Use Copy Backup Codes instead.',
        };
      }
      return {
        ok: true,
        method: 'printed',
        message: 'Print dialog opened for your backup recovery codes. You can now tap Continue.',
      };
    } catch {
      return {
        ok: false,
        error: 'Print dialog was blocked or failed to open. Use Copy Backup Codes instead.',
      };
    } finally {
      if (cleanupPrintSheet) {
        cleanupPrintSheet();
      }
    }
  }

  if (!deps.fileDirectory || !deps.writeFileFn || !deps.sharingAvailableFn || !deps.shareFileFn) {
    return {
      ok: false,
      error: 'Device storage directory is unavailable to export backup codes.',
    };
  }

  const uri = `${deps.fileDirectory}mybatchoy_backup_codes_${Date.now()}.txt`;
  try {
    await deps.writeFileFn(uri, formattedText);
    const available = await deps.sharingAvailableFn();
    if (!available) {
      return {
        ok: false,
        error: 'File sharing/printing is unavailable on this device. Use Copy / Share Backup Codes instead.',
      };
    }
    await deps.shareFileFn(uri, {
      mimeType: 'text/plain',
      dialogTitle: 'Save or Print Backup Recovery Codes',
    });
    return {
      ok: true,
      method: 'printed',
      message: 'Backup recovery codes file opened for saving or printing. Tap Continue when done.',
    };
  } catch {
    return {
      ok: false,
      error: 'Unable to save or open print sheet for backup recovery codes.',
    };
  }
}

