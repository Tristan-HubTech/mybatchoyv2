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
import { apiRequest, generateIdempotencyKey } from '../services/api';
import { COLORS } from '../theme/colors';
import {
  AuditLogModel,
  BusinessAccessRequestModel,
  StockAdjustmentRequestModel,
  UserProfile,
} from '../types/models';
import {
  BannerMessage,
  ConfirmModal,
  EmptyState,
  FilterChips,
  FormField,
  PrimaryButton,
  ScreenHeader,
  SearchBar,
  SkeletonList,
  StatusBadge,
} from '../components/UI';

export interface StaffLaunchRequest {
  section: 'staff' | 'adjustments' | 'access' | 'audit';
  nonce: number;
}

const SECTION_TABS = [
  { key: 'staff', label: 'Staff Accounts' },
  { key: 'adjustments', label: 'Stock Approvals' },
  { key: 'access', label: 'Access Requests' },
  { key: 'audit', label: 'Activity History' },
];

export const StaffAuditScreen: React.FC<{
  launchRequest?: StaffLaunchRequest | null;
}> = ({ launchRequest }) => {
  const { user, refreshProfile } = useAuth();
  const [section, setSection] = useState<'staff' | 'adjustments' | 'access' | 'audit'>('staff');

  useEffect(() => {
    if (!launchRequest) return;
    setSection(launchRequest.section);
    setError(null);
  }, [launchRequest]);
  const [staffList, setStaffList] = useState<UserProfile[]>([]);
  const [adjustmentRequests, setAdjustmentRequests] = useState<StockAdjustmentRequestModel[]>([]);
  const [accessRequests, setAccessRequests] = useState<BusinessAccessRequestModel[]>([]);
  const [auditLogs, setAuditLogs] = useState<AuditLogModel[]>([]);

  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState('all');

  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [success, setSuccess] = useState<string | null>(null);

  // Staff Create/Edit Modal
  const [staffFormVisible, setStaffFormVisible] = useState(false);
  const [editingStaff, setEditingStaff] = useState<UserProfile | null>(null);
  const [name, setName] = useState('');
  const [username, setUsername] = useState('');
  const [email, setEmail] = useState('');
  const [phone, setPhone] = useState('');
  const [password, setPassword] = useState('');
  const [passwordConfirm, setPasswordConfirm] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [idempotencyKey, setIdempotencyKey] = useState(generateIdempotencyKey());

  // Password Reset Modal
  const [resetTarget, setResetTarget] = useState<UserProfile | null>(null);
  const [newPass, setNewPass] = useState('');
  const [newPassConfirm, setNewPassConfirm] = useState('');
  const [resetMfaCode, setResetMfaCode] = useState('');

  // Status Toggle Confirmation
  const [statusTarget, setStatusTarget] = useState<UserProfile | null>(null);

  // Stock Adjustment Approval Modal
  const [adjTarget, setAdjTarget] = useState<StockAdjustmentRequestModel | null>(null);
  const [adjAction, setAdjAction] = useState<'approve' | 'reject'>('approve');
  const [adjReviewNotes, setAdjReviewNotes] = useState('');

  // Business Access Request Review Modal
  const [accessTarget, setAccessTarget] = useState<BusinessAccessRequestModel | null>(null);
  const [accessAction, setAccessAction] = useState<'approve' | 'reject' | 'revoke'>('approve');
  const [accessPassword, setAccessPassword] = useState('');
  const [accessReviewNotes, setAccessReviewNotes] = useState('');

  const loadData = useCallback(
    async (isRefresh = false) => {
      if (isRefresh) setRefreshing(true);
      else setLoading(true);
      setError(null);

      try {
        if (section === 'staff') {
          const res = await apiRequest<{ staff: UserProfile[] }>('/staff', {
            params: {
              search: search.trim() || undefined,
              status: statusFilter !== 'all' ? statusFilter : undefined,
            },
          });
          setStaffList(res.staff);
        } else if (section === 'adjustments') {
          const res = await apiRequest<{ adjustment_requests: StockAdjustmentRequestModel[] }>(
            '/adjustment-requests'
          );
          setAdjustmentRequests(res.adjustment_requests || []);
        } else if (section === 'access') {
          const res = await apiRequest<{ access_requests: BusinessAccessRequestModel[] }>(
            '/access-requests'
          );
          setAccessRequests(res.access_requests || []);
        } else {
          const res = await apiRequest<{ logs: AuditLogModel[] }>('/audit-logs', {
            params: { search: search.trim() || undefined },
          });
          setAuditLogs(res.logs);
        }
      } catch (err: any) {
        setError(err?.message || 'Failed to load data.');
      } finally {
        setLoading(false);
        setRefreshing(false);
      }
    },
    [section, search, statusFilter]
  );

  useEffect(() => {
    loadData();
  }, [loadData]);

  const openStaffForm = (member?: UserProfile) => {
    setEditingStaff(member || null);
    setName(member?.name || '');
    setUsername(member?.username || '');
    setEmail(member?.email || '');
    setPhone(member?.phone || '');
    setPassword('');
    setPasswordConfirm('');
    setIdempotencyKey(generateIdempotencyKey());
    setStaffFormVisible(true);
  };

  const handleSaveStaff = async () => {
    if (!name.trim() || !username.trim() || !email.trim()) {
      setError('Name, username, and email are required.');
      return;
    }
    setSubmitting(true);
    setError(null);
    try {
      if (editingStaff) {
        await apiRequest(`/staff/${editingStaff.id}`, {
          method: 'PUT',
          idempotencyKey,
          body: {
            name: name.trim(),
            username: username.trim(),
            email: email.trim(),
            phone: phone.trim() || null,
          },
        });
        setSuccess('Staff account updated.');
      } else {
        await apiRequest('/staff', {
          method: 'POST',
          idempotencyKey,
          body: {
            name: name.trim(),
            username: username.trim(),
            email: email.trim(),
            phone: phone.trim() || null,
            password,
            password_confirmation: passwordConfirm,
            is_active: true,
          },
        });
        setSuccess('Staff account created.');
      }
      setStaffFormVisible(false);
      await loadData(true);
    } catch (err: any) {
      setError(err?.message || 'Failed to save staff account.');
    } finally {
      setSubmitting(false);
    }
  };

  const handleToggleStatus = async () => {
    if (!statusTarget) return;
    setSubmitting(true);
    setError(null);
    try {
      await apiRequest(`/staff/${statusTarget.id}/status`, {
        method: 'PATCH',
        body: { is_active: !statusTarget.is_active },
      });
      setSuccess(
        `Staff account ${!statusTarget.is_active ? 'activated' : 'deactivated'} successfully.`
      );
      setStatusTarget(null);
      await loadData(true);
    } catch (err: any) {
      setError(err?.message || 'Unable to update staff status.');
    } finally {
      setSubmitting(false);
    }
  };

  const handleResetStaffPassword = async () => {
    if (!resetTarget) return;
    if (user?.mfa_enabled && !resetMfaCode.trim()) {
      setError('Enter your 6-digit Authenticator code or backup recovery code.');
      return;
    }
    setSubmitting(true);
    setError(null);
    try {
      const payload: Record<string, string> = {
        password: newPass,
        password_confirmation: newPassConfirm,
      };
      if (user?.mfa_enabled) {
        payload.mfa_code = resetMfaCode.trim();
      }
      await apiRequest(`/staff/${resetTarget.id}/password`, {
        method: 'PUT',
        body: payload,
      });
      await refreshProfile();
      setSuccess(`Password reset for ${resetTarget.name}. Active mobile sessions revoked.`);
      setResetTarget(null);
      setNewPass('');
      setNewPassConfirm('');
      setResetMfaCode('');
    } catch (err: any) {
      setError(err?.message || 'Password reset failed.');
    } finally {
      setSubmitting(false);
    }
  };

  const handleReviewAdjustment = async () => {
    if (!adjTarget) return;
    setSubmitting(true);
    setError(null);
    try {
      const res = await apiRequest<{ message: string }>(
        `/adjustment-requests/${adjTarget.id}/${adjAction}`,
        {
          method: 'POST',
          idempotencyKey: generateIdempotencyKey(),
          body: { review_notes: adjReviewNotes.trim() || null },
        }
      );
      setSuccess(res.message);
      setAdjTarget(null);
      setAdjReviewNotes('');
      await loadData(true);
    } catch (err: any) {
      setError(err?.message || 'Failed to review adjustment request.');
    } finally {
      setSubmitting(false);
    }
  };

  const handleAccessRequestAction = async () => {
    if (!accessTarget) return;
    if ((accessAction === 'approve' || accessAction === 'revoke') && !accessPassword) {
      setError('Enter your Owner password to confirm this access decision.');
      return;
    }
    setSubmitting(true);
    setError(null);
    try {
      const body =
        accessAction === 'reject'
          ? { review_notes: accessReviewNotes.trim() || null }
          : accessAction === 'approve'
          ? {
              current_password: accessPassword,
              review_notes: accessReviewNotes.trim() || null,
            }
          : { current_password: accessPassword };

      const res = await apiRequest<{ message: string }>(
        `/access-requests/${accessTarget.id}/${accessAction}`,
        {
          method: 'POST',
          idempotencyKey: generateIdempotencyKey(),
          body,
        }
      );
      setSuccess(res.message);
      setAccessTarget(null);
      setAccessPassword('');
      setAccessReviewNotes('');
      await loadData(true);
    } catch (err: any) {
      setError(err?.message || 'Failed to process access request.');
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <View style={styles.container}>
      <ScrollView
        contentContainerStyle={styles.content}
        refreshControl={
          <RefreshControl
            refreshing={refreshing}
            onRefresh={() => loadData(true)}
            tintColor={COLORS.primary}
          />
        }
      >
        <ScreenHeader
          section="Administration"
          title={
            section === 'staff'
              ? 'Staff Management'
              : section === 'adjustments'
              ? 'Stock Approvals'
              : section === 'access'
              ? 'Access Requests'
              : 'Audit Logs'
          }
          subtitle={
            section === 'staff'
              ? 'Manage staff access, reset passwords, and add new team accounts.'
              : section === 'adjustments'
              ? 'Approve or reject shelf counts and stock adjustment requests submitted by staff.'
              : section === 'access'
              ? 'Review temporary System Admin requests to view business data.'
              : 'Read-only trail of stock changes, purchases, and security actions.'
          }
        />

        <FilterChips
          options={SECTION_TABS}
          selected={section}
          onSelect={(k) => {
            setSection(k as 'staff' | 'adjustments' | 'access' | 'audit');
            setSearch('');
            setError(null);
          }}
        />

        <BannerMessage type="error" message={error} onDismiss={() => setError(null)} />
        <BannerMessage type="success" message={success} onDismiss={() => setSuccess(null)} />

        {section === 'staff' ? (
          <>
            <View style={styles.topRow}>
              <Text style={styles.heading}>Staff Accounts ({staffList.length})</Text>
              <PrimaryButton
                title="Add Staff"
                icon="person-add-outline"
                onPress={() => openStaffForm()}
                style={{ minHeight: 38, paddingVertical: 6 }}
              />
            </View>

            <SearchBar
              value={search}
              onChangeText={setSearch}
              placeholder="Search staff name, username, or email..."
            />

            <FilterChips
              options={[
                { key: 'all', label: 'All Staff' },
                { key: 'active', label: 'Active' },
                { key: 'inactive', label: 'Inactive' },
              ]}
              selected={statusFilter}
              onSelect={setStatusFilter}
            />

            {loading && staffList.length === 0 ? (
              <SkeletonList count={4} height={95} />
            ) : staffList.length === 0 ? (
              <EmptyState icon="people-outline" title="No staff accounts found" />
            ) : (
              staffList.map((member) => (
                <View key={member.id} style={styles.card}>
                  <View style={styles.rowBetween}>
                    <View style={{ flex: 1 }}>
                      <Text style={styles.cardTitle}>{member.name}</Text>
                      <Text style={styles.cardSub}>
                        @{member.username} • {member.email}
                      </Text>
                    </View>
                    <StatusBadge status={member.is_active ? 'Available' : 'Inactive'} />
                  </View>

                  <View style={styles.staffActionRow}>
                    <TouchableOpacity
                      style={styles.smallBtn}
                      onPress={() => openStaffForm(member)}
                    >
                      <Ionicons name="create-outline" size={16} color={COLORS.text} />
                      <Text style={styles.smallBtnText}>Edit</Text>
                    </TouchableOpacity>

                    <TouchableOpacity
                      style={styles.smallBtn}
                      onPress={() => {
                        setResetTarget(member);
                        setNewPass('');
                        setNewPassConfirm('');
                        setResetMfaCode('');
                      }}
                    >
                      <Ionicons name="key-outline" size={16} color={COLORS.secondary} />
                      <Text style={[styles.smallBtnText, { color: COLORS.secondary }]}>
                        Reset Password
                      </Text>
                    </TouchableOpacity>

                    <TouchableOpacity
                      style={styles.smallBtn}
                      onPress={() => setStatusTarget(member)}
                    >
                      <Ionicons
                        name={member.is_active ? 'ban-outline' : 'checkmark-circle-outline'}
                        size={16}
                        color={member.is_active ? COLORS.danger : COLORS.success}
                      />
                      <Text
                        style={[
                          styles.smallBtnText,
                          { color: member.is_active ? COLORS.danger : COLORS.success },
                        ]}
                      >
                        {member.is_active ? 'Disable Account' : 'Enable Account'}
                      </Text>
                    </TouchableOpacity>
                  </View>
                </View>
              ))
            )}
          </>
        ) : section === 'adjustments' ? (
          <>
            <Text style={[styles.heading, { marginBottom: 4 }]}>
              Stock Adjustment &amp; Count Requests ({adjustmentRequests.length})
            </Text>
            <Text style={[styles.cardSub, { marginBottom: 10 }]}>
              Approving a request immediately updates stock quantity and records a permanent adjustment log.
            </Text>
            {loading && adjustmentRequests.length === 0 ? (
              <SkeletonList count={4} height={96} />
            ) : adjustmentRequests.length === 0 ? (
              <EmptyState
                icon="checkmark-done-outline"
                title="No adjustment requests"
                subtitle="Staff count requests needing Owner review appear here."
              />
            ) : (
              adjustmentRequests.map((req) => {
                const unit = req.inventory_item?.unit?.short_name || 'units';
                return (
                  <View key={req.id} style={styles.card}>
                    <View style={styles.rowBetween}>
                      <View style={{ flex: 1, paddingRight: 8 }}>
                        <Text style={styles.cardTitle}>
                          {req.inventory_item?.name || `Item #${req.inventory_item_id}`}
                        </Text>
                        <Text style={styles.cardSub}>
                          By {req.requester?.name || 'Staff'} •{' '}
                          {req.request_type === 'stock_count' ? 'Physical Count' : 'Adjustment'}
                        </Text>
                      </View>
                      <StatusBadge
                        status={req.status}
                        label={req.status.toUpperCase()}
                      />
                    </View>
                    <Text style={[styles.cardSub, { color: COLORS.text, marginTop: 6 }]}>
                      Before: {req.previous_quantity} {unit} → Counted: {req.counted_quantity} {unit}
                    </Text>
                    <Text style={styles.cardSub}>Reason: {req.reason}</Text>
                    {req.review_notes ? (
                      <Text style={[styles.cardSub, { color: COLORS.secondary }]}>
                        Owner Note: {req.review_notes}
                      </Text>
                    ) : null}
                    {req.status === 'pending' && (
                      <View style={styles.staffActionRow}>
                        <TouchableOpacity
                          style={styles.smallBtn}
                          onPress={() => {
                            setAdjTarget(req);
                            setAdjAction('approve');
                            setAdjReviewNotes('');
                          }}
                        >
                          <Ionicons name="checkmark-circle-outline" size={16} color={COLORS.success} />
                          <Text style={[styles.smallBtnText, { color: COLORS.success }]}>
                            Approve &amp; Apply
                          </Text>
                        </TouchableOpacity>
                        <TouchableOpacity
                          style={styles.smallBtn}
                          onPress={() => {
                            setAdjTarget(req);
                            setAdjAction('reject');
                            setAdjReviewNotes('');
                          }}
                        >
                          <Ionicons name="close-circle-outline" size={16} color={COLORS.danger} />
                          <Text style={[styles.smallBtnText, { color: COLORS.danger }]}>
                            Reject
                          </Text>
                        </TouchableOpacity>
                      </View>
                    )}
                  </View>
                );
              })
            )}
          </>
        ) : section === 'access' ? (
          <>
            <Text style={[styles.heading, { marginBottom: 4 }]}>
              System Admin Business Access ({accessRequests.length})
            </Text>
            <Text style={[styles.cardSub, { marginBottom: 10 }]}>
              Grant or revoke temporary, time-limited inspection access requested by System Admins.
            </Text>
            {loading && accessRequests.length === 0 ? (
              <SkeletonList count={4} height={96} />
            ) : accessRequests.length === 0 ? (
              <EmptyState
                icon="shield-half-outline"
                title="No admin access requests"
                subtitle="Requests from System Admin for temporary business access appear here."
              />
            ) : (
              accessRequests.map((req) => (
                <View key={req.id} style={styles.card}>
                  <View style={styles.rowBetween}>
                    <View style={{ flex: 1, paddingRight: 8 }}>
                      <Text style={styles.cardTitle}>
                        {req.system_admin?.name || `Admin #${req.system_admin_id}`}
                      </Text>
                      <Text style={styles.cardSub}>
                        Scope: {req.scope} • Duration: {req.duration_minutes} mins
                      </Text>
                    </View>
                    <StatusBadge
                      status={req.status}
                      label={req.status.toUpperCase()}
                    />
                  </View>
                  <Text style={[styles.cardSub, { color: COLORS.text, marginTop: 6 }]}>
                    Reason: {req.reason}
                  </Text>
                  {req.expires_at && (
                    <Text style={styles.cardSub}>
                      Expires: {new Date(req.expires_at).toLocaleString()}
                    </Text>
                  )}
                  {req.review_notes ? (
                    <Text style={[styles.cardSub, { color: COLORS.secondary }]}>
                      Review Note: {req.review_notes}
                    </Text>
                  ) : null}

                  {req.status === 'pending' && (
                    <View style={styles.staffActionRow}>
                      <TouchableOpacity
                        style={styles.smallBtn}
                        onPress={() => {
                          setAccessTarget(req);
                          setAccessAction('approve');
                          setAccessPassword('');
                          setAccessReviewNotes('');
                        }}
                      >
                        <Ionicons name="checkmark-circle-outline" size={16} color={COLORS.success} />
                        <Text style={[styles.smallBtnText, { color: COLORS.success }]}>
                          Approve Grant
                        </Text>
                      </TouchableOpacity>
                      <TouchableOpacity
                        style={styles.smallBtn}
                        onPress={() => {
                          setAccessTarget(req);
                          setAccessAction('reject');
                          setAccessPassword('');
                          setAccessReviewNotes('');
                        }}
                      >
                        <Ionicons name="close-circle-outline" size={16} color={COLORS.danger} />
                        <Text style={[styles.smallBtnText, { color: COLORS.danger }]}>Reject</Text>
                      </TouchableOpacity>
                    </View>
                  )}

                  {req.status === 'approved' && !req.revoked_at && (
                    <View style={styles.staffActionRow}>
                      <TouchableOpacity
                        style={styles.smallBtn}
                        onPress={() => {
                          setAccessTarget(req);
                          setAccessAction('revoke');
                          setAccessPassword('');
                          setAccessReviewNotes('');
                        }}
                      >
                        <Ionicons name="ban-outline" size={16} color={COLORS.danger} />
                        <Text style={[styles.smallBtnText, { color: COLORS.danger }]}>
                          Revoke Access Now
                        </Text>
                      </TouchableOpacity>
                    </View>
                  )}
                </View>
              ))
            )}
          </>
        ) : (
          <>
            <Text style={[styles.heading, { marginBottom: 4 }]}>
              Activity History
            </Text>
            <Text style={[styles.cardSub, { marginBottom: 10 }]}>
              Permanent record of logins, staff changes, and inventory updates. Records cannot be edited or deleted.
            </Text>
            <SearchBar
              value={search}
              onChangeText={setSearch}
              placeholder="Search person, action, or details..."
            />

            {loading && auditLogs.length === 0 ? (
              <SkeletonList count={5} height={82} />
            ) : auditLogs.length === 0 ? (
              <EmptyState icon="shield-checkmark-outline" title="No activity history found" />
            ) : (
              auditLogs.map((log) => (
                <View key={log.id} style={styles.card}>
                  <View style={styles.rowBetween}>
                    <Text style={[styles.cardTitle, { color: COLORS.secondary }]}>
                      {log.action}
                    </Text>
                    <Text style={styles.cardSub}>
                      {log.created_at ? new Date(log.created_at).toLocaleString() : ''}
                    </Text>
                  </View>
                  <Text style={[styles.cardSub, { color: COLORS.text, marginTop: 4 }]}>
                    {log.details}
                  </Text>
                  <Text style={styles.cardSub}>
                    User: {log.user_name} {log.ip_address ? `• IP: ${log.ip_address}` : ''}
                  </Text>
                </View>
              ))
            )}
          </>
        )}
      </ScrollView>

      {/* Add/Edit Staff Modal */}
      <Modal
        visible={staffFormVisible}
        transparent
        animationType="slide"
        onRequestClose={() => setStaffFormVisible(false)}
      >
        <View style={styles.modalBackdrop}>
          <View style={styles.modalSheet}>
            <ScrollView keyboardShouldPersistTaps="handled">
              <View style={[styles.rowBetween, { marginBottom: 12 }]}>
                <Text style={styles.heading}>
                  {editingStaff ? 'Edit Staff Account' : 'Add Staff Account'}
                </Text>
                <TouchableOpacity onPress={() => setStaffFormVisible(false)}>
                  <Ionicons name="close-circle" size={26} color={COLORS.textSecondary} />
                </TouchableOpacity>
              </View>
              <FormField label="Full Name" value={name} onChangeText={setName} required />
              <FormField label="Username" value={username} onChangeText={setUsername} required />
              <FormField
                label="Email"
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
              {!editingStaff && (
                <>
                  <FormField
                    label="Password (min 12 chars, upper/lower, number, symbol)"
                    value={password}
                    onChangeText={setPassword}
                    secureTextEntry
                    required
                  />
                  <FormField
                    label="Confirm Password"
                    value={passwordConfirm}
                    onChangeText={setPasswordConfirm}
                    secureTextEntry
                    required
                  />
                </>
              )}
              <PrimaryButton
                title={editingStaff ? 'Save Changes' : 'Create Staff Account'}
                onPress={handleSaveStaff}
                loading={submitting}
              />
            </ScrollView>
          </View>
        </View>
      </Modal>

      {/* Reset Staff Password Modal */}
      <Modal
        visible={!!resetTarget}
        transparent
        animationType="fade"
        onRequestClose={() => setResetTarget(null)}
      >
        <View style={styles.modalBackdrop}>
          <View style={styles.modalSheet}>
            <Text style={styles.heading}>Reset Password: {resetTarget?.name}</Text>
            <Text style={[styles.cardSub, { marginVertical: 8 }]}>
              Resetting a staff password immediately invalidates their active web and mobile
              sessions.
            </Text>
            <FormField
              label="New Password (min 12 chars, mixed case, number, symbol)"
              value={newPass}
              onChangeText={setNewPass}
              secureTextEntry
              required
            />
            <FormField
              label="Confirm New Password"
              value={newPassConfirm}
              onChangeText={setNewPassConfirm}
              secureTextEntry
              required
            />
            {user?.mfa_enabled && (
              <FormField
                label="Owner Authenticator or Backup Code"
                value={resetMfaCode}
                onChangeText={setResetMfaCode}
                placeholder="123456 or XXXX-XXXX"
                required
              />
            )}
            <View style={{ flexDirection: 'row', marginTop: 8 }}>
              <PrimaryButton
                title="Cancel"
                variant="outline"
                onPress={() => {
                  setResetTarget(null);
                  setResetMfaCode('');
                }}
                style={{ flex: 1, marginRight: 8 }}
              />
              <PrimaryButton
                title="Reset Password"
                variant="danger"
                onPress={handleResetStaffPassword}
                loading={submitting}
                style={{ flex: 1 }}
              />
            </View>
          </View>
        </View>
      </Modal>

      <ConfirmModal
        visible={!!statusTarget}
        title={statusTarget?.is_active ? 'Disable Staff Account?' : 'Enable Staff Account?'}
        message={
          statusTarget?.is_active
            ? `Warning: Disabling ${statusTarget.name} will sign them out immediately and block access until enabled again.`
            : `Allow ${statusTarget?.name} to sign in and use MyBatchoy again?`
        }
        confirmText={statusTarget?.is_active ? 'Yes, Disable' : 'Yes, Enable'}
        confirmVariant={statusTarget?.is_active ? 'danger' : 'primary'}
        loading={submitting}
        onConfirm={handleToggleStatus}
        onCancel={() => setStatusTarget(null)}
      />

      {/* Adjustment Request Review Modal */}
      <Modal
        visible={!!adjTarget}
        transparent
        animationType="slide"
        onRequestClose={() => setAdjTarget(null)}
      >
        <View style={styles.modalBackdrop}>
          <View style={styles.modalSheet}>
            <View style={[styles.rowBetween, { marginBottom: 10 }]}>
              <Text style={styles.heading}>
                {adjAction === 'approve' ? 'Approve Stock Request' : 'Reject Stock Request'}
              </Text>
              <TouchableOpacity onPress={() => setAdjTarget(null)}>
                <Ionicons name="close-circle" size={26} color={COLORS.textSecondary} />
              </TouchableOpacity>
            </View>
            {adjTarget && (
              <Text style={[styles.cardSub, { marginBottom: 12, color: COLORS.text }]}>
                {adjTarget.inventory_item?.name}: {adjTarget.previous_quantity} →{' '}
                {adjTarget.counted_quantity}{' '}
                {adjTarget.inventory_item?.unit?.short_name || 'units'}
              </Text>
            )}
            <FormField
              label="Owner Review Note (Optional)"
              value={adjReviewNotes}
              onChangeText={setAdjReviewNotes}
              placeholder="Reason or note for staff..."
              multiline
            />
            <PrimaryButton
              title={adjAction === 'approve' ? 'Confirm Approval' : 'Confirm Rejection'}
              variant={adjAction === 'reject' ? 'danger' : 'primary'}
              onPress={handleReviewAdjustment}
              loading={submitting}
            />
          </View>
        </View>
      </Modal>

      {/* Access Request Decision Modal */}
      <Modal
        visible={!!accessTarget}
        transparent
        animationType="slide"
        onRequestClose={() => setAccessTarget(null)}
      >
        <View style={styles.modalBackdrop}>
          <View style={styles.modalSheet}>
            <View style={[styles.rowBetween, { marginBottom: 10 }]}>
              <Text style={styles.heading}>
                {accessAction === 'approve'
                  ? 'Approve Admin Access'
                  : accessAction === 'revoke'
                  ? 'Revoke Active Access'
                  : 'Reject Access Request'}
              </Text>
              <TouchableOpacity onPress={() => setAccessTarget(null)}>
                <Ionicons name="close-circle" size={26} color={COLORS.textSecondary} />
              </TouchableOpacity>
            </View>
            {accessTarget && (
              <Text style={[styles.cardSub, { marginBottom: 12, color: COLORS.text }]}>
                {accessTarget.system_admin?.name || 'System Admin'} • {accessTarget.scope} (
                {accessTarget.duration_minutes}m)
              </Text>
            )}
            {(accessAction === 'approve' || accessAction === 'revoke') && (
              <FormField
                label="Owner Current Password"
                value={accessPassword}
                onChangeText={setAccessPassword}
                secureTextEntry
                required
              />
            )}
            {accessAction !== 'revoke' && (
              <FormField
                label="Review Note (Optional)"
                value={accessReviewNotes}
                onChangeText={setAccessReviewNotes}
                placeholder="Notes for audit log..."
                multiline
              />
            )}
            <PrimaryButton
              title={
                accessAction === 'approve'
                  ? 'Verify & Approve Grant'
                  : accessAction === 'revoke'
                  ? 'Verify & Revoke Grant'
                  : 'Confirm Reject'
              }
              variant={accessAction === 'approve' ? 'primary' : 'danger'}
              onPress={handleAccessRequestAction}
              loading={submitting}
            />
          </View>
        </View>
      </Modal>
    </View>
  );
};

const styles = StyleSheet.create({
  container: { flex: 1, backgroundColor: COLORS.background },
  content: { padding: 16, paddingBottom: 32 },
  topRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    marginBottom: 10,
  },
  heading: { color: COLORS.text, fontSize: 17, fontWeight: '700' },
  card: {
    backgroundColor: COLORS.card,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: COLORS.border,
    padding: 14,
    marginBottom: 9,
  },
  rowBetween: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
  },
  cardTitle: { color: COLORS.text, fontSize: 14, fontWeight: '700' },
  cardSub: { color: COLORS.textSecondary, fontSize: 12, marginTop: 2 },
  staffActionRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    marginTop: 12,
    paddingTop: 10,
    borderTopWidth: 1,
    borderTopColor: COLORS.border,
  },
  smallBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingVertical: 4,
    paddingHorizontal: 8,
  },
  smallBtnText: {
    color: COLORS.text,
    fontSize: 12,
    fontWeight: '600',
    marginLeft: 4,
  },
  modalBackdrop: {
    flex: 1,
    backgroundColor: COLORS.overlay,
    justifyContent: 'flex-end',
  },
  modalSheet: {
    backgroundColor: COLORS.card,
    borderTopLeftRadius: 18,
    borderTopRightRadius: 18,
    borderWidth: 1,
    borderColor: COLORS.border,
    padding: 18,
    maxHeight: '85%',
  },
});

