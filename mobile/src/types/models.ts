export type UserRole = 'system_admin' | 'owner' | 'staff' | 'supplier';

export interface UserProfile {
  id: number;
  name: string;
  username: string;
  email: string;
  phone: string | null;
  role: UserRole;
  role_label: string;
  supplier_id?: number | null;
  supplier_name?: string | null;
  permission_groups?: string[];
  is_active: boolean;
  mfa_enabled: boolean;
  mfa_required?: boolean;
  mfa_enrollment_required?: boolean;
  backup_codes_remaining?: number;
  last_login_at: string | null;
  created_at?: string | null;
}

export interface BusinessSummary {
  business_name: string;
  session_timeout_minutes: number;
  default_minimum_stock_level: number;
  default_reorder_level: number;
}

export interface InventoryItemModel {
  id: number;
  name: string;
  sku: string;
  description: string | null;
  category_id: number;
  category_name: string;
  unit_id: number;
  unit_name: string;
  unit_short_name: string;
  current_quantity: number;
  minimum_stock_level: number;
  reorder_level: number;
  status: 'Available' | 'Low Stock' | 'Out of Stock';
  is_low_stock: boolean;
  is_out_of_stock: boolean;
  is_active: boolean;
  last_counted_at: string | null;
  updated_at?: string | null;
}

export interface CategoryOption {
  id: number;
  name: string;
  description?: string | null;
  is_active: boolean;
  items_count?: number;
}

export interface UnitOption {
  id: number;
  name: string;
  short_name: string;
  description?: string | null;
  is_active: boolean;
  items_count?: number;
}

export type TransactionType = 'stock_in' | 'stock_out' | 'adjustment' | 'spoilage';

export interface StockTransactionModel {
  id: number;
  inventory_item_id: number;
  item_name: string;
  item_sku: string;
  unit_short_name: string;
  user_id: number;
  user_name: string;
  transaction_type: TransactionType;
  quantity: number;
  previous_quantity: number;
  updated_quantity: number;
  reason: string | null;
  transaction_date: string | null;
}

export interface SupplierModel {
  id: number;
  name: string;
  contact_person: string | null;
  phone: string | null;
  email: string | null;
  address: string | null;
  notes: string | null;
  is_active: boolean;
  purchases_count: number;
  created_at: string | null;
}

export interface PurchaseLineItemModel {
  id: number;
  inventory_item_id: number;
  item_name: string;
  item_sku: string;
  unit_short_name: string;
  quantity: number;
  unit_cost: number;
  total_cost: number;
}

export interface PurchaseModel {
  id: number;
  purchase_number: string;
  supplier_id: number | null;
  supplier_name: string;
  created_by: number;
  created_by_name: string;
  purchase_date: string;
  total_amount: number;
  notes: string | null;
  fulfillment_mode?: 'direct_received' | 'supplier_po';
  supplier_status?: 'pending' | 'confirmed' | 'rejected';
  delivery_status?: 'awaiting_confirmation' | 'scheduled' | 'in_transit' | 'delivered' | 'cancelled';
  received_in_inventory?: boolean;
  invoice_number?: string | null;
  delivery_notes?: string | null;
  supplier_responded_at?: string | null;
  delivered_at?: string | null;
  items_count: number;
  items?: PurchaseLineItemModel[];
  created_at?: string | null;
}

export interface PendingCounts {
  adjustments: number;
  supplier_pos: number;
  confirmed_po_receipts: number;
  access_requests: number;
  staff_requests: number;
}

export interface StockAdjustmentRequestModel {
  id: number;
  inventory_item_id: number;
  requested_by: number;
  reviewed_by?: number | null;
  request_type: 'adjustment' | 'stock_count';
  previous_quantity: number | string;
  counted_quantity: number | string;
  reason: string;
  status: 'pending' | 'approved' | 'rejected';
  review_notes?: string | null;
  reviewed_at?: string | null;
  created_at?: string | null;
  inventory_item?: {
    id: number;
    name: string;
    sku?: string;
    current_quantity?: number | string;
    unit?: { short_name: string; name?: string } | null;
  } | null;
  requester?: { id: number; name: string; username: string } | null;
  reviewer?: { id: number; name: string; username: string } | null;
}

export interface BusinessAccessRequestModel {
  id: number;
  system_admin_id: number;
  scope: string;
  reason: string;
  duration_minutes: number;
  status: 'pending' | 'approved' | 'rejected' | 'expired' | 'revoked';
  review_notes?: string | null;
  reviewed_at?: string | null;
  expires_at?: string | null;
  revoked_at?: string | null;
  created_at?: string | null;
  system_admin?: { id: number; name: string; username: string; email?: string } | null;
  reviewer?: { id: number; name: string; username: string } | null;
}

export interface AuditLogModel {
  id: number;
  user_id: number | null;
  user_name: string;
  username: string | null;
  user_role: string | null;
  action: string;
  model_type: string | null;
  model_id: number | null;
  details: string | null;
  ip_address: string | null;
  created_at: string | null;
}

export type NotificationCategory = 'out_of_stock' | 'low_stock' | 'reorder' | 'spoilage';
export type NotificationSeverity = 'danger' | 'warning' | 'info' | 'spoilage';
export type NotificationActionType = 'stock_in' | 'spoilage_history';

export interface StockNotificationItem {
  id: string;
  category: NotificationCategory;
  severity: NotificationSeverity;
  badge: string;
  title: string;
  message: string;
  item_id: number | null;
  transaction_id: number | null;
  action_type: NotificationActionType;
  time_ago: string | null;
  created_at: string | null;
}

export interface StockNotificationCounts {
  out_of_stock: number;
  low_stock: number;
  reorder: number;
  spoilage: number;
}

export interface StockNotificationResponse {
  total_count: number;
  counts: StockNotificationCounts;
  notifications: StockNotificationItem[];
}

export interface ActiveSessionRecord {
  user_id: number;
  username: string;
  name: string;
  role: string | null;
  device_info: string;
  logged_in_at: string | null;
  last_activity_at: string | null;
  status: string;
}

export interface SettingsSystemInfo {
  application_version?: string;
  environment?: string;
  database_driver?: string;
  database_status: string;
  single_active_session_status: string;
  email_mfa_available?: boolean;
  email_mfa_reason?: string | null;
  owner_mfa_status: string;
}

export interface MfaStartResponse {
  message: string;
  enrollment_id: string;
  setup_key: string;
  otpauth_uri: string;
  issuer: string;
  account: string;
  mandatory: boolean;
}

export interface MfaVerifyResponse {
  message: string;
  enrollment_id: string;
  backup_codes: string[];
  mfa_enabled: boolean;
}

export interface MfaConfirmResponse {
  message: string;
  mfa_enabled: boolean;
  mfa_confirmed_at: string | null;
  backup_codes_remaining: number;
}

export interface RegenerateBackupCodesResponse {
  message: string;
  backup_codes: string[];
  backup_codes_remaining: number;
}



