<?php

namespace App\Http\Controllers;

use App\Models\CashTransaction;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use Carbon\Carbon;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function index()
    {
        $today = Carbon::today();
        $startOfMonth = Carbon::now()->startOfMonth();
        $endOfMonth = Carbon::now()->endOfMonth();

        // Sales are issued invoices plus confirmed cash receipts (paid on the spot or on credit).
        // Drafts are not sales yet.
        $cashSales = fn () => CashTransaction::cashSales()->where('status', 'posted');

        // 1. Sales Today
        $salesToday = (float) Invoice::issued()->whereDate('date', $today)->sum('total')
            + (float) $cashSales()->whereDate('date', $today)->sum('total');

        // 2. Receivables: unpaid issued invoices plus credit cash receipts (hutang) still owed
        $receivables = (float) Invoice::issued()->where('outstanding_amount', '>', 0)->sum('outstanding_amount')
            + (float) CashTransaction::outstandingCredit()->sum(\DB::raw('total - amount_paid'));

        // 3. Payables: confirmed credit purchases not yet paid in full
        $payables = PurchaseInvoice::whereIn('status', ['posted', 'partial'])
            ->where('outstanding_amount', '>', 0)
            ->sum('outstanding_amount');

        // 4. Low Stock Items
        // Assuming reorder_level is nullable, default to 10 if null
        $lowStock = Product::where('type', 'product')
            ->where('track_inventory', true)
            ->where('is_active', true)
            ->whereRaw('current_stock <= COALESCE(reorder_level, 10)')
            ->count();

        // 5. Sales Trend (Last 7 Days): every day is listed, with 0 for a day without sales,
        // so the chart always has seven bars (a week without invoices used to render nothing).
        $trendStart = $today->copy()->subDays(6);
        $daily = fn ($query) => $query->selectRaw('DATE(date) as day, SUM(total) as total')
            ->whereDate('date', '>=', $trendStart)
            ->whereDate('date', '<=', $today)
            ->groupByRaw('DATE(date)')
            ->pluck('total', 'day');
        $invoiceTotals = $daily(Invoice::issued());
        $cashTotals = $daily($cashSales());

        $chartData = collect(range(0, 6))->map(function (int $offset) use ($trendStart, $invoiceTotals, $cashTotals) {
            $day = $trendStart->copy()->addDays($offset)->toDateString();

            return [
                'date' => $day,
                'total' => round((float) ($invoiceTotals[$day] ?? 0) + (float) ($cashTotals[$day] ?? 0), 2),
            ];
        });

        // 6. Recent Invoices
        $recentInvoices = Invoice::with('customer')
            ->where('status', '!=', 'void')
            ->latest('created_at')
            ->take(5)
            ->get();

        return Inertia::render('Dashboard', [
            'metrics' => [
                'sales_today' => $salesToday,
                'receivables' => $receivables,
                'payables' => $payables,
                'low_stock' => $lowStock,
            ],
            'chartData' => $chartData,
            'recentInvoices' => $recentInvoices,
            // G2-03: WhatsApp reminders waiting (null = not on this plan or not allowed to send).
            'whatsappReminders' => \App\Support\Modules::enabled('whatsapp_reminders') && auth()->user()?->can('sales.create')
                ? \App\Http\Controllers\Sales\ReminderTaskController::openCount()
                : null,
        ]);
    }
}
