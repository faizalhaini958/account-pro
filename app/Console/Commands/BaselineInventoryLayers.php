<?php

namespace App\Console\Commands;

use App\Exceptions\MissingGlAccountException;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\Tenant;
use App\Services\InventoryService;
use App\Services\Posting\GLAccountResolver;
use App\Services\Posting\Rules\InventoryAdjustmentPostingRule;
use App\Services\PostingService;
use App\Services\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * P2-12 one-off: stock typed straight into the old product form has no stock
 * movement, no FIFO layer and no GL value. For each tracked product whose
 * current_stock exceeds the sum of its movements, record the difference as an
 * opening-balance layer at the product's purchase cost and post
 * Dr Inventory / Cr 3900 Opening Balance Equity.
 *
 * Stock that came in through purchases already has movements, so it is never
 * counted twice. Products with LESS stock than their movements are only reported.
 * Dry run by default.
 */
class BaselineInventoryLayers extends Command
{
    protected $signature = 'inventory:baseline-layers {--tenant= : Only this tenant id} {--apply : Write the changes (default is a dry run)}';

    protected $description = 'Turn stock without movements into opening FIFO layers with a GL entry (dry run by default)';

    public function handle(InventoryService $inventory, PostingService $posting, GLAccountResolver $resolver): int
    {
        $rows = [];
        $reportOnly = [];

        $tenants = Tenant::query()->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id))->orderBy('id')->get();

        foreach ($tenants as $tenant) {
            TenantContext::setTenant($tenant);

            $products = Product::where('type', 'product')->where('track_inventory', true)
                ->withSum('stockMovements as moved', 'quantity')
                ->orderBy('id')->get();

            $todo = [];
            foreach ($products as $product) {
                $missing = round((float) $product->current_stock - (float) $product->moved, 2);
                if ($missing > 0) {
                    $todo[] = [$product, $missing];
                    $rows[] = [$tenant->id, $product->id, $product->name, $missing, number_format((float) $product->purchase_cost, 2), number_format($missing * (float) $product->purchase_cost, 2)];
                } elseif ($missing < 0) {
                    $reportOnly[] = [$tenant->id, $product->id, $product->name, (float) $product->current_stock, (float) $product->moved];
                }
            }

            if (! $this->option('apply') || $todo === []) {
                continue;
            }

            try {
                DB::transaction(function () use ($todo, $inventory, $posting, $resolver, $tenant) {
                    $equityId = $resolver->getAccount('3900')?->id ?? throw new MissingGlAccountException('opening_balance_equity', $tenant->id);

                    foreach ($todo as [$product, $missing]) {
                        // stockIn() adds to current_stock; the stock already exists, so take it back out of the counter.
                        $movement = $inventory->stockIn($product, $missing, (float) $product->purchase_cost, 'Opening stock (baseline)', 'opening_balance', $product);
                        Product::whereKey($product->id)->decrement('current_stock', $missing);

                        if (round(abs((float) $movement->total_cost), 2) > 0) {
                            $posting->post(
                                $movement->setRelation('product', $product),
                                new InventoryAdjustmentPostingRule($product->inventory_account_id ?: $resolver->getAccountId('inventory'), $equityId)
                            );
                        }
                    }

                    AuditLog::create([
                        'tenant_id' => $tenant->id,
                        'action' => 'inventory_baseline_layers',
                        'model_type' => Tenant::class,
                        'model_id' => $tenant->id,
                        'new_values' => ['products' => count($todo), 'command' => 'inventory:baseline-layers'],
                    ]);
                });
            } catch (MissingGlAccountException $e) {
                $this->error("Tenant {$tenant->id}: {$e->getMessage()}");
            }
        }

        TenantContext::clear();

        if ($rows === [] && $reportOnly === []) {
            $this->info('Every stock-tracked product already matches its movements.');

            return self::SUCCESS;
        }

        if ($rows) {
            $this->table(['tenant', 'product id', 'product', 'qty without layer', 'unit cost', 'value'], $rows);
        }
        if ($reportOnly) {
            $this->warn('Products with less stock than their movements (check by hand, not changed):');
            $this->table(['tenant', 'product id', 'product', 'current_stock', 'sum of movements'], $reportOnly);
        }

        $this->option('apply')
            ? $this->info('Baseline layers created.')
            : $this->warn('Dry run only. Back up the database, then re-run with --apply.');

        return self::SUCCESS;
    }
}
