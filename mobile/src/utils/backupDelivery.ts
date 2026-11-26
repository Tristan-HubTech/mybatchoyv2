import { Platform, Share } from 'react-native';
import * as FileSystem from 'expo-file-system/legacy';
import * as Sharing from 'expo-sharing';
import {
  BackupAckMethod,
  canContinueAfterAck,
  copyOrShareBackupCodesWithDeps,
  DeliveryResult,
  formatBackupCodesText,
  printOrSaveBackupCodesWithDeps,
} from './backupDeliveryCore';

export type { BackupAckMethod, DeliveryResult };
export { canContinueAfterAck, formatBackupCodesText };

export async function copyOrShareBackupCodes(text: string): Promise<DeliveryResult> {
  return copyOrShareBackupCodesWithDeps(text, {
    platformOs: Platform.OS,
    clipboardWrite:
      Platform.OS === 'web' && typeof navigator !== 'undefined' && navigator.clipboard?.writeText
        ? (val: string) => navigator.clipboard.writeText(val)
        : undefined,
    shareFn: (payload) => Share.share(payload),
    shareDismissedAction: Share.dismissedAction,
  });
}

export async function printOrSaveBackupCodes(
  codes: string[],
  accountLabel?: string
): Promise<DeliveryResult> {
  return printOrSaveBackupCodesWithDeps(codes, accountLabel, {
    platformOs: Platform.OS,
    printFn:
      Platform.OS === 'web' && typeof window !== 'undefined' && typeof window.print === 'function'
        ? () => window.print()
        : undefined,
    fileDirectory: FileSystem.cacheDirectory || FileSystem.documentDirectory,
    writeFileFn: (uri: string, content: string) => FileSystem.writeAsStringAsync(uri, content),
    sharingAvailableFn: () => Sharing.isAvailableAsync(),
    shareFileFn: (uri: string, opts: { mimeType: string; dialogTitle: string }) =>
      Sharing.shareAsync(uri, opts),
  });
}
