<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Unit;
use App\Services\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ProductController extends Controller
{
    public function index()
    {
        $products = Product::orderBy('name')
            ->orderBy('id', 'desc')
            ->get();

        $categories = ProductCategory::where('is_active', true)->orderBy('name')->get();

        return Inertia::render('Master/Products/Index', [
            'products' => ['data' => $products],
            'categories' => $categories,
        ]);
    }

    public function store(Request $request)
    {
        // D10: inventory.create may create anything; a salesperson (sales.create) may quick-create
        // non-stock items from an invoice or quotation — no tracking, no opening stock, no GL entry.
        $user = $request->user();
        $fullAccess = $user->can('inventory.create');
        abort_unless($fullAccess || $user->can('sales.create'), 403, __('Anda tiada kebenaran untuk menambah produk.'));

        if (! $fullAccess) {
            $request->merge(['track_inventory' => false, 'current_stock' => 0]);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'sku' => ['nullable', 'string', 'max:50', Rule::unique('products')->where('tenant_id', TenantContext::getTenantId())],
            'type' => 'required|in:product,service',
            'retail_price' => 'required|numeric|min:0',
            'purchase_cost' => 'required|numeric|min:0',
            'description' => 'nullable|string',
            'product_category_id' => 'nullable|tenant_exists:product_categories,id',
            'track_inventory' => 'boolean',
            'current_stock' => 'nullable|numeric|min:0',
            'is_active' => 'boolean',
        ]);

        $product = Product::create([
            // 'tenant_id' => 1,
            'name' => $validated['name'],
            'sku' => $validated['sku'] ?? null,
            'type' => $validated['type'],
            'retail_price' => $validated['retail_price'],
            'purchase_cost' => $validated['purchase_cost'],
            'description' => $validated['description'] ?? null,
            'category_id' => $validated['product_category_id'] ?? null,
            'track_inventory' => $validated['type'] === 'product' && ($validated['track_inventory'] ?? false),
            'current_stock' => 0,
            'is_active' => $validated['is_active'] ?? true,
        ]);

        // P2-12: initial stock is a real FIFO layer with a GL entry, not a bare number.
        $opening = (float) ($validated['current_stock'] ?? 0);
        if ($product->type === 'product' && $product->track_inventory && $opening > 0) {
            \DB::transaction(function () use ($product, $opening) {
                $movement = app(\App\Services\InventoryService::class)->stockIn(
                    $product, $opening, (float) $product->purchase_cost, 'Opening stock', 'opening_balance', $product
                );
                $this->postStockValue($movement, $product, 'opening');
            });
            $product->refresh();
        }

        // Return JSON if requested via AJAX (for modal forms)
        if ($request->wantsJson()) {
            return response()->json($product);
        }

        return redirect()->route('master.products.index')
            ->with('success', 'Product created successfully.');
    }

    public function edit(Product $product)
    {
        $categories = \App\Models\ProductCategory::where('is_active', true)->orderBy('name')->get();
        // $units = Unit::all();

        return Inertia::render('Master/Products/Edit', [
            'product' => $product,
            'categories' => $categories,
            // 'units' => $units,
        ]);
    }

    public function update(Request $request, Product $product)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'sku' => ['nullable', 'string', 'max:50', Rule::unique('products')->ignore($product->id)->where('tenant_id', TenantContext::getTenantId())],
            'type' => 'required|in:product,service',
            'retail_price' => 'required|numeric|min:0',
            'purchase_cost' => 'required|numeric|min:0',
            'description' => 'nullable|string',
            'product_category_id' => 'nullable|tenant_exists:product_categories,id',
            'track_inventory' => 'boolean',
            'current_stock' => 'nullable|numeric|min:0',
            'is_active' => 'boolean',
        ]);

        $product->update([
            'name' => $validated['name'],
            'sku' => $validated['sku'] ?? null,
            'type' => $validated['type'],
            'retail_price' => $validated['retail_price'],
            'purchase_cost' => $validated['purchase_cost'],
            'description' => $validated['description'] ?? null,
            'category_id' => $validated['product_category_id'] ?? null,
            'track_inventory' => $validated['type'] === 'product' && ($validated['track_inventory'] ?? false),
            // P2-12: stock never changes from this form; use "Adjust stock" (a movement + GL entry).
            // Services cannot hold stock, so converting to a service clears it.
            ...($validated['type'] === 'service' ? ['current_stock' => 0] : []),
            'is_active' => $validated['is_active'] ?? true,
        ]);

        return redirect()->route('master.products.index')
            ->with('success', 'Product updated successfully.');
    }

    /**
     * P2-12: explicit stock adjustment with a reason, a stock movement and a GL entry
     * (Dr/Cr Inventory against COGS). Stock may not go below zero (D8).
     */
    public function adjustStock(Request $request, Product $product)
    {
        $this->authorize('inventory.edit');

        $validated = $request->validate([
            'quantity' => ['required', 'numeric', 'not_in:0'],
            'unit_cost' => 'nullable|numeric|min:0',
            'reason' => 'required|string|max:255',
        ]);

        \DB::transaction(function () use ($product, $validated) {
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();

            if ($product->type !== 'product' || ! $product->track_inventory) {
                throw new \App\Exceptions\DocumentStateException('Produk ini tidak menjejak stok. (This product does not track stock.)');
            }

            $qty = (float) $validated['quantity'];
            if ($qty < 0 && abs($qty) > (float) $product->current_stock) {
                throw new \App\Exceptions\DocumentStateException(
                    "Stok tidak mencukupi: baki {$product->current_stock}. (Not enough stock to remove.)"
                );
            }

            $inventory = app(\App\Services\InventoryService::class);
            $reference = 'Adjustment: '.$validated['reason'];
            $movement = $qty > 0
                ? $inventory->stockIn($product, $qty, (float) ($validated['unit_cost'] ?? $product->purchase_cost), $reference, 'adjustment_in', $product)
                : $inventory->stockOut($product, abs($qty), $reference, 'adjustment_out', $product)['movement'];

            $this->postStockValue($movement, $product, 'adjustment');
        });

        return back()->with('success', 'Stok dilaraskan. (Stock adjusted.)');
    }

    /** GL entry for a manual stock movement: against 3900 for opening stock, COGS for adjustments. */
    private function postStockValue(\App\Models\StockMovement $movement, Product $product, string $kind): void
    {
        if (round(abs((float) $movement->total_cost), 2) == 0) {
            return;
        }

        $resolver = app(\App\Services\Posting\GLAccountResolver::class);
        $inventoryId = $product->inventory_account_id ?: $resolver->getAccountId('inventory');
        $contraId = $kind === 'opening'
            ? ($resolver->getAccount('3900')?->id ?? throw new \App\Exceptions\MissingGlAccountException('opening_balance_equity'))
            : ($product->cogs_account_id ?: $resolver->getAccountId('cogs_account'));

        app(\App\Services\PostingService::class)->post(
            $movement->setRelation('product', $product),
            new \App\Services\Posting\Rules\InventoryAdjustmentPostingRule($inventoryId, $contraId)
        );
    }

    public function destroy(Product $product, Request $request)
    {
        // Check if bulk delete
        if ($request->has('ids')) {
            $ids = $request->input('ids');
            Product::whereIn('id', $ids)->delete();

            return redirect()->route('master.products.index')
                ->with('success', count($ids).' product(s) deleted successfully.');
        }

        // Single delete
        $product->delete();

        return redirect()->route('master.products.index')
            ->with('success', 'Product deleted successfully.');
    }
}
