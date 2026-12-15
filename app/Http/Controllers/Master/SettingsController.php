<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class SettingsController extends Controller
{
    public function index()
    {
        $tenant = \App\Services\TenantContext::getTenant();

        if (! $tenant) {
            abort(403, 'No active tenant selected.');
        }

        return Inertia::render('Master/Settings/Index', [
            'tenant' => $tenant,
            'coa_assets' => \App\Models\ChartOfAccount::selectable()->where('type', 'asset')->get(),
            'coa_income' => \App\Models\ChartOfAccount::selectable()->where('type', 'income')->get(),
            'coa_liabilities' => \App\Models\ChartOfAccount::selectable()->where('type', 'liability')->get(),
            'coa_cogs' => \App\Models\ChartOfAccount::selectable()->whereIn('type', ['cogs', 'expense'])->orderBy('code')->get(),
            'gl_settings' => collect(\App\Services\Posting\GLAccountResolver::CONFIGURABLE_ROLES)
                ->mapWithKeys(fn ($role) => [$role => (string) data_get($tenant->settings, "gl.{$role}", '')])
                ->all(),
            // G2-02: the reminder switch moved to Settings → Reminders; this card only links there.
            'payment_reminders' => \App\Services\Messaging\ReminderPolicy::enabled($tenant),
        ]);
    }

    public function update(Request $request)
    {
        $tenant = \App\Services\TenantContext::getTenant();

        if (! $tenant) {
            abort(403, 'No active tenant selected.');
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => [$tenant->setup_required ? 'required' : 'nullable', 'string', 'max:50'],
            // 'address' => 'nullable|string', // Removed simple address
            'address_1' => [$tenant->setup_required ? 'required' : 'nullable', 'string', 'max:255'],
            'address_2' => 'nullable|string|max:255',
            'city' => [$tenant->setup_required ? 'required' : 'nullable', 'string', 'max:100'],
            'state' => [$tenant->setup_required ? 'required' : 'nullable', 'string', 'max:100'],
            'postcode' => [$tenant->setup_required ? 'required' : 'nullable', 'string', 'max:20'],
            'country' => 'nullable|string|max:100',
            'website' => 'nullable|url|max:255',
            'logo' => 'nullable|image|max:2048', // Max 2MB
            'remove_logo' => 'nullable|boolean',
            'signature' => 'nullable|image|mimes:png,jpg,jpeg,svg|max:2048', // Max 2MB
            'signature_name' => 'nullable|string|max:255',
            'remove_signature' => 'nullable|boolean',
            'sst_number' => 'nullable|string|max:50',
            'sst_rate' => 'required|numeric|min:0|max:100',
            'is_sst_registered' => 'boolean',
            'sst_registration_number' => 'nullable|string|max:50',
            ...\App\Services\Posting\GLAccountResolver::validationRules($tenant->id),
        ]);

        $settings = \App\Services\Posting\GLAccountResolver::mergeSettings(
            $tenant->settings ?? [],
            $validated['gl_settings'] ?? null,
        );

        // Handle Logo Upload
        if ($request->hasFile('logo')) {
            $oldLogo = $tenant->logo_path;
            $path = $request->file('logo')->store('logos', 'public');
            $tenant->logo_path = $path;
            $tenant->save();
            if ($oldLogo) {
                Storage::disk('public')->delete($oldLogo);
            }
        } elseif ($request->boolean('remove_logo')) {
            $oldLogo = $tenant->logo_path;
            $tenant->logo_path = null;
            $tenant->save();
            if ($oldLogo) {
                Storage::disk('public')->delete($oldLogo);
            }
        }

        // Handle Signature Upload
        if ($request->hasFile('signature')) {
            // Delete old signature if exists
            if ($tenant->signature_path && Storage::disk('public')->exists($tenant->signature_path)) {
                Storage::disk('public')->delete($tenant->signature_path);
            }

            // Store new signature
            $path = $request->file('signature')->store('signatures', 'public');
            $tenant->signature_path = $path;
            $tenant->signature_name = $validated['signature_name'] ?? null;
            $tenant->save();
        } elseif ($request->input('signature_name') && ! $request->input('remove_signature')) {
            // Update signature name only
            $tenant->signature_name = $validated['signature_name'];
            $tenant->save();
        }

        // Handle Signature Removal
        if ($request->input('remove_signature')) {
            if ($tenant->signature_path && Storage::disk('public')->exists($tenant->signature_path)) {
                Storage::disk('public')->delete($tenant->signature_path);
            }
            $tenant->signature_path = null;
            $tenant->signature_name = null;
            $tenant->save();
        }

        $tenant->update([
            'name' => $validated['name'],
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'],
            'address_1' => $validated['address_1'] ?? null,
            'address_2' => $validated['address_2'] ?? null,
            'city' => $validated['city'] ?? null,
            'state' => $validated['state'] ?? null,
            'postcode' => $validated['postcode'] ?? null,
            'country' => $validated['country'] ?? 'Malaysia',
            // 'address' => $validated['address'],
            'website' => $validated['website'] ?? null,
            'sst_number' => $validated['sst_number'] ?? null,
            'sst_rate' => $validated['sst_rate'],
            'settings' => $settings,
            'setup_required' => false,
        ]);

        return redirect()->back()->with('success', 'Settings updated successfully.');
    }
}
