<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\BusinessSetting;
use App\Models\InventoryCategory;
use App\Models\InventoryItem;
use App\Models\Unit;
use App\Services\StockNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class InventoryItemController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:100',
            'category' => 'nullable|integer|exists:inventory_categories,id',
            'status' => 'nullable|in:in_stock,low_stock,out_of_stock',
        ]);

        $search = trim((string) ($validated['search'] ?? ''));

        $query = InventoryItem::with(['category', 'unit'])
            ->select('inventory_items.*')
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($subQuery) use ($search) {
                    $subQuery->where('inventory_items.name', 'like', '%' . $search . '%')
                        ->orWhere('inventory_items.sku', 'like', '%' . $search . '%');
                });
            })
            ->when(!empty($validated['category']), function ($q) use ($validated) {
                $q->where('inventory_items.category_id', $validated['category']);
            })
            ->when(!empty($validated['status']), function ($q) use ($validated) {
                if ($validated['status'] === 'out_of_stock') {
                    $q->where('inventory_items.current_quantity', '<=', 0);
                } elseif ($validated['status'] === 'low_stock') {
                    $q->where('inventory_items.current_quantity', '>', 0)
                        ->whereColumn('inventory_items.current_quantity', '<=', 'inventory_items.minimum_stock_level');
                } elseif ($validated['status'] === 'in_stock') {
                    $q->whereColumn('inventory_items.current_quantity', '>', 'inventory_items.minimum_stock_level');
                }
            })
            ->distinct();

        $items = $query->latest('inventory_items.created_at')->paginate(15)->withQueryString();
        $categories = InventoryCategory::orderBy('name')->get();

        return view('inventory.index', compact('items', 'categories'));
    }

    public function create()
    {
        $settings = BusinessSetting::find(1);

        return view('inventory.form', [
            'item' => null,
            'categories' => InventoryCategory::where('is_active', true)->orderBy('name')->get(),
            'units' => Unit::where('is_active', true)->orderBy('name')->get(),
            'defaultMinimumStockLevel' => $settings?->default_minimum_stock_level ?? 0,
            'defaultReorderLevel' => $settings?->default_reorder_level ?? 0,
        ]);
    }

    public function store(Request $request)
    {
        $validated = InventoryItem::validateItemRequest($request);

        $item = InventoryItem::create($validated);
        StockNotificationService::clearStockCache();

        AuditLog::create([
            'user_id' => auth()->id(),
            'action' => 'inventory_created',
            'model_type' => InventoryItem::class,
            'model_id' => $item->id,
            'details' => 'Created inventory item: ' . $item->name,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->route('owner.inventory.index')->with('success', 'Inventory item created successfully.');
    }

    public function edit(InventoryItem $item)
    {
        return view('inventory.form', [
            'item' => $item,
            'categories' => InventoryCategory::where('is_active', true)
                ->orWhere('id', $item->category_id)
                ->orderBy('name')
                ->get(),
            'units' => Unit::where('is_active', true)
                ->orWhere('id', $item->unit_id)
                ->orderBy('name')
                ->get(),
            'defaultMinimumStockLevel' => 0,
            'defaultReorderLevel' => 0,
        ]);
    }

    public function update(Request $request, InventoryItem $item)
    {
        $validated = InventoryItem::validateItemRequest($request, $item);

        $item->update($validated);
        StockNotificationService::clearStockCache();

        AuditLog::create([
            'user_id' => auth()->id(),
            'action' => 'inventory_updated',
            'model_type' => InventoryItem::class,
            'model_id' => $item->id,
            'details' => 'Updated inventory item: ' . $item->name,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->route('owner.inventory.index')->with('success', 'Inventory item updated successfully.');
    }
}
