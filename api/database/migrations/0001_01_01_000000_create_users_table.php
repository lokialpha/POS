<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Identity tables are created by the PostgreSQL identity migration.
     * This stock bigint users migration must not run.
     */
    public function up(): void
    {
        //
    }

    public function down(): void
    {
        //
    }
};
