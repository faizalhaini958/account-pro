<?php

namespace App\Http\Controllers\Assets;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetMaintenance;
use App\Models\Supplier;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class AssetMaintenanceController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('assets.view');

        $query = AssetMaintenance::with(['asset', 'supplier', 'performedByUser'])
            ->orderByDesc('maintenance_date');

        // Filter by asset
        if ($request->filled('asset_id')) {
            $query->where('asset_id', $request->asset_id);
        }

        // Filter by status
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Filter by type
        if ($request->filled('maintenance_type')) {
            $query->where('maintenance_type', $request->maintenance_type);
        }

        $maintenances = $query->paginate(15)->withQueryString();

        $assets = Asset::active()->orderBy('name')->get(['id', 'asset_code', 'name']);

        // Get overdue maintenances count
        $overdueCount = AssetMaintenance::overdue()->count();

        return Inertia::render('Assets/Maintenance/Index', [
            'maintenances' => $maintenances,
            'assets' => $assets,
            'overdueCount' => $overdueCount,
            'filters' => $request->only(['asset_id', 'status', 'maintenance_type']),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('assets.create');

        $validated = $request->validate([
            'asset_id' => 'required|tenant_exists:assets,id',
            'maintenance_date' => 'required|date',
            'maintenance_type' => 'required|in:preventive,corrective,emergency,upgrade,inspection',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'cost' => 'nullable|numeric|min:0',
            'supplier_id' => 'nullable|tenant_exists:suppliers,id',
            'invoice_reference' => 'nullable|string|max:100',
            'next_maintenance_date' => 'nullable|date',
            'maintenance_interval_days' => 'nullable|integer|min:1',
            'status' => 'required|in:scheduled,in_progress,completed,cancelled',
            'performed_by' => 'nullable|tenant_member',
            'capitalize_cost' => 'boolean',
            'notes' => 'nullable|string',
        ]);

        DB::transaction(function () use ($validated) {
            $maintenance = AssetMaintenance::create([
                'tenant_id' => TenantContext::getTenantId(),
                ...$validated,
            ]);

            // If capitalizing cost, add to asset value
            if ($validated['capitalize_cost'] && $validated['cost'] > 0) {
                $asset = Asset::find($validated['asset_id']);
                $asset->update([
                    'purchase_cost' => $asset->purchase_cost + $validated['cost'],
                    'current_book_value' => $asset->current_book_value + $validated['cost'],
                ]);
            }
        });

        if ($request->wantsJson()) {
            return response()->json(['success' => true]);
        }

        return redirect()->route('assets.maintenance.index')
            ->with('success', 'Maintenance record created successfully.');
    }

    public function update(Request $request, AssetMaintenance $maintenance)
    {
        $this->authorize('assets.edit');

        $validated = $request->validate([
            'maintenance_date' => 'required|date',
            'maintenance_type' => 'required|in:preventive,corrective,emergency,upgrade,inspection',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'cost' => 'nullable|numeric|min:0',
            'supplier_id' => 'nullable|tenant_exists:suppliers,id',
            'invoice_reference' => 'nullable|string|max:100',
            'next_maintenance_date' => 'nullable|date',
            'maintenance_interval_days' => 'nullable|integer|min:1',
            'status' => 'required|in:scheduled,in_progress,completed,cancelled',
            'performed_by' => 'nullable|tenant_member',
            'notes' => 'nullable|string',
        ]);

        $maintenance->update($validated);

        return redirect()->route('assets.maintenance.index')
            ->with('success', 'Maintenance record updated successfully.');
    }

    public function destroy(AssetMaintenance $maintenance, Request $request)
    {
        $this->authorize('assets.delete');

        // Handle bulk delete
        if ($request->has('ids')) {
            $ids = $request->input('ids');
            AssetMaintenance::whereIn('id', $ids)->delete();

            return redirect()->route('assets.maintenance.index')
                ->with('success', count($ids) . ' maintenance records deleted successfully.');
        }

        $maintenance->delete();

        return redirect()->route('assets.maintenance.index')
            ->with('success', 'Maintenance record deleted successfully.');
    }
}
