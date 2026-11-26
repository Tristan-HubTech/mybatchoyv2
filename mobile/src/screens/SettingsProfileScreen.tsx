import React, { useCallback, useEffect, useState } from 'react';
import {
  Modal,
  RefreshControl,
  ScrollView,
  StyleSheet,
  Text,
  TouchableOpacity,
  View,
} from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useAuth } from '../context/AuthContext';
import { apiRequest } from '../services/api';
import { COLORS } from '../theme/colors';
import { ActiveSessionRecord, SettingsSystemInfo } from '../types/models';
import { MfaSetupModal } from '../components/MfaSetupModal';
import { RegenerateBackupCodesModal } from '../components/RegenerateBackupCodesModal';
import {
  BannerMessage,
  ConfirmModal,
  FilterChips,
  FormField,
  PrimaryButton,
  ScreenHeader,
  StatusBadge,
} from '../components/UI';

export interface SettingsLaunchRequest {
  tab: 'profile' | 'business' | 'backup';
  nonce: number;
}

export const SettingsProfileScreen: React.FC<{
  launchRequest?: SettingsLaunchRequest | null;
}> = ({ launchRequest }) => {
  const { user, logout, refreshProfile } = useAuth();
  const isOwner = user?.role === 'owner';

  const [tab, setTab] = useState<'profile' | 'business' | 'backup'>('profile');

  useEffect(() => {
    if (!launchRequest) return;
    if (!isOwner && launchRequest.tab !== 'profile') {
      setTab('profile');
      return;
    }
    setTab(launchRequest.tab);
    setError(null);
  }, [launchRequest, isOwner]);

  // Profile fields
  const [name, setName] = useState(user?.name || '');
  const [email, setEmail] = useState(user?.email || '');
  const [phone, setPhone] = useState(user?.phone || '');

  // Password fields
  const [currentPassword, setCurrentPassword] = useState('');
  const [newPassword, setNewPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [passwordMfaCode, setPasswordMfaCode] = useState('');

  // Business settings fields (Owner only)
  const [businessName, setBusinessName] = useState('MyBatchoy');
  const [bizPhone, setBizPhone] = useState('');
  const [bizEmail, setBizEmail] = useState('');
  const [bizAddress, setBizAddress] = useState('');
  const [sessionTimeout, setSessionTimeout] = useState('60');
  const [defaultMinStock, setDefaultMinStock] = useState('0');
  const [defaultReorder, setDefaultReorder] = useState('0');
  const [systemInfo, setSystemInfo] = useState<SettingsSystemInfo | null>(null);
  const [activeSessions, setActiveSessions] = useState<ActiveSessionRecord[]>([]);
  const [backupData, setBackupData] = useState<any>(null);

  const [newCategoryName, setNewCategoryName] = useState('');
  const [newUnitName, setNewUnitName] = useState('');
  const [newUnitShort, setNewUnitShort] = useState('');

  // MFA self-service & session recovery modals
  const [mfaSetupVisible, setMfaSetupVisible] = useState(false);
  const [regenModalVisible, setRegenModalVisible] = useState(false);
  const [disableMfaOpen, setDisableMfaOpen] = useState(false);
  const [disableMfaPassword, setDisableMfaPassword] = useState('');
  const [disableMfaCode, setDisableMfaCode] = useState('');

  const [revokeTarget, setRevokeTarget] = useState<ActiveSessionRecord | null>(null);
  const [revokePassword, setRevokePassword] = useState('');
  const [revokeMfaCode, setRevokeMfaCode] = useState('');

  const [loading, setLoading] = useState(false);
  const [refreshing, setRefreshing] = useState(false);
  const [logoutModal, setLogoutModal] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [success, setSuccess] = useState<string | null>(null);

  const loadOwnerSettings = useCallback(async () => {
    if (!isOwner) return;
    try {
      const [settingsRes, backupRes] = await Promise.all([
        apiRequest('/settings', { skipCache: true }),
        apiRequest('/backup', { skipCache: true }),
      ]);
      const s = settingsRes.settings;
      if (s) {
        setBusinessName(s.business_name || '');
        setBizPhone(s.phone || '');
        setBizEmail(s.email || '');
        setBizAddress(s.address || '');
        setSessionTimeout(String(s.session_timeout_minutes ?? 60));
        setDefaultMinStock(String(s.default_minimum_stock_level ?? 0));
        setDefaultReorder(String(s.default_reorder_level ?? 0));
      }
      setSystemInfo(settingsRes.system_info || null);
      setActiveSessions(Array.isArray(settingsRes.active_sessions) ? settingsRes.active_sessions : []);
      setBackupData(backupRes);
    } catch {
      // Ignore if not owner
    }
  }, [isOwner]);

  useEffect(() => {
    loadOwnerSettings();
  }, [loadOwnerSettings]);

  const handleUpdateProfile = async () => {
    setLoading(true);
    setError(null);
    setSuccess(null);
    try {
      const res = await apiRequest<{ message: string }>('/profile', {
        method: 'PUT',
        body: {
          name: name.trim(),
          email: email.trim(),
          phone: phone.trim() || null,
        },
      });
      await refreshProfile();
      setSuccess(res.message);
    } catch (err: any) {
      setError(err?.message || 'Failed to update profile.');
    } finally {
      setLoading(false);
    }
  };

  const handleUpdatePassword = async () => {
    if (!currentPassword || !newPassword) {
      setError('Enter your current password and new password.');
      return;
    }
    if (user?.mfa_enabled && !passwordMfaCode.trim()) {
      setError('Enter your 6-digit Authenticator code or a backup recovery code.');
      return;
    }
    setLoading(true);
    setError(null);
    setSuccess(null);
    try {
      const payload: Record<string, string> = {
        current_password: currentPassword,
        password: newPassword,
        password_confirmation: confirmPassword,
      };
      if (user?.mfa_enabled) {
        payload.mfa_code = passwordMfaCode.trim();
      }
      const res = await apiRequest<{ message: string }>('/profile/password', {
        method: 'PUT',
        body: payload,
      });
      setCurrentPassword('');
      setNewPassword('');
      setConfirmPassword('');
      setPasswordMfaCode('');
      await refreshProfile();
      setSuccess(res.message);
    } catch (err: any) {
      setError(err?.message || 'Failed to change password.');
    } finally {
      setLoading(false);
    }
  };

  const handleUpdateBusinessSettings = async () => {
    setLoading(true);
    setError(null);
    setSuccess(null);
    try {
      const res = await apiRequest<{ message: string }>('/settings', {
        method: 'PUT',
        body: {
          business_name: businessName.trim(),
          phone: bizPhone.trim() || null,
          email: bizEmail.trim() || null,
          address: bizAddress.trim() || null,
          session_timeout_minutes: Number(sessionTimeout || 60),
          default_minimum_stock_level: Number(defaultMinStock || 0),
          default_reorder_level: Number(defaultReorder || 0),
        },
      });
      await refreshProfile();
      setSuccess(res.message);
    } catch (err: any) {
      setError(err?.message || 'Failed to update business settings.');
    } finally {
      setLoading(false);
    }
  };

  const handleCreateCategory = async () => {
    if (!newCategoryName.trim()) return;
    setLoading(true);
    setError(null);
    try {
      await apiRequest('/settings/categories', {
        method: 'POST',
        body: { name: newCategoryName.trim() },
      });
      setNewCategoryName('');
      setSuccess('Inventory category added.');
    } catch (err: any) {
      setError(err?.message || 'Unable to add category.');
    } finally {
      setLoading(false);
    }
  };

  const handleCreateUnit = async () => {
    if (!newUnitName.trim() || !newUnitShort.trim()) return;
    setLoading(true);
    setError(null);
    try {
      await apiRequest('/settings/units', {
        method: 'POST',
        body: { name: newUnitName.trim(), short_name: newUnitShort.trim() },
      });
      setNewUnitName('');
      setNewUnitShort('');
      setSuccess('Measurement unit added.');
    } catch (err: any) {
      setError(err?.message || 'Unable to add unit.');
    } finally {
      setLoading(false);
    }
  };

  const handleDisableMfa = async () => {
    if (!disableMfaPassword || !disableMfaCode.trim()) {
      setError('Enter your current password and 6-digit authenticator or backup code.');
      return;
    }
    setLoading(true);
    setError(null);
    setSuccess(null);
    try {
      const res = await apiRequest<{ message: string }>('/profile/mfa', {
        method: 'DELETE',
        body: {
          current_password: disableMfaPassword,
          mfa_code: disableMfaCode.trim(),
        },
        skipCache: true,
      });
      setDisableMfaOpen(false);
      setDisableMfaPassword('');
      setDisableMfaCode('');
      await refreshProfile();
      await loadOwnerSettings();
      setSuccess(res.message);
    } catch (err: any) {
      setError(err?.message || 'Unable to disable MFA.');
    } finally {
      setLoading(false);
    }
  };

  const handleSendEmailMfaChallenge = async () => {
    setLoading(true);
    setError(null);
    setSuccess(null);
    try {
      const res = await apiRequest<{ message: string }>('/settings/security/mfa-challenge', {
        method: 'POST',
        skipCache: true,
      });
      setSuccess(res.message);
    } catch (err: any) {
      setError(err?.message || 'Unable to send email MFA code.');
    } finally {
      setLoading(false);
    }
  };

  const handleRevokeSession = async () => {
    if (!revokeTarget) return;
    if (!revokePassword || !revokeMfaCode.trim()) {
      setError('Enter Owner password and 6-digit MFA or backup code.');
      return;
    }
    setLoading(true);
    setError(null);
    setSuccess(null);
    try {
      const res = await apiRequest<{ message: string }>(
        `/settings/sessions/${revokeTarget.user_id}/revoke`,
        {
          method: 'POST',
          body: {
            current_password: revokePassword,
            mfa_code: revokeMfaCode.trim(),
          },
          skipCache: true,
        }
      );
      setRevokeTarget(null);
      setRevokePassword('');
      setRevokeMfaCode('');
      await loadOwnerSettings();
      setSuccess(res.message);
    } catch (err: any) {
      setError(err?.message || 'Unable to revoke active session.');
    } finally {
      setLoading(false);
    }
  };

  const tabs = isOwner
    ? [
        { key: 'profile', label: 'My Profile & Password' },
        { key: 'business', label: 'Business Settings' },
        { key: 'backup', label: 'Sessions & Backup' },
      ]
    : [{ key: 'profile', label: 'My Profile & Password' }];

  return (
    <ScrollView
      style={styles.container}
      contentContainerStyle={styles.content}
      refreshControl={
        <RefreshControl
          refreshing={refreshing}
          onRefresh={async () => {
            setRefreshing(true);
            await refreshProfile();
            await loadOwnerSettings();
            setRefreshing(false);
          }}
          tintColor={COLORS.primary}
        />
      }
      keyboardShouldPersistTaps="handled"
    >
      <ScreenHeader
        section="Account"
        title={tab === 'business' ? 'Settings' : tab === 'backup' ? 'Sessions & Backup' : 'My Profile'}
        subtitle={
          tab === 'business'
            ? 'Configure business profile, timeouts, stock defaults, categories, and units.'
            : tab === 'backup'
            ? 'Manage active business login sessions and review signed backup history.'
            : 'Update your personal information and security password.'
        }
      />

      <FilterChips
        options={tabs}
        selected={tab}
        onSelect={(k) => {
          setTab(k as any);
          setError(null);
        }}
      />

      <BannerMessage type="error" message={error} onDismiss={() => setError(null)} />
      <BannerMessage type="success" message={success} onDismiss={() => setSuccess(null)} />

      {tab === 'profile' && (
        <>
          <View style={styles.card}>
            <Text style={styles.cardTitle}>Account Profile</Text>
            <Text style={styles.cardSub}>
              Username: @{user?.username} • Role: {user?.role_label}
            </Text>

            <View style={{ marginTop: 12 }}>
              <FormField label="Full Name" value={name} onChangeText={setName} required />
              <FormField
                label="Email Address"
                value={email}
                onChangeText={setEmail}
                keyboardType="email-address"
                required
              />
              <FormField
                label="Phone"
                value={phone}
                onChangeText={setPhone}
                keyboardType="phone-pad"
              />
              <PrimaryButton
                title="Update Profile"
                icon="save-outline"
                onPress={handleUpdateProfile}
                loading={loading}
              />
            </View>
          </View>

          <View style={styles.card}>
            <Text style={styles.cardTitle}>Change Password</Text>
            <Text style={[styles.cardSub, { marginBottom: 12 }]}>
              Minimum 12 characters with uppercase, lowercase, number, and symbol.
            </Text>
            <FormField
              label="Current Password"
              value={currentPassword}
              onChangeText={setCurrentPassword}
              secureTextEntry
              required
            />
            <FormField
              label="New Password"
              value={newPassword}
              onChangeText={setNewPassword}
              secureTextEntry
              required
            />
            <FormField
              label="Confirm New Password"
              value={confirmPassword}
              onChangeText={setConfirmPassword}
              secureTextEntry
              required
            />
            {user?.mfa_enabled && (
              <FormField
                label="Authenticator or Backup Code"
                value={passwordMfaCode}
                onChangeText={setPasswordMfaCode}
                placeholder="123456 or XXXX-XXXX"
                required
              />
            )}
            <PrimaryButton
              title="Change Password"
              icon="lock-closed-outline"
              onPress={handleUpdatePassword}
              loading={loading}
            />
          </View>

          <View style={styles.card}>
            <View style={styles.cardHeaderRow}>
              <Text style={styles.cardTitle}>Multi-Factor Authentication (2FA)</Text>
              <StatusBadge
                status={
                  user?.mfa_enabled
                    ? 'Active'
                    : user?.mfa_enrollment_required
                    ? 'Inactive'
                    : 'Not Enabled'
                }
              />
            </View>
            <Text style={[styles.cardSub, { marginBottom: 12 }]}>
              Protect sign-ins with time-based authenticator codes and single-use backup recovery codes.
            </Text>

            {user?.mfa_enabled ? (
              <>
                <Text style={[styles.cardSub, { color: COLORS.text, marginBottom: 10 }]}>
                  Remaining unused backup codes: {user.backup_codes_remaining ?? 0}
                </Text>
                <PrimaryButton
                  title="Regenerate Backup Codes"
                  variant="secondary"
                  icon="refresh-outline"
                  onPress={() => setRegenModalVisible(true)}
                  style={{ marginBottom: 8 }}
                />
                {!user.mfa_required ? (
                  <>
                    <PrimaryButton
                      title={disableMfaOpen ? 'Hide Disable MFA' : 'Disable MFA'}
                      variant="outline"
                      icon="shield-outline"
                      onPress={() => setDisableMfaOpen((v) => !v)}
                    />
                    {disableMfaOpen && (
                      <View style={{ marginTop: 12 }}>
                        <FormField
                          label="Current Password"
                          value={disableMfaPassword}
                          onChangeText={setDisableMfaPassword}
                          secureTextEntry
                          required
                        />
                        <FormField
                          label="Authenticator or Backup Code"
                          value={disableMfaCode}
                          onChangeText={setDisableMfaCode}
                          placeholder="123456 or XXXX-XXXX"
                          required
                        />
                        <PrimaryButton
                          title="Confirm Disable MFA"
                          variant="danger"
                          onPress={handleDisableMfa}
                          loading={loading}
                        />
                      </View>
                    )}
                  </>
                ) : (
                  <Text style={{ color: COLORS.warning, fontSize: 12, marginTop: 4 }}>
                    Multi-factor authentication is mandatory for this account and cannot be disabled.
                  </Text>
                )}
              </>
            ) : (
              <PrimaryButton
                title="Set Up Authenticator App MFA"
                icon="qr-code-outline"
                onPress={() => setMfaSetupVisible(true)}
              />
            )}
          </View>

          <PrimaryButton
            title="Sign Out of Account"
            icon="log-out-outline"
            variant="danger"
            onPress={() => setLogoutModal(true)}
            style={{ marginTop: 6 }}
          />
        </>
      )}

      {isOwner && tab === 'business' && (
        <>
          <View style={styles.card}>
            <Text style={styles.cardTitle}>Business Details &amp; Stock Defaults</Text>
            <Text style={[styles.cardSub, { marginBottom: 10 }]}>
              Update your shop contact details, auto sign-out timer, and default low-stock numbers.
            </Text>
            <FormField
              label="Business Name"
              value={businessName}
              onChangeText={setBusinessName}
              placeholder="e.g. Eustace Batchoy"
              required
            />
            <FormField
              label="Business Phone"
              value={bizPhone}
              onChangeText={setBizPhone}
              keyboardType="phone-pad"
            />
            <FormField
              label="Business Email"
              value={bizEmail}
              onChangeText={setBizEmail}
              keyboardType="email-address"
            />
            <FormField label="Shop Address" value={bizAddress} onChangeText={setBizAddress} />
            <FormField
              label="Auto Sign-Out After Inactive Minutes (5–240)"
              value={sessionTimeout}
              onChangeText={setSessionTimeout}
              keyboardType="numeric"
              required
            />
            <FormField
              label="Default Minimum Stock (Warn when below)"
              value={defaultMinStock}
              onChangeText={setDefaultMinStock}
              keyboardType="decimal-pad"
              required
            />
            <FormField
              label="Default Reorder Level (Suggested order point)"
              value={defaultReorder}
              onChangeText={setDefaultReorder}
              keyboardType="decimal-pad"
              required
            />
            <PrimaryButton
              title="Save Business Settings"
              onPress={handleUpdateBusinessSettings}
              loading={loading}
            />
          </View>

          <View style={styles.card}>
            <Text style={styles.cardTitle}>Quick Add Category & Measurement Unit</Text>
            <FormField
              label="New Category Name"
              value={newCategoryName}
              onChangeText={setNewCategoryName}
              placeholder="e.g. Condiments"
            />
            <PrimaryButton
              title="Add Category"
              variant="outline"
              onPress={handleCreateCategory}
              style={{ marginBottom: 14 }}
            />
            <FormField
              label="New Unit Name"
              value={newUnitName}
              onChangeText={setNewUnitName}
              placeholder="e.g. Liters"
            />
            <FormField
              label="Unit Short Name"
              value={newUnitShort}
              onChangeText={setNewUnitShort}
              placeholder="e.g. L"
            />
            <PrimaryButton title="Add Unit" variant="outline" onPress={handleCreateUnit} />
          </View>
        </>
      )}

      {isOwner && tab === 'backup' && (
        <>
          <View style={styles.card}>
            <Text style={styles.cardTitle}>Active Login Sessions &amp; Device Recovery</Text>
            <Text style={styles.cardSub}>
              Owner MFA Status: {systemInfo?.owner_mfa_status || 'Loading...'}
            </Text>

            {systemInfo && systemInfo.email_mfa_available === false ? (
              <View style={styles.smtpNoticeBox}>
                <Text style={styles.smtpNoticeText}>
                  {systemInfo.email_mfa_reason ||
                    'Email verification codes are unavailable because outbound email is not configured. Use Authenticator App MFA (works offline) or ask your System Administrator.'}
                </Text>
              </View>
            ) : (
              <PrimaryButton
                title="Send 6-Digit MFA Code to Email"
                variant="outline"
                icon="mail-outline"
                onPress={handleSendEmailMfaChallenge}
                loading={loading}
                style={{ marginTop: 10, marginBottom: 6 }}
              />
            )}

            <Text style={[styles.cardTitle, { marginTop: 12, marginBottom: 6 }]}>
              Active Sessions ({activeSessions.length})
            </Text>
            {activeSessions.length === 0 ? (
              <Text style={styles.cardSub}>No active sessions recorded.</Text>
            ) : (
              activeSessions.map((sessionItem) => (
                <View key={sessionItem.user_id} style={styles.sessionRow}>
                  <View style={{ flex: 1, marginRight: 10 }}>
                    <Text style={{ color: COLORS.text, fontSize: 13, fontWeight: '700' }}>
                      {sessionItem.username} ({sessionItem.name})
                    </Text>
                    <Text style={styles.cardSub}>{sessionItem.device_info}</Text>
                    <Text style={styles.cardSub}>Status: {sessionItem.status}</Text>
                  </View>
                  <TouchableOpacity
                    onPress={() => {
                      setRevokePassword('');
                      setRevokeMfaCode('');
                      setRevokeTarget(sessionItem);
                    }}
                    style={styles.revokeBtn}
                  >
                    <Text style={{ color: COLORS.danger, fontSize: 12, fontWeight: '700' }}>
                      Revoke
                    </Text>
                  </TouchableOpacity>
                </View>
              ))
            )}
          </View>

          <View style={styles.card}>
            <Text style={styles.cardTitle}>Business Backup &amp; Recovery History</Text>
            <Text style={[styles.cardSub, { marginBottom: 10 }]}>
              Export HMAC-signed business backups or restore verified snapshots from the Owner web dashboard. Technical server diagnostics are restricted to System Admin.
            </Text>
            {(backupData?.backup_history || []).length === 0 ? (
              <Text style={styles.cardSub}>No business backup events recorded yet.</Text>
            ) : (
              (backupData?.backup_history || []).map((entry: any) => (
                <View key={entry.id} style={styles.tableRow}>
                  <View style={{ flex: 1, marginRight: 8 }}>
                    <Text style={{ color: COLORS.text, fontSize: 12, fontWeight: '700' }}>
                      {entry.action === 'database_backup_restored'
                        ? 'Backup Restored'
                        : 'Signed Export Generated'}
                    </Text>
                    <Text style={styles.cardSub}>{entry.user_name}</Text>
                  </View>
                  <Text style={styles.cardSub}>
                    {entry.created_at ? new Date(entry.created_at).toLocaleDateString() : ''}
                  </Text>
                </View>
              ))
            )}
          </View>
        </>
      )}

      <MfaSetupModal
        visible={mfaSetupVisible}
        mandatory={Boolean(user?.mfa_required && !user?.mfa_enabled)}
        accountLabel={user?.username}
        onClose={() => setMfaSetupVisible(false)}
        onCompleted={async (res) => {
          setMfaSetupVisible(false);
          await refreshProfile();
          await loadOwnerSettings();
          setSuccess(res.message);
        }}
      />

      <RegenerateBackupCodesModal
        visible={regenModalVisible}
        accountLabel={user?.username}
        onClose={() => setRegenModalVisible(false)}
        onCompleted={async () => {
          await refreshProfile();
          setSuccess('Backup recovery codes regenerated. Old unused codes are no longer valid.');
        }}
      />

      <Modal
        visible={Boolean(revokeTarget)}
        transparent
        animationType="fade"
        onRequestClose={() => setRevokeTarget(null)}
      >
        <View style={styles.modalBackdrop}>
          <View style={styles.modalCard}>
            <View style={styles.cardHeaderRow}>
              <Text style={styles.cardTitle}>Revoke Active Session</Text>
              <TouchableOpacity onPress={() => setRevokeTarget(null)}>
                <Ionicons name="close" size={20} color={COLORS.textSecondary} />
              </TouchableOpacity>
            </View>
            <Text style={[styles.cardSub, { marginBottom: 12 }]}>
              Sign out @{revokeTarget?.username} from {revokeTarget?.device_info}?
            </Text>
            <FormField
              label="Owner/Admin Password"
              value={revokePassword}
              onChangeText={setRevokePassword}
              secureTextEntry
              required
            />
            <FormField
              label="MFA or Backup Code"
              value={revokeMfaCode}
              onChangeText={setRevokeMfaCode}
              placeholder="123456 or XXXX-XXXX"
              required
            />
            <PrimaryButton
              title="Verify & Revoke Session"
              variant="danger"
              onPress={handleRevokeSession}
              loading={loading}
            />
          </View>
        </View>
      </Modal>

      <ConfirmModal
        visible={logoutModal}
        title="Sign Out"
        message="Are you sure you want to sign out of your MyBatchoy account on this device?"
        confirmText="Sign Out"
        confirmVariant="danger"
        onConfirm={logout}
        onCancel={() => setLogoutModal(false)}
      />
    </ScrollView>
  );
};

const styles = StyleSheet.create({
  container: { flex: 1, backgroundColor: COLORS.background },
  content: { padding: 16, paddingBottom: 32 },
  card: {
    backgroundColor: COLORS.card,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: COLORS.border,
    padding: 15,
    marginBottom: 12,
  },
  cardTitle: { color: COLORS.text, fontSize: 15, fontWeight: '700', marginBottom: 4 },
  cardHeaderRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    marginBottom: 4,
  },
  cardSub: { color: COLORS.textSecondary, fontSize: 12, marginTop: 2 },
  smtpNoticeBox: {
    backgroundColor: 'rgba(255, 193, 7, 0.14)',
    borderWidth: 1,
    borderColor: COLORS.warning,
    borderRadius: 10,
    padding: 10,
    marginTop: 8,
  },
  smtpNoticeText: { color: COLORS.warning, fontSize: 12, lineHeight: 17 },
  sessionRow: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    paddingVertical: 10,
    borderBottomWidth: 1,
    borderBottomColor: COLORS.border,
  },
  revokeBtn: {
    borderWidth: 1,
    borderColor: COLORS.danger,
    borderRadius: 8,
    paddingHorizontal: 10,
    paddingVertical: 6,
  },
  modalBackdrop: {
    flex: 1,
    backgroundColor: COLORS.overlay,
    justifyContent: 'center',
    padding: 16,
  },
  modalCard: {
    backgroundColor: COLORS.card,
    borderRadius: 14,
    borderWidth: 1,
    borderColor: COLORS.border,
    padding: 16,
  },
  tableRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    paddingVertical: 6,
    borderBottomWidth: 1,
    borderBottomColor: COLORS.border,
  },
});

