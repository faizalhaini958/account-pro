<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Product;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

/**
 * Operational reports (/reporting/*): sales listing and stock on hand. Financial statements are
 * FinancialReportController (/reports/*). Both use the same rules (P4-06): issued() for sales,
 * FIFO for stock value, so the figures agree.
 */
class OperationalReportController extends Controller
{
    public function index()
    {
        return Inertia::render('Reporting/Index');
    }

    public function sales(Request $request)
    {
        $startDate = $request->input('start_date', Carbon::now()->startOfMonth()->toDateString());
        $endDate = $request->input('end_date', Carbon::now()->endOfMonth()->toDateString());

        $invoices = Invoice::with('customer')
            ->whereBetween('date', [$startDate, $endDate])
            ->issued() // P2-04: drafts are not sales
            ->orderBy('date')
            ->get();

        // Chart Data: Sales per Day
        $chartData = Invoice::selectRaw('DATE(date) as date, SUM(total) as total')
            ->whereBetween('date', [$startDate, $endDate])
            ->issued()
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        $summary = [
            'total_sales' => $invoices->sum('total'),
            'total_tax' => $invoices->sum('tax_amount'),
            'total_paid' => $invoices->sum('paid_amount'),
            'total_outstanding' => $invoices->sum('outstanding_amount'),
            'invoice_count' => $invoices->count(),
        ];

        return Inertia::render('Reporting/Sales/Index', [
            'invoices' => $invoices,
            'summary' => $summary,
            'chartData' => $chartData,
            'filters' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ]
        ]);
    }

    public function stock(Request $request, \App\Services\InventoryService $inventory)
    {
        $products = Product::where('type', 'product')
            ->where('track_inventory', true)
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(function ($product) use ($inventory) {
                // Same FIFO valuation as Reports → Inventory Valuation and the GL (P4-06).
                $valuation = $inventory->getValuation($product);

                return [
                    'id' => $product->id,
                    'code' => $product->sku ?? 'N/A',
                    'name' => $product->name,
                    'current_stock' => $product->current_stock,
                    'purchase_cost' => $valuation['average_cost'],
                    'retail_price' => $product->retail_price,
                    'stock_value' => $valuation['value'],
                    'potential_revenue' => $product->current_stock * $product->retail_price,
                    'reorder_level' => $product->reorder_level ?? 10,
                ];
            });

        $summary = [
            'total_items' => $products->sum('current_stock'),
            'total_value' => round((float) $products->sum('stock_value'), 2),
            'total_potential_revenue' => $products->sum('potential_revenue'),
            // Same rule as the dashboard: at or below the product's reorder level (default 10).
            'low_stock_count' => $products->filter(fn ($p) => $p['current_stock'] <= $p['reorder_level'])->count(),
        ];

        return Inertia::render('Reporting/Stock/Index', [
            'products' => $products,
            'summary' => $summary,
        ]);
    }
}
