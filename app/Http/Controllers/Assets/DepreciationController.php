<?php

namespace App\Http\Controllers\Assets;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetDepreciation;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class DepreciationController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('assets.view');

        $year = $request->input('year', now()->year);
        $month = $request->input('month', now()->month);

        // Get depreciation records for the period
        $depreciations = AssetDepreciation::with('asset')
            ->forPeriod($year, $month)
            ->orderBy('depreciation_date')
            ->get();

        // Get assets that can be depreciated
        $depreciableAssets = Asset::depreciable()
            ->with('category')
            ->get()
            ->map(function ($asset) use ($year, $month) {
                $asset->has_depreciation = $asset->depreciations()
                    ->forPeriod($year, $month)
                    ->exists();
                $asset->monthly_depreciation = $asset->calculateMonthlyDepreciation();
                return $asset;
            });

        // Summary
        $summary = [
            'total_assets' => $depreciableAssets->count(),
            'processed' => $depreciations->count(),
            'pending' => $depreciableAssets->where('has_depreciation', false)->count(),
            'total_depreciation' => $depreciations->sum('depreciation_amount'),
            'draft_count' => $depreciations->where('status', 'draft')->count(),
            'posted_count' => $depreciations->where('status', 'posted')->count(),
        ];

        return Inertia::render('Assets/Depreciation/Index', [
            'depreciations' => $depreciations,
            'depreciableAssets' => $depreciableAssets,
            'summary' => $summary,
            'currentPeriod' => [
                'year' => (int) $year,
                'month' => (int) $month,
            ],
        ]);
    }

    /**
     * Calculate depreciation for all assets for a given period.
     */
    public function calculate(Request $request)
    {
        $this->authorize('assets.create');

        $validated = $request->validate([
            'year' => 'required|integer|min:2000|max:2100',
            'month' => 'required|integer|min:1|max:12',
        ]);

        $year = $validated['year'];
        $month = $validated['month'];
        $depreciationDate = Carbon::createFromDate($year, $month, 1)->endOfMonth();

        $created = 0;
        $skipped = 0;

        DB::transaction(function () use ($year, $month, $depreciationDate, &$created, &$skipped) {
            $assets = Asset::depreciable()->get();

            foreach ($assets as $asset) {
                // Check if already calculated for this period
                $existing = AssetDepreciation::where('asset_id', $asset->id)
                    ->forPeriod($year, $month)
                    ->first();

                if ($existing) {
                    $skipped++;
                    continue;
                }

                // Calculate depreciation
                $depreciationAmount = $asset->calculateMonthlyDepreciation();

                if ($depreciationAmount <= 0) {
                    $skipped++;
                    continue;
                }

                // Ensure we don't depreciate below salvage value
                $maxDepreciation = $asset->current_book_value - $asset->salvage_value;
                $depreciationAmount = min($depreciationAmount, $maxDepreciation);

                if ($depreciationAmount <= 0) {
                    $skipped++;
                    continue;
                }

                $newAccumulatedDepreciation = $asset->accumulated_depreciation + $depreciationAmount;
                $closingBookValue = $asset->purchase_cost - $newAccumulatedDepreciation;

                AssetDepreciation::create([
                    'tenant_id' => TenantContext::getTenantId(),
                    'asset_id' => $asset->id,
                    'depreciation_date' => $depreciationDate,
                    'period_year' => $year,
                    'period_month' => $month,
                    'opening_book_value' => $asset->current_book_value,
                    'depreciation_amount' => $depreciationAmount,
                    'accumulated_depreciation' => $newAccumulatedDepreciation,
                    'closing_book_value' => $closingBookValue,
                    'depreciation_method' => $asset->depreciation_method,
                    'status' => 'draft',
                ]);

                $created++;
            }
        });

        return redirect()->route('assets.depreciation.index', ['year' => $year, 'month' => $month])
            ->with('success', "Depreciation calculated: {$created} assets processed, {$skipped} skipped.");
    }

    /**
     * Post depreciation entries to GL.
     */
    public function post(Request $request)
    {
        $this->authorize('assets.approve');

        $validated = $request->validate([
            'year' => 'required|integer',
            'month' => 'required|integer',
        ]);

        $year = $validated['year'];
        $month = $validated['month'];

        DB::transaction(function () use ($year, $month) {
            $draftDepreciations = AssetDepreciation::with('asset.category')
                ->forPeriod($year, $month)
                ->draft()
                ->get();

            if ($draftDepreciations->isEmpty()) {
                return;
            }

            // Group by category for batch posting
            $groupedByCategory = $draftDepreciations->groupBy(fn($d) => $d->asset->asset_category_id ?? 0);

            foreach ($groupedByCategory as $categoryId => $depreciations) {
                $category = $categoryId ? AssetCategory::find($categoryId) : null;
                $totalAmount = $depreciations->sum('depreciation_amount');

                // Get GL accounts (from category or first asset)
                $firstAsset = $depreciations->first()->asset;
                $depreciationAccountId = $firstAsset->depreciation_account_id
                    ?? $category?->depreciation_account_id;
                $accumulatedAccountId = $firstAsset->accumulated_depreciation_account_id
                    ?? $category?->accumulated_depreciation_account_id;

                if (!$depreciationAccountId || !$accumulatedAccountId) {
                    continue; // Skip if no GL accounts configured
                }

                // Create journal entry
                $journalEntry = JournalEntry::create([
                    'tenant_id' => TenantContext::getTenantId(),
                    'entry_number' => 'DEP-' . $year . str_pad($month, 2, '0', STR_PAD_LEFT) . '-' . ($categoryId ?: 'GEN'),
                    'date' => Carbon::createFromDate($year, $month, 1)->endOfMonth(),
                    'reference' => 'Asset Depreciation - ' . ($category?->name ?? 'General'),
                    'description' => "Monthly depreciation for " . Carbon::createFromDate($year, $month, 1)->format('F Y'),
                    'status' => 'posted',
                    'posted_at' => now(),
                ]);

                // Debit: Depreciation Expense
                JournalLine::create([
                    'journal_entry_id' => $journalEntry->id,
                    'chart_of_account_id' => $depreciationAccountId,
                    'description' => 'Depreciation expense',
                    'debit' => $totalAmount,
                    'credit' => 0,
                ]);

                // Credit: Accumulated Depreciation
                JournalLine::create([
                    'journal_entry_id' => $journalEntry->id,
                    'chart_of_account_id' => $accumulatedAccountId,
                    'description' => 'Accumulated depreciation',
                    'debit' => 0,
                    'credit' => $totalAmount,
                ]);

                // Update depreciation records and assets
                foreach ($depreciations as $depreciation) {
                    $depreciation->update([
                        'journal_entry_id' => $journalEntry->id,
                        'status' => 'posted',
                        'posted_at' => now(),
                    ]);

                    // Update asset values
                    $asset = $depreciation->asset;
                    $asset->update([
                        'accumulated_depreciation' => $depreciation->accumulated_depreciation,
                        'current_book_value' => $depreciation->closing_book_value,
                        'last_depreciation_date' => $depreciation->depreciation_date,
                        'status' => $depreciation->closing_book_value <= $asset->salvage_value
                            ? 'fully_depreciated'
                            : $asset->status,
                    ]);
                }
            }
        });

        return redirect()->route('assets.depreciation.index', ['year' => $year, 'month' => $month])
            ->with('success', 'Depreciation entries posted to General Ledger.');
    }

    /**
     * Get depreciation schedule for an asset.
     */
    public function schedule(Asset $asset)
    {
        $this->authorize('assets.view');

        $schedule = [];
        $bookValue = $asset->purchase_cost;
        $accumulatedDepreciation = 0.0;
        $startDate = Carbon::parse($asset->in_service_date ?? $asset->purchase_date);

        for ($i = 1; $i <= $asset->useful_life_months; $i++) {
            $periodDate = $startDate->copy()->addMonths($i - 1)->endOfMonth();

            // Calculate depreciation for this period
            $tempAsset = clone $asset;
            $tempAsset->current_book_value = (float) $bookValue;
            $tempAsset->accumulated_depreciation = (float) $accumulatedDepreciation;

            $depreciation = $tempAsset->calculateMonthlyDepreciation();
            $depreciation = min($depreciation, $bookValue - $asset->salvage_value);

            if ($depreciation <= 0) {
                break;
            }

            $accumulatedDepreciation += $depreciation;
            $bookValue = $asset->purchase_cost - $accumulatedDepreciation;

            $schedule[] = [
                'period' => $i,
                'date' => $periodDate->format('Y-m-d'),
                'opening_value' => round($bookValue + $depreciation, 2),
                'depreciation' => round($depreciation, 2),
                'accumulated' => round($accumulatedDepreciation, 2),
                'closing_value' => round($bookValue, 2),
            ];

            if ($bookValue <= $asset->salvage_value) {
                break;
            }
        }

        return response()->json([
            'asset' => $asset,
            'schedule' => $schedule,
        ]);
    }
}
