<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P2-13: `journal_lines.account_id` cascaded on delete, so hard-deleting an account
 * silently destroyed its ledger lines. The database now refuses such a delete.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->replaceAccountForeignKey(fn ($foreign) => $foreign->restrictOnDelete());
    }

    public function down(): void
    {
        $this->replaceAccountForeignKey(fn ($foreign) => $foreign->cascadeOnDelete());
    }

    private function replaceAccountForeignKey(callable $onDelete): void
    {
        $existing = collect(Schema::getForeignKeys('journal_lines'))
            ->filter(fn (array $key) => $key['columns'] === ['account_id'])
            ->pluck('name')
            ->filter();

        Schema::table('journal_lines', function (Blueprint $table) use ($existing, $onDelete) {
            foreach ($existing as $name) {
                $table->dropForeign($name);
            }

            $onDelete(
                $table->foreign('account_id', 'journal_lines_account_id_foreign')
                    ->references('id')
                    ->on('chart_of_accounts')
            );
        });
    }
};
