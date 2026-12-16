<?php

namespace App\Http\Controllers\Assets;

use App\Http\Controllers\Controller;
use App\Models\AssetLocation;
use App\Services\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class AssetLocationController extends Controller
{
    public function index()
    {
        $this->authorize('assets.view');

        $locations = AssetLocation::withCount('assets')
            ->orderBy('name')
            ->get();

        return Inertia::render('Assets/Locations/Index', [
            'locations' => $locations,
        ]);
    }

    public function store(Request $request)
    {
        $this->authorize('assets.create');

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:20', Rule::unique('asset_locations')->where('tenant_id', TenantContext::getTenantId())],
            'name' => 'required|string|max:255',
            'address' => 'nullable|string',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'country' => 'nullable|string|max:100',
            'contact_person' => 'nullable|string|max:100',
            'contact_phone' => 'nullable|string|max:20',
            'is_active' => 'boolean',
        ]);

        AssetLocation::create($validated);

        if ($request->wantsJson()) {
            return response()->json(['success' => true]);
        }

        return redirect()->route('assets.locations.index')
            ->with('success', 'Asset location created successfully.');
    }

    public function update(Request $request, AssetLocation $location)
    {
        $this->authorize('assets.edit');

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:20', Rule::unique('asset_locations')->where('tenant_id', TenantContext::getTenantId())->ignore($location->id)],
            'name' => 'required|string|max:255',
            'address' => 'nullable|string',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'country' => 'nullable|string|max:100',
            'contact_person' => 'nullable|string|max:100',
            'contact_phone' => 'nullable|string|max:20',
            'is_active' => 'boolean',
        ]);

        $location->update($validated);

        return redirect()->route('assets.locations.index')
            ->with('success', 'Asset location updated successfully.');
    }

    public function destroy(AssetLocation $location, Request $request)
    {
        $this->authorize('assets.delete');

        // Check if location has assets
        if ($location->assets()->exists()) {
            return back()->with('error', 'Cannot delete location with existing assets.');
        }

        // Handle bulk delete
        if ($request->has('ids')) {
            $ids = $request->input('ids');

            $locationsWithAssets = AssetLocation::whereIn('id', $ids)
                ->whereHas('assets')
                ->count();

            if ($locationsWithAssets > 0) {
                return back()->with('error', 'Cannot delete locations with existing assets.');
            }

            AssetLocation::whereIn('id', $ids)->delete();

            return redirect()->route('assets.locations.index')
                ->with('success', count($ids).' locations deleted successfully.');
        }

        $location->delete();

        return redirect()->route('assets.locations.index')
            ->with('success', 'Asset location deleted successfully.');
    }
}
