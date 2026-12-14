<?php

namespace Database\Seeders;

use App\Models\PaymentGateway;
use Illuminate\Database\Seeder;

class PaymentGatewaySeeder extends Seeder
{
    /**
     * Seed every gateway in PaymentGateway::catalog(). Existing rows are left
     * alone so re-running never wipes configured credentials.
     */
    public function run(): void
    {
        foreach (PaymentGateway::catalog() as $code => $defaults) {
            PaymentGateway::firstOrCreate(['code' => $code], $defaults);
        }
    }
}
