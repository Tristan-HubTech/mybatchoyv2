import React, { useEffect, useState } from 'react';
import {
  Modal,
  Platform,
  ScrollView,
  StyleSheet,
  Text,
  TouchableOpacity,
  View,
} from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { apiRequest } from '../services/api';
import { COLORS } from '../theme/colors';
import { RegenerateBackupCodesResponse } from '../types/models';
import {
  BackupAckMethod,
  canContinueAfterAck,
  copyOrShareBackupCodes,
  formatBackupCodesText,
  printOrSaveBackupCodes,
} from '../utils/backupDelivery';
import { BannerMessage, FormField, PrimaryButton } from './UI';

export const RegenerateBackupCodesModal: React.FC<{
  visible: boolean;
  accountLabel?: string;
  onClose: () => void;
  onCompleted: () => Promise<void> | void;
}> = ({ visible, accountLabel, onClose, onCompleted }) => {
  const [password, setPassword] = useState('');
  const [mfaCode, setMfaCode] = useState('');
  const [confirmedInvalidate, setConfirmedInvalidate] = useState(false);
  const [newCodes, setNewCodes] = useState<string[]>([]);
  const [ackMethod, setAckMethod] = useState<BackupAckMethod | null>(null);
  const [ackNotice, setAckNotice] = useState<{ ok: boolean; text: string } | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!visible) {
      setPassword('');
      setMfaCode('');
      setConfirmedInvalidate(false);
      setNewCodes([]);
      setAckMethod(null);
      setAckNotice(null);
      setBusy(false);
      setError(null);
    }
  }, [visible]);

  const generated = newCodes.length > 0;
  const canContinue = canContinueAfterAck(3, ackMethod, busy);

  const handleRegenerate = async () => {
    if (!password || !mfaCode.trim()) {
      setError('Enter your current password and current 6-digit authenticator or backup code.');
      return;
    }
    if (!confirmedInvalidate) {
      setError('Confirm that existing unused backup recovery codes will be permanently invalidated.');
      return;
    }

    setBusy(true);
    setError(null);
    try {
      const res = await apiRequest<RegenerateBackupCodesResponse>(
        '/profile/mfa/backup-codes/regenerate',
        {
          method: 'POST',
          body: {
            current_password: password,
            mfa_code: mfaCode.trim(),
            confirm_invalidate: true,
          },
          skipCache: true,
        }
      );
      setNewCodes(Array.isArray(res.backup_codes) ? res.backup_codes : []);
      setAckMethod(null);
      setAckNotice(null);
      await onCompleted();
    } catch (err: any) {
      setError(err?.message || 'Unable to regenerate backup recovery codes.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal
      visible={visible}
      transparent
      animationType="slide"
      onRequestClose={() => {
        if (!generated) {
          onClose();
        }
      }}
    >
      <View style={styles.backdrop}>
        <View style={styles.sheet}>
          <View style={styles.header}>
            <Text style={styles.title}>Regenerate Backup Codes</Text>
            {!generated && (
              <TouchableOpacity onPress={onClose} style={{ padding: 4 }}>
                <Ionicons name="close" size={20} color={COLORS.textSecondary} />
              </TouchableOpacity>
            )}
          </View>

          <ScrollView keyboardShouldPersistTaps="handled" style={{ maxHeight: 460 }}>
            <BannerMessage type="error" message={error} onDismiss={() => setError(null)} />

            {!generated ? (
              <View>
                <View style={styles.warnBox}>
                  <Text style={styles.warnText}>
                    Generating new backup recovery codes permanently invalidates all remaining unused
                    codes immediately.
                  </Text>
                </View>

                <FormField
                  label="Current Password"
                  value={password}
                  onChangeText={setPassword}
                  secureTextEntry
                  required
                />
                <FormField
                  label="Authenticator or Current Backup Code"
                  value={mfaCode}
                  onChangeText={setMfaCode}
                  placeholder="123456 or XXXX-XXXX"
                  required
                />

                <TouchableOpacity
                  style={styles.checkRow}
                  onPress={() => setConfirmedInvalidate((v) => !v)}
                  activeOpacity={0.8}
                >
                  <Ionicons
                    name={confirmedInvalidate ? 'checkbox' : 'square-outline'}
                    size={22}
                    color={confirmedInvalidate ? COLORS.warning : COLORS.textSecondary}
                  />
                  <Text style={styles.checkLabel}>
                    I understand existing unused backup codes will stop working immediately.
                  </Text>
                </TouchableOpacity>

                <PrimaryButton
                  title="Regenerate Backup Codes"
                  variant="secondary"
                  icon="refresh-outline"
                  onPress={handleRegenerate}
                  loading={busy}
                  style={{ marginTop: 10 }}
                />
              </View>
            ) : (
              <View>
                <View style={styles.warnBox}>
                  <Text style={styles.warnText}>
                    Previous backup codes are now invalid. Save these single-use recovery codes before
                    tapping Continue.
                  </Text>
                </View>

                <View style={styles.codesGrid}>
                  {newCodes.map((code) => (
                    <View key={code} style={styles.codeChip}>
                      <Text selectable style={styles.codeChipText}>
                        {code}
                      </Text>
                    </View>
                  ))}
                </View>

                <View style={{ flexDirection: 'row', marginTop: 6 }}>
                  <PrimaryButton
                    title={Platform.OS === 'web' ? 'Copy Backup Codes' : 'Copy / Share Codes'}
                    variant="outline"
                    icon="copy-outline"
                    onPress={async () => {
                      const res = await copyOrShareBackupCodes(
                        formatBackupCodesText(newCodes, accountLabel)
                      );
                      if (!res.ok) {
                        setAckNotice({ ok: false, text: res.error || 'Copy failed.' });
                        return;
                      }
                      setAckMethod('copied');
                      setAckNotice({ ok: true, text: res.message || 'Copied!' });
                    }}
                    style={{ flex: 1, marginRight: 8 }}
                  />
                  <PrimaryButton
                    title={Platform.OS === 'web' ? 'Print Backup Codes' : 'Save / Print Codes'}
                    variant="outline"
                    icon="print-outline"
                    onPress={async () => {
                      const res = await printOrSaveBackupCodes(newCodes, accountLabel);
                      if (!res.ok) {
                        setAckNotice({ ok: false, text: res.error || 'Print/save failed.' });
                        return;
                      }
                      setAckMethod('printed');
                      setAckNotice({ ok: true, text: res.message || 'Ready!' });
                    }}
                    style={{ flex: 1 }}
                  />
                </View>

                {ackNotice && (
                  <Text
                    style={{
                      color: ackNotice.ok ? COLORS.success : COLORS.danger,
                      fontSize: 12,
                      fontWeight: '700',
                      marginTop: 8,
                    }}
                  >
                    {ackNotice.text}
                  </Text>
                )}

                <PrimaryButton
                  title="Continue"
                  icon="checkmark-circle-outline"
                  onPress={onClose}
                  disabled={!canContinue}
                  style={{ marginTop: 14 }}
                />
              </View>
            )}
          </ScrollView>
        </View>
      </View>
    </Modal>
  );
};

const styles = StyleSheet.create({
  backdrop: {
    flex: 1,
    backgroundColor: COLORS.overlay,
    justifyContent: 'center',
    padding: 16,
  },
  sheet: {
    backgroundColor: COLORS.card,
    borderRadius: 16,
    borderWidth: 1,
    borderColor: COLORS.border,
    padding: 16,
    maxHeight: '90%',
  },
  header: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    marginBottom: 10,
  },
  title: { color: COLORS.text, fontSize: 16, fontWeight: '800' },
  warnBox: {
    backgroundColor: 'rgba(255, 193, 7, 0.14)',
    borderWidth: 1,
    borderColor: COLORS.warning,
    borderRadius: 10,
    padding: 10,
    marginBottom: 12,
  },
  warnText: { color: COLORS.warning, fontSize: 12, lineHeight: 17 },
  checkRow: { flexDirection: 'row', alignItems: 'center', gap: 10, marginVertical: 8 },
  checkLabel: { color: COLORS.textSecondary, fontSize: 12, flex: 1, lineHeight: 17 },
  codesGrid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    justifyContent: 'space-between',
    gap: 8,
    marginVertical: 6,
  },
  codeChip: {
    width: '48%',
    backgroundColor: COLORS.background,
    borderWidth: 1,
    borderColor: COLORS.border,
    borderRadius: 8,
    paddingVertical: 9,
    alignItems: 'center',
  },
  codeChipText: {
    color: COLORS.text,
    fontFamily: Platform.OS === 'ios' ? 'Menlo' : 'monospace',
    fontSize: 13,
    fontWeight: '700',
    letterSpacing: 1,
  },
});

