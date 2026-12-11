<?php

namespace App\Http\Controllers\Assets;

use App\Http\Controllers\Controller;
use App\Models\AssetCategory;
use App\Models\ChartOfAccount;
use App\Services\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class AssetCategoryController extends Controller
{
    public function index()
    {
        $this->authorize('assets.view');

        $categories = AssetCategory::withCount('assets')
            ->with(['assetAccount', 'depreciationAccount', 'accumulatedDepreciationAccount'])
            ->orderBy('name')
            ->get();

        return Inertia::render('Assets/Categories/Index', [
            'categories' => $categories,
        ]);
    }

    public function create()
    {
        $this->authorize('assets.create');

        $assetAccounts = ChartOfAccount::selectable()->where('type', 'asset')
            ->where('subtype', 'fixed_asset')
            ->orderBy('code')
            ->get(['id', 'code', 'name']);

        $expenseAccounts = ChartOfAccount::selectable()->where('type', 'expense')
            ->orderBy('code')
            ->get(['id', 'code', 'name']);

        $liabilityAccounts = ChartOfAccount::selectable()->where('type', 'asset')
            ->where(function($q) {
                $q->where('subtype', 'fixed_asset')
                    ->orWhere('name', 'like', '%accumulated%depreciation%');
            })
            ->orderBy('code')
            ->get(['id', 'code', 'name']);

        return Inertia::render('Assets/Categories/Create', [
            'assetAccounts' => $assetAccounts,
            'expenseAccounts' => $expenseAccounts,
            'liabilityAccounts' => $liabilityAccounts,
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('assets.create');

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:20', Rule::unique('asset_categories')->where('tenant_id', TenantContext::getTenantId())],
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'depreciation_method' => 'required|in:straight_line,declining_balance,sum_of_years,none',
            'useful_life_years' => 'nullable|integer|min:1|max:100',
            'depreciation_rate' => 'nullable|numeric|min:0|max:100',
            'salvage_value_percent' => 'nullable|numeric|min:0|max:100',
            'asset_account_id' => 'nullable|tenant_exists:chart_of_accounts,id',
            'depreciation_account_id' => 'nullable|tenant_exists:chart_of_accounts,id',
            'accumulated_depreciation_account_id' => 'nullable|tenant_exists:chart_of_accounts,id',
            'is_active' => 'boolean',
        ]);

        AssetCategory::create($validated);

        if ($request->wantsJson()) {
            return response()->json(['success' => true]);
        }

        return redirect()->route('assets.categories.index')
            ->with('success', 'Asset category created successfully.');
    }

    public function edit(AssetCategory $category)
    {
        $this->authorize('assets.edit');

        $selectedAccountIds = [$category->asset_account_id, $category->depreciation_account_id, $category->accumulated_depreciation_account_id];

        $assetAccounts = ChartOfAccount::selectable(...$selectedAccountIds)->where('type', 'asset')
            ->where('subtype', 'fixed_asset')
            ->orderBy('code')
            ->get(['id', 'code', 'name']);

        $expenseAccounts = ChartOfAccount::selectable(...$selectedAccountIds)->where('type', 'expense')
            ->orderBy('code')
            ->get(['id', 'code', 'name']);

        $liabilityAccounts = ChartOfAccount::selectable(...$selectedAccountIds)->where('type', 'asset')
            ->where(function($q) {
                $q->where('subtype', 'fixed_asset')
                    ->orWhere('name', 'like', '%accumulated%depreciation%');
            })
            ->orderBy('code')
            ->get(['id', 'code', 'name']);

        return Inertia::render('Assets/Categories/Edit', [
            'category' => $category,
            'assetAccounts' => $assetAccounts,
            'expenseAccounts' => $expenseAccounts,
            'liabilityAccounts' => $liabilityAccounts,
        ]);
    }

    public function update(Request $request, AssetCategory $category)
    {
        $this->authorize('assets.edit');

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:20', Rule::unique('asset_categories')->where('tenant_id', TenantContext::getTenantId())->ignore($category->id)],
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'depreciation_method' => 'required|in:straight_line,declining_balance,sum_of_years,none',
            'useful_life_years' => 'nullable|integer|min:1|max:100',
            'depreciation_rate' => 'nullable|numeric|min:0|max:100',
            'salvage_value_percent' => 'nullable|numeric|min:0|max:100',
            'asset_account_id' => 'nullable|tenant_exists:chart_of_accounts,id',
            'depreciation_account_id' => 'nullable|tenant_exists:chart_of_accounts,id',
            'accumulated_depreciation_account_id' => 'nullable|tenant_exists:chart_of_accounts,id',
            'is_active' => 'boolean',
        ]);

        $category->update($validated);

        return redirect()->route('assets.categories.index')
            ->with('success', 'Asset category updated successfully.');
    }

    public function destroy(AssetCategory $category, Request $request)
    {
        $this->authorize('assets.delete');

        // Check if category has assets
        if ($category->assets()->exists()) {
            return back()->with('error', 'Cannot delete category with existing assets.');
        }

        // Handle bulk delete
        if ($request->has('ids')) {
            $ids = $request->input('ids');

            // Check if any categories have assets
            $categoriesWithAssets = AssetCategory::whereIn('id', $ids)
                ->whereHas('assets')
                ->count();

            if ($categoriesWithAssets > 0) {
                return back()->with('error', 'Cannot delete categories with existing assets.');
            }

            AssetCategory::whereIn('id', $ids)->delete();

            return redirect()->route('assets.categories.index')
                ->with('success', count($ids) . ' categories deleted successfully.');
        }

        $category->delete();

        return redirect()->route('assets.categories.index')
            ->with('success', 'Asset category deleted successfully.');
    }
}
