import React, { useCallback, useEffect, useState } from 'react';
import {
  ActivityIndicator,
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
import { MfaConfirmResponse, MfaStartResponse, MfaVerifyResponse } from '../types/models';
import {
  BackupAckMethod,
  canContinueAfterAck,
  copyOrShareBackupCodes,
  formatBackupCodesText,
  printOrSaveBackupCodes,
} from '../utils/backupDelivery';
import { QrCodeMatrix } from './QrCodeMatrix';
import { BannerMessage, FormField, PrimaryButton } from './UI';

export const MfaSetupModal: React.FC<{
  visible: boolean;
  mandatory?: boolean;
  accountLabel?: string;
  onClose: () => void;
  onCompleted: (response: MfaConfirmResponse) => Promise<void> | void;
}> = ({ visible, mandatory = false, accountLabel, onClose, onCompleted }) => {
  const [step, setStep] = useState<1 | 2 | 3>(1);
  const [isMandatory, setIsMandatory] = useState<boolean>(mandatory);
  const [enrollmentId, setEnrollmentId] = useState<string>('');
  const [setupKey, setSetupKey] = useState<string>('');
  const [otpauthUri, setOtpauthUri] = useState<string>('');
  const [verifyCode, setVerifyCode] = useState<string>('');
  const [backupCodes, setBackupCodes] = useState<string[]>([]);
  const [ackMethod, setAckMethod] = useState<BackupAckMethod | null>(null);
  const [keyCopyNotice, setKeyCopyNotice] = useState<{ ok: boolean; text: string } | null>(null);
  const [ackNotice, setAckNotice] = useState<{ ok: boolean; text: string } | null>(null);
  const [discardPrompt, setDiscardPrompt] = useState<boolean>(false);
  const [initializing, setInitializing] = useState<boolean>(false);
  const [busy, setBusy] = useState<boolean>(false);
  const [error, setError] = useState<string | null>(null);

  const resetLocalState = useCallback(() => {
    setStep(1);
    setEnrollmentId('');
    setSetupKey('');
    setOtpauthUri('');
    setVerifyCode('');
    setBackupCodes([]);
    setAckMethod(null);
    setKeyCopyNotice(null);
    setAckNotice(null);
    setDiscardPrompt(false);
    setBusy(false);
    setError(null);
  }, []);

  const beginEnrollment = useCallback(async () => {
    resetLocalState();
    setIsMandatory(mandatory);
    setInitializing(true);
    try {
      const res = await apiRequest<MfaStartResponse>('/profile/mfa/start', {
        method: 'POST',
        body: {},
        skipCache: true,
      });
      setEnrollmentId(res.enrollment_id);
      setSetupKey(res.setup_key);
      setOtpauthUri(res.otpauth_uri);
      if (typeof res.mandatory === 'boolean') {
        setIsMandatory(mandatory || res.mandatory);
      }
    } catch (err: any) {
      setError(err?.message || 'Unable to start MFA enrollment. Please try again.');
    } finally {
      setInitializing(false);
    }
  }, [mandatory, resetLocalState]);

  useEffect(() => {
    if (visible) {
      beginEnrollment();
    } else {
      resetLocalState();
    }
  }, [visible, beginEnrollment, resetLocalState]);

  const handleCopyManualKey = async () => {
    if (!setupKey) return;
    const res = await copyOrShareBackupCodes(setupKey);
    if (res.ok) {
      setKeyCopyNotice({ ok: true, text: 'Manual setup key copied/shared.' });
    } else {
      setKeyCopyNotice({ ok: false, text: res.error || 'Could not copy setup key.' });
    }
  };

  const handleVerifyStep2 = async () => {
    const cleaned = verifyCode.replace(/\s+/g, '').trim();
    if (!/^\d{6}$/.test(cleaned)) {
      setError('Enter the 6-digit numeric code shown in your authenticator app.');
      return;
    }
    if (!enrollmentId) {
      setError('MFA enrollment session missing. Please reopen setup.');
      return;
    }

    setBusy(true);
    setError(null);
    try {
      const res = await apiRequest<MfaVerifyResponse>('/profile/mfa/verify', {
        method: 'POST',
        body: {
          enrollment_id: enrollmentId,
          code: cleaned,
        },
        skipCache: true,
      });
      setBackupCodes(Array.isArray(res.backup_codes) ? res.backup_codes : []);
      setAckMethod(null);
      setAckNotice(null);
      setStep(3);
    } catch (err: any) {
      setError(err?.message || 'Invalid or expired 6-digit authenticator code.');
    } finally {
      setBusy(false);
    }
  };

  const handleCopyBackupCodes = async () => {
    if (step !== 3 || backupCodes.length === 0) return;
    const formatted = formatBackupCodesText(backupCodes, accountLabel);
    const res = await copyOrShareBackupCodes(formatted);
    if (!res.ok) {
      setAckNotice({ ok: false, text: res.error || 'Clipboard copy failed.' });
      return;
    }
    setAckMethod('copied');
    setAckNotice({ ok: true, text: res.message || 'Backup recovery codes copied.' });
  };

  const handlePrintOrSaveCodes = async () => {
    if (step !== 3 || backupCodes.length === 0) return;
    const res = await printOrSaveBackupCodes(backupCodes, accountLabel);
    if (!res.ok) {
      setAckNotice({ ok: false, text: res.error || 'Print or save failed.' });
      return;
    }
    setAckMethod('printed');
    setAckNotice({ ok: true, text: res.message || 'Backup recovery codes exported.' });
  };

  const handleContinueConfirm = async () => {
    if (!canContinueAfterAck(step, ackMethod, busy) || !enrollmentId || !ackMethod) {
      setAckNotice({
        ok: false,
        text: 'Copy or print/save your backup recovery codes first to enable Continue.',
      });
      return;
    }

    setBusy(true);
    setError(null);
    try {
      const res = await apiRequest<MfaConfirmResponse>('/profile/mfa/confirm', {
        method: 'POST',
        body: {
          enrollment_id: enrollmentId,
          acknowledged: true,
          acknowledgment_method: ackMethod,
        },
        skipCache: true,
      });
      await onCompleted(res);
    } catch (err: any) {
      // Keep modal open on error so user can retry Continue without losing state.
      setError(
        err?.message ||
          'Could not finish MFA confirmation. Modal kept open so you can tap Continue to retry.'
      );
    } finally {
      setBusy(false);
    }
  };

  const handleCancelRequest = async (forceDiscard = false) => {
    if (isMandatory) {
      setError('Multi-factor authentication setup is mandatory for your account.');
      return;
    }
    if (step === 3 && !forceDiscard) {
      setDiscardPrompt(true);
      return;
    }

    if (enrollmentId) {
      try {
        await apiRequest('/profile/mfa/cancel', {
          method: 'POST',
          body: { enrollment_id: enrollmentId },
          skipCache: true,
        });
      } catch {
        // Local state resets even if network cancel fails.
      }
    }

    resetLocalState();
    onClose();
  };

  const canContinue = canContinueAfterAck(step, ackMethod, busy);
  const copyBtnLabel = Platform.OS === 'web' ? 'Copy Backup Codes' : 'Copy / Share Codes';
  const printBtnLabel = Platform.OS === 'web' ? 'Print Backup Codes' : 'Save / Print Codes';

  return (
    <Modal
      visible={visible}
      transparent
      animationType="slide"
      onRequestClose={() => {
        if (!isMandatory) {
          handleCancelRequest(false);
        }
      }}
    >
      <View style={styles.backdrop}>
        <View style={styles.sheet}>
          <View style={styles.header}>
            <View style={{ flex: 1 }}>
              <Text style={styles.title}>Set Up Multi-Factor Auth</Text>
              <Text style={styles.subtitle}>
                Protect your account with an authenticator app and single-use backup codes.
              </Text>
            </View>
            {!isMandatory && (
              <TouchableOpacity
                onPress={() => handleCancelRequest(false)}
                accessibilityLabel="Close MFA Setup"
                style={styles.closeBtn}
              >
                <Ionicons name="close" size={20} color={COLORS.textSecondary} />
              </TouchableOpacity>
            )}
          </View>

          {isMandatory && (
            <View style={styles.mandatoryBanner}>
              <Ionicons name="shield-checkmark" size={16} color={COLORS.warning} />
              <Text style={styles.mandatoryText}>
                Mandatory setup required before accessing operational tools.
              </Text>
            </View>
          )}

          {/* 3-Step Progress Bar */}
          <View style={styles.stepper}>
            {[
              { num: 1, label: '1. Scan QR' },
              { num: 2, label: '2. Verify' },
              { num: 3, label: '3. Backup Codes' },
            ].map((item) => {
              const active = step === item.num;
              const complete = step > item.num;
              return (
                <View
                  key={item.num}
                  style={[
                    styles.stepPill,
                    active && styles.stepPillActive,
                    complete && styles.stepPillComplete,
                  ]}
                >
                  <Text style={styles.stepPillText}>{item.label}</Text>
                </View>
              );
            })}
          </View>

          <ScrollView keyboardShouldPersistTaps="handled" style={{ maxHeight: 460 }}>
            <BannerMessage type="error" message={error} onDismiss={() => setError(null)} />

            {initializing ? (
              <View style={{ paddingVertical: 36, alignItems: 'center' }}>
                <ActivityIndicator size="large" color={COLORS.primary} />
                <Text style={{ color: COLORS.textSecondary, marginTop: 10, fontSize: 12 }}>
                  Generating secure MFA secret...
                </Text>
              </View>
            ) : (
              <>
                {step === 1 && (
                  <View>
                    <Text style={styles.stepHeading}>Step 1: Scan QR Code</Text>
                    <Text style={styles.helperText}>
                      Scan this QR code with Google Authenticator, Microsoft Authenticator, or any
                      compatible TOTP app.
                    </Text>

                    <View style={{ marginVertical: 14 }}>
                      <QrCodeMatrix value={otpauthUri} size={184} />
                    </View>

                    <Text style={styles.keyLabel}>Manual Setup Key</Text>
                    <View style={styles.keyBox}>
                      <Text selectable style={styles.keyText}>
                        {setupKey}
                      </Text>
                    </View>
                    <PrimaryButton
                      title={Platform.OS === 'web' ? 'Copy Setup Key' : 'Copy / Share Setup Key'}
                      variant="outline"
                      icon="copy-outline"
                      onPress={handleCopyManualKey}
                      style={{ marginTop: 8 }}
                    />
                    {keyCopyNotice && (
                      <Text
                        style={{
                          color: keyCopyNotice.ok ? COLORS.success : COLORS.danger,
                          fontSize: 12,
                          marginTop: 6,
                        }}
                      >
                        {keyCopyNotice.text}
                      </Text>
                    )}

                    <View style={styles.footerRow}>
                      {!isMandatory && (
                        <PrimaryButton
                          title="Cancel"
                          variant="outline"
                          onPress={() => handleCancelRequest(false)}
                          style={{ flex: 1, marginRight: 8 }}
                        />
                      )}
                      <PrimaryButton
                        title="Next: Verify Code"
                        icon="arrow-forward-outline"
                        onPress={() => {
                          setError(null);
                          setStep(2);
                        }}
                        disabled={!enrollmentId}
                        style={{ flex: 1 }}
                      />
                    </View>
                  </View>
                )}

                {step === 2 && (
                  <View>
                    <Text style={styles.stepHeading}>Step 2: Verify Authenticator Code</Text>
                    <Text style={styles.helperText}>
                      Enter the current 6-digit code shown in your authenticator app before
                      generating backup recovery codes.
                    </Text>

                    <View style={{ marginTop: 12 }}>
                      <FormField
                        label="6-Digit Authenticator Code"
                        value={verifyCode}
                        onChangeText={setVerifyCode}
                        keyboardType="numeric"
                        placeholder="000000"
                        required
                      />
                    </View>

                    <View style={styles.footerRow}>
                      <PrimaryButton
                        title="Back"
                        variant="outline"
                        onPress={() => {
                          setError(null);
                          setStep(1);
                        }}
                        disabled={busy}
                        style={{ flex: 1, marginRight: 8 }}
                      />
                      <PrimaryButton
                        title="Verify Code"
                        icon="checkmark-circle-outline"
                        onPress={handleVerifyStep2}
                        loading={busy}
                        style={{ flex: 1 }}
                      />
                    </View>
                  </View>
                )}

                {step === 3 && (
                  <View>
                    <Text style={styles.stepHeading}>Step 3: Save Backup Recovery Codes</Text>
                    <View style={styles.warnBox}>
                      <Text style={styles.warnText}>
                        Store these codes in a secure location. Each backup recovery code can only
                        be used ONCE. MFA is not enabled until you copy or print/save these codes
                        and tap Continue.
                      </Text>
                    </View>

                    <View style={styles.codesGrid}>
                      {backupCodes.map((code) => (
                        <View key={code} style={styles.codeChip}>
                          <Text selectable style={styles.codeChipText}>
                            {code}
                          </Text>
                        </View>
                      ))}
                    </View>

                    <View style={styles.actionsPair}>
                      <PrimaryButton
                        title={copyBtnLabel}
                        variant="outline"
                        icon="copy-outline"
                        onPress={handleCopyBackupCodes}
                        style={{ flex: 1, marginRight: 8 }}
                      />
                      <PrimaryButton
                        title={printBtnLabel}
                        variant="outline"
                        icon="print-outline"
                        onPress={handlePrintOrSaveCodes}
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

                    {discardPrompt && !isMandatory && (
                      <View style={styles.discardBox}>
                        <Text style={{ color: COLORS.text, fontSize: 12, marginBottom: 8 }}>
                          Closing before clicking Continue cancels MFA activation and invalidates
                          these codes. Discard setup?
                        </Text>
                        <View style={{ flexDirection: 'row' }}>
                          <PrimaryButton
                            title="Discard"
                            variant="danger"
                            onPress={() => handleCancelRequest(true)}
                            style={{ flex: 1, marginRight: 8 }}
                          />
                          <PrimaryButton
                            title="Keep Going"
                            variant="outline"
                            onPress={() => setDiscardPrompt(false)}
                            style={{ flex: 1 }}
                          />
                        </View>
                      </View>
                    )}

                    <PrimaryButton
                      title="Continue"
                      icon="shield-checkmark-outline"
                      onPress={handleContinueConfirm}
                      disabled={!canContinue}
                      loading={busy}
                      style={{ marginTop: 14 }}
                    />
                  </View>
                )}
              </>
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
    maxHeight: '92%',
  },
  header: {
    flexDirection: 'row',
    alignItems: 'flex-start',
    marginBottom: 10,
  },
  title: { color: COLORS.text, fontSize: 17, fontWeight: '800' },
  subtitle: { color: COLORS.textSecondary, fontSize: 12, marginTop: 2 },
  closeBtn: { padding: 4, marginLeft: 8 },
  mandatoryBanner: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    backgroundColor: 'rgba(255, 193, 7, 0.14)',
    borderWidth: 1,
    borderColor: COLORS.warning,
    borderRadius: 10,
    padding: 9,
    marginBottom: 10,
  },
  mandatoryText: { color: COLORS.warning, fontSize: 12, fontWeight: '700', flex: 1 },
  stepper: { flexDirection: 'row', gap: 6, marginBottom: 12 },
  stepPill: {
    flex: 1,
    paddingVertical: 7,
    paddingHorizontal: 6,
    borderRadius: 8,
    backgroundColor: COLORS.background,
    borderWidth: 1,
    borderColor: COLORS.border,
    alignItems: 'center',
  },
  stepPillActive: {
    borderColor: COLORS.primary,
    backgroundColor: 'rgba(229, 57, 53, 0.16)',
  },
  stepPillComplete: {
    borderColor: COLORS.success,
    backgroundColor: 'rgba(76, 175, 80, 0.14)',
  },
  stepPillText: { color: COLORS.text, fontSize: 11, fontWeight: '700' },
  stepHeading: { color: COLORS.text, fontSize: 15, fontWeight: '700', marginBottom: 4 },
  helperText: { color: COLORS.textSecondary, fontSize: 12, lineHeight: 18 },
  keyLabel: { color: COLORS.text, fontSize: 12, fontWeight: '700', marginBottom: 4 },
  keyBox: {
    backgroundColor: COLORS.background,
    borderWidth: 1,
    borderColor: COLORS.border,
    borderRadius: 10,
    padding: 10,
  },
  keyText: {
    color: COLORS.warning,
    fontFamily: Platform.OS === 'ios' ? 'Menlo' : 'monospace',
    fontSize: 12,
    letterSpacing: 1,
  },
  footerRow: { flexDirection: 'row', marginTop: 14 },
  warnBox: {
    backgroundColor: 'rgba(255, 193, 7, 0.14)',
    borderWidth: 1,
    borderColor: COLORS.warning,
    borderRadius: 10,
    padding: 10,
    marginVertical: 8,
  },
  warnText: { color: COLORS.warning, fontSize: 12, lineHeight: 17 },
  codesGrid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    justifyContent: 'space-between',
    gap: 8,
    marginVertical: 8,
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
  actionsPair: { flexDirection: 'row', marginTop: 6 },
  discardBox: {
    backgroundColor: 'rgba(229, 57, 53, 0.16)',
    borderWidth: 1,
    borderColor: COLORS.danger,
    borderRadius: 10,
    padding: 10,
    marginTop: 10,
  },
});

