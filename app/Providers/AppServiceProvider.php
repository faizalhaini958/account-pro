<?php

namespace App\Providers;

use App\Models\AuditLog;
use App\Models\ChartOfAccount;
use App\Models\EInvoiceDocument;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\PurchaseInvoice;
use App\Models\Quotation;
use App\Models\UserSubscription;
use App\Observers\EInvoiceDocumentObserver;
use App\Observers\SubscriptionObserver;
use App\Policies\AuditLogPolicy;
use App\Policies\ChartOfAccountPolicy;
use App\Policies\InvoicePolicy;
use App\Policies\JournalEntryPolicy;
use App\Policies\PurchaseInvoicePolicy;
use App\Policies\QuotationPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * The model to policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected array $policies = [
        Invoice::class => InvoicePolicy::class,
        PurchaseInvoice::class => PurchaseInvoicePolicy::class,
        JournalEntry::class => JournalEntryPolicy::class,
        Quotation::class => QuotationPolicy::class,
        ChartOfAccount::class => ChartOfAccountPolicy::class,
        AuditLog::class => AuditLogPolicy::class,
        \App\Models\Tenant::class => \App\Policies\TenantPolicy::class,
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Only a mock exists today; submission stays behind config('features.einvoice_submission').
        $this->app->bind(\App\Contracts\MyInvoisGateway::class, \App\Services\MockMyInvoisGateway::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // P3-03: `Route::resource(...)->permissions('sales')` guards every resource action with the
        // matching permission (view / create / edit / delete). `$overrides` maps a resource method to
        // another permission, or to null when the controller makes that decision itself.
        \Illuminate\Routing\PendingResourceRegistration::macro('permissions', function (string $module, array $overrides = []) {
            $actions = [
                'index' => 'view', 'show' => 'view',
                'create' => 'create', 'store' => 'create',
                'edit' => 'edit', 'update' => 'edit',
                'destroy' => 'delete',
            ];

            foreach ($actions as $method => $action) {
                $permission = array_key_exists($method, $overrides) ? $overrides[$method] : "{$module}.{$action}";

                if ($permission !== null) {
                    $this->middlewareFor($method, "permission:{$permission}");
                }
            }

            return $this;
        });

        // `tenant_exists:table,column` — like `exists`, but the row must belong to the current
        // tenant. Fails closed when there is no tenant context.
        \Illuminate\Support\Facades\Validator::extend('tenant_exists', function ($attribute, $value, $parameters) {
            $tenantId = \App\Services\TenantContext::getTenantId();
            if ($tenantId === null || $value === null || $value === '') {
                return $tenantId !== null;
            }

            return \Illuminate\Support\Facades\DB::table($parameters[0])
                ->where($parameters[1] ?? 'id', $value)
                ->where('tenant_id', $tenantId)
                ->exists();
        }, 'The selected :attribute is invalid.');

        // `tenant_member` — the value is a user id that belongs to the current tenant.
        \Illuminate\Support\Facades\Validator::extend('tenant_member', function ($attribute, $value) {
            $tenantId = \App\Services\TenantContext::getTenantId();

            return $tenantId !== null && \Illuminate\Support\Facades\DB::table('tenant_user')
                ->where('tenant_id', $tenantId)
                ->where('user_id', $value)
                ->exists();
        }, 'The selected :attribute is invalid.');

        // P3-14: queued jobs run as the company they were dispatched from.
        \App\Support\QueueTenantContext::register();

        // Load SMTP settings from database
        $this->configureMail();

        // Register observers
        UserSubscription::observe(SubscriptionObserver::class);
        EInvoiceDocument::observe(EInvoiceDocumentObserver::class);
        // P3-09: payment emails come from TransactionObserver (#[ObservedBy] on Transaction).

        // Register policies
        foreach ($this->policies as $model => $policy) {
            Gate::policy($model, $policy);
        }

        // User management inside a company (P3-04).
        Gate::define('tenant-users.assign-role', [\App\Policies\TenantUserPolicy::class, 'assignRole']);
        Gate::define('tenant-users.manage', [\App\Policies\TenantUserPolicy::class, 'manage']);

        Gate::before(function ($user, $ability) {
            return $user->isSuperAdmin() ? true : null;
        });

        // Dynamic permission check for all other capabilities
        Gate::after(function ($user, $ability) {
            return $user->hasPermission($ability);
        });

        Vite::prefetch(concurrency: 3);
    }

    /**
     * Configure mail settings from database
     */
    protected function configureMail(): void
    {
        try {
            // Check if database connection is available
            if (! \Illuminate\Support\Facades\Schema::hasTable('system_settings')) {
                return;
            }

            $settings = \App\Models\SystemSetting::getGroup('smtp');

            if (! empty($settings)) {
                config([
                    'mail.default' => $settings['mail_driver'] ?? config('mail.default'),
                    'mail.mailers.smtp.host' => $settings['mail_host'] ?? config('mail.mailers.smtp.host'),
                    'mail.mailers.smtp.port' => $settings['mail_port'] ?? config('mail.mailers.smtp.port'),
                    'mail.mailers.smtp.username' => $settings['mail_username'] ?? config('mail.mailers.smtp.username'),
                    'mail.mailers.smtp.password' => $settings['mail_password'] ?? config('mail.mailers.smtp.password'),
                    'mail.mailers.smtp.encryption' => $settings['mail_encryption'] ?? config('mail.mailers.smtp.encryption'),
                    'mail.from.address' => $settings['mail_from_address'] ?? config('mail.from.address'),
                    'mail.from.name' => $settings['mail_from_name'] ?? config('mail.from.name'),
                ]);
            }
        } catch (\Exception $e) {
            // Silently fail if database is not available (e.g., during migration)
            // This prevents errors during initial setup
        }
    }
}
