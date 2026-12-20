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
            CREATE SCHEMA IF NOT EXISTS app AUTHORIZATION app_migrator;

            CREATE OR REPLACE FUNCTION app.current_uuid(setting_name text)
            RETURNS uuid
            LANGUAGE sql
            STABLE
            SET search_path = pg_catalog, public
            AS $$
                SELECT CASE
                    WHEN current_setting(setting_name, true) IS NULL THEN NULL
                    WHEN btrim(current_setting(setting_name, true)) = '' THEN NULL
                    WHEN btrim(current_setting(setting_name, true)) ~* '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'
                        THEN btrim(current_setting(setting_name, true))::uuid
                    ELSE NULL
                END
            $$;

            REVOKE ALL ON FUNCTION app.current_uuid(text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION app.current_uuid(text) TO app_tenant, app_superadmin, app_login;

            CREATE OR REPLACE FUNCTION app.platform_admin_active(actor uuid)
            RETURNS boolean
            LANGUAGE sql
            STABLE
            SET search_path = pg_catalog, public
            AS $$
                SELECT EXISTS (
                    SELECT 1
                    FROM public.platform_admins
                    WHERE user_id = actor
                      AND status = 'active'
                );
            $$;

            REVOKE ALL ON FUNCTION app.platform_admin_active(uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION app.platform_admin_active(uuid) TO app_superadmin;

            REVOKE ALL ON TABLE tenants, branches, users, user_credentials, roles, permissions, role_permissions, memberships, platform_admins, platform_audit_events FROM PUBLIC;
            GRANT USAGE ON SCHEMA app TO app_tenant, app_login, app_superadmin;

            REVOKE ALL ON TABLE user_credentials FROM PUBLIC, app_tenant, app_superadmin, app_login;
            GRANT SELECT (user_id, email, password) ON TABLE user_credentials TO app_login;

            REVOKE ALL ON TABLE platform_admins FROM PUBLIC, app_tenant, app_login;
            GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE platform_admins TO app_superadmin;

            REVOKE ALL ON TABLE platform_audit_events FROM PUBLIC, app_tenant, app_login;
            GRANT SELECT, INSERT ON TABLE platform_audit_events TO app_superadmin;

            REVOKE INSERT, UPDATE, DELETE ON TABLE permissions FROM app_tenant;
            REVOKE INSERT, DELETE ON TABLE tenants FROM app_tenant;
            REVOKE UPDATE ON TABLE users FROM app_tenant;
            GRANT UPDATE (name) ON TABLE users TO app_tenant;

            GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE tenants, branches, users, memberships, roles, role_permissions, permissions TO app_superadmin;

            ALTER TABLE user_credentials ENABLE ROW LEVEL SECURITY;
            ALTER TABLE user_credentials FORCE ROW LEVEL SECURITY;
            CREATE POLICY user_credentials_one_email ON user_credentials
                FOR SELECT
                TO app_login
                USING (
                    lower(email) = lower(nullif(current_setting('app.login_email', true), ''))
                );

            ALTER TABLE tenants ENABLE ROW LEVEL SECURITY;
            ALTER TABLE tenants FORCE ROW LEVEL SECURITY;
            CREATE POLICY tenants_select ON tenants
                FOR SELECT
                TO app_tenant
                USING (id = app.current_uuid('app.tenant_id'));
            CREATE POLICY tenants_update ON tenants
                FOR UPDATE
                USING (id = app.current_uuid('app.tenant_id'))
                WITH CHECK (id = app.current_uuid('app.tenant_id'));
            CREATE POLICY tenants_platform_write ON tenants
                FOR ALL
                TO app_superadmin
                USING (app.platform_admin_active(app.current_uuid('app.user_id')))
                WITH CHECK (app.platform_admin_active(app.current_uuid('app.user_id')));

            ALTER TABLE branches ENABLE ROW LEVEL SECURITY;
            ALTER TABLE branches FORCE ROW LEVEL SECURITY;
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
            CREATE POLICY branches_tenant_write ON branches
                FOR ALL
                USING (
                    tenant_id = app.current_uuid('app.tenant_id')
                    AND app.current_uuid('app.branch_id') IS NULL
                )
                WITH CHECK (
                    tenant_id = app.current_uuid('app.tenant_id')
                    AND app.current_uuid('app.branch_id') IS NULL
                );
            CREATE POLICY branches_platform_write ON branches
                FOR ALL
                TO app_superadmin
                USING (app.platform_admin_active(app.current_uuid('app.user_id')))
                WITH CHECK (app.platform_admin_active(app.current_uuid('app.user_id')));

            ALTER TABLE memberships ENABLE ROW LEVEL SECURITY;
            ALTER TABLE memberships FORCE ROW LEVEL SECURITY;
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
            CREATE POLICY memberships_tenant_write ON memberships
                FOR ALL
                USING (
                    tenant_id = app.current_uuid('app.tenant_id')
                    AND app.current_uuid('app.branch_id') IS NULL
                )
                WITH CHECK (
                    tenant_id = app.current_uuid('app.tenant_id')
                    AND app.current_uuid('app.branch_id') IS NULL
                    AND (
                        branch_id IS NULL
                        OR branch_id IN (
                            SELECT id FROM branches
                            WHERE tenant_id = app.current_uuid('app.tenant_id')
                        )
                    )
                );
            CREATE POLICY memberships_platform_write ON memberships
                FOR ALL
                TO app_superadmin
                USING (app.platform_admin_active(app.current_uuid('app.user_id')))
                WITH CHECK (app.platform_admin_active(app.current_uuid('app.user_id')));

            ALTER TABLE users ENABLE ROW LEVEL SECURITY;
            ALTER TABLE users FORCE ROW LEVEL SECURITY;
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
            CREATE POLICY users_update_self ON users
                FOR UPDATE
                USING (id = app.current_uuid('app.user_id'))
                WITH CHECK (id = app.current_uuid('app.user_id'));
            CREATE POLICY users_platform ON users
                FOR ALL
                TO app_superadmin
                USING (app.platform_admin_active(app.current_uuid('app.user_id')))
                WITH CHECK (app.platform_admin_active(app.current_uuid('app.user_id')));

            ALTER TABLE roles ENABLE ROW LEVEL SECURITY;
            ALTER TABLE roles FORCE ROW LEVEL SECURITY;
            CREATE POLICY roles_select ON roles
                FOR SELECT
                TO app_tenant
                USING (
                    tenant_id IS NULL
                    OR tenant_id = app.current_uuid('app.tenant_id')
                );
            CREATE POLICY roles_tenant_write ON roles
                FOR ALL
                USING (
                    tenant_id = app.current_uuid('app.tenant_id')
                    AND app.current_uuid('app.branch_id') IS NULL
                )
                WITH CHECK (
                    tenant_id = app.current_uuid('app.tenant_id')
                    AND tenant_id IS NOT NULL
                    AND app.current_uuid('app.branch_id') IS NULL
                );
            CREATE POLICY roles_platform ON roles
                FOR ALL
                TO app_superadmin
                USING (app.platform_admin_active(app.current_uuid('app.user_id')))
                WITH CHECK (app.platform_admin_active(app.current_uuid('app.user_id')));

            ALTER TABLE role_permissions ENABLE ROW LEVEL SECURITY;
            ALTER TABLE role_permissions FORCE ROW LEVEL SECURITY;
            CREATE POLICY role_permissions_select ON role_permissions
                FOR SELECT
                TO app_tenant
                USING (
                    tenant_id IS NULL
                    OR tenant_id = app.current_uuid('app.tenant_id')
                );
            CREATE POLICY role_permissions_tenant_write ON role_permissions
                FOR ALL
                USING (
                    tenant_id = app.current_uuid('app.tenant_id')
                    AND app.current_uuid('app.branch_id') IS NULL
                )
                WITH CHECK (
                    tenant_id = app.current_uuid('app.tenant_id')
                    AND tenant_id IS NOT NULL
                    AND app.current_uuid('app.branch_id') IS NULL
                );
            CREATE POLICY role_permissions_platform ON role_permissions
                FOR ALL
                TO app_superadmin
                USING (app.platform_admin_active(app.current_uuid('app.user_id')))
                WITH CHECK (app.platform_admin_active(app.current_uuid('app.user_id')));

            ALTER TABLE platform_audit_events ENABLE ROW LEVEL SECURITY;
            ALTER TABLE platform_audit_events FORCE ROW LEVEL SECURITY;
            CREATE POLICY platform_audit_superadmin ON platform_audit_events
                FOR ALL
                TO app_superadmin
                USING (app.platform_admin_active(app.current_uuid('app.user_id')))
                WITH CHECK (
                    app.platform_admin_active(app.current_uuid('app.user_id'))
                    AND actor_user_id = app.current_uuid('app.user_id')
                );
        SQL);
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            DROP POLICY IF EXISTS platform_audit_superadmin ON platform_audit_events;
            DROP POLICY IF EXISTS role_permissions_platform ON role_permissions;
            DROP POLICY IF EXISTS role_permissions_tenant_write ON role_permissions;
            DROP POLICY IF EXISTS role_permissions_select ON role_permissions;
            DROP POLICY IF EXISTS roles_platform ON roles;
            DROP POLICY IF EXISTS roles_tenant_write ON roles;
            DROP POLICY IF EXISTS roles_select ON roles;
            DROP POLICY IF EXISTS users_platform ON users;
            DROP POLICY IF EXISTS users_update_self ON users;
            DROP POLICY IF EXISTS users_select ON users;
            DROP POLICY IF EXISTS memberships_platform_write ON memberships;
            DROP POLICY IF EXISTS memberships_tenant_write ON memberships;
            DROP POLICY IF EXISTS memberships_select ON memberships;
            DROP POLICY IF EXISTS branches_platform_write ON branches;
            DROP POLICY IF EXISTS branches_tenant_write ON branches;
            DROP POLICY IF EXISTS branches_select ON branches;
            DROP POLICY IF EXISTS tenants_platform_write ON tenants;
            DROP POLICY IF EXISTS tenants_update ON tenants;
            DROP POLICY IF EXISTS tenants_select ON tenants;
            DROP POLICY IF EXISTS user_credentials_one_email ON user_credentials;
            ALTER TABLE IF EXISTS platform_audit_events DISABLE ROW LEVEL SECURITY;
            ALTER TABLE IF EXISTS role_permissions DISABLE ROW LEVEL SECURITY;
            ALTER TABLE IF EXISTS roles DISABLE ROW LEVEL SECURITY;
            ALTER TABLE IF EXISTS users DISABLE ROW LEVEL SECURITY;
            ALTER TABLE IF EXISTS memberships DISABLE ROW LEVEL SECURITY;
            ALTER TABLE IF EXISTS branches DISABLE ROW LEVEL SECURITY;
            ALTER TABLE IF EXISTS tenants DISABLE ROW LEVEL SECURITY;
            ALTER TABLE IF EXISTS user_credentials DISABLE ROW LEVEL SECURITY;
            DROP FUNCTION IF EXISTS app.platform_admin_active(uuid);
            DROP FUNCTION IF EXISTS app.current_uuid(text);
        SQL);
    }
};
