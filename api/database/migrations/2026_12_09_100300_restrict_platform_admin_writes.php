<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * app_superadmin keeps SELECT on platform_admins.
     * INSERT, UPDATE, and DELETE stay revoked. Restoring them would let the
     * platform process appoint administrators again, so down() does not grant
     * those privileges back. Dropping the nullable operator column is safe.
     */
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            REVOKE INSERT, UPDATE, DELETE ON TABLE platform_admins FROM app_superadmin;
            GRANT SELECT ON TABLE platform_admins TO app_superadmin;
            ALTER TABLE platform_audit_events ADD COLUMN operator text NULL;
        SQL);
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE platform_audit_events DROP COLUMN IF EXISTS operator;
        SQL);
    }
};
