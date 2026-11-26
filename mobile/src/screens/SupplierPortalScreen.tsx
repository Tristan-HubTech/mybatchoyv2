import React, { useCallback, useEffect, useMemo, useState } from 'react';
import {
  Modal,
  RefreshControl,
  SafeAreaView,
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
  BannerMessage,
  ConfirmModal,
  EmptyState,
  FilterChips,
  FormField,
  MetricCard,
  PrimaryButton,
  ScreenHeader,
  SkeletonList,
  StatusBadge,
} from '../components/UI';
import { MfaSetupModal } from '../components/MfaSetupModal';
import { RegenerateBackupCodesModal } from '../components/RegenerateBackupCodesModal';

interface SupplierOrderLine {
  item_name: string | null;
  unit: string;
  quantity: number;
  unit_cost: number;
  total_cost: number;
}

interface SupplierOrder {
  id: number;
  purchase_number: string;
  purchase_date: string | null;
  supplier_status: 'pending' | 'confirmed' | 'rejected';
  delivery_status: string;
  invoice_number: string | null;
  delivery_notes: string | null;
  received_in_inventory: boolean;
  total_amount: number;
  items: SupplierOrderLine[];
}

interface SupplierProfileInfo {
  id: number;
  name: string;
  contact_person: string | null;
  phone: string | null;
  email: string | null;
  address: string | null;
}

type ValidDeliveryStatus = 'preparing' | 'in_transit' | 'delivered';

function toEditableDeliveryStatus(raw?: string | null): ValidDeliveryStatus {
  if (raw === 'in_transit' || raw === 'delivered' || raw === 'preparing') {
    return raw;
  }
  return 'preparing';
}

export const SupplierPortalScreen: React.FC = () => {
  const { user, logout, refreshProfile } = useAuth();
  const [tab, setTab] = useState<'orders' | 'profile'>('orders');
  const [statusFilter, setStatusFilter] = useState<string>('all');

  const [supplier, setSupplier] = useState<SupplierProfileInfo | null>(null);
  const [orders, setOrders] = useState<SupplierOrder[]>([]);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [success, setSuccess] = useState<string | null>(null);

  // Reject / Delivery modals
  const [confirmTarget, setConfirmTarget] = useState<SupplierOrder | null>(null);
  const [rejectTarget, setRejectTarget] = useState<SupplierOrder | null>(null);
  const [rejectReason, setRejectReason] = useState('');
  const [deliveryTarget, setDeliveryTarget] = useState<SupplierOrder | null>(null);
  const [deliveryStatus, setDeliveryStatus] = useState<ValidDeliveryStatus>('preparing');
  const [invoiceNumber, setInvoiceNumber] = useState('');
  const [deliveryNotes, setDeliveryNotes] = useState('');

  // Contact form
  const [contactPerson, setContactPerson] = useState('');
  const [phone, setPhone] = useState('');
  const [email, setEmail] = useState('');
  const [address, setAddress] = useState('');

  // Account Password & MFA
  const [currentPassword, setCurrentPassword] = useState('');
  const [newPassword, setNewPassword] = useState('');
  const [confirmPassword, setConfirmPassword] = useState('');
  const [passwordMfaCode, setPasswordMfaCode] = useState('');
  const [mfaSetupVisible, setMfaSetupVisible] = useState(false);
  const [regenModalVisible, setRegenModalVisible] = useState(false);

  const [logoutVisible, setLogoutVisible] = useState(false);

  const loadData = useCallback(async (isRefresh = false) => {
    if (isRefresh) setRefreshing(true);
    else setLoading(true);
    setError(null);
    try {
      const res = await apiRequest<{
        supplier: SupplierProfileInfo;
        orders: SupplierOrder[];
      }>('/supplier/orders', { skipCache: true });
      setSupplier(res.supplier);
      setOrders(res.orders || []);
      setContactPerson(res.supplier?.contact_person || '');
      setPhone(res.supplier?.phone || '');
      setEmail(res.supplier?.email || '');
      setAddress(res.supplier?.address || '');
    } catch (err: any) {
      setError(err?.message || 'Unable to load supplier orders.');
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  }, []);

  useEffect(() => {
    loadData();
  }, [loadData]);

  const kpis = useMemo(() => {
    const pending = orders.filter((o) => o.supplier_status === 'pending').length;
    const activeDeliveries = orders.filter(
      (o) =>
        o.supplier_status === 'confirmed' &&
        (o.delivery_status === 'preparing' || o.delivery_status === 'in_transit')
    ).length;
    const delivered = orders.filter((o) => o.delivery_status === 'delivered').length;
    return { pending, activeDeliveries, delivered, total: orders.length };
  }, [orders]);

  const filteredOrders = orders.filter((o) => {
    if (statusFilter === 'all') return true;
    if (statusFilter === 'delivered') return o.delivery_status === 'delivered';
    return o.supplier_status === statusFilter;
  });

  const handleConfirmOrder = async () => {
    if (!confirmTarget) return;
    setSubmitting(true);
    setError(null);
    try {
      const res = await apiRequest<{ message: string }>(
        `/supplier/orders/${confirmTarget.id}/confirm`,
        {
          method: 'POST',
          idempotencyKey: generateIdempotencyKey(),
        }
      );
      setSuccess(res.message);
      setConfirmTarget(null);
      await loadData(true);
    } catch (err: any) {
      setError(err?.message || 'Failed to confirm order.');
    } finally {
      setSubmitting(false);
    }
  };

  const handleRejectOrder = async () => {
    if (!rejectTarget) return;
    if (!rejectReason.trim()) {
      setError('Enter a reason for rejecting this Purchase Order.');
      return;
    }
    setSubmitting(true);
    setError(null);
    try {
      const res = await apiRequest<{ message: string }>(
        `/supplier/orders/${rejectTarget.id}/reject`,
        {
          method: 'POST',
          idempotencyKey: generateIdempotencyKey(),
          body: { delivery_notes: rejectReason.trim() },
        }
      );
      setSuccess(res.message);
      setRejectTarget(null);
      setRejectReason('');
      await loadData(true);
    } catch (err: any) {
      setError(err?.message || 'Failed to reject order.');
    } finally {
      setSubmitting(false);
    }
  };

  const handleUpdateDelivery = async () => {
    if (!deliveryTarget) return;
    setSubmitting(true);
    setError(null);
    try {
      const res = await apiRequest<{ message: string }>(
        `/supplier/orders/${deliveryTarget.id}/delivery`,
        {
          method: 'PATCH',
          idempotencyKey: generateIdempotencyKey(),
          body: {
            delivery_status: deliveryStatus,
            invoice_number: invoiceNumber.trim() || null,
            delivery_notes: deliveryNotes.trim() || null,
          },
        }
      );
      setSuccess(res.message);
      setDeliveryTarget(null);
      await loadData(true);
    } catch (err: any) {
      setError(err?.message || 'Failed to update delivery.');
    } finally {
      setSubmitting(false);
    }
  };

  const handleSaveProfile = async () => {
    setSubmitting(true);
    setError(null);
    setSuccess(null);
    try {
      const res = await apiRequest<{ message: string }>('/supplier/profile', {
        method: 'PUT',
        idempotencyKey: generateIdempotencyKey(),
        body: {
          contact_person: contactPerson.trim() || null,
          phone: phone.trim() || null,
          email: email.trim() || null,
          address: address.trim() || null,
        },
      });
      setSuccess(res.message || 'Supplier contact profile updated.');
      await loadData(true);
    } catch (err: any) {
      setError(err?.message || 'Unable to save supplier contact profile.');
    } finally {
      setSubmitting(false);
    }
  };

  const handleChangePassword = async () => {
    if (!currentPassword || !newPassword) {
      setError('Enter your current password and new password.');
      return;
    }
    if (user?.mfa_enabled && !passwordMfaCode.trim()) {
      setError('Enter your 6-digit Authenticator code or a backup recovery code.');
      return;
    }
    setSubmitting(true);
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
      setSuccess(res.message || 'Password updated.');
    } catch (err: any) {
      setError(err?.message || 'Unable to change password.');
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <SafeAreaView style={styles.container}>
      <View style={styles.topBar}>
        <View style={{ flex: 1 }}>
          <Text style={styles.brandLabel}>SUPPLIER PORTAL</Text>
          <Text style={styles.brandTitle} numberOfLines={1}>
            {supplier?.name || user?.supplier_name || user?.name}
          </Text>
        </View>
        <TouchableOpacity style={styles.signOutBtn} onPress={() => setLogoutVisible(true)}>
          <Ionicons name="log-out-outline" size={18} color={COLORS.text} />
          <Text style={styles.signOutText}>Sign Out</Text>
        </TouchableOpacity>
      </View>

      <ScrollView
        contentContainerStyle={styles.content}
        refreshControl={
          <RefreshControl
            refreshing={refreshing}
            onRefresh={() => loadData(true)}
            tintColor={COLORS.primary}
          />
        }
        keyboardShouldPersistTaps="handled"
      >
        <ScreenHeader
          section="External Fulfillment"
          title={tab === 'orders' ? 'Assigned Purchase Orders' : 'Profile & Account Security'}
          subtitle={
            tab === 'orders'
              ? 'Confirm or reject assigned POs and keep delivery status up to date.'
              : 'Update business contact info, change password, and manage Authenticator 2FA.'
          }
        />

        <FilterChips
          options={[
            { key: 'orders', label: `Purchase Orders (${orders.length})` },
            { key: 'profile', label: 'Profile & Security' },
          ]}
          selected={tab}
          onSelect={(k) => {
            setTab(k as 'orders' | 'profile');
            setError(null);
          }}
        />

        <BannerMessage type="error" message={error} onDismiss={() => setError(null)} />
        <BannerMessage type="success" message={success} onDismiss={() => setSuccess(null)} />

        {tab === 'orders' ? (
          <>
            <View style={styles.kpiGrid}>
              <View style={styles.kpiCell}>
                <MetricCard
                  label="Pending POs"
                  value={kpis.pending}
                  icon="time-outline"
                  accentColor={COLORS.warning}
                />
              </View>
              <View style={styles.kpiCell}>
                <MetricCard
                  label="Active Deliveries"
                  value={kpis.activeDeliveries}
                  icon="car-outline"
                  accentColor={COLORS.secondary}
                />
              </View>
              <View style={styles.kpiCell}>
                <MetricCard
                  label="Delivered"
                  value={kpis.delivered}
                  icon="checkmark-done-outline"
                  accentColor={COLORS.success}
                />
              </View>
              <View style={styles.kpiCell}>
                <MetricCard
                  label="Total Assigned"
                  value={kpis.total}
                  icon="cart-outline"
                  accentColor={COLORS.primary}
                />
              </View>
            </View>

            <FilterChips
              options={[
                { key: 'all', label: 'All Orders' },
                { key: 'pending', label: 'Pending' },
                { key: 'confirmed', label: 'Confirmed' },
                { key: 'delivered', label: 'Delivered' },
                { key: 'rejected', label: 'Rejected' },
              ]}
              selected={statusFilter}
              onSelect={setStatusFilter}
            />

            {loading && orders.length === 0 ? (
              <SkeletonList count={4} height={110} />
            ) : filteredOrders.length === 0 ? (
              <EmptyState
                icon="cart-outline"
                title="No purchase orders found"
                subtitle="Purchase Orders assigned to your supplier account will appear here."
              />
            ) : (
              filteredOrders.map((po) => (
                <View key={po.id} style={styles.card}>
                  <View style={styles.rowBetween}>
                    <View style={{ flex: 1, paddingRight: 8 }}>
                      <Text style={styles.cardTitle}>{po.purchase_number}</Text>
                      <Text style={styles.cardSub}>Order Date: {po.purchase_date || 'N/A'}</Text>
                    </View>
                    <View style={{ alignItems: 'flex-end', gap: 4 }}>
                      <Text style={styles.totalAmount}>
                        ₱{po.total_amount.toLocaleString('en-PH', { minimumFractionDigits: 2 })}
                      </Text>
                      <StatusBadge
                        status={po.supplier_status}
                        label={po.supplier_status.toUpperCase()}
                      />
                    </View>
                  </View>

                  <Text style={[styles.cardSub, { color: COLORS.secondary, marginTop: 6 }]}>
                    Delivery: {po.delivery_status.replace('_', ' ').toUpperCase()}
                    {po.invoice_number ? ` • Invoice: ${po.invoice_number}` : ''}
                    {po.received_in_inventory ? ' • Received by Store' : ''}
                  </Text>

                  {po.delivery_notes ? (
                    <Text style={[styles.cardSub, { color: COLORS.text, marginTop: 4 }]}>
                      Notes: {po.delivery_notes}
                    </Text>
                  ) : null}

                  <View style={styles.linesBox}>
                    {po.items.map((line, idx) => (
                      <Text key={`${po.id}-${idx}`} style={styles.lineText}>
                        • {line.item_name || 'Item'}: {line.quantity} {line.unit} @ ₱
                        {line.unit_cost.toFixed(2)} = ₱{line.total_cost.toFixed(2)}
                      </Text>
                    ))}
                  </View>

                  {po.supplier_status === 'pending' && (
                    <View style={styles.actionRow}>
                      <TouchableOpacity
                        style={styles.smallBtn}
                        onPress={() => setConfirmTarget(po)}
                      >
                        <Ionicons name="checkmark-circle-outline" size={17} color={COLORS.success} />
                        <Text style={[styles.smallBtnText, { color: COLORS.success }]}>
                          Confirm PO
                        </Text>
                      </TouchableOpacity>
                      <TouchableOpacity
                        style={styles.smallBtn}
                        onPress={() => {
                          setRejectTarget(po);
                          setRejectReason('');
                        }}
                      >
                        <Ionicons name="close-circle-outline" size={17} color={COLORS.danger} />
                        <Text style={[styles.smallBtnText, { color: COLORS.danger }]}>
                          Reject PO
                        </Text>
                      </TouchableOpacity>
                    </View>
                  )}

                  {po.supplier_status === 'confirmed' && !po.received_in_inventory && (
                    <PrimaryButton
                      title="Update Delivery & Invoice"
                      variant="secondary"
                      icon="car-outline"
                      onPress={() => {
                        setDeliveryTarget(po);
                        setDeliveryStatus(toEditableDeliveryStatus(po.delivery_status));
                        setInvoiceNumber(po.invoice_number || '');
                        setDeliveryNotes(po.delivery_notes || '');
                      }}
                      style={{ marginTop: 10, minHeight: 38, paddingVertical: 8 }}
                    />
                  )}
                </View>
              ))
            )}
          </>
        ) : (
          <>
            <View style={styles.card}>
              <Text style={[styles.cardTitle, { marginBottom: 8 }]}>Supplier Contact Info</Text>
              <FormField
                label="Contact Person"
                value={contactPerson}
                onChangeText={setContactPerson}
                placeholder="e.g. Mang Pedro"
              />
              <FormField
                label="Phone Number"
                value={phone}
                onChangeText={setPhone}
                keyboardType="phone-pad"
              />
              <FormField
                label="Email"
                value={email}
                onChangeText={setEmail}
                keyboardType="email-address"
              />
              <FormField
                label="Business Address"
                value={address}
                onChangeText={setAddress}
                multiline
              />
              <PrimaryButton
                title="Save Contact Profile"
                icon="save-outline"
                onPress={handleSaveProfile}
                loading={submitting}
              />
            </View>

            <View style={styles.card}>
              <Text style={[styles.cardTitle, { marginBottom: 8 }]}>Change Account Password</Text>
              <FormField
                label="Current Password"
                value={currentPassword}
                onChangeText={setCurrentPassword}
                secureTextEntry
                required
              />
              <FormField
                label="New Password (12+ chars)"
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
                title="Update Password"
                variant="outline"
                icon="lock-closed-outline"
                onPress={handleChangePassword}
                loading={submitting}
              />
            </View>

            <View style={styles.card}>
              <View style={styles.rowBetween}>
                <Text style={styles.cardTitle}>Authenticator 2FA</Text>
                <StatusBadge status={user?.mfa_enabled ? 'Active' : 'Not Enabled'} />
              </View>
              <Text style={[styles.cardSub, { marginBottom: 10 }]}>
                Protect your supplier account with time-based authenticator codes.
              </Text>
              {user?.mfa_enabled ? (
                <PrimaryButton
                  title="Regenerate Backup Codes"
                  variant="secondary"
                  icon="refresh-outline"
                  onPress={() => setRegenModalVisible(true)}
                />
              ) : (
                <PrimaryButton
                  title="Set Up Authenticator App MFA"
                  icon="qr-code-outline"
                  onPress={() => setMfaSetupVisible(true)}
                />
              )}
            </View>
          </>
        )}
      </ScrollView>

      <ConfirmModal
        visible={!!confirmTarget}
        title="Confirm Purchase Order"
        message={`Confirm fulfillment for ${confirmTarget?.purchase_number}? This notifies the store that you are preparing the order.`}
        confirmText="Confirm PO"
        loading={submitting}
        onConfirm={handleConfirmOrder}
        onCancel={() => setConfirmTarget(null)}
      />

      <Modal
        visible={!!rejectTarget}
        transparent
        animationType="slide"
        onRequestClose={() => setRejectTarget(null)}
      >
        <View style={styles.modalBackdrop}>
          <View style={styles.modalSheet}>
            <View style={[styles.rowBetween, { marginBottom: 10 }]}>
              <Text style={styles.cardTitle}>Reject {rejectTarget?.purchase_number}</Text>
              <TouchableOpacity onPress={() => setRejectTarget(null)}>
                <Ionicons name="close-circle" size={26} color={COLORS.textSecondary} />
              </TouchableOpacity>
            </View>
            <FormField
              label="Reason for Rejection"
              value={rejectReason}
              onChangeText={setRejectReason}
              placeholder="e.g. Out of stock until Friday"
              multiline
              required
            />
            <PrimaryButton
              title="Submit Rejection"
              variant="danger"
              onPress={handleRejectOrder}
              loading={submitting}
            />
          </View>
        </View>
      </Modal>

      <Modal
        visible={!!deliveryTarget}
        transparent
        animationType="slide"
        onRequestClose={() => setDeliveryTarget(null)}
      >
        <View style={styles.modalBackdrop}>
          <View style={styles.modalSheet}>
            <View style={[styles.rowBetween, { marginBottom: 10 }]}>
              <Text style={styles.cardTitle}>
                Update Delivery ({deliveryTarget?.purchase_number})
              </Text>
              <TouchableOpacity onPress={() => setDeliveryTarget(null)}>
                <Ionicons name="close-circle" size={26} color={COLORS.textSecondary} />
              </TouchableOpacity>
            </View>
            <FilterChips
              options={[
                { key: 'preparing', label: 'Preparing' },
                { key: 'in_transit', label: 'In Transit' },
                { key: 'delivered', label: 'Delivered' },
              ]}
              selected={deliveryStatus}
              onSelect={(k) => setDeliveryStatus(k as ValidDeliveryStatus)}
            />
            <FormField
              label="Invoice / DR Number (Optional)"
              value={invoiceNumber}
              onChangeText={setInvoiceNumber}
              placeholder="e.g. INV-2026-0412"
            />
            <FormField
              label="Delivery Notes (Optional)"
              value={deliveryNotes}
              onChangeText={setDeliveryNotes}
              placeholder="ETA, driver, or delivery details"
              multiline
            />
            <PrimaryButton
              title="Save Delivery Update"
              onPress={handleUpdateDelivery}
              loading={submitting}
            />
          </View>
        </View>
      </Modal>

      <MfaSetupModal
        visible={mfaSetupVisible}
        mandatory={false}
        accountLabel={user?.username}
        onClose={() => setMfaSetupVisible(false)}
        onCompleted={async (res) => {
          setMfaSetupVisible(false);
          await refreshProfile();
          setSuccess(res.message);
        }}
      />

      <RegenerateBackupCodesModal
        visible={regenModalVisible}
        accountLabel={user?.username}
        onClose={() => setRegenModalVisible(false)}
        onCompleted={async () => {
          await refreshProfile();
          setSuccess('Backup recovery codes regenerated.');
        }}
      />

      <ConfirmModal
        visible={logoutVisible}
        title="Sign Out"
        message="Sign out from your Supplier Portal session?"
        confirmText="Sign Out"
        confirmVariant="danger"
        onConfirm={logout}
        onCancel={() => setLogoutVisible(false)}
      />
    </SafeAreaView>
  );
};

const styles = StyleSheet.create({
  container: { flex: 1, backgroundColor: COLORS.background },
  content: { padding: 16, paddingBottom: 32 },
  topBar: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    paddingHorizontal: 16,
    paddingVertical: 12,
    borderBottomWidth: 1,
    borderBottomColor: COLORS.border,
    backgroundColor: COLORS.navBackground,
  },
  brandLabel: {
    color: COLORS.secondary,
    fontSize: 10,
    fontWeight: '800',
    letterSpacing: 1,
  },
  brandTitle: {
    color: COLORS.text,
    fontSize: 16,
    fontWeight: '800',
  },
  signOutBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 5,
    paddingHorizontal: 10,
    paddingVertical: 7,
    borderRadius: 8,
    borderWidth: 1,
    borderColor: COLORS.border,
    backgroundColor: COLORS.card,
  },
  signOutText: { color: COLORS.text, fontSize: 12, fontWeight: '700' },
  kpiGrid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: 8,
    marginBottom: 12,
  },
  kpiCell: {
    width: '48.5%',
  },
  card: {
    backgroundColor: COLORS.card,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: COLORS.border,
    padding: 14,
    marginBottom: 10,
  },
  rowBetween: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
  },
  cardTitle: { color: COLORS.text, fontSize: 15, fontWeight: '700' },
  cardSub: { color: COLORS.textSecondary, fontSize: 12, marginTop: 2 },
  totalAmount: { color: COLORS.secondary, fontSize: 15, fontWeight: '700' },
  linesBox: {
    marginTop: 8,
    paddingTop: 8,
    borderTopWidth: 1,
    borderTopColor: COLORS.border,
  },
  lineText: { color: COLORS.textSecondary, fontSize: 12, marginBottom: 3 },
  actionRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    marginTop: 10,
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
  smallBtnText: { fontSize: 13, fontWeight: '700', marginLeft: 5 },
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
