<?php

namespace App\Http\Controllers\Assets;

use App\Exceptions\DocumentStateException;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetDepreciation;
use App\Models\AssetLocation;
use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Posting\GLAccountResolver;
use App\Services\Posting\Rules\AssetAcquisitionPostingRule;
use App\Services\Posting\Rules\AssetDisposalPostingRule;
use App\Services\PostingService;
use App\Services\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AssetController extends Controller
{
    /** Statuses an asset can be disposed of from. */
    private const DISPOSABLE = ['active', 'inactive', 'fully_depreciated'];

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
        $suggestedCode = 'AST-'.str_pad($nextNumber, 5, '0', STR_PAD_LEFT);

        return Inertia::render('Assets/Create', [
            'categories' => $categories,
            'locations' => $locations,
            'suppliers' => $suppliers,
            'users' => $users,
            'assetAccounts' => $assetAccounts,
            'expenseAccounts' => $expenseAccounts,
            'fundingAccounts' => $this->fundingAccounts(),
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
            ...$this->acquisitionRules(),
            'assigned_to' => 'nullable|tenant_member',
            'assigned_department' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
        ]);

        $validated = $this->normaliseAcquisition($validated);

        // One step, like expenses (D7): the asset and its purchase entry, all or nothing.
        DB::transaction(function () use ($validated) {
            $asset = Asset::create([
                ...$validated,
                'salvage_value' => $validated['salvage_value'] ?? 0,
                'accumulated_depreciation' => 0,
                'current_book_value' => $validated['purchase_cost'],
                'status' => 'active',
            ]);

            $this->postAcquisition($asset);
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
            'depreciations' => fn ($q) => $q->orderByDesc('depreciation_date')->limit(12),
            'maintenances' => fn ($q) => $q->orderByDesc('maintenance_date')->limit(10),
            'disposalAccount:id,code,name',
            'disposalJournal:id,number',
        ]);

        return Inertia::render('Assets/Show', [
            'asset' => $asset->append('disposal_gain_loss'),
            // Where disposal proceeds can be received: cash, bank and other non-fixed asset accounts.
            'proceedsAccounts' => ChartOfAccount::selectable()
                ->where('type', 'asset')
                ->where(fn ($q) => $q->whereNull('subtype')->orWhereNotIn('subtype', ['fixed_asset', 'depreciation']))
                ->orderBy('code')
                ->get(['id', 'code', 'name']),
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
            'fundingAccounts' => $this->fundingAccounts($asset->acquisition_account_id),
            // Cost, date, accounts and payment are fixed once depreciated or disposed of.
            'ledgerLocked' => rescue(fn () => $this->guardLedgerChange($asset) ?? false, true, false),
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
            ...$this->acquisitionRules(),
            'assigned_to' => 'nullable|tenant_member',
            'assigned_department' => 'nullable|string|max:100',
            'status' => 'nullable|in:active,inactive',
            'notes' => 'nullable|string',
        ]);

        $validated = $this->normaliseAcquisition($validated);

        DB::transaction(function () use ($asset, $validated) {
            $asset = Asset::with('category')->lockForUpdate()->findOrFail($asset->id);
            $before = $this->ledgerSignature($asset);

            if (in_array($asset->status, ['disposed', 'sold'], true)) {
                unset($validated['status']); // a disposed asset stays disposed
            }

            $asset->fill([
                ...$validated,
                'current_book_value' => max(0, $validated['purchase_cost'] - $asset->accumulated_depreciation),
            ]);
            $asset->unsetRelation('category');

            // Cost, date, accounts or how it was paid changed: reverse the purchase entry and post it again.
            if ($this->ledgerSignature($asset) !== $before) {
                $this->guardLedgerChange($asset);
                $this->reverseAcquisition($asset, 'Edit asset '.$asset->asset_code);
                $asset->acquisition_journal_id = null;
                $asset->save();
                $this->postAcquisition($asset);
            } else {
                $asset->save();
            }
        });

        return redirect()->route('assets.index')
            ->with('success', 'Asset updated successfully.');
    }

    public function destroy(Asset $asset, Request $request)
    {
        $this->authorize('assets.delete');

        // Bulk delete or one asset; each one's purchase entry is reversed, all or nothing.
        $ids = $request->has('ids') ? (array) $request->input('ids') : [$asset->id];

        DB::transaction(function () use ($ids) {
            foreach (Asset::with('category')->whereIn('id', $ids)->lockForUpdate()->get() as $one) {
                $this->guardLedgerChange($one, deleting: true);
                $this->reverseAcquisition($one, 'Delete asset '.$one->asset_code);
                AssetDepreciation::where('asset_id', $one->id)->draft()->delete();
                $one->delete();
            }
        });

        return redirect()->route('assets.index')
            ->with('success', count($ids) > 1 ? count($ids).' assets deleted successfully.' : 'Asset deleted successfully.');
    }

    /** Fields of the purchase entry: a change to any of them reposts it. */
    private function ledgerSignature(Asset $asset): array
    {
        return [
            number_format((float) $asset->purchase_cost, 2, '.', ''),
            $asset->purchase_date?->format('Y-m-d'),
            $asset->acquisition_method,
            $asset->acquisition_method === 'paid' ? (int) $asset->acquisition_account_id : null,
            app(AssetAcquisitionPostingRule::class)->resolveAssetAccountId($asset),
        ];
    }

    /**
     * Validation for how the purchase was paid. The paying account is a bank, cash or other
     * current asset, or a liability such as a credit card or hire purchase, but not the AP
     * control account (bills on credit go through purchase invoices).
     */
    private function acquisitionRules(): array
    {
        $apAccountId = rescue(fn () => app(GLAccountResolver::class)->getAccountId('ap_account'), null, false);

        return [
            'acquisition_method' => 'required|in:paid,opening,recorded',
            'acquisition_account_id' => [
                'nullable',
                'required_if:acquisition_method,paid',
                Rule::exists('chart_of_accounts', 'id')
                    ->where('tenant_id', TenantContext::getTenantId())
                    ->where('is_active', true)
                    ->whereNull('deleted_at')
                    ->where(fn ($q) => $this->fundingAccountScope($q))
                    ->when($apAccountId, fn ($rule) => $rule->whereNot('id', $apAccountId)),
            ],
        ];
    }

    /** Accounts an asset purchase can be paid from or financed by. */
    private function fundingAccountScope($query)
    {
        return $query->where(fn ($asset) => $asset->where('type', 'asset')
            ->where(fn ($q) => $q->whereNull('subtype')->orWhereNotIn('subtype', ['fixed_asset', 'depreciation', 'receivable', 'inventory'])))
            ->orWhere(fn ($liability) => $liability->where('type', 'liability')
                ->where(fn ($q) => $q->whereNull('subtype')->orWhere('subtype', '!=', 'tax_payable')));
    }

    private function fundingAccounts(?int $keepId = null)
    {
        $apAccountId = rescue(fn () => app(GLAccountResolver::class)->getAccountId('ap_account'), null, false);

        return ChartOfAccount::selectable($keepId)
            ->where(fn ($q) => $this->fundingAccountScope($q))
            ->when($apAccountId, fn ($q) => $q->whereKeyNot($apAccountId))
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'type']);
    }

    /**
     * Only "paid" keeps a paying account. A posted purchase needs an asset cost account.
     *
     * @throws ValidationException
     */
    private function normaliseAcquisition(array $validated): array
    {
        if ($validated['acquisition_method'] !== 'paid') {
            $validated['acquisition_account_id'] = null;
        }

        if ($validated['acquisition_method'] !== 'recorded' && (float) $validated['purchase_cost'] > 0) {
            $categoryAccount = ! empty($validated['asset_category_id'])
                ? AssetCategory::whereKey($validated['asset_category_id'])->value('asset_account_id')
                : null;
            if (empty($validated['asset_account_id']) && ! $categoryAccount) {
                throw ValidationException::withMessages([
                    'asset_account_id' => 'Pilih akaun GL aset (atau tetapkannya pada kategori) supaya pembelian boleh dipos. '
                        .'(Choose the asset GL account, or set one on the category, so the purchase can be posted.)',
                ]);
            }
        }

        return $validated;
    }

    /**
     * Once depreciation is posted or the asset is disposed of, its cost and accounts are
     * fixed in the ledger: they can't be edited and the asset can't be deleted.
     */
    private function guardLedgerChange(Asset $asset, bool $deleting = false): void
    {
        $why = match (true) {
            in_array($asset->status, ['disposed', 'sold'], true) => 'it has been disposed of',
            AssetDepreciation::where('asset_id', $asset->id)->where('status', 'posted')->exists() => 'depreciation has been posted for it',
            default => null,
        };

        if ($why) {
            throw new DocumentStateException($deleting
                ? "Aset {$asset->asset_code} tidak boleh dipadam kerana ia telah disusut nilai atau dilupuskan. Lupuskan aset ini sebagai ganti. "
                    ."(Asset {$asset->asset_code} cannot be deleted because {$why}. Dispose of it instead.)"
                : "Kos, tarikh, akaun dan cara bayaran aset {$asset->asset_code} tidak boleh diubah kerana ia telah disusut nilai atau dilupuskan. "
                    ."(The cost, date, accounts and payment of asset {$asset->asset_code} cannot change because {$why}.)");
        }
    }

    /** Post the purchase entry, if this asset's acquisition is posted. Call inside a transaction. */
    private function postAcquisition(Asset $asset): void
    {
        $rule = app(AssetAcquisitionPostingRule::class);
        $asset->loadMissing('category');

        if ($rule->getJournalLines($asset) === []) {
            return;
        }

        $entry = app(PostingService::class)->post($asset, $rule, $asset->purchase_date);
        $asset->forceFill(['acquisition_journal_id' => $entry->id])->save();
    }

    /** Reverse the purchase entry, dated on the original so that period nets to zero. */
    private function reverseAcquisition(Asset $asset, string $reason): void
    {
        $entry = $asset->acquisition_journal_id
            ? JournalEntry::with('lines')->whereKey($asset->acquisition_journal_id)->where('status', 'posted')->first()
            : null;

        if ($entry) {
            app(PostingService::class)->reverse($entry, $reason, false)->update(['date' => $entry->date]);
        }
    }

    /**
     * Dispose of an asset and post the disposal to the ledger (see AssetDisposalPostingRule).
     * Posting to the GL needs .approve (D9).
     */
    public function dispose(Request $request, Asset $asset, PostingService $postingService, AssetDisposalPostingRule $rule)
    {
        $this->authorize('assets.approve');

        $validated = $request->validate([
            'disposal_date' => 'required|date_format:Y-m-d',
            'disposal_method' => 'required|in:sold,scrapped,donated,traded_in,stolen,other',
            'disposal_amount' => 'nullable|numeric|min:0|max:9999999999999.99',
            'disposal_account_id' => [
                'nullable',
                Rule::exists('chart_of_accounts', 'id')
                    ->where('tenant_id', TenantContext::getTenantId())
                    ->where('type', 'asset')
                    ->where(fn ($q) => $q->whereNull('subtype')->orWhereNotIn('subtype', ['fixed_asset', 'depreciation']))
                    ->where('is_active', true)
                    ->whereNull('deleted_at'),
            ],
            'disposal_notes' => 'nullable|string',
        ]);

        $amount = round((float) ($validated['disposal_amount'] ?? 0), 2);
        if ($amount > 0 && empty($validated['disposal_account_id'])) {
            throw ValidationException::withMessages([
                'disposal_account_id' => 'Pilih akaun yang menerima hasil pelupusan. (Choose the account that received the proceeds.)',
            ]);
        }

        DB::transaction(function () use ($asset, $validated, $amount, $postingService, $rule) {
            $asset = Asset::with('category')->lockForUpdate()->findOrFail($asset->id);

            if (! in_array($asset->status, self::DISPOSABLE, true)) {
                throw new DocumentStateException('Aset ini sudah dilupuskan. (This asset has already been disposed of.)');
            }

            $date = $validated['disposal_date'];
            if ($asset->last_depreciation_date && $date < $asset->last_depreciation_date->format('Y-m-d')) {
                throw new DocumentStateException(
                    'Tarikh pelupusan tidak boleh sebelum susut nilai terakhir yang telah dipos ('.$asset->last_depreciation_date->format('d/m/Y').'). '
                    .'(The disposal date cannot be before the last posted depreciation, '.$asset->last_depreciation_date->format('d/m/Y').'.)'
                );
            }

            // Depreciation not yet posted: up to the disposal date it must be posted first
            // (it changes the book value); after it, it no longer applies.
            $drafts = AssetDepreciation::where('asset_id', $asset->id)->draft();
            if ((clone $drafts)->whereDate('depreciation_date', '<=', $date)->exists()) {
                throw new DocumentStateException(
                    'Pos susut nilai draf aset ini sehingga tarikh pelupusan dahulu. '
                    .'(Post this asset\'s draft depreciation up to the disposal date first.)'
                );
            }
            (clone $drafts)->delete();

            $asset->fill([
                'status' => $validated['disposal_method'] === 'sold' ? 'sold' : 'disposed',
                'disposal_date' => $date,
                'disposal_method' => $validated['disposal_method'],
                'disposal_amount' => $amount,
                'disposal_account_id' => $amount > 0 ? $validated['disposal_account_id'] : null,
                'disposal_notes' => $validated['disposal_notes'] ?? null,
            ]);

            $lines = $rule->getJournalLines($asset);
            if ($lines !== []) {
                $entry = $postingService->post($asset, $rule, $date);
                $asset->disposal_journal_id = $entry->id;
            }

            $asset->current_book_value = 0;
            $asset->save();
        });

        return redirect()->route('assets.show', $asset)
            ->with('success', 'Aset dilupuskan dan dipos ke lejar. (Asset disposed of and posted to the ledger.)');
    }
}
