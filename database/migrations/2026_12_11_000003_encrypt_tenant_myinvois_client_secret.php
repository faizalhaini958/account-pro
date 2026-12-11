<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P1-03: store the MyInvois client secret encrypted (Tenant casts it as 'encrypted').
 * Encrypted payloads are longer than 255 characters, so the column becomes TEXT first.
 * Idempotent: values that already decrypt are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->text('myinvois_client_secret')->nullable()->change();
        });

        DB::table('tenants')->whereNotNull('myinvois_client_secret')->where('myinvois_client_secret', '!=', '')
            ->orderBy('id')
            ->each(function ($tenant) {
                if ($this->isEncrypted($tenant->myinvois_client_secret)) {
                    return;
                }

                DB::table('tenants')->where('id', $tenant->id)->update([
                    'myinvois_client_secret' => Crypt::encryptString($tenant->myinvois_client_secret),
                ]);
            });
    }

    public function down(): void
    {
        DB::table('tenants')->whereNotNull('myinvois_client_secret')->where('myinvois_client_secret', '!=', '')
            ->orderBy('id')
            ->each(function ($tenant) {
                if (! $this->isEncrypted($tenant->myinvois_client_secret)) {
                    return;
                }

                DB::table('tenants')->where('id', $tenant->id)->update([
                    'myinvois_client_secret' => Crypt::decryptString($tenant->myinvois_client_secret),
                ]);
            });
        // The column stays TEXT: shrinking it could truncate data.
    }

    private function isEncrypted(string $value): bool
    {
        try {
            Crypt::decryptString($value);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }
};
