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
            ALTER TABLE sales DROP CONSTRAINT sales_check,
                ADD COLUMN payment_method text NOT NULL DEFAULT 'cash',
                ADD COLUMN payment_ref text,
                ADD COLUMN transferred bigint NOT NULL DEFAULT 0,
                ADD CONSTRAINT payment_terms CHECK (
                    (payment_method='cash' AND transferred=0 AND payment_ref IS NULL
                        AND cash>=0 AND (cash>=total OR customer_id IS NOT NULL))
                    OR (payment_method IN ('qr','bank') AND cash=0 AND transferred=total
                        AND payment_ref IS NOT NULL AND length(btrim(payment_ref)) BETWEEN 1 AND 80)
                );
            CREATE UNIQUE INDEX branch_transfer_ref ON sales(branch_id,lower(payment_ref)) WHERE payment_ref IS NOT NULL;
        SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve payment references. Apply a forward migration.');
    }
};
