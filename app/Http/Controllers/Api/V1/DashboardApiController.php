<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\DashboardController;
use App\Models\BusinessAccessRequest;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\Purchase;
use App\Models\Role;
use App\Models\StockAdjustmentRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardApiController extends DashboardController
{
    public function overview(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['role', 'supplier']);
        $roleName = $user->roleName();

        if ($roleName === 'system_admin') {
            \App\Services\PermissionService::expireElapsedGrants();

            return response()->json([
                'role' => 'system_admin',
                'summary' => [
                    'active_sessions' => \App\Models\UserActiveSession::count(),
                    'pending_access_requests' => \App\Models\BusinessAccessRequest::where('system_admin_id', $user->id)->where('status', 'pending')->count(),
                    'active_access_grants' => \App\Models\BusinessAccessRequest::activeGrants($user->id)->count(),
                    'maintenance_mode' => \App\Services\ActiveSessionManager::hasTable('technical_settings')
                        ? (bool) \App\Models\TechnicalSetting::current()->maintenance_mode
                        : false,
                ],
                'recent_security_events' => \App\Services\ActiveSessionManager::hasTable('technical_audit_logs')
                    ? \App\Models\TechnicalAuditLog::latest()->take(10)->get(['id', 'category', 'action', 'details', 'created_at'])
                    : [],
            ]);
        }

        if ($roleName === 'supplier') {
            $supplierId = (int) ($user->supplier_id ?? 0);
            $ordersQuery = Purchase::where('supplier_id', $supplierId);

            return response()->json([
                'role' => 'supplier',
                'supplier_name' => $user->supplier?->name,
                'summary' => [
                    'pending_orders' => (clone $ordersQuery)->where('supplier_status', 'pending')->count(),
                    'confirmed_orders' => (clone $ordersQuery)->where('supplier_status', 'confirmed')->count(),
                    'delivered_orders' => (clone $ordersQuery)->where('delivery_status', 'delivered')->count(),
                    'total_orders' => (clone $ordersQuery)->count(),
                ],
                'recent_orders' => (clone $ordersQuery)
                    ->latest('purchase_date')
                    ->take(8)
                    ->get(['id', 'purchase_number', 'purchase_date', 'supplier_status', 'delivery_status', 'invoice_number', 'total_amount']),
            ]);
        }

        [$startDate, $endDate, $rangeKey, $rangeLabel] = $this->resolveDateRange($request);

        [$totalItemsCount, $inStockCount, $lowStockCount, $outOfStockCount] = $this->getInventorySummaryCounts();

        $urgentItems = InventoryItem::with(['category', 'unit'])
            ->where('is_active', true)
            ->where(function ($q) {
                $q->where('current_quantity', '<=', 0)
                    ->orWhereColumn('current_quantity', '<=', 'minimum_stock_level');
            })
            ->orderByRaw('CASE WHEN current_quantity <= 0 THEN 0 ELSE 1 END ASC')
            ->orderByRaw('(current_quantity / NULLIF(minimum_stock_level, 0)) ASC')
            ->take(10)
            ->get()
            ->map(fn (InventoryItem $item) => InventoryApiController::formatItem($item));

        $statusDistribution = [
            'labels' => ['In Stock (Healthy)', 'Low Stock (Warning)', 'Out of Stock (Depleted)'],
            'data' => [$inStockCount, $lowStockCount, $outOfStockCount],
        ];

        $isOwner = $user->isOwner();

        if ($isOwner) {
            $purchaseStats = Purchase::realized()
                ->where('purchase_date', '>=', $startDate->format('Y-m-d'))
                ->where('purchase_date', '<=', $endDate->format('Y-m-d 23:59:59'))
                ->selectRaw('COALESCE(SUM(total_amount), 0) as total_expenses, COUNT(*) as purchases_count')
                ->first();

            $purchasingExpenses = (float) ($purchaseStats->total_expenses ?? 0);
            $purchasesCount = (int) ($purchaseStats->purchases_count ?? 0);

            $periodMovementsCount = InventoryTransaction::whereBetween('transaction_date', [
                $startDate->copy()->startOfDay(),
                $endDate->copy()->endOfDay(),
            ])->count();

            [$chartLabels, $stockInData, $stockOutData, $hasStockMovement] = $this->buildStockMovementTimeline($startDate, $endDate);
            [$purchaseLabels, $purchaseSpendData, $hasPurchasesInPeriod] = $this->buildPurchasesTimeline($startDate, $endDate);

            $recentTransactions = InventoryTransaction::with(['inventoryItem.unit', 'user'])
                ->latest('transaction_date')
                ->take(8)
                ->get()
                ->map(fn (InventoryTransaction $tx) => TransactionApiController::formatTransaction($tx));

            $recentPurchases = Purchase::with(['supplier', 'creator'])
                ->withCount('items')
                ->latest('purchase_date')
                ->take(5)
                ->get()
                ->map(fn (Purchase $purchase) => [
                    'id' => $purchase->id,
                    'purchase_number' => $purchase->purchase_number,
                    'supplier_name' => $purchase->supplier?->name ?? 'Direct / Walk-in',
                    'created_by_name' => $purchase->creator?->name ?? 'System',
                    'purchase_date' => $purchase->purchase_date?->format('Y-m-d'),
                    'items_count' => (int) $purchase->items_count,
                    'total_amount' => (float) $purchase->total_amount,
                    'fulfillment_mode' => $purchase->fulfillment_mode ?? 'direct_received',
                    'supplier_status' => $purchase->supplier_status ?? 'confirmed',
                    'delivery_status' => $purchase->delivery_status ?? 'delivered',
                    'received_in_inventory' => (bool) ($purchase->received_in_inventory ?? true),
                ]);

            $staffRoleId = Role::where('name', 'staff')->value('id');
            $pendingCounts = [
                'adjustments' => StockAdjustmentRequest::where('status', 'pending')->count(),
                'supplier_pos' => Purchase::where('supplier_status', 'pending')->count(),
                'confirmed_po_receipts' => Purchase::where('supplier_status', 'confirmed')->where('received_in_inventory', false)->count(),
                'access_requests' => BusinessAccessRequest::where('status', 'pending')->count(),
                'staff_requests' => $staffRoleId
                    ? User::where('role_id', $staffRoleId)->where('is_active', false)->whereNull('last_login_at')->count()
                    : 0,
            ];

            return response()->json([
                'role' => 'owner',
                'range' => [
                    'key' => $rangeKey,
                    'label' => $rangeLabel,
                    'from' => $startDate->format('Y-m-d'),
                    'to' => $endDate->format('Y-m-d'),
                ],
                'summary' => [
                    'total_items' => $totalItemsCount,
                    'in_stock_count' => $inStockCount,
                    'low_stock_count' => $lowStockCount,
                    'out_of_stock_count' => $outOfStockCount,
                    'period_movements_count' => $periodMovementsCount,
                    'purchasing_expenses' => round($purchasingExpenses, 2),
                    'purchases_count' => $purchasesCount,
                ],
                'pending_counts' => $pendingCounts,
                'urgent_items' => $urgentItems,
                'charts' => [
                    'stock_movements' => [
                        'labels' => $chartLabels,
                        'stock_in' => $stockInData,
                        'stock_out' => $stockOutData,
                        'has_data' => $hasStockMovement,
                    ],
                    'purchases_timeline' => [
                        'labels' => $purchaseLabels,
                        'spend' => $purchaseSpendData,
                        'has_data' => $hasPurchasesInPeriod,
                    ],
                    'status_distribution' => $statusDistribution,
                ],
                'recent_transactions' => $recentTransactions,
                'recent_purchases' => $recentPurchases,
            ]);
        }

        $staffUserId = (int) $user->id;
        $periodMovementsCount = InventoryTransaction::where('user_id', $staffUserId)
            ->whereBetween('transaction_date', [
                $startDate->copy()->startOfDay(),
                $endDate->copy()->endOfDay(),
            ])->count();

        [$chartLabels, $stockInData, $stockOutData, $hasStockMovement] = $this->buildStockMovementTimeline($startDate, $endDate, $staffUserId);

        $recentTransactions = InventoryTransaction::with(['inventoryItem.unit', 'user'])
            ->where('user_id', $staffUserId)
            ->latest('transaction_date')
            ->take(8)
            ->get()
            ->map(fn (InventoryTransaction $tx) => TransactionApiController::formatTransaction($tx));

        return response()->json([
            'role' => 'staff',
            'range' => [
                'key' => $rangeKey,
                'label' => $rangeLabel,
                'from' => $startDate->format('Y-m-d'),
                'to' => $endDate->format('Y-m-d'),
            ],
            'summary' => [
                'total_items' => $totalItemsCount,
                'in_stock_count' => $inStockCount,
                'low_stock_count' => $lowStockCount,
                'out_of_stock_count' => $outOfStockCount,
                'period_movements_count' => $periodMovementsCount,
                'pending_adjustment_requests' => StockAdjustmentRequest::where('requested_by', $staffUserId)->where('status', 'pending')->count(),
            ],
            'urgent_items' => $urgentItems,
            'charts' => [
                'stock_movements' => [
                    'labels' => $chartLabels,
                    'stock_in' => $stockInData,
                    'stock_out' => $stockOutData,
                    'has_data' => $hasStockMovement,
                ],
                'status_distribution' => $statusDistribution,
            ],
            'recent_transactions' => $recentTransactions,
        ]);
    }
}
