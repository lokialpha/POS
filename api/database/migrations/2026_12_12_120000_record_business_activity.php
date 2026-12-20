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
            CREATE FUNCTION app.business_role() RETURNS text
            LANGUAGE sql STABLE SECURITY INVOKER SET search_path = pg_catalog AS $$
                SELECT r.key FROM public.memberships m JOIN public.roles r ON r.id = m.role_id
                WHERE m.user_id = app.current_uuid('app.user_id') AND m.status = 'active'
                  AND m.tenant_id = app.current_uuid('app.tenant_id')
                  AND (m.branch_id IS NULL OR m.branch_id = app.current_uuid('app.branch_id'))
            $$;
            REVOKE ALL ON FUNCTION app.business_role() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION app.business_role() TO app_tenant;

            CREATE POLICY business_reports ON sales FOR SELECT TO app_tenant USING (
                tenant_id = app.current_uuid('app.tenant_id') AND branch_id = app.current_uuid('app.branch_id')
                AND app.business_role() IN ('owner','manager')
            );
            DROP POLICY products_branch ON products;
            CREATE POLICY products_branch ON products FOR SELECT TO app_tenant USING (
                tenant_id = app.current_uuid('app.tenant_id') AND branch_id = app.current_uuid('app.branch_id')
            );
            CREATE POLICY products_create ON products FOR INSERT TO app_tenant WITH CHECK (
                tenant_id = app.current_uuid('app.tenant_id') AND branch_id = app.current_uuid('app.branch_id')
                AND app.business_role() IN ('owner','manager')
            );
            CREATE POLICY products_change ON products FOR UPDATE TO app_tenant USING (
                tenant_id = app.current_uuid('app.tenant_id') AND branch_id = app.current_uuid('app.branch_id')
                AND app.business_role() IN ('owner','manager','cashier','staff','warehouse')
            );
            GRANT INSERT, UPDATE(name,price,category,barcode) ON products TO app_tenant;
            CREATE TABLE stock_events (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                tenant_id uuid NOT NULL, branch_id uuid NOT NULL, product_id uuid NOT NULL REFERENCES products(id),
                product_name text NOT NULL, actor text NOT NULL, actor_id uuid,
                previous integer, remaining integer NOT NULL, reason text NOT NULL,
                checkout_id uuid, recorded_at timestamptz NOT NULL DEFAULT clock_timestamp()
            );
            CREATE INDEX stock_events_branch ON stock_events(branch_id, recorded_at DESC);
            REVOKE ALL ON stock_events FROM PUBLIC, app_tenant, app_login, app_superadmin;
            GRANT SELECT ON stock_events TO app_tenant, app_superadmin;
            ALTER TABLE stock_events ENABLE ROW LEVEL SECURITY;
            ALTER TABLE stock_events FORCE ROW LEVEL SECURITY;
            CREATE POLICY events_business ON stock_events FOR SELECT TO app_tenant USING (
                tenant_id = app.current_uuid('app.tenant_id') AND branch_id = app.current_uuid('app.branch_id')
                AND app.business_role() IN ('owner','manager','warehouse')
            );
            CREATE POLICY events_platform ON stock_events FOR SELECT TO app_superadmin USING (
                app.platform_admin_active(app.current_uuid('app.user_id'))
            );
            INSERT INTO stock_events (tenant_id,branch_id,product_id,product_name,actor,remaining,reason)
                SELECT tenant_id,branch_id,id,name,'System',stock,'Opening balance' FROM products;

            CREATE FUNCTION app.capture_stock() RETURNS trigger LANGUAGE plpgsql
            SECURITY DEFINER SET search_path = pg_catalog AS $$
            DECLARE
                actor_id uuid := app.current_uuid('app.user_id');
                checkout uuid := app.current_uuid('app.checkout_id');
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.stock = NEW.stock THEN RETURN NEW; END IF;
                INSERT INTO public.stock_events
                    (tenant_id,branch_id,product_id,product_name,actor,actor_id,previous,remaining,reason,checkout_id)
                VALUES (NEW.tenant_id,NEW.branch_id,NEW.id,NEW.name,
                    COALESCE((SELECT name FROM public.users WHERE id=actor_id),'System'),
                    actor_id,OLD.stock,NEW.stock,
                    CASE WHEN checkout IS NOT NULL THEN 'Sale' WHEN TG_OP='INSERT' THEN 'New product'
                    ELSE COALESCE(NULLIF(current_setting('app.stock_note',true),''),'Stock count') END,checkout);
                RETURN NEW;
            END $$;
            REVOKE ALL ON FUNCTION app.capture_stock() FROM PUBLIC;
            CREATE TRIGGER capture_stock AFTER INSERT OR UPDATE OF stock ON products
                FOR EACH ROW EXECUTE FUNCTION app.capture_stock();
            CREATE FUNCTION app.protect_catalog() RETURNS trigger LANGUAGE plpgsql
            SECURITY INVOKER SET search_path = pg_catalog AS $$
            BEGIN
                IF current_user <> 'app_tenant' THEN RETURN NEW; END IF;
                IF app.business_role() IN ('cashier','staff','warehouse') THEN
                    IF (NEW.name,NEW.price,NEW.category,NEW.barcode) IS DISTINCT FROM (OLD.name,OLD.price,OLD.category,OLD.barcode)
                       OR (app.business_role() <> 'warehouse' AND
                          (app.current_uuid('app.checkout_id') IS NULL OR NEW.stock >= OLD.stock)) THEN
                        RAISE EXCEPTION 'Catalog changes require management access';
                    END IF;
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER protect_catalog BEFORE UPDATE ON products FOR EACH ROW EXECUTE FUNCTION app.protect_catalog();
        SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve the inventory ledger. Apply a forward migration.');
    }
};
