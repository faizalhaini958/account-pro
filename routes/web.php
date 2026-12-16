<?php

use App\Http\Controllers\ProfileController;
use App\Models\SubscriptionPlan;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    $plans = SubscriptionPlan::active()
        ->orderBy('price_monthly')
        ->get(['id', 'code', 'name', 'description', 'price_monthly', 'price_yearly', 'features']);

    // Mark the most popular plan (usually the middle-tier one)
    $plans = $plans->map(function ($plan, $index) use ($plans) {
        $plan->is_popular = $index === 1 && $plans->count() >= 3; // Second plan if 3+ plans

        return $plan;
    });

    return Inertia::render('Home', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'plans' => $plans,
    ]);
});

// Public pages
Route::get('/about', function () {
    return Inertia::render('About');
})->name('about');

Route::get('/privacy', function () {
    return Inertia::render('PrivacyPolicy');
})->name('privacy');

Route::get('/terms', function () {
    return Inertia::render('TermsOfUse');
})->name('terms');

Route::get('/refund-policy', function () {
    return Inertia::render('RefundPolicy');
})->name('refund');

Route::get('/shipping-policy', function () {
    return Inertia::render('ShippingPolicy');
})->name('shipping');

Route::get('/dashboard', [\App\Http\Controllers\DashboardController::class, 'index'])
    ->middleware(['auth', 'verified', 'subscription.active'])
    ->name('dashboard');

Route::match(['get', 'post'], '/checkout/callback/{gateway}', [\App\Http\Controllers\Subscription\PaymentCallbackController::class, 'handle'])
    ->name('checkout.callback');

// G0-04: shared document links for customers (no login). Tenant comes from the link, not the URL.
Route::middleware([\App\Http\Middleware\PublicDocumentHeaders::class, 'throttle:60,1'])->group(function () {
    Route::get('/d/{token}', [\App\Http\Controllers\Public\SharedDocumentController::class, 'show'])
        ->where('token', \App\Services\Sharing\DocumentShareService::TOKEN_PATTERN)
        ->name('public.documents.show');
    Route::get('/d/{token}/pdf', [\App\Http\Controllers\Public\SharedDocumentController::class, 'pdf'])
        ->where('token', \App\Services\Sharing\DocumentShareService::TOKEN_PATTERN)
        ->name('public.documents.pdf');
    // G4-03: Pay now (10 a minute per link, on top of the per-IP limit).
    Route::post('/d/{token}/pay', [\App\Http\Controllers\Public\SharedDocumentController::class, 'pay'])
        ->where('token', \App\Services\Sharing\DocumentShareService::TOKEN_PATTERN)
        ->middleware('throttle:document-pay')
        ->name('public.documents.pay');
});

// G4-04: CHIP's callback for a company's own account (sent with each purchase, G4-03). No login,
// CSRF-exempt (bootstrap/app.php); the signature is mandatory.
Route::post('/webhooks/chip/{account}', \App\Http\Controllers\Public\ChipWebhookController::class)
    ->whereUuid('account')
    ->middleware('throttle:120,1')
    ->name('webhooks.chip.tenant');

// Profile stays reachable before the email is verified, so a mistyped address can be corrected.
Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

// P3-10: the app needs a verified email; P3-11: writes need an active subscription.
Route::middleware(['auth', 'verified', 'subscription.active'])->group(function () {
    Route::get('/profile/receipt/{transaction}', [ProfileController::class, 'receipt'])->name('profile.receipt');
    Route::delete('/subscription/cancel', [\App\Http\Controllers\Subscription\SubscriptionController::class, 'destroy'])->name('subscription.cancel');
    Route::post('/switch-tenant', \App\Http\Controllers\System\TenantSwitchController::class)->name('tenant.switch');

    // Subscription / Checkout
    Route::get('/checkout', [\App\Http\Controllers\Subscription\CheckoutController::class, 'index'])->name('checkout.index');
    Route::post('/checkout', [\App\Http\Controllers\Subscription\CheckoutController::class, 'store'])->name('checkout.store');

    // Payment redirect routes (for user-facing redirects after payment)
    Route::get('/subscription/payment/success', [\App\Http\Controllers\Subscription\PaymentRedirectController::class, 'success'])->name('subscription.payment.success');
    Route::get('/subscription/payment/failed', [\App\Http\Controllers\Subscription\PaymentRedirectController::class, 'failed'])->name('subscription.payment.failed');

    // Company Management Routes
    Route::get('/companies', [\App\Http\Controllers\System\TenantController::class, 'index'])->name('companies.index');
    Route::post('/companies', [\App\Http\Controllers\System\TenantController::class, 'store'])->name('companies.store');
    Route::get('/companies/{company}/edit', [\App\Http\Controllers\System\TenantController::class, 'edit'])->name('companies.edit');
    Route::patch('/companies/{company}', [\App\Http\Controllers\System\TenantController::class, 'update'])->name('companies.update');
    Route::delete('/companies/{company}', [\App\Http\Controllers\System\TenantController::class, 'destroy'])->name('companies.destroy');

    // Sales Routes (legacy group - kept for compatibility)
    Route::group(['prefix' => 'sales', 'as' => 'sales.', 'middleware' => 'permission:sales.view'], function () {
        Route::post('quotations/{quotation}/mark-sent', [\App\Http\Controllers\Sales\QuotationController::class, 'markAsSent'])->middleware('permission:sales.edit')->name('quotations.mark-sent');
        Route::post('quotations/{quotation}/mark-accepted', [\App\Http\Controllers\Sales\QuotationController::class, 'markAsAccepted'])->middleware('permission:sales.edit')->name('quotations.mark-accepted');
        Route::post('quotations/{quotation}/mark-rejected', [\App\Http\Controllers\Sales\QuotationController::class, 'markAsRejected'])->middleware('permission:sales.edit')->name('quotations.mark-rejected');
        Route::get('quotations/{quotation}/pdf', [\App\Http\Controllers\Sales\QuotationController::class, 'pdf'])->name('quotations.pdf');
        Route::post('quotations/{quotation}/convert', [\App\Http\Controllers\Sales\QuotationController::class, 'convertToInvoice'])->middleware('permission:sales.create')->name('quotations.convert');

        // Quotation Signature Routes
        Route::post('quotations/{quotation}/signature/computer', [\App\Http\Controllers\Sales\QuotationController::class, 'addComputerSignature'])->middleware('permission:sales.edit')->name('quotations.signature.computer');
        Route::post('quotations/{quotation}/signature/live', [\App\Http\Controllers\Sales\QuotationController::class, 'addLiveSignature'])->middleware('permission:sales.edit')->name('quotations.signature.live');
        Route::delete('quotations/{quotation}/signature', [\App\Http\Controllers\Sales\QuotationController::class, 'removeSignature'])->middleware('permission:sales.edit')->name('quotations.signature.remove');

        Route::resource('quotations', \App\Http\Controllers\Sales\QuotationController::class)->except(['create'])->permissions('sales');
        Route::resource('delivery-orders', \App\Http\Controllers\Sales\DeliveryOrderController::class)->except(['create', 'show'])->permissions('sales');

        Route::get('delivery-orders/{deliveryOrder}/pdf', [\App\Http\Controllers\Sales\DeliveryOrderController::class, 'pdf'])->name('delivery-orders.pdf');
        Route::middleware('module:credit_notes')->group(function () {
            Route::get('credit-notes/{creditNote}/pdf', [\App\Http\Controllers\Sales\CreditNoteController::class, 'pdf'])->name('credit-notes.pdf');
            // D9: posting and voiding need .approve
            Route::post('credit-notes/{creditNote}/post', [\App\Http\Controllers\Sales\CreditNoteController::class, 'post'])->middleware('permission:sales.approve')->name('credit-notes.post');
            Route::post('credit-notes/{creditNote}/void', [\App\Http\Controllers\Sales\CreditNoteController::class, 'void'])->middleware('permission:sales.approve')->name('credit-notes.void');
            Route::resource('credit-notes', \App\Http\Controllers\Sales\CreditNoteController::class)->except(['create', 'show'])->permissions('sales');
        });

        Route::get('customers/import-template/{format}', [\App\Http\Controllers\Master\CustomerImportController::class, 'template'])->middleware('permission:sales.create')->name('customers.import-template');
        Route::post('customers/import', [\App\Http\Controllers\Master\CustomerImportController::class, 'store'])->middleware('permission:sales.create')->name('customers.import');
        Route::resource('customers', \App\Http\Controllers\Master\CustomerController::class)->except(['create', 'show'])->permissions('sales');
    });

    // Sales Module
    Route::prefix('sales')->name('sales.')->middleware('permission:sales.view')->group(function () {
        Route::get('customers/{customer}/outstanding-invoices', [\App\Http\Controllers\Sales\ReceiptController::class, 'getOutstandingInvoices'])->name('customers.outstanding-invoices');
        Route::get('customers/{customer}/outstanding-credit-sales', [\App\Http\Controllers\Sales\ReceiptController::class, 'getOutstandingCreditSales'])->name('customers.outstanding-credit-sales');
        // G3-02: Statement of Account
        Route::get('customers/{customer}/statement', [\App\Http\Controllers\Sales\CustomerStatementController::class, 'show'])->name('customers.statement');
        Route::get('customers/{customer}/statement/pdf', [\App\Http\Controllers\Sales\CustomerStatementController::class, 'pdf'])->name('customers.statement.pdf');
        Route::post('customers/{customer}/statement/send/email', [\App\Http\Controllers\Sales\CustomerStatementController::class, 'email'])->middleware(['permission:sales.create', 'throttle:20,1'])->name('customers.statement.send.email');
        Route::post('customers/{customer}/statement/link', [\App\Http\Controllers\Sales\CustomerStatementController::class, 'link'])->middleware('permission:sales.create')->name('customers.statement.link');
        Route::get('statements', [\App\Http\Controllers\Sales\CustomerStatementController::class, 'index'])->name('statements.index');
        Route::post('statements/send', [\App\Http\Controllers\Sales\CustomerStatementController::class, 'sendMonth'])->middleware(['permission:sales.create', 'throttle:5,1'])->name('statements.send');
        Route::post('statements/settings', [\App\Http\Controllers\Sales\CustomerStatementController::class, 'settings'])->middleware('permission:settings.edit')->name('statements.settings');
        // G3-03: Letters of Demand (issue/send/withdraw need sales.approve, D9)
        Route::post('customers/{customer}/dispute', [\App\Http\Controllers\Sales\DemandLetterController::class, 'dispute'])->middleware('permission:sales.edit')->name('customers.dispute');
        Route::middleware('module:demand_letters')->group(function () {
            Route::get('demand-letters', [\App\Http\Controllers\Sales\DemandLetterController::class, 'index'])->name('demand-letters.index');
            Route::get('customers/{customer}/demand-letters/create', [\App\Http\Controllers\Sales\DemandLetterController::class, 'create'])->middleware('permission:sales.approve')->name('demand-letters.create');
            Route::post('customers/{customer}/demand-letters', [\App\Http\Controllers\Sales\DemandLetterController::class, 'store'])->middleware(['permission:sales.approve', 'throttle:10,1'])->name('demand-letters.store');
            Route::get('demand-letters/{demandLetter}', [\App\Http\Controllers\Sales\DemandLetterController::class, 'show'])->name('demand-letters.show');
            Route::get('demand-letters/{demandLetter}/pdf', [\App\Http\Controllers\Sales\DemandLetterController::class, 'pdf'])->name('demand-letters.pdf');
            Route::post('demand-letters/{demandLetter}/send/email', [\App\Http\Controllers\Sales\DemandLetterController::class, 'email'])->middleware(['permission:sales.approve', 'throttle:20,1'])->name('demand-letters.send.email');
            Route::post('demand-letters/{demandLetter}/link', [\App\Http\Controllers\Sales\DemandLetterController::class, 'link'])->middleware('permission:sales.approve')->name('demand-letters.link');
            Route::post('demand-letters/{demandLetter}/printed', [\App\Http\Controllers\Sales\DemandLetterController::class, 'printed'])->middleware('permission:sales.approve')->name('demand-letters.printed');
            Route::post('demand-letters/{demandLetter}/withdraw', [\App\Http\Controllers\Sales\DemandLetterController::class, 'withdraw'])->middleware('permission:sales.approve')->name('demand-letters.withdraw');
        });
        Route::get('receipts/{receipt}/pdf', [\App\Http\Controllers\Sales\ReceiptController::class, 'pdf'])->name('receipts.pdf');
        Route::get('receipts/{receipt}/evidence', [\App\Http\Controllers\Sales\ReceiptController::class, 'evidence'])->name('receipts.evidence');
        Route::get('invoices/{invoice}/pdf', [\App\Http\Controllers\Sales\SalesInvoiceController::class, 'pdf'])->name('invoices.pdf');
        Route::get('invoices/{invoice}/items', [\App\Http\Controllers\Sales\SalesInvoiceController::class, 'getItems'])->name('invoices.items');
        Route::post('invoices/{invoice}/post', [\App\Http\Controllers\Sales\SalesInvoiceController::class, 'post'])->middleware('permission:sales.approve')->name('invoices.post');
        Route::post('invoices/{invoice}/void', [\App\Http\Controllers\Sales\SalesInvoiceController::class, 'void'])->middleware('permission:sales.approve')->name('invoices.void');
        Route::get('invoices/{invoice}/payment', [\App\Http\Controllers\Sales\SalesInvoiceController::class, 'payment'])->name('invoices.payment');

        // Invoice Signature Routes
        Route::post('invoices/{invoice}/signature/computer', [\App\Http\Controllers\Sales\SalesInvoiceController::class, 'addComputerSignature'])->middleware('permission:sales.edit')->name('invoices.signature.computer');
        Route::post('invoices/{invoice}/signature/live', [\App\Http\Controllers\Sales\SalesInvoiceController::class, 'addLiveSignature'])->middleware('permission:sales.edit')->name('invoices.signature.live');
        Route::delete('invoices/{invoice}/signature', [\App\Http\Controllers\Sales\SalesInvoiceController::class, 'removeSignature'])->middleware('permission:sales.edit')->name('invoices.signature.remove');

        // G0-04: customer links
        Route::post('invoices/{invoice}/shares', [\App\Http\Controllers\Sales\InvoiceShareController::class, 'store'])->middleware('permission:sales.create')->name('invoices.shares.store');
        Route::delete('invoices/{invoice}/shares/{share}', [\App\Http\Controllers\Sales\InvoiceShareController::class, 'destroy'])->middleware('permission:sales.create')->name('invoices.shares.destroy');
        // G0-05: Send menu
        Route::post('invoices/{invoice}/send/email', [\App\Http\Controllers\Sales\InvoiceSendController::class, 'email'])->middleware(['permission:sales.create', 'throttle:20,1'])->name('invoices.send.email');
        Route::get('invoices/{invoice}/send/whatsapp', [\App\Http\Controllers\Sales\InvoiceSendController::class, 'whatsappDraft'])->middleware('permission:sales.create')->name('invoices.send.whatsapp.draft');
        Route::post('invoices/{invoice}/send/whatsapp', [\App\Http\Controllers\Sales\InvoiceSendController::class, 'whatsapp'])->middleware(['permission:sales.create', 'throttle:30,1'])->name('invoices.send.whatsapp');
        // G2-03: WhatsApp reminders waiting to be sent
        Route::middleware('module:whatsapp_reminders')->group(function () {
            Route::get('reminders', [\App\Http\Controllers\Sales\ReminderTaskController::class, 'index'])->name('reminders.index');
            Route::post('reminders/{task}/send', [\App\Http\Controllers\Sales\ReminderTaskController::class, 'send'])->middleware(['permission:sales.create', 'throttle:60,1'])->name('reminders.send');
            Route::post('reminders/{task}/skip', [\App\Http\Controllers\Sales\ReminderTaskController::class, 'skip'])->middleware('permission:sales.create')->name('reminders.skip');
        });

        // G4-06: settle an online payment held for review (DG-4)
        Route::post('invoices/{invoice}/payment-requests/{paymentRequest}/record', [\App\Http\Controllers\Sales\InvoicePaymentRequestController::class, 'record'])->middleware('permission:sales.approve')->name('invoices.payment-requests.record');
        Route::post('invoices/{invoice}/payment-requests/{paymentRequest}/refunded', [\App\Http\Controllers\Sales\InvoicePaymentRequestController::class, 'refunded'])->middleware('permission:sales.approve')->name('invoices.payment-requests.refunded');

        Route::resource('invoices', \App\Http\Controllers\Sales\SalesInvoiceController::class)->except(['create'])->permissions('sales');
        // D4: receipts are voided, never deleted (keeps the audit trail).
        Route::post('receipts/{receipt}/void', [\App\Http\Controllers\Sales\ReceiptController::class, 'void'])->middleware('permission:sales.approve')->name('receipts.void');
        Route::resource('receipts', \App\Http\Controllers\Sales\ReceiptController::class)->except(['create', 'edit', 'update', 'destroy'])->permissions('sales');

        // Cash Transactions
        Route::get('cash-transactions/{cashTransaction}/receipt', [\App\Http\Controllers\Sales\CashTransactionController::class, 'receipt'])->name('cash-transactions.receipt');
        Route::post('cash-transactions/{cashTransaction}/post', [\App\Http\Controllers\Sales\CashTransactionController::class, 'post'])->middleware('permission:sales.approve')->name('cash-transactions.post');
        Route::post('cash-transactions/{cashTransaction}/void', [\App\Http\Controllers\Sales\CashTransactionController::class, 'void'])->middleware('permission:sales.approve')->name('cash-transactions.void');
        Route::post('cash-transactions/{cashTransaction}/upload-receipt', [\App\Http\Controllers\Sales\CashTransactionController::class, 'uploadReceipt'])->middleware('permission:sales.edit')->name('cash-transactions.upload-receipt');
        Route::post('cash-transactions/{cashTransaction}/payments', [\App\Http\Controllers\Sales\CashTransactionController::class, 'storePayment'])->middleware('permission:sales.create')->name('cash-transactions.payments.store');
        Route::post('cash-transactions/{cashTransaction}/payments/{payment}/void', [\App\Http\Controllers\Sales\CashTransactionController::class, 'voidPayment'])->middleware('permission:sales.approve')->name('cash-transactions.payments.void');
        Route::delete('cash-transactions/{cashTransaction}/remove-receipt', [\App\Http\Controllers\Sales\CashTransactionController::class, 'removeReceipt'])->middleware('permission:sales.edit')->name('cash-transactions.remove-receipt');
        Route::resource('cash-transactions', \App\Http\Controllers\Sales\CashTransactionController::class)->except(['create', 'edit'])->permissions('sales');
    });

    // Purchase Module
    Route::prefix('purchase')->name('purchase.')->middleware('permission:purchases.view')->group(function () {
        Route::get('expenses/{expense}/attachment', [\App\Http\Controllers\Purchase\ExpenseController::class, 'attachment'])->name('expenses.attachment');
        Route::get('suppliers/{supplier}/outstanding-invoices', [\App\Http\Controllers\Purchase\PurchaseInvoiceController::class, 'getOutstanding'])->name('suppliers.outstanding-invoices');
        Route::resource('suppliers', \App\Http\Controllers\Purchase\SupplierController::class)->except(['create', 'show'])->permissions('purchases');
        Route::resource('expense-categories', \App\Http\Controllers\Purchase\ExpenseCategoryController::class)->except(['create', 'show'])->permissions('purchases');
        Route::resource('expenses', \App\Http\Controllers\Purchase\ExpenseController::class)->except(['create', 'show'])->permissions('purchases');

        // Parameter names must match the controllers' $purchaseInvoice / $supplierPayment, or Laravel injects an empty model.
        Route::middleware('module:bills')->group(function () {
            Route::post('invoices/{purchaseInvoice}/post', [\App\Http\Controllers\Purchase\PurchaseInvoiceController::class, 'markAsPosted'])->middleware('permission:purchases.approve')->name('invoices.post');
            Route::post('invoices/{purchaseInvoice}/void', [\App\Http\Controllers\Purchase\PurchaseInvoiceController::class, 'markAsVoid'])->middleware('permission:purchases.approve')->name('invoices.void');
            Route::resource('invoices', \App\Http\Controllers\Purchase\PurchaseInvoiceController::class)
                ->parameters(['invoices' => 'purchaseInvoice'])
                ->except(['create', 'show'])
                ->permissions('purchases');
        });
        Route::middleware('module:payments')->group(function () {
            Route::resource('payments', \App\Http\Controllers\Purchase\SupplierPaymentController::class)
                ->parameters(['payments' => 'supplierPayment'])
                ->except(['create', 'edit', 'update'])
                ->permissions('purchases');
        });
    });

    // Accounting Module
    Route::prefix('accounting')->name('accounting.')->middleware('permission:accounting.view')->group(function () {
        Route::post('coa/seed-defaults', [\App\Http\Controllers\Accounting\ChartOfAccountController::class, 'seedDefaults'])->middleware('permission:accounting.create')->name('coa.seed-defaults');
        Route::post('coa/{chartOfAccount}/deactivate', [\App\Http\Controllers\Accounting\ChartOfAccountController::class, 'deactivate'])->middleware('permission:accounting.edit')->name('coa.deactivate');
        Route::post('coa/{chartOfAccount}/activate', [\App\Http\Controllers\Accounting\ChartOfAccountController::class, 'activate'])->middleware('permission:accounting.edit')->name('coa.activate');
        Route::resource('coa', \App\Http\Controllers\Accounting\ChartOfAccountController::class)->parameters(['coa' => 'chartOfAccount'])->except(['create', 'show'])->permissions('accounting');
        Route::resource('journals', \App\Http\Controllers\Accounting\JournalEntryController::class)->except(['create', 'edit'])->permissions('accounting');
        Route::get('general-ledger', [\App\Http\Controllers\Accounting\GeneralLedgerController::class, 'index'])->name('general-ledger');
        Route::get('cashbook', [\App\Http\Controllers\Accounting\CashbookController::class, 'index'])->name('cashbook');

        // Bank Accounts
        Route::resource('bank-accounts', \App\Http\Controllers\Accounting\BankAccountController::class)->except(['create', 'show'])->permissions('accounting');
        Route::get('bank-accounts/{bankAccount}/reconciliation', [\App\Http\Controllers\Accounting\BankAccountController::class, 'reconciliation'])->name('bank-accounts.reconciliation');
        Route::post('bank-accounts/{bankAccount}/reconciliation', [\App\Http\Controllers\Accounting\BankAccountController::class, 'saveReconciliation'])->middleware('permission:accounting.edit')->name('bank-accounts.reconciliation.save');
        Route::post('bank-accounts/{bankAccount}/reconciliation/reopen', [\App\Http\Controllers\Accounting\BankAccountController::class, 'reopenReconciliation'])->middleware('permission:accounting.edit')->name('bank-accounts.reconciliation.reopen');
        Route::delete('bank-accounts/{bankAccount}/reconciliation', [\App\Http\Controllers\Accounting\BankAccountController::class, 'discardReconciliation'])->middleware('permission:accounting.edit')->name('bank-accounts.reconciliation.discard');
        // G4-06: payment QR printed on invoices
        Route::post('bank-accounts/{bankAccount}/qr', [\App\Http\Controllers\Accounting\BankAccountController::class, 'uploadQr'])->middleware(['permission:accounting.edit', 'throttle:20,1'])->name('bank-accounts.qr.store');
        Route::delete('bank-accounts/{bankAccount}/qr', [\App\Http\Controllers\Accounting\BankAccountController::class, 'removeQr'])->middleware('permission:accounting.edit')->name('bank-accounts.qr.destroy');
        Route::get('bank-accounts/{bankAccount}/statement', [\App\Http\Controllers\Accounting\BankAccountController::class, 'statement'])->name('bank-accounts.statement');
    });

    // Reporting Module
    Route::prefix('reporting')->name('reporting.')->middleware('permission:reports.view')->group(function () {
        Route::get('/', [\App\Http\Controllers\Reports\OperationalReportController::class, 'index'])->name('index');
        Route::get('/sales', [\App\Http\Controllers\Reports\OperationalReportController::class, 'sales'])->name('sales');
        Route::get('/stock', [\App\Http\Controllers\Reports\OperationalReportController::class, 'stock'])->name('stock');
    });

    // Financial Reports Module
    Route::prefix('reports')->name('reports.')->middleware('permission:reports.view')->group(function () {
        Route::get('/', [\App\Http\Controllers\Reports\FinancialReportController::class, 'index'])->name('index');
        Route::get('/profit-and-loss', [\App\Http\Controllers\Reports\FinancialReportController::class, 'profitAndLoss'])->name('profit-and-loss');
        Route::get('/balance-sheet', [\App\Http\Controllers\Reports\FinancialReportController::class, 'balanceSheet'])->name('balance-sheet');
        Route::get('/trial-balance', [\App\Http\Controllers\Reports\FinancialReportController::class, 'trialBalance'])->name('trial-balance');
        Route::get('/ar-aging', [\App\Http\Controllers\Reports\FinancialReportController::class, 'arAging'])->name('ar-aging');
        Route::get('/ap-aging', [\App\Http\Controllers\Reports\FinancialReportController::class, 'apAging'])->name('ap-aging');
        Route::get('/inventory-valuation', [\App\Http\Controllers\Reports\FinancialReportController::class, 'inventoryValuation'])->name('inventory-valuation');
        Route::get('/sst-summary', [\App\Http\Controllers\Reports\FinancialReportController::class, 'sstSummary'])->name('sst-summary');
        Route::get('/audit-trail', [\App\Http\Controllers\Reports\FinancialReportController::class, 'auditTrail'])->name('audit-trail');
    });

    // e-Invoice Module
    Route::prefix('einvoice')->name('einvoice.')->middleware(['module:einvoice', 'permission:sales.view'])->group(function () {
        Route::get('/', [\App\Http\Controllers\EInvoiceController::class, 'index'])->name('index');
        Route::get('/settings', [\App\Http\Controllers\EInvoiceController::class, 'settings'])->name('settings');
        Route::post('/settings', [\App\Http\Controllers\EInvoiceController::class, 'updateSettings'])->middleware('permission:settings.edit')->name('settings.update');
        Route::get('/{document}', [\App\Http\Controllers\EInvoiceController::class, 'show'])->name('show');
        Route::post('/prepare/{invoice}', [\App\Http\Controllers\EInvoiceController::class, 'prepare'])->middleware('permission:einvoice.submit')->name('prepare');
        Route::post('/submit/{document}', [\App\Http\Controllers\EInvoiceController::class, 'submit'])->middleware('permission:einvoice.submit')->name('submit');
        Route::post('/batch-submit', [\App\Http\Controllers\EInvoiceController::class, 'batchSubmit'])->middleware('permission:einvoice.submit')->name('batch-submit');
        Route::post('/check-status/{document}', [\App\Http\Controllers\EInvoiceController::class, 'checkStatus'])->middleware('permission:einvoice.submit')->name('check-status');
        Route::post('/cancel/{document}', [\App\Http\Controllers\EInvoiceController::class, 'cancel'])->middleware('permission:einvoice.cancel')->name('cancel');
    });

    // Module Root Redirects
    Route::redirect('/sales', '/sales/invoices');
    Route::redirect('/purchase', '/purchase/invoices');
    Route::redirect('/accounting', '/accounting/journals');
    Route::redirect('/inventory', '/inventory/products');
    Route::redirect('/settings', '/master/settings');
    Route::redirect('/users', '/master/users');

    // Inventory Module
    Route::prefix('inventory')->name('inventory.')->middleware('permission:inventory.view')->group(function () {
        // D10: store is decided in the controller (inventory.create, or sales.create for non-stock items).
        Route::get('products/import-template/{format}', [\App\Http\Controllers\Master\ProductImportController::class, 'template'])->middleware('permission:inventory.create')->name('products.import-template');
        Route::post('products/import', [\App\Http\Controllers\Master\ProductImportController::class, 'store'])->middleware('permission:inventory.create')->name('products.import');
        Route::resource('products', \App\Http\Controllers\Master\ProductController::class)->except(['create', 'show'])->permissions('inventory', ['store' => null]);
        Route::resource('categories', \App\Http\Controllers\Master\ProductCategoryController::class)->parameters(['categories' => 'category'])->except(['create', 'show'])->permissions('inventory');
        Route::get('movements', [\App\Http\Controllers\Inventory\StockMovementController::class, 'index'])->name('movements.index');
    });

    // Asset Management Module
    Route::prefix('assets')->name('assets.')->middleware(['module:assets', 'permission:assets.view'])->group(function () {
        // Asset List and Create (must be before wildcard routes)
        Route::get('/', [\App\Http\Controllers\Assets\AssetController::class, 'index'])->name('index');
        Route::get('/create', [\App\Http\Controllers\Assets\AssetController::class, 'create'])->middleware('permission:assets.create')->name('create');
        Route::post('/', [\App\Http\Controllers\Assets\AssetController::class, 'store'])->middleware('permission:assets.create')->name('store');

        // Asset Categories
        Route::resource('categories', \App\Http\Controllers\Assets\AssetCategoryController::class)->parameters(['categories' => 'category'])->except(['create', 'show', 'edit'])->permissions('assets');

        // Asset Locations
        Route::get('/locations', [\App\Http\Controllers\Assets\AssetLocationController::class, 'index'])->name('locations.index');
        Route::post('/locations', [\App\Http\Controllers\Assets\AssetLocationController::class, 'store'])->middleware('permission:assets.create')->name('locations.store');
        Route::patch('/locations/{location}', [\App\Http\Controllers\Assets\AssetLocationController::class, 'update'])->middleware('permission:assets.edit')->name('locations.update');
        Route::delete('/locations/{location}', [\App\Http\Controllers\Assets\AssetLocationController::class, 'destroy'])->middleware('permission:assets.delete')->name('locations.destroy');

        // Depreciation
        Route::get('/depreciation', [\App\Http\Controllers\Assets\DepreciationController::class, 'index'])->name('depreciation.index');
        Route::post('/depreciation/calculate', [\App\Http\Controllers\Assets\DepreciationController::class, 'calculate'])->middleware('permission:assets.create')->name('depreciation.calculate');
        Route::post('/depreciation/post', [\App\Http\Controllers\Assets\DepreciationController::class, 'post'])->middleware('permission:assets.approve')->name('depreciation.post');

        // Maintenance
        Route::get('/maintenance', [\App\Http\Controllers\Assets\AssetMaintenanceController::class, 'index'])->name('maintenance.index');
        Route::post('/maintenance', [\App\Http\Controllers\Assets\AssetMaintenanceController::class, 'store'])->middleware('permission:assets.create')->name('maintenance.store');
        Route::patch('/maintenance/{maintenance}', [\App\Http\Controllers\Assets\AssetMaintenanceController::class, 'update'])->middleware('permission:assets.edit')->name('maintenance.update');
        Route::delete('/maintenance/{maintenance}', [\App\Http\Controllers\Assets\AssetMaintenanceController::class, 'destroy'])->middleware('permission:assets.delete')->name('maintenance.destroy');

        // Asset CRUD with wildcard (must be LAST to avoid catching specific routes)
        Route::get('/{asset}', [\App\Http\Controllers\Assets\AssetController::class, 'show'])->name('show');
        Route::get('/{asset}/edit', [\App\Http\Controllers\Assets\AssetController::class, 'edit'])->middleware('permission:assets.edit')->name('edit');
        Route::patch('/{asset}', [\App\Http\Controllers\Assets\AssetController::class, 'update'])->middleware('permission:assets.edit')->name('update');
        Route::delete('/{asset}', [\App\Http\Controllers\Assets\AssetController::class, 'destroy'])->middleware('permission:assets.delete')->name('destroy');
        Route::post('/{asset}/dispose', [\App\Http\Controllers\Assets\AssetController::class, 'dispose'])->middleware('permission:assets.approve')->name('dispose');
        Route::get('/{asset}/depreciation-schedule', [\App\Http\Controllers\Assets\DepreciationController::class, 'schedule'])->name('depreciation.schedule');
    });

    // Audit Logs (Admin only)
    Route::prefix('audit-logs')->name('audit-logs.')->middleware('permission:audit-log.view')->group(function () {
        Route::get('/', [\App\Http\Controllers\AuditLogController::class, 'index'])->name('index');
        Route::get('/export', [\App\Http\Controllers\AuditLogController::class, 'export'])->middleware('permission:audit-log.export')->name('export');
        Route::get('/{auditLog}', [\App\Http\Controllers\AuditLogController::class, 'show'])->name('show');
    });

    // Master Data / Settings
    Route::prefix('master')->name('master.')->group(function () {
        // G4-01: the company's own CHIP account. settings.* here, and owner only in the controller.
        Route::middleware('module:online_payments')->group(function () {
            Route::get('settings/online-payments', [\App\Http\Controllers\Settings\OnlinePaymentsController::class, 'show'])->middleware('permission:settings.view')->name('settings.online-payments');
            Route::post('settings/online-payments', [\App\Http\Controllers\Settings\OnlinePaymentsController::class, 'store'])->middleware(['permission:settings.edit', 'throttle:10,1'])->name('settings.online-payments.store');
            Route::post('settings/online-payments/test', [\App\Http\Controllers\Settings\OnlinePaymentsController::class, 'test'])->middleware(['permission:settings.edit', 'throttle:10,1'])->name('settings.online-payments.test');
            Route::delete('settings/online-payments', [\App\Http\Controllers\Settings\OnlinePaymentsController::class, 'destroy'])->middleware('permission:settings.edit')->name('settings.online-payments.destroy');
        });
        // Settings - requires settings permission
        Route::get('settings', [\App\Http\Controllers\Master\SettingsController::class, 'index'])->middleware('permission:settings.view')->name('settings.index');
        Route::post('settings', [\App\Http\Controllers\Master\SettingsController::class, 'update'])->middleware('permission:settings.edit')->name('settings.update');
        // G2-02: reminders and message templates
        Route::get('settings/reminders', [\App\Http\Controllers\Master\ReminderSettingsController::class, 'index'])->middleware('permission:settings.view')->name('settings.reminders');
        Route::put('settings/reminders', [\App\Http\Controllers\Master\ReminderSettingsController::class, 'update'])->middleware('permission:settings.edit')->name('settings.reminders.update');
        Route::get('settings/message-templates', [\App\Http\Controllers\Master\MessageTemplateController::class, 'index'])->middleware('permission:settings.view')->name('settings.message-templates');
        Route::put('settings/message-templates', [\App\Http\Controllers\Master\MessageTemplateController::class, 'update'])->middleware('permission:settings.edit')->name('settings.message-templates.update');
        Route::delete('settings/message-templates', [\App\Http\Controllers\Master\MessageTemplateController::class, 'destroy'])->middleware('permission:settings.edit')->name('settings.message-templates.destroy');

        // User management (role-escalation rules live in TenantUserPolicy, P3-04)
        Route::resource('users', \App\Http\Controllers\Master\TenantUserController::class)->except(['create', 'show'])->permissions('users');

        // Customer/Product management - part of sales/inventory
        Route::resource('customers', \App\Http\Controllers\Master\CustomerController::class)->except(['create', 'show'])->permissions('sales');
        Route::put('customers/{customer}/messaging', [\App\Http\Controllers\Master\CustomerMessagingController::class, 'update'])->middleware('permission:sales.edit')->name('customers.messaging.update');
        Route::post('products/{product}/adjust-stock', [\App\Http\Controllers\Master\ProductController::class, 'adjustStock'])->name('products.adjust-stock')->middleware('permission:inventory.edit');
        // D10: store is decided in the controller (inventory.create, or sales.create for non-stock items).
        Route::get('products/import-template/{format}', [\App\Http\Controllers\Master\ProductImportController::class, 'template'])->middleware('permission:inventory.create')->name('products.import-template');
        Route::post('products/import', [\App\Http\Controllers\Master\ProductImportController::class, 'store'])->middleware('permission:inventory.create')->name('products.import');
        Route::resource('products', \App\Http\Controllers\Master\ProductController::class)->except(['create', 'show'])->permissions('inventory', ['store' => null]);
        Route::resource('categories', \App\Http\Controllers\Master\ProductCategoryController::class)->parameters(['categories' => 'category'])->except(['create', 'show'])->permissions('inventory');
    });

    // Super Admin Routes
    Route::prefix('admin')->name('admin.')->middleware('super-admin')->group(function () {
        // Admin Dashboard
        Route::get('/', [\App\Http\Controllers\Admin\AdminDashboardController::class, 'index'])->name('dashboard');
        // P4-04: replaces the unauthenticated public clear-cache.php (for hosts without SSH).
        Route::post('/maintenance/clear-cache', [\App\Http\Controllers\Admin\AdminDashboardController::class, 'clearCache'])->name('maintenance.clear-cache');

        // SMTP Settings
        Route::get('/settings/smtp', [\App\Http\Controllers\Admin\SmtpSettingsController::class, 'index'])->name('settings.smtp');
        Route::post('/settings/smtp', [\App\Http\Controllers\Admin\SmtpSettingsController::class, 'update'])->name('settings.smtp.update');
        Route::post('/settings/smtp/test', [\App\Http\Controllers\Admin\SmtpSettingsController::class, 'test'])->name('settings.smtp.test');

        // Module switches (site-wide)
        Route::get('/settings/modules', [\App\Http\Controllers\Admin\ModuleSettingsController::class, 'index'])->name('settings.modules');
        Route::post('/settings/modules', [\App\Http\Controllers\Admin\ModuleSettingsController::class, 'update'])->name('settings.modules.update');

        // Email Templates
        Route::get('/email-templates', [\App\Http\Controllers\Admin\EmailTemplateController::class, 'index'])->name('email-templates.index');
        Route::get('/email-templates/{emailTemplate}/edit', [\App\Http\Controllers\Admin\EmailTemplateController::class, 'edit'])->name('email-templates.edit');
        Route::put('/email-templates/{emailTemplate}', [\App\Http\Controllers\Admin\EmailTemplateController::class, 'update'])->name('email-templates.update');
        Route::get('/email-templates/{emailTemplate}/preview', [\App\Http\Controllers\Admin\EmailTemplateController::class, 'preview'])->name('email-templates.preview');
        Route::post('/email-templates/{emailTemplate}/reset', [\App\Http\Controllers\Admin\EmailTemplateController::class, 'reset'])->name('email-templates.reset');

        // Payment Gateway Settings
        Route::get('/settings/payment-gateways', [\App\Http\Controllers\Admin\PaymentGatewayController::class, 'index'])->name('settings.payment-gateways');
        Route::post('/settings/payment-gateways', [\App\Http\Controllers\Admin\PaymentGatewayController::class, 'store'])->name('settings.payment-gateways.store');
        Route::get('/settings/payment-gateways/{gateway}/edit', [\App\Http\Controllers\Admin\PaymentGatewayController::class, 'edit'])->name('settings.payment-gateways.edit');
        Route::patch('/settings/payment-gateways/{gateway}', [\App\Http\Controllers\Admin\PaymentGatewayController::class, 'update'])->name('settings.payment-gateways.update');
        Route::post('/settings/payment-gateways/{gateway}/toggle', [\App\Http\Controllers\Admin\PaymentGatewayController::class, 'toggle'])->name('settings.payment-gateways.toggle');
        Route::post('/settings/payment-gateways/{gateway}/test', [\App\Http\Controllers\Admin\PaymentGatewayController::class, 'test'])->name('settings.payment-gateways.test');

        // Subscription Plans
        Route::get('/subscription-plans', [\App\Http\Controllers\Admin\SubscriptionPlanController::class, 'index'])->name('subscription-plans.index');
        Route::get('/subscription-plans/create', [\App\Http\Controllers\Admin\SubscriptionPlanController::class, 'create'])->name('subscription-plans.create');
        Route::post('/subscription-plans', [\App\Http\Controllers\Admin\SubscriptionPlanController::class, 'store'])->name('subscription-plans.store');
        Route::get('/subscription-plans/{subscriptionPlan}/edit', [\App\Http\Controllers\Admin\SubscriptionPlanController::class, 'edit'])->name('subscription-plans.edit');
        Route::patch('/subscription-plans/{subscriptionPlan}', [\App\Http\Controllers\Admin\SubscriptionPlanController::class, 'update'])->name('subscription-plans.update');
        Route::post('/subscription-plans/{subscriptionPlan}/toggle', [\App\Http\Controllers\Admin\SubscriptionPlanController::class, 'toggle'])->name('subscription-plans.toggle');
        Route::delete('/subscription-plans/{subscriptionPlan}', [\App\Http\Controllers\Admin\SubscriptionPlanController::class, 'destroy'])->name('subscription-plans.destroy');

        // Subscription Management
        Route::post('/subscriptions/{subscription}/resume', [\App\Http\Controllers\Admin\SubscriptionController::class, 'resume'])->name('subscriptions.resume');
        Route::post('/subscriptions/{subscription}/extend', [\App\Http\Controllers\Admin\SubscriptionController::class, 'extend'])->name('subscriptions.extend');
        Route::resource('subscriptions', \App\Http\Controllers\Admin\SubscriptionController::class)->only(['index', 'destroy']);
        Route::resource('transactions', \App\Http\Controllers\Admin\TransactionController::class)->only(['index']);

        // User Management
        Route::get('/users', [\App\Http\Controllers\Admin\UserManagementController::class, 'index'])->name('users.index');
        Route::get('/users/{user}', [\App\Http\Controllers\Admin\UserManagementController::class, 'show'])->name('users.show');
        Route::get('/users/{user}/edit', [\App\Http\Controllers\Admin\UserManagementController::class, 'edit'])->name('users.edit');
        Route::patch('/users/{user}', [\App\Http\Controllers\Admin\UserManagementController::class, 'update'])->name('users.update');
        Route::post('/users/{user}/ban', [\App\Http\Controllers\Admin\UserManagementController::class, 'ban'])->name('users.ban');
        Route::post('/users/{user}/unban', [\App\Http\Controllers\Admin\UserManagementController::class, 'unban'])->name('users.unban');
        Route::post('/users/{user}/toggle', [\App\Http\Controllers\Admin\UserManagementController::class, 'toggle'])->name('users.toggle');
        Route::post('/users/{user}/subscription', [\App\Http\Controllers\Admin\UserManagementController::class, 'assignSubscription'])->name('users.subscription.assign');
        Route::delete('/users/{user}/subscription', [\App\Http\Controllers\Admin\UserManagementController::class, 'cancelSubscription'])->name('users.subscription.cancel');
        Route::post('/users/{user}/impersonate', [\App\Http\Controllers\Admin\UserManagementController::class, 'impersonate'])->name('users.impersonate');
        Route::delete('/users/{user}', [\App\Http\Controllers\Admin\UserManagementController::class, 'destroy'])->name('users.destroy');
    });

    // Stop Impersonation (outside admin group so impersonated users can access)
    Route::post('/stop-impersonating', [\App\Http\Controllers\Admin\UserManagementController::class, 'stopImpersonating'])->name('stop-impersonating');
});

require __DIR__.'/auth.php';
