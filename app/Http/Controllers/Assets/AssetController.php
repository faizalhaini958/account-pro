<?php

namespace App\Http\Controllers\Assets;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetLocation;
use App\Models\ChartOfAccount;
use App\Models\Supplier;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class AssetController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('assets.view');

        $query = Asset::with(['category', 'location', 'assignedUser'])
            ->orderByDesc('created_at');

        // Filter by status
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Filter by category
        if ($request->filled('category_id')) {
            $query->where('asset_category_id', $request->category_id);
        }

        // Filter by location
        if ($request->filled('location_id')) {
            $query->where('asset_location_id', $request->location_id);
        }

        // Search
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('asset_code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhere('serial_number', 'like', "%{$search}%");
            });
        }

        $assets = $query->paginate(15)->withQueryString();

        $categories = AssetCategory::active()->orderBy('name')->get(['id', 'name', 'code']);
        $locations = AssetLocation::active()->orderBy('name')->get(['id', 'name', 'code']);

        // Summary statistics
        $statistics = [
            'total_assets' => Asset::count(),
            'total_value' => Asset::sum('purchase_cost'),
            'total_book_value' => Asset::sum('current_book_value'),
            'total_depreciation' => Asset::sum('accumulated_depreciation'),
            'active_count' => Asset::where('status', 'active')->count(),
            'disposed_count' => Asset::whereIn('status', ['disposed', 'sold', 'written_off'])->count(),
        ];

        return Inertia::render('Assets/Index', [
            'assets' => $assets,
            'categories' => $categories,
            'locations' => $locations,
            'statistics' => $statistics,
            'filters' => $request->only(['status', 'category_id', 'location_id', 'search']),
        ]);
    }

    public function create()
    {
        $this->authorize('assets.create');

        $categories = AssetCategory::active()->orderBy('name')->get();
        $locations = AssetLocation::active()->orderBy('name')->get();
        $suppliers = Supplier::orderBy('name')->get(['id', 'name']);
        // Only this company's members (the old query listed every user in the system).
        $users = User::whereHas('tenants', fn ($q) => $q->where('tenants.id', \App\Services\TenantContext::getTenantId()))->orderBy('name')->get(['id', 'name']);

        // Get relevant GL accounts
        $assetAccounts = ChartOfAccount::selectable()->where('type', 'asset')
            ->where('subtype', 'fixed_asset')
            ->orderBy('code')
            ->get(['id', 'code', 'name']);

        $expenseAccounts = ChartOfAccount::selectable()->where('type', 'expense')
            ->orderBy('code')
            ->get(['id', 'code', 'name']);

        // Generate next asset code
        $lastAsset = Asset::orderByDesc('id')->first();
        $nextNumber = $lastAsset ? (int) preg_replace('/[^0-9]/', '', $lastAsset->asset_code) + 1 : 1;
        $suggestedCode = 'AST-' . str_pad($nextNumber, 5, '0', STR_PAD_LEFT);

        return Inertia::render('Assets/Create', [
            'categories' => $categories,
            'locations' => $locations,
            'suppliers' => $suppliers,
            'users' => $users,
            'assetAccounts' => $assetAccounts,
            'expenseAccounts' => $expenseAccounts,
            'suggestedCode' => $suggestedCode,
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('assets.create');

        $validated = $request->validate([
            'asset_code' => ['required', 'string', 'max:30', Rule::unique('assets')->where('tenant_id', TenantContext::getTenantId())],
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'serial_number' => 'nullable|string|max:100',
            'model' => 'nullable|string|max:100',
            'manufacturer' => 'nullable|string|max:100',
            'barcode' => 'nullable|string|max:50',
            'asset_category_id' => 'nullable|tenant_exists:asset_categories,id',
            'asset_location_id' => 'nullable|tenant_exists:asset_locations,id',
            'purchase_date' => 'required|date',
            'in_service_date' => 'nullable|date',
            'purchase_cost' => 'required|numeric|min:0',
            'supplier_id' => 'nullable|tenant_exists:suppliers,id',
            'purchase_invoice_no' => 'nullable|string|max:50',
            'warranty_expiry' => 'nullable|string|max:50',
            'depreciation_method' => 'required|in:straight_line,declining_balance,sum_of_years,none',
            'useful_life_months' => 'required|integer|min:1',
            'salvage_value' => 'nullable|numeric|min:0',
            'depreciation_rate' => 'nullable|numeric|min:0|max:100',
            'asset_account_id' => 'nullable|tenant_exists:chart_of_accounts,id',
            'depreciation_account_id' => 'nullable|tenant_exists:chart_of_accounts,id',
            'accumulated_depreciation_account_id' => 'nullable|tenant_exists:chart_of_accounts,id',
            'assigned_to' => 'nullable|tenant_member',
            'assigned_department' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
        ]);

        DB::transaction(function () use ($validated) {
            $purchaseCost = $validated['purchase_cost'];
            $salvageValue = $validated['salvage_value'] ?? 0;

            Asset::create([
                ...$validated,
                'salvage_value' => $salvageValue,
                'accumulated_depreciation' => 0,
                'current_book_value' => $purchaseCost,
                'status' => 'active',
            ]);
        });

        if ($request->wantsJson()) {
            return response()->json(['success' => true]);
        }

        return redirect()->route('assets.index')
            ->with('success', 'Asset created successfully.');
    }

    public function show(Asset $asset)
    {
        $this->authorize('assets.view');

        $asset->load([
            'category',
            'location',
            'supplier',
            'assignedUser',
            'depreciations' => fn($q) => $q->orderByDesc('depreciation_date')->limit(12),
            'maintenances' => fn($q) => $q->orderByDesc('maintenance_date')->limit(10),
        ]);

        return Inertia::render('Assets/Show', [
            'asset' => $asset,
        ]);
    }

    public function edit(Asset $asset)
    {
        $this->authorize('assets.edit');

        $categories = AssetCategory::active()->orderBy('name')->get();
        $locations = AssetLocation::active()->orderBy('name')->get();
        $suppliers = Supplier::orderBy('name')->get(['id', 'name']);
        // Only this company's members (the old query listed every user in the system).
        $users = User::whereHas('tenants', fn ($q) => $q->where('tenants.id', \App\Services\TenantContext::getTenantId()))->orderBy('name')->get(['id', 'name']);

        $selectedAccountIds = [$asset->asset_account_id, $asset->depreciation_account_id, $asset->accumulated_depreciation_account_id];

        $assetAccounts = ChartOfAccount::selectable(...$selectedAccountIds)->where('type', 'asset')
            ->where('subtype', 'fixed_asset')
            ->orderBy('code')
            ->get(['id', 'code', 'name']);

        $expenseAccounts = ChartOfAccount::selectable(...$selectedAccountIds)->where('type', 'expense')
            ->orderBy('code')
            ->get(['id', 'code', 'name']);

        return Inertia::render('Assets/Edit', [
            'asset' => $asset,
            'categories' => $categories,
            'locations' => $locations,
            'suppliers' => $suppliers,
            'users' => $users,
            'assetAccounts' => $assetAccounts,
            'expenseAccounts' => $expenseAccounts,
        ]);
    }

    public function update(Request $request, Asset $asset)
    {
        $this->authorize('assets.edit');

        $validated = $request->validate([
            'asset_code' => ['required', 'string', 'max:30', Rule::unique('assets')->where('tenant_id', TenantContext::getTenantId())->ignore($asset->id)],
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'serial_number' => 'nullable|string|max:100',
            'model' => 'nullable|string|max:100',
            'manufacturer' => 'nullable|string|max:100',
            'barcode' => 'nullable|string|max:50',
            'asset_category_id' => 'nullable|tenant_exists:asset_categories,id',
            'asset_location_id' => 'nullable|tenant_exists:asset_locations,id',
            'purchase_date' => 'required|date',
            'in_service_date' => 'nullable|date',
            'purchase_cost' => 'required|numeric|min:0',
            'supplier_id' => 'nullable|tenant_exists:suppliers,id',
            'purchase_invoice_no' => 'nullable|string|max:50',
            'warranty_expiry' => 'nullable|string|max:50',
            'depreciation_method' => 'required|in:straight_line,declining_balance,sum_of_years,none',
            'useful_life_months' => 'required|integer|min:1',
            'salvage_value' => 'nullable|numeric|min:0',
            'depreciation_rate' => 'nullable|numeric|min:0|max:100',
            'asset_account_id' => 'nullable|tenant_exists:chart_of_accounts,id',
            'depreciation_account_id' => 'nullable|tenant_exists:chart_of_accounts,id',
            'accumulated_depreciation_account_id' => 'nullable|tenant_exists:chart_of_accounts,id',
            'assigned_to' => 'nullable|tenant_member',
            'assigned_department' => 'nullable|string|max:100',
            'status' => 'nullable|in:active,inactive',
            'notes' => 'nullable|string',
        ]);

        DB::transaction(function () use ($asset, $validated) {
            // Recalculate book value if cost changed
            $newPurchaseCost = $validated['purchase_cost'];
            $currentBookValue = $newPurchaseCost - $asset->accumulated_depreciation;

            $asset->update([
                ...$validated,
                'current_book_value' => max(0, $currentBookValue),
            ]);
        });

        return redirect()->route('assets.index')
            ->with('success', 'Asset updated successfully.');
    }

    public function destroy(Asset $asset, Request $request)
    {
        $this->authorize('assets.delete');

        // Handle bulk delete
        if ($request->has('ids')) {
            $ids = $request->input('ids');
            Asset::whereIn('id', $ids)->delete();

            return redirect()->route('assets.index')
                ->with('success', count($ids) . ' assets deleted successfully.');
        }

        $asset->delete();

        return redirect()->route('assets.index')
            ->with('success', 'Asset deleted successfully.');
    }

    /**
     * Dispose of an asset.
     */
    public function dispose(Request $request, Asset $asset)
    {
        $this->authorize('assets.edit');

        $validated = $request->validate([
            'disposal_date' => 'required|date',
            'disposal_method' => 'required|in:sold,scrapped,donated,traded_in,stolen,other',
            'disposal_amount' => 'nullable|numeric|min:0',
            'disposal_notes' => 'nullable|string',
        ]);

        DB::transaction(function () use ($asset, $validated) {
            $asset->update([
                'status' => $validated['disposal_method'] === 'sold' ? 'sold' : 'disposed',
                'disposal_date' => $validated['disposal_date'],
                'disposal_method' => $validated['disposal_method'],
                'disposal_amount' => $validated['disposal_amount'] ?? 0,
                'disposal_notes' => $validated['disposal_notes'],
            ]);

            // TODO: Create disposal journal entry if needed
        });

        return redirect()->route('assets.show', $asset)
            ->with('success', 'Asset disposed successfully.');
    }
}
