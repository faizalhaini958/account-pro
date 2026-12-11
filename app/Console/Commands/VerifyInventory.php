<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * P2-12: nightly integrity check. For every stock-tracked product, compare
 * products.current_stock with (a) the sum of its stock movements and (b) the
 * quantity left in its FIFO layers. Reports drift; changes nothing.
 * Exit code 1 when drift is found, so a scheduler/monitor can alert.
 */
class VerifyInventory extends Command
{
    protected $signature = 'inventory:verify {--tenant= : Only this tenant id}';

    protected $description = 'Report products whose stock does not match their stock movements or FIFO layers';

    public function handle(): int
    {
        $rows = DB::table('products')
            ->leftJoinSub(
                DB::table('stock_movements')->groupBy('product_id')->selectRaw("product_id,
                    SUM(quantity) as moved,
                    SUM(CASE WHEN type IN ('purchase','adjustment_in','opening_balance') THEN balance_quantity ELSE 0 END) as layered"),
                'm', 'm.product_id', '=', 'products.id'
            )
            ->where('products.type', 'product')
            ->where('products.track_inventory', true)
            ->whereNull('products.deleted_at')
            ->when($this->option('tenant'), fn ($q, $id) => $q->where('products.tenant_id', $id))
            ->orderBy('products.tenant_id')->orderBy('products.id')
            ->get(['products.tenant_id', 'products.id', 'products.name', 'products.current_stock', 'm.moved', 'm.layered'])
            ->filter(fn ($p) => round((float) $p->current_stock - (float) $p->moved, 2) != 0
                || round((float) $p->current_stock - (float) $p->layered, 2) != 0)
            ->map(fn ($p) => [
                $p->tenant_id, $p->id, $p->name,
                (float) $p->current_stock, (float) $p->moved, (float) $p->layered,
            ])->values();

        if ($rows->isEmpty()) {
            $this->info('All stock-tracked products match their movements and FIFO layers.');

            return self::SUCCESS;
        }

        $this->table(['tenant', 'product id', 'product', 'current_stock', 'sum of movements', 'in FIFO layers'], $rows->all());
        $this->warn($rows->count().' product(s) with stock drift. Correct with a stock adjustment after checking the history.');

        return self::FAILURE;
    }
}
