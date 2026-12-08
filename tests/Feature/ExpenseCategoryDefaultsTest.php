<?php

namespace Tests\Feature;

use App\Models\ChartOfAccount;
use App\Models\ExpenseCategory;
use App\Models\Tenant;
use App\Services\ExpenseCategoryDefaults;
use App\Services\TenantContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ExpenseCategoryDefaultsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');

        Schema::create('chart_of_accounts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('code');
            $table->string('name');
            $table->string('type');
            $table->string('subtype')->nullable();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('account_id');
            $table->string('code')->nullable();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function test_empty_categories_are_created_from_active_expense_accounts_once_per_tenant(): void
    {
        $defaults = app(ExpenseCategoryDefaults::class);
        TenantContext::setTenant((new Tenant())->forceFill(['id' => 1]));

        $header = ChartOfAccount::create(['tenant_id' => 1, 'code' => '6000', 'name' => 'EXPENSES', 'type' => 'expense']);
        $account = ChartOfAccount::create(['tenant_id' => 1, 'code' => '6230', 'name' => 'Office Supplies', 'type' => 'expense', 'subtype' => 'operating', 'parent_id' => $header->id]);
        ChartOfAccount::create(['tenant_id' => 1, 'code' => '6210', 'name' => 'Utilities', 'type' => 'expense', 'subtype' => 'operating', 'is_active' => false]);
        ChartOfAccount::create(['tenant_id' => 1, 'code' => '4100', 'name' => 'Sales', 'type' => 'income', 'subtype' => 'sales']);

        $defaults->ensureForCurrentTenant();
        $category = ExpenseCategory::sole();
        $this->assertSame($account->id, $category->account_id);
        $this->assertSame('Office Supplies', $category->name);

        $category->update(['name' => 'Stationery', 'is_active' => false]);
        $defaults->ensureForCurrentTenant();
        $this->assertSame(1, ExpenseCategory::count());
        $this->assertSame('Stationery', $category->fresh()->name);
        $this->assertFalse($category->fresh()->is_active);

        TenantContext::setTenant((new Tenant())->forceFill(['id' => 2]));
        $this->assertSame(0, ExpenseCategory::count());
        ChartOfAccount::create(['tenant_id' => 2, 'code' => '6230', 'name' => 'Other Tenant Supplies', 'type' => 'expense', 'subtype' => 'operating']);
        $defaults->ensureForCurrentTenant();
        $this->assertSame('Other Tenant Supplies', ExpenseCategory::sole()->name);
    }
}
