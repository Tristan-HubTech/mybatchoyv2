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
  InventoryItemModel,
  PurchaseModel,
  SupplierModel,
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

export interface PurchasesLaunchRequest {
  tab: 'purchases' | 'new_purchase' | 'suppliers' | 'accounts';
  nonce: number;
}

const SUB_TABS = [
  { key: 'purchases', label: 'Supply Orders' },
  { key: 'new_purchase', label: '+ New Supply Order' },
  { key: 'suppliers', label: 'Manage Suppliers' },
  { key: 'accounts', label: 'Supplier Accounts' },
];

interface DraftLineItem {
  inventory_item_id: number;
  quantity: string;
  unit_cost: string;
}

export const PurchasesSuppliersScreen: React.FC<{
  launchRequest?: PurchasesLaunchRequest | null;
}> = ({ launchRequest }) => {
  const { user } = useAuth();
  const [tab, setTab] = useState<'purchases' | 'new_purchase' | 'suppliers' | 'accounts'>(
    'purchases'
  );

  useEffect(() => {
    if (!launchRequest) return;
    setTab(launchRequest.tab);
    setError(null);
  }, [launchRequest]);

  const [purchases, setPurchases] = useState<PurchaseModel[]>([]);
  const [suppliers, setSuppliers] = useState<SupplierModel[]>([]);
  const [supplierAccounts, setSupplierAccounts] = useState<UserProfile[]>([]);
  const [items, setItems] = useState<InventoryItemModel[]>([]);

  const [supplierFilter, setSupplierFilter] = useState<string>('all');
  const [supplierSearch, setSupplierSearch] = useState('');

  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [success, setSuccess] = useState<string | null>(null);

  // Purchase form state
  const [poSupplierId, setPoSupplierId] = useState<number | null>(null);
  const [poFulfillmentMode, setPoFulfillmentMode] = useState<'direct_received' | 'supplier_po'>(
    'direct_received'
  );
  const [poDate, setPoDate] = useState(new Date().toISOString().slice(0, 10));
  const [poNotes, setPoNotes] = useState('');
  const [poLines, setPoLines] = useState<DraftLineItem[]>([]);
  const [poSubmitting, setPoSubmitting] = useState(false);
  const [receiveTarget, setReceiveTarget] = useState<PurchaseModel | null>(null);
  const [idempotencyKey, setIdempotencyKey] = useState(generateIdempotencyKey());

  // Supplier modal & detail state
  const [selectedSupplier, setSelectedSupplier] = useState<SupplierModel | null>(null);
  const [supplierPurchases, setSupplierPurchases] = useState<PurchaseModel[]>([]);
  const [supplierFormVisible, setSupplierFormVisible] = useState(false);
  const [editingSupplier, setEditingSupplier] = useState<SupplierModel | null>(null);
  const [supName, setSupName] = useState('');
  const [supContact, setSupContact] = useState('');
  const [supPhone, setSupPhone] = useState('');
  const [supEmail, setSupEmail] = useState('');
  const [supAddress, setSupAddress] = useState('');
  const [supNotes, setSupNotes] = useState('');

  // Supplier portal account creation / management state
  const [accountFormVisible, setAccountFormVisible] = useState(false);
  const [acctSupplierId, setAcctSupplierId] = useState<number>(0);
  const [acctName, setAcctName] = useState('');
  const [acctUsername, setAcctUsername] = useState('');
  const [acctEmail, setAcctEmail] = useState('');
  const [acctPhone, setAcctPhone] = useState('');
  const [acctPassword, setAcctPassword] = useState('');
  const [acctPasswordConfirm, setAcctPasswordConfirm] = useState('');
  const [acctOwnerPassword, setAcctOwnerPassword] = useState('');
  const [acctMfaCode, setAcctMfaCode] = useState('');
  const [acctActive, setAcctActive] = useState(true);

  const [acctStatusTarget, setAcctStatusTarget] = useState<UserProfile | null>(null);
  const [acctResetTarget, setAcctResetTarget] = useState<UserProfile | null>(null);
  const [acctNewPass, setAcctNewPass] = useState('');
  const [acctNewPassConfirm, setAcctNewPassConfirm] = useState('');
  const [acctResetOwnerPass, setAcctResetOwnerPass] = useState('');
  const [acctResetMfa, setAcctResetMfa] = useState('');

  const loadAll = useCallback(
    async (isRefresh = false) => {
      if (isRefresh) setRefreshing(true);
      else setLoading(true);
      setError(null);

      try {
        const [poRes, supRes, acctRes] = await Promise.all([
          apiRequest<{
            purchases: PurchaseModel[];
            items: InventoryItemModel[];
          }>('/purchases', {
            params: {
              supplier: supplierFilter !== 'all' ? Number(supplierFilter) : undefined,
            },
          }),
          apiRequest<{ suppliers: SupplierModel[] }>('/suppliers', {
            params: { search: supplierSearch.trim() || undefined },
          }),
          apiRequest<{ supplier_accounts: UserProfile[] }>('/supplier-accounts'),
        ]);
        setPurchases(poRes.purchases);
        setItems(poRes.items);
        setSuppliers(supRes.suppliers);
        setSupplierAccounts(acctRes.supplier_accounts || []);

        if (poLines.length === 0 && poRes.items.length > 0) {
          setPoLines([
            {
              inventory_item_id: poRes.items[0].id,
              quantity: '1',
              unit_cost: '0',
            },
          ]);
        }
        if (!acctSupplierId && supRes.suppliers.length > 0) {
          setAcctSupplierId(supRes.suppliers[0].id);
        }
      } catch (err: any) {
        setError(err?.message || 'Failed to load purchasing & supplier data.');
      } finally {
        setLoading(false);
        setRefreshing(false);
      }
    },
    [supplierFilter, supplierSearch, poLines.length, acctSupplierId]
  );

  useEffect(() => {
    loadAll();
  }, [loadAll]);

  const addLineItem = () => {
    if (items.length === 0) return;
    setPoLines((prev) => [
      ...prev,
      { inventory_item_id: items[0].id, quantity: '1', unit_cost: '0' },
    ]);
  };

  const removeLineItem = (idx: number) => {
    setPoLines((prev) => prev.filter((_, i) => i !== idx));
  };

  const updateLineItem = (idx: number, patch: Partial<DraftLineItem>) => {
    setPoLines((prev) => prev.map((line, i) => (i === idx ? { ...line, ...patch } : line)));
  };

  const computedGrandTotal = poLines.reduce((acc, line) => {
    const q = Number(line.quantity) || 0;
    const c = Number(line.unit_cost) || 0;
    return acc + q * c;
  }, 0);

  const handleCreatePurchase = async () => {
    if (!poDate.trim() || poLines.length === 0) {
      setError('Provide a purchase date and at least one purchased item.');
      return;
    }

    if (poFulfillmentMode === 'supplier_po' && !poSupplierId) {
      setError('Select a supplier when sending a Purchase Order to the Supplier Portal.');
      return;
    }

    for (const line of poLines) {
      if (!line.inventory_item_id || Number(line.quantity) <= 0 || Number(line.unit_cost) < 0) {
        setError('Each item must have a quantity greater than 0 and a valid unit cost.');
        return;
      }
    }

    setPoSubmitting(true);
    setError(null);
    try {
      const res = await apiRequest<{ message: string }>('/purchases', {
        method: 'POST',
        idempotencyKey,
        body: {
          supplier_id: poSupplierId,
          fulfillment_mode: poFulfillmentMode,
          purchase_date: poDate.trim(),
          notes: poNotes.trim() || null,
          items: poLines.map((l) => ({
            inventory_item_id: l.inventory_item_id,
            quantity: Number(l.quantity),
            unit_cost: Number(l.unit_cost),
          })),
        },
      });
      setSuccess(res.message);
      setPoNotes('');
      setIdempotencyKey(generateIdempotencyKey());
      setTab('purchases');
      await loadAll(true);
    } catch (err: any) {
      setError(err?.message || 'Unable to record purchase.');
    } finally {
      setPoSubmitting(false);
    }
  };

  const handleMarkReceived = async () => {
    if (!receiveTarget) return;
    setPoSubmitting(true);
    setError(null);
    try {
      const res = await apiRequest<{ message: string }>(`/purchases/${receiveTarget.id}/receive`, {
        method: 'POST',
        idempotencyKey: generateIdempotencyKey(),
      });
      setSuccess(res.message);
      setReceiveTarget(null);
      await loadAll(true);
    } catch (err: any) {
      setError(err?.message || 'Failed to mark Purchase Order received.');
    } finally {
      setPoSubmitting(false);
    }
  };

  const handleCreateSupplierAccount = async () => {
    if (
      !acctSupplierId ||
      !acctName.trim() ||
      !acctUsername.trim() ||
      !acctEmail.trim() ||
      acctPassword.length < 12 ||
      acctPassword !== acctPasswordConfirm ||
      !acctOwnerPassword ||
      (user?.mfa_enabled && !acctMfaCode.trim())
    ) {
      setError(
        'Fill supplier, name, username, email, matching 12+ character password, Owner password, and MFA code (if enabled).'
      );
      return;
    }

    setPoSubmitting(true);
    setError(null);
    try {
      const res = await apiRequest<{ message: string }>('/supplier-accounts', {
        method: 'POST',
        idempotencyKey,
        body: {
          supplier_id: acctSupplierId,
          name: acctName.trim(),
          username: acctUsername.trim(),
          email: acctEmail.trim(),
          phone: acctPhone.trim() || null,
          password: acctPassword,
          password_confirmation: acctPasswordConfirm,
          is_active: acctActive,
          current_password: acctOwnerPassword,
          mfa_code: acctMfaCode.trim() || undefined,
        },
      });
      setSuccess(res.message);
      setAccountFormVisible(false);
      setAcctName('');
      setAcctUsername('');
      setAcctEmail('');
      setAcctPhone('');
      setAcctPassword('');
      setAcctPasswordConfirm('');
      setAcctOwnerPassword('');
      setAcctMfaCode('');
      setIdempotencyKey(generateIdempotencyKey());
      await loadAll(true);
    } catch (err: any) {
      setError(err?.message || 'Failed to create supplier account.');
    } finally {
      setPoSubmitting(false);
    }
  };

  const handleToggleAccountStatus = async () => {
    if (!acctStatusTarget) return;
    setPoSubmitting(true);
    setError(null);
    try {
      const res = await apiRequest<{ message: string }>(
        `/supplier-accounts/${acctStatusTarget.id}/status`,
        {
          method: 'PATCH',
          idempotencyKey: generateIdempotencyKey(),
          body: { is_active: !acctStatusTarget.is_active },
        }
      );
      setSuccess(res.message);
      setAcctStatusTarget(null);
      await loadAll(true);
    } catch (err: any) {
      setError(err?.message || 'Failed to update supplier account status.');
    } finally {
      setPoSubmitting(false);
    }
  };

  const handleResetAccountPassword = async () => {
    if (!acctResetTarget) return;
    if (
      acctNewPass.length < 12 ||
      acctNewPass !== acctNewPassConfirm ||
      !acctResetOwnerPass ||
      (user?.mfa_enabled && !acctResetMfa.trim())
    ) {
      setError(
        'Enter matching 12+ character password, Owner password, and MFA code (if enabled).'
      );
      return;
    }
    setPoSubmitting(true);
    setError(null);
    try {
      const res = await apiRequest<{ message: string }>(
        `/supplier-accounts/${acctResetTarget.id}/password`,
        {
          method: 'PUT',
          idempotencyKey: generateIdempotencyKey(),
          body: {
            password: acctNewPass,
            password_confirmation: acctNewPassConfirm,
            current_password: acctResetOwnerPass,
            mfa_code: acctResetMfa.trim() || undefined,
          },
        }
      );
      setSuccess(res.message);
      setAcctResetTarget(null);
      setAcctNewPass('');
      setAcctNewPassConfirm('');
      setAcctResetOwnerPass('');
      setAcctResetMfa('');
      await loadAll(true);
    } catch (err: any) {
      setError(err?.message || 'Failed to reset supplier password.');
    } finally {
      setPoSubmitting(false);
    }
  };

  const openSupplierDetails = async (sup: SupplierModel) => {
    setSelectedSupplier(sup);
    try {
      const res = await apiRequest<{ supplier: SupplierModel; purchases: PurchaseModel[] }>(
        `/suppliers/${sup.id}`
      );
      setSelectedSupplier(res.supplier);
      setSupplierPurchases(res.purchases || []);
    } catch {
      setSupplierPurchases([]);
    }
  };

  const openSupplierForm = (sup?: SupplierModel) => {
    setSelectedSupplier(null);
    setEditingSupplier(sup || null);
    setSupName(sup?.name || '');
    setSupContact(sup?.contact_person || '');
    setSupPhone(sup?.phone || '');
    setSupEmail(sup?.email || '');
    setSupAddress(sup?.address || '');
    setSupNotes(sup?.notes || '');
    setIdempotencyKey(generateIdempotencyKey());
    setSupplierFormVisible(true);
  };

  const handleSaveSupplier = async () => {
    if (!supName.trim()) {
      setError('Supplier name is required.');
      return;
    }
    setPoSubmitting(true);
    setError(null);
    try {
      const body = {
        name: supName.trim(),
        contact_person: supContact.trim() || null,
        phone: supPhone.trim() || null,
        email: supEmail.trim() || null,
        address: supAddress.trim() || null,
        notes: supNotes.trim() || null,
      };
      if (editingSupplier) {
        await apiRequest(`/suppliers/${editingSupplier.id}`, {
          method: 'PUT',
          body,
          idempotencyKey,
        });
        setSuccess('Supplier updated successfully.');
      } else {
        await apiRequest('/suppliers', {
          method: 'POST',
          body,
          idempotencyKey,
        });
        setSuccess('Supplier created successfully.');
      }
      setSupplierFormVisible(false);
      await loadAll(true);
    } catch (err: any) {
      setError(err?.message || 'Failed to save supplier.');
    } finally {
      setPoSubmitting(false);
    }
  };

  return (
    <View style={styles.container}>
      <ScrollView
        contentContainerStyle={styles.content}
        refreshControl={
          <RefreshControl
            refreshing={refreshing}
            onRefresh={() => loadAll(true)}
            tintColor={COLORS.primary}
          />
        }
        keyboardShouldPersistTaps="handled"
      >
        <ScreenHeader
          section="Purchasing"
          title="Suppliers & Purchases"
          subtitle="Save supplier contacts and record deliveries to update inventory stock automatically."
        />

        <FilterChips
          options={SUB_TABS}
          selected={tab}
          onSelect={(k) => {
            setTab(k as any);
            setError(null);
          }}
        />

        <BannerMessage type="error" message={error} onDismiss={() => setError(null)} />
        <BannerMessage type="success" message={success} onDismiss={() => setSuccess(null)} />

        {tab === 'purchases' && (
          <>
            <FilterChips
              options={[
                { key: 'all', label: 'All Suppliers' },
                ...suppliers.map((s) => ({ key: String(s.id), label: s.name })),
              ]}
              selected={supplierFilter}
              onSelect={setSupplierFilter}
            />

            {loading && purchases.length === 0 ? (
              <SkeletonList count={4} height={94} />
            ) : purchases.length === 0 ? (
              <EmptyState
                icon="cart-outline"
                title="No supply orders found"
                subtitle="Record a supply order to add delivered items and track costs automatically."
              />
            ) : (
              purchases.map((po) => {
                const statusBadge = po.received_in_inventory
                  ? 'Available'
                  : po.supplier_status === 'rejected'
                    ? 'Rejected'
                    : po.supplier_status === 'confirmed'
                      ? 'Warning'
                      : 'Low Stock';
                const statusText = po.received_in_inventory
                  ? 'Received'
                  : po.supplier_status === 'rejected'
                    ? 'Rejected'
                    : po.supplier_status === 'confirmed'
                      ? 'Confirmed • Pending Receipt'
                      : 'Awaiting Supplier';

                return (
                  <View key={po.id} style={styles.card}>
                    <View style={styles.cardTop}>
                      <View style={{ flex: 1, paddingRight: 8 }}>
                        <Text style={styles.cardTitle}>{po.purchase_number}</Text>
                        <Text style={styles.cardSub}>
                          {po.supplier_name} • {po.purchase_date}
                        </Text>
                      </View>
                      <View style={{ alignItems: 'flex-end', gap: 4 }}>
                        <Text style={styles.totalAmount}>
                          ₱{po.total_amount.toLocaleString('en-PH', { minimumFractionDigits: 2 })}
                        </Text>
                        <StatusBadge status={statusBadge} label={statusText} />
                      </View>
                    </View>
                    {po.fulfillment_mode === 'supplier_po' && (
                      <Text style={[styles.cardSub, { marginTop: 6, color: COLORS.secondary }]}>
                        Delivery: {(po.delivery_status || 'awaiting_confirmation').replace('_', ' ').toUpperCase()}
                        {po.invoice_number ? ` • Invoice: ${po.invoice_number}` : ''}
                      </Text>
                    )}
                    {po.delivery_notes ? (
                      <Text
                        style={[
                          styles.cardSub,
                          {
                            marginTop: 4,
                            color: po.supplier_status === 'rejected' ? COLORS.danger : COLORS.text,
                          },
                        ]}
                      >
                        {po.supplier_status === 'rejected' ? 'Rejection Reason: ' : 'Delivery Note: '}
                        {po.delivery_notes}
                      </Text>
                    ) : null}
                    {po.items && po.items.length > 0 && (
                      <View style={styles.linesBox}>
                        {po.items.map((line) => (
                          <Text key={line.id} style={styles.lineText}>
                            • {line.item_name}: {po.received_in_inventory ? '+' : ''}
                            {line.quantity} {line.unit_short_name} @ ₱{line.unit_cost.toFixed(2)} = ₱
                            {line.total_cost.toFixed(2)}
                          </Text>
                        ))}
                      </View>
                    )}
                    {po.supplier_status === 'confirmed' && !po.received_in_inventory && (
                      <PrimaryButton
                        title="Mark Received into Inventory"
                        icon="checkmark-done-outline"
                        onPress={() => setReceiveTarget(po)}
                        style={{ marginTop: 10, minHeight: 38, paddingVertical: 8 }}
                      />
                    )}
                    <Text style={styles.cardFooter}>Recorded by {po.created_by_name}</Text>
                  </View>
                );
              })
            )}
          </>
        )}

        {tab === 'new_purchase' && (
          <View style={styles.card}>
            <Text style={styles.cardTitle}>Record New Supply Order</Text>
            <Text style={[styles.cardSub, { marginBottom: 4 }]}>
              Step 1: Pick supplier and delivery date → Step 2: Add items bought → Step 3: Save to add stock.
            </Text>

            <Text style={[styles.cardSub, { marginTop: 10, marginBottom: 6 }]}>Fulfillment Mode</Text>
            <FilterChips
              options={[
                { key: 'direct_received', label: 'Direct Received (Add Stock Now)' },
                { key: 'supplier_po', label: 'Send to Supplier Portal' },
              ]}
              selected={poFulfillmentMode}
              onSelect={(k) => {
                const next = k as 'direct_received' | 'supplier_po';
                setPoFulfillmentMode(next);
                if (next === 'supplier_po' && !poSupplierId && suppliers.length > 0) {
                  setPoSupplierId(suppliers[0].id);
                }
              }}
            />

            <Text style={[styles.cardSub, { marginTop: 6, marginBottom: 6 }]}>Supplier</Text>
            <FilterChips
              options={[
                ...(poFulfillmentMode === 'direct_received'
                  ? [{ key: 'none', label: 'Direct / Walk-in' }]
                  : []),
                ...suppliers.map((s) => ({ key: String(s.id), label: s.name })),
              ]}
              selected={poSupplierId ? String(poSupplierId) : 'none'}
              onSelect={(k) => setPoSupplierId(k === 'none' ? null : Number(k))}
            />

            <FormField
              label="Purchase Date (YYYY-MM-DD)"
              value={poDate}
              onChangeText={setPoDate}
              placeholder="2026-11-14"
              required
            />

            <View style={styles.linesHeader}>
              <Text style={styles.cardTitle}>Purchased Items</Text>
              <TouchableOpacity onPress={addLineItem} style={styles.addLineBtn}>
                <Ionicons name="add-circle" size={18} color={COLORS.secondary} />
                <Text style={styles.addLineText}>Add Line</Text>
              </TouchableOpacity>
            </View>

            {poLines.map((line, index) => (
              <View key={index} style={styles.lineFormBox}>
                <View style={styles.cardTop}>
                  <Text style={styles.cardSub}>Item #{index + 1}</Text>
                  {poLines.length > 1 && (
                    <TouchableOpacity onPress={() => removeLineItem(index)}>
                      <Ionicons name="trash-outline" size={18} color={COLORS.danger} />
                    </TouchableOpacity>
                  )}
                </View>
                <FilterChips
                  options={items.map((it) => ({
                    key: String(it.id),
                    label: `${it.name} (${it.unit_short_name})`,
                  }))}
                  selected={String(line.inventory_item_id)}
                  onSelect={(k) => updateLineItem(index, { inventory_item_id: Number(k) })}
                />
                <View style={{ flexDirection: 'row', gap: 10 }}>
                  <View style={{ flex: 1 }}>
                    <FormField
                      label="Quantity"
                      value={line.quantity}
                      onChangeText={(v) => updateLineItem(index, { quantity: v })}
                      keyboardType="decimal-pad"
                      required
                    />
                  </View>
                  <View style={{ flex: 1 }}>
                    <FormField
                      label="Unit Cost (₱)"
                      value={line.unit_cost}
                      onChangeText={(v) => updateLineItem(index, { unit_cost: v })}
                      keyboardType="decimal-pad"
                      required
                    />
                  </View>
                </View>
              </View>
            ))}

            <FormField
              label="Purchase Notes"
              value={poNotes}
              onChangeText={setPoNotes}
              placeholder="Invoice / delivery receipt notes"
              multiline
            />

            <View style={styles.grandTotalRow}>
              <Text style={styles.cardTitle}>Total Supply Order Cost</Text>
              <Text style={styles.totalAmount}>
                ₱{computedGrandTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 })}
              </Text>
            </View>

            <PrimaryButton
              title={
                poFulfillmentMode === 'supplier_po'
                  ? 'Send Purchase Order to Supplier'
                  : 'Save Supply Order & Add Stock'
              }
              icon="checkmark-circle-outline"
              onPress={handleCreatePurchase}
              loading={poSubmitting}
            />
          </View>
        )}

        {tab === 'suppliers' && (
          <>
            <View style={[styles.cardTop, { marginBottom: 10 }]}>
              <View style={{ flex: 1 }}>
                <Text style={styles.cardTitle}>Manage Suppliers ({suppliers.length})</Text>
                <Text style={styles.cardSub}>Tap any supplier to view past orders.</Text>
              </View>
              <PrimaryButton
                title="+ Add Supplier"
                icon="person-add-outline"
                onPress={() => openSupplierForm()}
                style={{ minHeight: 38, paddingVertical: 6 }}
              />
            </View>

            <SearchBar
              value={supplierSearch}
              onChangeText={setSupplierSearch}
              placeholder="Search supplier name or contact person..."
            />

            {suppliers.length === 0 ? (
              <EmptyState
                icon="business-outline"
                title="No suppliers found"
                subtitle="Add suppliers here so you can select them quickly when recording deliveries."
              />
            ) : (
              suppliers.map((sup) => (
                <TouchableOpacity
                  key={sup.id}
                  style={styles.card}
                  onPress={() => openSupplierDetails(sup)}
                >
                  <View style={styles.cardTop}>
                    <View style={{ flex: 1 }}>
                      <Text style={styles.cardTitle}>{sup.name}</Text>
                      <Text style={styles.cardSub}>
                        Contact: {sup.contact_person || 'N/A'} • {sup.phone || 'No phone'}
                      </Text>
                    </View>
                    <TouchableOpacity onPress={() => openSupplierForm(sup)}>
                      <Ionicons name="create-outline" size={20} color={COLORS.secondary} />
                    </TouchableOpacity>
                  </View>
                  <Text style={styles.cardFooter}>
                    {sup.purchases_count} recorded purchase order(s)
                  </Text>
                </TouchableOpacity>
              ))
            )}
          </>
        )}

        {tab === 'accounts' && (
          <>
            <View style={[styles.cardTop, { marginBottom: 10 }]}>
              <View style={{ flex: 1, paddingRight: 8 }}>
                <Text style={styles.cardTitle}>
                  Supplier Portal Accounts ({supplierAccounts.length})
                </Text>
                <Text style={styles.cardSub}>
                  Provision and manage login access for suppliers.
                </Text>
              </View>
              <PrimaryButton
                title="+ Account"
                icon="key-outline"
                onPress={() => {
                  setError(null);
                  setIdempotencyKey(generateIdempotencyKey());
                  setAccountFormVisible(true);
                }}
                style={{ minHeight: 38, paddingVertical: 6 }}
              />
            </View>

            {loading && supplierAccounts.length === 0 ? (
              <SkeletonList count={3} height={92} />
            ) : supplierAccounts.length === 0 ? (
              <EmptyState
                icon="key-outline"
                title="No supplier portal accounts"
                subtitle="Create a Supplier Portal account so suppliers can confirm assigned Purchase Orders."
              />
            ) : (
              supplierAccounts.map((acct) => (
                <View key={acct.id} style={styles.card}>
                  <View style={styles.cardTop}>
                    <View style={{ flex: 1, paddingRight: 8 }}>
                      <Text style={styles.cardTitle}>{acct.name}</Text>
                      <Text style={styles.cardSub}>
                        @{acct.username} • {acct.email}
                      </Text>
                      {acct.supplier_name ? (
                        <Text style={[styles.cardSub, { color: COLORS.secondary }]}>
                          Linked Supplier: {acct.supplier_name}
                        </Text>
                      ) : null}
                    </View>
                    <StatusBadge status={acct.is_active ? 'Available' : 'Inactive'} />
                  </View>

                  <View style={styles.accountActionRow}>
                    <TouchableOpacity
                      style={styles.smallBtn}
                      onPress={() => {
                        setAcctResetTarget(acct);
                        setAcctNewPass('');
                        setAcctNewPassConfirm('');
                        setAcctResetOwnerPass('');
                        setAcctResetMfa('');
                      }}
                    >
                      <Ionicons name="key-outline" size={16} color={COLORS.secondary} />
                      <Text style={[styles.smallBtnText, { color: COLORS.secondary }]}>
                        Reset Password
                      </Text>
                    </TouchableOpacity>
                    <TouchableOpacity
                      style={styles.smallBtn}
                      onPress={() => setAcctStatusTarget(acct)}
                    >
                      <Ionicons
                        name={acct.is_active ? 'ban-outline' : 'checkmark-circle-outline'}
                        size={16}
                        color={acct.is_active ? COLORS.danger : COLORS.success}
                      />
                      <Text
                        style={[
                          styles.smallBtnText,
                          { color: acct.is_active ? COLORS.danger : COLORS.success },
                        ]}
                      >
                        {acct.is_active ? 'Deactivate' : 'Activate'}
                      </Text>
                    </TouchableOpacity>
                  </View>
                </View>
              ))
            )}
          </>
        )}
      </ScrollView>

      {/* Supplier Purchase History Modal */}
      <Modal
        visible={!!selectedSupplier}
        transparent
        animationType="slide"
        onRequestClose={() => setSelectedSupplier(null)}
      >
        <View style={styles.modalBackdrop}>
          <View style={styles.modalSheet}>
            {selectedSupplier && (
              <ScrollView>
                <View style={styles.cardTop}>
                  <Text style={styles.cardTitle}>{selectedSupplier.name}</Text>
                  <TouchableOpacity onPress={() => setSelectedSupplier(null)}>
                    <Ionicons name="close-circle" size={26} color={COLORS.textSecondary} />
                  </TouchableOpacity>
                </View>
                <Text style={styles.cardSub}>
                  Contact: {selectedSupplier.contact_person || 'N/A'} | Phone:{' '}
                  {selectedSupplier.phone || 'N/A'}
                </Text>
                <Text style={styles.cardSub}>
                  Email: {selectedSupplier.email || 'N/A'} | Address:{' '}
                  {selectedSupplier.address || 'N/A'}
                </Text>
                <Text style={[styles.cardTitle, { marginTop: 14, marginBottom: 8 }]}>
                  Supplier Purchase Records ({supplierPurchases.length})
                </Text>
                {supplierPurchases.length === 0 ? (
                  <Text style={styles.cardSub}>No purchases recorded for this supplier yet.</Text>
                ) : (
                  supplierPurchases.map((po) => (
                    <View key={po.id} style={styles.lineFormBox}>
                      <View style={styles.cardTop}>
                        <Text style={styles.cardTitle}>{po.purchase_number}</Text>
                        <Text style={styles.totalAmount}>₱{po.total_amount.toFixed(2)}</Text>
                      </View>
                      <Text style={styles.cardSub}>Date: {po.purchase_date}</Text>
                    </View>
                  ))
                )}
              </ScrollView>
            )}
          </View>
        </View>
      </Modal>

      {/* Add/Edit Supplier Modal */}
      <Modal
        visible={supplierFormVisible}
        transparent
        animationType="slide"
        onRequestClose={() => setSupplierFormVisible(false)}
      >
        <View style={styles.modalBackdrop}>
          <View style={styles.modalSheet}>
            <ScrollView keyboardShouldPersistTaps="handled">
              <View style={[styles.cardTop, { marginBottom: 12 }]}>
                <Text style={styles.cardTitle}>
                  {editingSupplier ? 'Edit Supplier' : 'Add Supplier'}
                </Text>
                <TouchableOpacity onPress={() => setSupplierFormVisible(false)}>
                  <Ionicons name="close-circle" size={26} color={COLORS.textSecondary} />
                </TouchableOpacity>
              </View>
              <FormField
                label="Supplier or Store Name"
                value={supName}
                onChangeText={setSupName}
                placeholder="e.g. Iloilo Fresh Meat Supply"
                required
              />
              <FormField
                label="Contact Person"
                value={supContact}
                onChangeText={setSupContact}
                placeholder="e.g. Mang Pedro"
              />
              <FormField
                label="Phone Number"
                value={supPhone}
                onChangeText={setSupPhone}
                placeholder="e.g. 0917 123 4567"
                keyboardType="phone-pad"
              />
              <FormField
                label="Email (Optional)"
                value={supEmail}
                onChangeText={setSupEmail}
                placeholder="e.g. supplier@example.com"
                keyboardType="email-address"
              />
              <FormField
                label="Store or Market Address"
                value={supAddress}
                onChangeText={setSupAddress}
                placeholder="e.g. La Paz Public Market"
              />
              <FormField
                label="Notes (Optional)"
                value={supNotes}
                onChangeText={setSupNotes}
                placeholder="Delivery days or payment terms"
                multiline
              />
              <PrimaryButton
                title={editingSupplier ? 'Update Supplier' : 'Save Supplier'}
                onPress={handleSaveSupplier}
                loading={poSubmitting}
              />
            </ScrollView>
          </View>
        </View>
      </Modal>

      {/* Create Supplier Account Modal */}
      <Modal
        visible={accountFormVisible}
        transparent
        animationType="slide"
        onRequestClose={() => setAccountFormVisible(false)}
      >
        <View style={styles.modalBackdrop}>
          <View style={styles.modalSheet}>
            <ScrollView keyboardShouldPersistTaps="handled">
              <View style={[styles.cardTop, { marginBottom: 12 }]}>
                <Text style={styles.cardTitle}>Create Supplier Portal Account</Text>
                <TouchableOpacity onPress={() => setAccountFormVisible(false)}>
                  <Ionicons name="close-circle" size={26} color={COLORS.textSecondary} />
                </TouchableOpacity>
              </View>
              <Text style={[styles.cardSub, { marginBottom: 6 }]}>Link to Supplier *</Text>
              <FilterChips
                options={suppliers.map((s) => ({ key: String(s.id), label: s.name }))}
                selected={String(acctSupplierId)}
                onSelect={(k) => setAcctSupplierId(Number(k))}
              />
              <FormField label="Full Name" value={acctName} onChangeText={setAcctName} required />
              <FormField label="Username" value={acctUsername} onChangeText={setAcctUsername} required />
              <FormField
                label="Email"
                value={acctEmail}
                onChangeText={setAcctEmail}
                keyboardType="email-address"
                required
              />
              <FormField
                label="Phone (Optional)"
                value={acctPhone}
                onChangeText={setAcctPhone}
                keyboardType="phone-pad"
              />
              <FormField
                label="Password (12+ chars, upper/lower/number/symbol)"
                value={acctPassword}
                onChangeText={setAcctPassword}
                secureTextEntry
                required
              />
              <FormField
                label="Confirm Password"
                value={acctPasswordConfirm}
                onChangeText={setAcctPasswordConfirm}
                secureTextEntry
                required
              />
              <FilterChips
                options={[
                  { key: 'active', label: 'Active Immediately' },
                  { key: 'inactive', label: 'Inactive Initially' },
                ]}
                selected={acctActive ? 'active' : 'inactive'}
                onSelect={(k) => setAcctActive(k === 'active')}
              />
              <FormField
                label="Owner Current Password"
                value={acctOwnerPassword}
                onChangeText={setAcctOwnerPassword}
                secureTextEntry
                required
              />
              {user?.mfa_enabled && (
                <FormField
                  label="Authenticator or Backup Code"
                  value={acctMfaCode}
                  onChangeText={setAcctMfaCode}
                  placeholder="123456 or XXXX-XXXX"
                  required
                />
              )}
              <PrimaryButton
                title="Create Supplier Account"
                onPress={handleCreateSupplierAccount}
                loading={poSubmitting}
              />
            </ScrollView>
          </View>
        </View>
      </Modal>

      {/* Reset Supplier Password Modal */}
      <Modal
        visible={!!acctResetTarget}
        transparent
        animationType="slide"
        onRequestClose={() => setAcctResetTarget(null)}
      >
        <View style={styles.modalBackdrop}>
          <View style={styles.modalSheet}>
            <ScrollView keyboardShouldPersistTaps="handled">
              <View style={[styles.cardTop, { marginBottom: 12 }]}>
                <Text style={styles.cardTitle}>
                  Reset Password (@{acctResetTarget?.username})
                </Text>
                <TouchableOpacity onPress={() => setAcctResetTarget(null)}>
                  <Ionicons name="close-circle" size={26} color={COLORS.textSecondary} />
                </TouchableOpacity>
              </View>
              <FormField
                label="New Password (12+ chars)"
                value={acctNewPass}
                onChangeText={setAcctNewPass}
                secureTextEntry
                required
              />
              <FormField
                label="Confirm New Password"
                value={acctNewPassConfirm}
                onChangeText={setAcctNewPassConfirm}
                secureTextEntry
                required
              />
              <FormField
                label="Owner Current Password"
                value={acctResetOwnerPass}
                onChangeText={setAcctResetOwnerPass}
                secureTextEntry
                required
              />
              {user?.mfa_enabled && (
                <FormField
                  label="Authenticator or Backup Code"
                  value={acctResetMfa}
                  onChangeText={setAcctResetMfa}
                  placeholder="123456 or XXXX-XXXX"
                  required
                />
              )}
              <PrimaryButton
                title="Reset Supplier Password"
                variant="danger"
                onPress={handleResetAccountPassword}
                loading={poSubmitting}
              />
            </ScrollView>
          </View>
        </View>
      </Modal>

      <ConfirmModal
        visible={!!receiveTarget}
        title="Confirm Inventory Receipt"
        message={
          receiveTarget
            ? `Mark ${receiveTarget.purchase_number} as received and add its ${receiveTarget.items_count} item line(s) into inventory stock?`
            : ''
        }
        confirmText="Mark Received"
        loading={poSubmitting}
        onConfirm={handleMarkReceived}
        onCancel={() => setReceiveTarget(null)}
      />

      <ConfirmModal
        visible={!!acctStatusTarget}
        title={acctStatusTarget?.is_active ? 'Deactivate Supplier Account?' : 'Activate Supplier Account?'}
        message={
          acctStatusTarget?.is_active
            ? `Deactivating @${acctStatusTarget.username} will sign them out immediately.`
            : `Allow @${acctStatusTarget?.username} to access the Supplier Portal?`
        }
        confirmText={acctStatusTarget?.is_active ? 'Deactivate' : 'Activate'}
        confirmVariant={acctStatusTarget?.is_active ? 'danger' : 'primary'}
        loading={poSubmitting}
        onConfirm={handleToggleAccountStatus}
        onCancel={() => setAcctStatusTarget(null)}
      />
    </View>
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
    padding: 14,
    marginBottom: 10,
  },
  cardTop: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
  },
  cardTitle: {
    color: COLORS.text,
    fontSize: 15,
    fontWeight: '700',
  },
  cardSub: {
    color: COLORS.textSecondary,
    fontSize: 12,
    marginTop: 2,
  },
  totalAmount: {
    color: COLORS.secondary,
    fontSize: 15,
    fontWeight: '700',
  },
  linesBox: {
    marginTop: 8,
    paddingTop: 8,
    borderTopWidth: 1,
    borderTopColor: COLORS.border,
  },
  lineText: {
    color: COLORS.textSecondary,
    fontSize: 12,
    marginBottom: 3,
  },
  cardFooter: {
    color: COLORS.textMuted,
    fontSize: 11,
    marginTop: 6,
  },
  accountActionRow: {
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
  smallBtnText: {
    color: COLORS.text,
    fontSize: 12,
    fontWeight: '600',
    marginLeft: 4,
  },
  linesHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    marginVertical: 10,
  },
  addLineBtn: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  addLineText: {
    color: COLORS.secondary,
    fontSize: 13,
    fontWeight: '700',
    marginLeft: 4,
  },
  lineFormBox: {
    backgroundColor: COLORS.navBackground,
    borderRadius: 10,
    borderWidth: 1,
    borderColor: COLORS.border,
    padding: 12,
    marginBottom: 10,
  },
  grandTotalRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    marginVertical: 12,
    paddingTop: 10,
    borderTopWidth: 1,
    borderTopColor: COLORS.border,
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

