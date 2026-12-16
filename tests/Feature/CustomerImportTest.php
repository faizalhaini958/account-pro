<?php

namespace Tests\Feature;

use App\Http\Controllers\Master\CustomerImportController;
use App\Models\Customer;
use App\Models\Tenant;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class CustomerImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $tenant = Tenant::factory()->create();
        TenantContext::setTenant($tenant);
        $this->withoutMiddleware();
        $this->actingAs(\App\Models\User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $tenant->id]));
    }

    private function upload(string $rows): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('customers.csv', implode(',', CustomerImportController::headings())."\n".$rows);
    }

    public function test_import_rejects_invalid_file_without_creating_customers(): void
    {
        $file = $this->upload("Valid,C-1,,,,,,,,,0,30,1\nBroken,C-2,not-an-email,,,,,,,,0,30,1\n");
        $this->post(route('sales.customers.import'), ['file' => $file])->assertSessionHasErrors('file');
        $this->assertSame(0, Customer::count());
    }

    public function test_templates_download_and_manual_customer_fields_round_trip(): void
    {
        $this->get(route('sales.customers.import-template', 'csv'))->assertOk();
        $this->get(route('sales.customers.import-template', 'xlsx'))->assertOk();
        $this->post(route('sales.customers.store'), [
            'name' => 'Manual Customer', 'address' => 'Street 1',
            'postal_code' => '05000', 'tax_identification_number' => 'TIN456',
        ])->assertSessionHasNoErrors();
        $customer = Customer::firstOrFail();
        $this->assertSame('Street 1', $customer->address);
        $this->assertSame('05000', $customer->postal_code);
        $this->assertSame('TIN456', $customer->tax_identification_number);
    }

    public function test_excel_upload_creates_customer(): void
    {
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray([
            CustomerImportController::headings(),
            ['Excel Customer', 'X-1', null, null, null, null, null, null, 'Malaysia', null, 0, 30, 1],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'customer-import-');
        try {
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save($path);
            $file = new UploadedFile($path, 'customers.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $this->post(route('sales.customers.import'), ['file' => $file])->assertSessionHasNoErrors();
            $this->assertSame('Excel Customer', Customer::firstOrFail()->name);
        } finally {
            $spreadsheet->disconnectWorksheets();
            @unlink($path);
        }
    }

    public function test_import_maps_customer_fields_and_rejects_duplicate_code(): void
    {
        $file = $this->upload("Ali,C-1,ali@example.com,0123456789,Example Road,KL,Selangor,50000,Malaysia,TIN123,0,30,1\n");
        $this->post(route('sales.customers.import'), ['file' => $file])->assertSessionHasNoErrors();
        $customer = Customer::firstOrFail();
        $this->assertSame('Example Road', $customer->billing_address);
        $this->assertSame('50000', $customer->postcode);
        $this->assertSame('TIN123', $customer->tin);
        $this->assertSame('Example Road', $customer->toArray()['address']);
        $this->post(route('sales.customers.import'), ['file' => $this->upload("Other,C-1,,,,,,,,,0,30,1\n")])->assertSessionHasErrors('file');
        $this->assertSame(1, Customer::count());
    }
}
