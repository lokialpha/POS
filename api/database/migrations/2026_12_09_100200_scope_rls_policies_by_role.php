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
            DROP POLICY IF EXISTS tenants_select ON tenants;
            CREATE POLICY tenants_select ON tenants
                FOR SELECT
                TO app_tenant
                USING (id = app.current_uuid('app.tenant_id'));

            DROP POLICY IF EXISTS branches_select ON branches;
            CREATE POLICY branches_select ON branches
                FOR SELECT
                TO app_tenant
                USING (
                    tenant_id = app.current_uuid('app.tenant_id')
                    AND (
                        app.current_uuid('app.branch_id') IS NULL
                        OR id = app.current_uuid('app.branch_id')
                    )
                );

            DROP POLICY IF EXISTS memberships_select ON memberships;
            CREATE POLICY memberships_select ON memberships
                FOR SELECT
                TO app_tenant
                USING (
                    user_id = app.current_uuid('app.user_id')
                    OR (
                        tenant_id = app.current_uuid('app.tenant_id')
                        AND (
                            app.current_uuid('app.branch_id') IS NULL
                            OR (
                                branch_id IS NOT NULL
                                AND branch_id = app.current_uuid('app.branch_id')
                            )
                        )
                    )
                );

            DROP POLICY IF EXISTS users_select ON users;
            CREATE POLICY users_select ON users
                FOR SELECT
                TO app_tenant
                USING (
                    id = app.current_uuid('app.user_id')
                    OR EXISTS (
                        SELECT 1 FROM memberships AS visible_memberships
                        WHERE visible_memberships.user_id = users.id
                          AND visible_memberships.tenant_id = app.current_uuid('app.tenant_id')
                          AND visible_memberships.status = 'active'
                    )
                );

            DROP POLICY IF EXISTS roles_select ON roles;
            CREATE POLICY roles_select ON roles
                FOR SELECT
                TO app_tenant
                USING (
                    tenant_id IS NULL
                    OR tenant_id = app.current_uuid('app.tenant_id')
                );

            DROP POLICY IF EXISTS role_permissions_select ON role_permissions;
            CREATE POLICY role_permissions_select ON role_permissions
                FOR SELECT
                TO app_tenant
                USING (
                    tenant_id IS NULL
                    OR tenant_id = app.current_uuid('app.tenant_id')
                );
        SQL);
    }

    public function down(): void
    {
        // Forward-only policy correction. The previous policies called a
        // function the tenant role cannot execute, so they are not restored.
    }
};
