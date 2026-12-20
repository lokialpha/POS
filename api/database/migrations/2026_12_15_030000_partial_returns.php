<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE account_entries
                ADD COLUMN return_lines jsonb,
                ADD COLUMN return_gross bigint CHECK (return_gross > 0),
                ADD COLUMN return_value bigint CHECK (return_value >= 0),
                ADD COLUMN return_cost bigint CHECK (return_cost >= 0),
                ADD CONSTRAINT return_fields CHECK (
                    (return_lines IS NULL AND return_gross IS NULL AND return_value IS NULL AND return_cost IS NULL)
                    OR (kind='refund' AND return_lines IS NOT NULL AND return_gross IS NOT NULL AND return_value IS NOT NULL)
                );
            DROP INDEX one_refund;
            CREATE UNIQUE INDEX one_legacy_refund ON account_entries(sale_id)
                WHERE kind='refund' AND return_lines IS NULL;
        SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Apply a forward migration to preserve return history.');
    }
};
