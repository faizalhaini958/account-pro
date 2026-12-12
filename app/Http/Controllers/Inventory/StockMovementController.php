<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\CashTransaction;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\StockMovement;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/**
 * Inventory → Stock Movements: the stock card for every stock-tracked product.
 * Read-only; movements are written by InventoryService from documents and adjustments.
 */
class StockMovementController extends Controller
{
    public const TYPES = [
        'opening_balance',
        'purchase',
        'purchase_return',
        'sale',
        'sale_return',
        'adjustment_in',
        'adjustment_out',
    ];

    public function index(Request $request)
    {
        $filters = $this->filters($request);

        $base = $this->filteredQuery($filters);

        $summary = (clone $base)
            ->toBase()
            ->selectRaw('COUNT(*) as entries')
            ->selectRaw('COALESCE(SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END), 0) as qty_in')
            ->selectRaw('COALESCE(SUM(CASE WHEN quantity < 0 THEN -quantity ELSE 0 END), 0) as qty_out')
            ->selectRaw('COALESCE(SUM(CASE WHEN quantity > 0 THEN total_cost ELSE 0 END), 0) as value_in')
            ->selectRaw('COALESCE(SUM(CASE WHEN quantity < 0 THEN -total_cost ELSE 0 END), 0) as value_out')
            ->first();

        // Stock on hand for the product after each movement (all of its movements up to and
        // including this one, regardless of the filters), so the list reads like a stock card.
        $runningBalance = DB::table('stock_movements as running')
            ->selectRaw('COALESCE(SUM(running.quantity), 0)')
            ->whereColumn('running.product_id', 'stock_movements.product_id')
            ->whereColumn('running.id', '<=', 'stock_movements.id');

        $user = $request->user();
        $movements = $base
            ->select('stock_movements.*')
            ->selectSub($runningBalance, 'balance_after')
            ->with('product:id,name,sku')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (StockMovement $m) => [
                'id' => $m->id,
                'date' => $m->date?->toDateString(),
                'type' => $m->type,
                'product' => $m->product ? [
                    'id' => $m->product->id,
                    'name' => $m->product->name,
                    'sku' => $m->product->sku,
                ] : null,
                'reference' => $m->reference,
                'notes' => $m->notes,
                'quantity' => (float) $m->quantity,
                'unit_cost' => (float) $m->unit_cost,
                'total_cost' => (float) $m->total_cost,
                'balance_after' => (float) $m->balance_after,
                'reversed' => $m->reversed_at !== null,
                'source_url' => $this->sourceUrl($m, $user),
            ]);

        $products = Product::where('type', 'product')
            ->where(fn (Builder $q) => $q->where('track_inventory', true)->orWhereHas('stockMovements'))
            ->orderBy('name')
            ->get(['id', 'name', 'sku']);

        return Inertia::render('Inventory/Movements/Index', [
            'movements' => $movements,
            'summary' => [
                'entries' => (int) $summary->entries,
                'qty_in' => (float) $summary->qty_in,
                'qty_out' => (float) $summary->qty_out,
                'value_in' => round((float) $summary->value_in, 2),
                'value_out' => round((float) $summary->value_out, 2),
            ],
            'products' => $products,
            'types' => self::TYPES,
            'filters' => (object) array_filter($filters, fn ($v) => $v !== null),
        ]);
    }

    /**
     * Filters from the query string. Bad values are dropped rather than failing the page.
     *
     * @return array{product_id: int|null, type: string|null, from_date: string|null, to_date: string|null, search: string|null}
     */
    private function filters(Request $request): array
    {
        $date = function (?string $value): ?string {
            if (! $value) {
                return null;
            }
            try {
                return Carbon::createFromFormat('!Y-m-d', $value)->toDateString();
            } catch (\Throwable) {
                return null;
            }
        };

        $productId = filter_var($request->query('product_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $type = $request->query('type');
        $search = trim((string) $request->query('search', ''));

        return [
            'product_id' => $productId === false ? null : $productId,
            'type' => in_array($type, self::TYPES, true) ? $type : null,
            'from_date' => $date($request->query('from_date')),
            'to_date' => $date($request->query('to_date')),
            'search' => $search === '' ? null : mb_substr($search, 0, 100),
        ];
    }

    private function filteredQuery(array $filters): Builder
    {
        return StockMovement::query()
            // FIFO bookkeeping rows ("restored layer") move no units; they are not movements.
            ->where('stock_movements.quantity', '!=', 0)
            ->when($filters['product_id'], fn (Builder $q, $id) => $q->where('stock_movements.product_id', $id))
            ->when($filters['type'], fn (Builder $q, $type) => $q->where('stock_movements.type', $type))
            ->when($filters['from_date'], fn (Builder $q, $from) => $q->whereDate('stock_movements.date', '>=', $from))
            ->when($filters['to_date'], fn (Builder $q, $to) => $q->whereDate('stock_movements.date', '<=', $to))
            ->when($filters['search'], function (Builder $q, $search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn (Builder $w) => $w
                    ->where('stock_movements.reference', 'like', $like)
                    ->orWhereHas('product', fn (Builder $p) => $p->where(fn (Builder $n) => $n->where('name', 'like', $like)->orWhere('sku', 'like', $like))));
            });
    }

    /** Link to the document behind a movement, when the user may open it. */
    private function sourceUrl(StockMovement $movement, ?User $user): ?string
    {
        if (! $movement->source_id) {
            return null;
        }

        [$route, $permissions] = match ($movement->source_type) {
            (new Invoice)->getMorphClass() => ['sales.invoices.show', ['sales.view']],
            (new CashTransaction)->getMorphClass() => ['sales.cash-transactions.show', ['sales.view']],
            (new PurchaseInvoice)->getMorphClass() => ['purchase.invoices.edit', ['purchases.view', 'purchases.edit']],
            (new Product)->getMorphClass() => ['inventory.products.edit', ['inventory.edit']],
            default => [null, []],
        };

        if (! $route || ! Route::has($route)) {
            return null;
        }

        foreach ($permissions as $permission) {
            if (! $user?->can($permission)) {
                return null;
            }
        }

        return route($route, $movement->source_id);
    }
}
