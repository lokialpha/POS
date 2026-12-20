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
            ALTER TABLE users ADD COLUMN credential_version integer NOT NULL DEFAULT 0;
            ALTER TABLE users ADD COLUMN change_required boolean NOT NULL DEFAULT false;
            CREATE POLICY owner_staff_view ON users FOR SELECT TO app_tenant USING (
                app.business_role()='owner' AND EXISTS (
                    SELECT 1 FROM memberships m WHERE m.user_id=users.id
                    AND m.tenant_id=app.current_uuid('app.tenant_id')
                    AND m.branch_id=app.current_uuid('app.branch_id') AND m.status='disabled'));
            CREATE TABLE receipt_profiles (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                tenant_id uuid NOT NULL, branch_id uuid NOT NULL,
                actor_id uuid NOT NULL REFERENCES users(id),
                name text NOT NULL, phone text, address text, footer text, logo text,
                currency text NOT NULL CHECK(currency IN ('MMK','THB','USD')),
                FOREIGN KEY (tenant_id,branch_id) REFERENCES branches(tenant_id,id),
                UNIQUE (branch_id,id)
            );
            ALTER TABLE sales ADD COLUMN profile_id uuid;
            ALTER TABLE sales ADD COLUMN currency text NOT NULL DEFAULT 'MMK' CHECK(currency IN ('MMK','THB','USD'));
            ALTER TABLE sales ADD CONSTRAINT sale_profile FOREIGN KEY(branch_id,profile_id) REFERENCES receipt_profiles(branch_id,id);
            REVOKE ALL ON receipt_profiles FROM PUBLIC, app_tenant, app_login, app_superadmin;
            GRANT SELECT ON receipt_profiles TO app_tenant,app_superadmin;
            GRANT INSERT ON receipt_profiles TO app_tenant;
            ALTER TABLE receipt_profiles ENABLE ROW LEVEL SECURITY;
            ALTER TABLE receipt_profiles FORCE ROW LEVEL SECURITY;
            CREATE POLICY profile_view ON receipt_profiles FOR SELECT TO app_tenant USING (
                tenant_id=app.current_uuid('app.tenant_id') AND branch_id=app.current_uuid('app.branch_id'));
            CREATE POLICY profile_owner ON receipt_profiles FOR INSERT TO app_tenant WITH CHECK (
                tenant_id=app.current_uuid('app.tenant_id') AND branch_id=app.current_uuid('app.branch_id')
                AND actor_id=app.current_uuid('app.user_id') AND app.business_role()='owner');
            CREATE POLICY profile_admin ON receipt_profiles FOR SELECT TO app_superadmin USING (
                app.platform_admin_active(app.current_uuid('app.user_id')));

            CREATE FUNCTION app.add_employee(b uuid, job text, display_name text, address text, digest text)
            RETURNS boolean LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog AS $$
            DECLARE
                shop uuid := app.current_uuid('app.tenant_id');
                employee uuid;
                job_id uuid;
            BEGIN
                IF app.business_role() IS DISTINCT FROM 'owner' OR app.current_uuid('app.branch_id') IS NOT NULL
                    OR job IS NULL OR job NOT IN ('manager','warehouse','cashier')
                    OR NOT EXISTS(SELECT 1 FROM public.branches x JOIN public.tenants t ON t.id=x.tenant_id
                        WHERE x.id=b AND t.id=shop AND x.status='active' AND t.status='active') THEN
                    RETURN false;
                END IF;
                INSERT INTO public.roles(tenant_id,key,name) VALUES(shop,job,initcap(job))
                    ON CONFLICT (tenant_id,key) WHERE tenant_id IS NOT NULL DO NOTHING;
                SELECT id INTO job_id FROM public.roles WHERE tenant_id=shop AND key=job;
                INSERT INTO public.users(name,status,change_required) VALUES(display_name,'active',true) RETURNING id INTO employee;
                INSERT INTO public.user_emails(user_id,email) VALUES(employee,address);
                INSERT INTO public.user_credentials(user_id,email,password) VALUES(employee,address,digest);
                INSERT INTO public.memberships(user_id,tenant_id,branch_id,role_id,status)
                    VALUES(employee,shop,b,job_id,'active');
                RETURN true;
            EXCEPTION WHEN unique_violation THEN RETURN false;
            END $$;
            REVOKE ALL ON FUNCTION app.add_employee(uuid,text,text,text,text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION app.add_employee(uuid,text,text,text,text) TO app_tenant;

            CREATE FUNCTION app.set_password(target_membership uuid, digest text, expected_version integer)
            RETURNS boolean LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog AS $$
            DECLARE
                actor uuid := app.current_uuid('app.user_id');
                recipient uuid := actor;
            BEGIN
                IF actor IS NULL OR NOT EXISTS(SELECT 1 FROM public.users WHERE id=actor AND status='active'
                    AND credential_version=expected_version FOR UPDATE) THEN RETURN false; END IF;
                IF target_membership IS NOT NULL THEN
                    IF app.business_role() IS DISTINCT FROM 'owner' OR app.current_uuid('app.branch_id') IS NOT NULL
                        THEN RETURN false; END IF;
                    SELECT m.user_id INTO recipient FROM public.memberships m
                        JOIN public.roles r ON r.id=m.role_id
                        JOIN public.tenants t ON t.id=m.tenant_id
                        WHERE m.id=target_membership AND m.tenant_id=app.current_uuid('app.tenant_id')
                        AND t.status='active' AND m.user_id<>actor AND m.branch_id IS NOT NULL
                        AND r.key IN ('manager','warehouse','cashier','staff')
                        AND NOT EXISTS(SELECT 1 FROM public.platform_admins p WHERE p.user_id=m.user_id)
                        AND NOT EXISTS(SELECT 1 FROM public.memberships x WHERE x.user_id=m.user_id AND x.id<>m.id);
                    IF recipient IS NULL THEN RETURN false; END IF;
                END IF;
                UPDATE public.user_credentials SET password=digest,updated_at=now() WHERE user_id=recipient;
                IF NOT FOUND THEN RETURN false; END IF;
                UPDATE public.users SET credential_version=credential_version+1,
                    change_required=target_membership IS NOT NULL,updated_at=now() WHERE id=recipient;
                RETURN true;
            END $$;
            REVOKE ALL ON FUNCTION app.set_password(uuid,text,integer) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION app.set_password(uuid,text,integer) TO app_tenant,app_superadmin;
        SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Use a forward migration to preserve historical receipts and password versions.');
    }
};
