<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER POLICY tenants_update ON tenants TO app_tenant;
            ALTER POLICY branches_tenant_write ON branches TO app_tenant;
            ALTER POLICY memberships_tenant_write ON memberships TO app_tenant;
            ALTER POLICY users_update_self ON users TO app_tenant;
            ALTER POLICY roles_tenant_write ON roles TO app_tenant;
            ALTER POLICY role_permissions_tenant_write ON role_permissions TO app_tenant;

            -- Global permissions are provisioned by the migrator, outside tenant RLS.
            REVOKE INSERT, UPDATE, DELETE ON permissions FROM app_superadmin;

            REVOKE UPDATE, DELETE, TRUNCATE ON platform_audit_events FROM app_superadmin;
            DROP POLICY IF EXISTS platform_audit_superadmin ON platform_audit_events;
            DROP POLICY IF EXISTS platform_audit_read ON platform_audit_events;
            DROP POLICY IF EXISTS platform_audit_append ON platform_audit_events;

            CREATE POLICY platform_audit_read ON platform_audit_events
                FOR SELECT TO app_superadmin
                USING (app.platform_admin_active(app.current_uuid('app.user_id')));

            CREATE POLICY platform_audit_append ON platform_audit_events
                FOR INSERT TO app_superadmin
                WITH CHECK (
                    app.platform_admin_active(app.current_uuid('app.user_id'))
                    AND actor_user_id = app.current_uuid('app.user_id')
                );
        SQL);
    }

    public function down(): void
    {
        // Forward-only. Rolling back application code must preserve the restricted grants.
    }
};
