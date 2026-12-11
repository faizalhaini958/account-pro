<?php

namespace App\Services;

use App\Models\Product;
use App\Models\StockMovement;
use App\Services\TenantContext;
use App\Exceptions\DocumentStateException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class InventoryService
{
    /**
     * Record stock in (purchase, opening balance, adjustment). Creates a FIFO layer.
     */
    public function stockIn(Product $product, float $quantity, float $unitCost, string $reference, string $type = 'purchase', ?Model $source = null): StockMovement
    {
        return DB::transaction(function () use ($product, $quantity, $unitCost, $reference, $type, $source) {
            $movement = StockMovement::create([
                'product_id' => $product->id,
                'type' => $type,
                'quantity' => $quantity,
                'unit_cost' => $unitCost,
                'total_cost' => round($quantity * $unitCost, 2),
                'reference' => $reference,
                'source_type' => $source?->getMorphClass(),
                'source_id' => $source?->getKey(),
                'date' => now(),
                'balance_quantity' => in_array($type, StockMovement::LAYER_TYPES, true) ? $quantity : 0,
            ]);

            $product->increment('current_stock', $quantity);
            $this->updateAverageCost($product);

            return $movement;
        });
    }

    /**
     * Record stock out (sale). Consumes FIFO layers and records which ones, so the
     * movement can later be reversed at the original cost (P2-12).
     *
     * @return array{movement: StockMovement, cogs: float}
     */
    public function stockOut(Product $product, float $quantity, string $reference, string $type = 'sale', ?Model $source = null): array
    {
        return DB::transaction(function () use ($product, $quantity, $reference, $type, $source) {
            [$cogs, $breakdown] = $this->consumeFifo($product, $quantity);

            $movement = StockMovement::create([
                'product_id' => $product->id,
                'type' => $type,
                'quantity' => -$quantity,
                'unit_cost' => $quantity > 0 ? $cogs / $quantity : 0,
                'total_cost' => -$cogs,
                'reference' => $reference,
                'source_type' => $source?->getMorphClass(),
                'source_id' => $source?->getKey(),
                'cost_breakdown' => $breakdown,
                'date' => now(),
            ]);

            $product->decrement('current_stock', $quantity);
            $this->updateAverageCost($product);

            return ['movement' => $movement, 'cogs' => $cogs];
        });
    }

    /**
     * Undo a movement exactly once (P2-12).
     *
     * - Stock in: refused if any of its units were already consumed (no negative stock, D8).
     * - Stock out: the consumed layers get their quantities back at the original cost.
     */
    public function reverseMovement(StockMovement $movement, string $reference): StockMovement
    {
        return DB::transaction(function () use ($movement, $reference) {
            $movement = StockMovement::whereKey($movement->id)->lockForUpdate()->firstOrFail();
            if ($movement->reversed_at) {
                throw new DocumentStateException('Pergerakan stok ini telah diterbalikkan. (This stock movement was already reversed.)');
            }

            $product = Product::whereKey($movement->product_id)->lockForUpdate()->firstOrFail();
            $qty = abs((float) $movement->quantity);

            if ((float) $movement->quantity > 0) {
                if (in_array($movement->type, StockMovement::LAYER_TYPES, true) && round((float) $movement->balance_quantity, 2) < round($qty, 2)) {
                    throw new DocumentStateException(
                        "Stok {$product->name} daripada dokumen ini telah dijual; tidak boleh dibatalkan. "
                        . '(Units from this document were already sold; it cannot be voided.)'
                    );
                }

                $movement->balance_quantity = 0;
                $reversal = StockMovement::create([
                    'product_id' => $product->id,
                    'type' => $movement->type === 'purchase' ? 'purchase_return' : 'adjustment_out',
                    'quantity' => -$qty,
                    'unit_cost' => $movement->unit_cost,
                    'total_cost' => -abs((float) $movement->total_cost),
                    'reference' => $reference,
                    'source_type' => $movement->source_type,
                    'source_id' => $movement->source_id,
                    'date' => now(),
                ]);
                $product->decrement('current_stock', $qty);
            } else {
                // Put consumed quantities back on their layers; anything without a layer
                // (older data, or stock sold below zero) becomes a new layer at its cost.
                $breakdown = $movement->cost_breakdown ?: [['layer_id' => null, 'quantity' => $qty, 'unit_cost' => (float) $movement->unit_cost]];
                foreach ($breakdown as $part) {
                    $layer = $part['layer_id'] ? StockMovement::whereKey($part['layer_id'])->lockForUpdate()->first() : null;
                    if ($layer) {
                        $layer->increment('balance_quantity', $part['quantity']);
                    } else {
                        StockMovement::create([
                            'product_id' => $product->id,
                            'type' => 'adjustment_in',
                            'quantity' => 0,
                            'unit_cost' => $part['unit_cost'],
                            'total_cost' => 0,
                            'balance_quantity' => $part['quantity'],
                            'reference' => $reference . ' (restored layer)',
                            'source_type' => $movement->source_type,
                            'source_id' => $movement->source_id,
                            'date' => now(),
                        ]);
                    }
                }

                $reversal = StockMovement::create([
                    'product_id' => $product->id,
                    'type' => 'sale_return',
                    'quantity' => $qty,
                    'unit_cost' => $movement->unit_cost,
                    'total_cost' => abs((float) $movement->total_cost),
                    'reference' => $reference,
                    'source_type' => $movement->source_type,
                    'source_id' => $movement->source_id,
                    'date' => now(),
                ]);
                $product->increment('current_stock', $qty);
            }

            $movement->reversed_at = now();
            $movement->save();
            $this->updateAverageCost($product);

            return $reversal;
        });
    }

    /** Unreversed movements caused by a document (new data links by source; older data by reference text). */
    public function movementsFor(Model $source, array $legacyReferences = []): \Illuminate\Support\Collection
    {
        $linked = StockMovement::where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->whereNull('reversed_at')
            ->whereNotIn('type', ['purchase_return', 'sale_return', 'adjustment_out'])
            ->orderBy('id')
            ->get();

        if ($linked->isNotEmpty() || $legacyReferences === []) {
            return $linked;
        }

        return StockMovement::whereNull('source_type')
            ->whereIn('reference', $legacyReferences)
            ->whereNull('reversed_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * Consume FIFO layers for a stock out.
     *
     * @return array{0: float, 1: list<array{layer_id: int|null, quantity: float, unit_cost: float}>}
     */
    protected function consumeFifo(Product $product, float $quantity): array
    {
        $remaining = $quantity;
        $total = 0.0;
        $breakdown = [];

        $layers = StockMovement::where('product_id', $product->id)
            ->whereIn('type', StockMovement::LAYER_TYPES)
            ->where('balance_quantity', '>', 0)
            ->orderBy('date')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($layers as $layer) {
            if ($remaining <= 0) {
                break;
            }

            $take = min($remaining, (float) $layer->balance_quantity);
            $total += $take * (float) $layer->unit_cost;
            $remaining -= $take;
            $layer->decrement('balance_quantity', $take);
            $breakdown[] = ['layer_id' => $layer->id, 'quantity' => $take, 'unit_cost' => (float) $layer->unit_cost];
        }

        // No layers left (older data without layers): fall back to the product's cost.
        if ($remaining > 0) {
            $unit = (float) ($product->purchase_cost ?? 0);
            $total += $remaining * $unit;
            $breakdown[] = ['layer_id' => null, 'quantity' => $remaining, 'unit_cost' => $unit];
        }

        return [round($total, 2), $breakdown];
    }

    /**
     * Update product's average cost
     * 
     * @param Product $product
     * @return void
     */
    protected function updateAverageCost(Product $product): void
    {
        // Get all stock layers with remaining balance
        $stockLayers = StockMovement::where('product_id', $product->id)
            ->whereIn('type', StockMovement::LAYER_TYPES)
            ->where('balance_quantity', '>', 0)
            ->get();

        $totalQuantity = $stockLayers->sum('balance_quantity');
        $totalValue = $stockLayers->sum(function ($layer) {
            return $layer->balance_quantity * $layer->unit_cost;
        });

        if ($totalQuantity > 0) {
            $averageCost = $totalValue / $totalQuantity;
            $product->update(['purchase_cost' => $averageCost]);
        }
    }

    /**
     * Adjust stock (for corrections)
     * 
     * @param Product $product
     * @param float $quantity Positive for increase, negative for decrease
     * @param float $unitCost
     * @param string $reason
     * @return StockMovement
     */
    public function adjustStock(Product $product, float $quantity, float $unitCost, string $reason): StockMovement
    {
        $type = $quantity > 0 ? 'adjustment_in' : 'adjustment_out';
        
        if ($quantity > 0) {
            return $this->stockIn($product, $quantity, $unitCost, $reason, $type);
        } else {
            $result = $this->stockOut($product, abs($quantity), $reason, $type);
            return $result['movement'];
        }
    }

    /**
     * Get current inventory valuation for a product
     * 
     * @param Product $product
     * @return array ['quantity' => float, 'value' => float, 'average_cost' => float]
     */
    public function getValuation(Product $product): array
    {
        $stockLayers = StockMovement::where('product_id', $product->id)
            ->whereIn('type', StockMovement::LAYER_TYPES)
            ->where('balance_quantity', '>', 0)
            ->get();

        $totalQuantity = $stockLayers->sum('balance_quantity');
        $totalValue = $stockLayers->sum(function ($layer) {
            return $layer->balance_quantity * $layer->unit_cost;
        });

        return [
            'quantity' => $totalQuantity,
            'value' => $totalValue,
            'average_cost' => $totalQuantity > 0 ? $totalValue / $totalQuantity : 0,
        ];
    }

    /**
     * Get total inventory valuation for all products
     * 
     * @return array ['total_quantity' => int, 'total_value' => float, 'products' => array]
     */
    public function getTotalValuation(): array
    {
        $tenant = TenantContext::getTenant();
        
        $products = Product::where('type', 'product')
            ->where('track_inventory', true)
            ->where('current_stock', '>', 0)
            ->get();

        $totalValue = 0;
        $totalQuantity = 0;
        $productDetails = [];

        foreach ($products as $product) {
            $valuation = $this->getValuation($product);
            
            $totalValue += $valuation['value'];
            $totalQuantity += $valuation['quantity'];
            
            $productDetails[] = [
                'product_id' => $product->id,
                'product_name' => $product->name,
                'sku' => $product->sku,
                'quantity' => $valuation['quantity'],
                'average_cost' => $valuation['average_cost'],
                'total_value' => $valuation['value'],
            ];
        }

        return [
            'total_quantity' => $totalQuantity,
            'total_value' => $totalValue,
            'products' => $productDetails,
        ];
    }

    /**
     * Get stock movement history for a product
     * 
     * @param Product $product
     * @param int $limit
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function getMovementHistory(Product $product, int $limit = 50)
    {
        return StockMovement::where('product_id', $product->id)
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc')
            ->limit($limit)
            ->get();
    }

    /**
     * Check if product has sufficient stock
     * 
     * @param Product $product
     * @param float $quantity
     * @return bool
     */
    public function hasSufficientStock(Product $product, float $quantity): bool
    {
        return $product->current_stock >= $quantity;
    }

    /**
     * Get low stock products
     * 
     * @param int $threshold
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function getLowStockProducts(int $threshold = 10)
    {
        return Product::where('type', 'product')
            ->where('track_inventory', true)
            ->where('current_stock', '<=', $threshold)
            ->where('current_stock', '>', 0)
            ->orderBy('current_stock')
            ->get();
    }
}
