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
            ALTER TABLE sale_costs ADD COLUMN line_costs jsonb;
            ALTER TABLE purchase_returns ADD COLUMN variance bigint;
            CREATE TABLE inventory_values (
                product_id uuid PRIMARY KEY, branch_id uuid NOT NULL, tenant_id uuid NOT NULL,
                currency text NOT NULL CHECK(currency IN ('MMK','THB','USD')),
                amount bigint NOT NULL CHECK(amount >= 0),
                FOREIGN KEY(tenant_id,branch_id) REFERENCES branches(tenant_id,id),
                FOREIGN KEY(branch_id,product_id) REFERENCES products(branch_id,id)
            );
            CREATE TABLE opening_costs (
                id uuid PRIMARY KEY DEFAULT uuidv7(), actor_id uuid NOT NULL REFERENCES users(id),
                tenant_id uuid NOT NULL, branch_id uuid NOT NULL, product_id uuid NOT NULL,
                currency text NOT NULL CHECK(currency IN ('MMK','THB','USD')),
                qty integer NOT NULL CHECK(qty>0), unit_cost bigint NOT NULL CHECK(unit_cost>0),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                FOREIGN KEY(tenant_id,branch_id) REFERENCES branches(tenant_id,id),
                FOREIGN KEY(branch_id,product_id) REFERENCES products(branch_id,id)
            );
            REVOKE ALL ON inventory_values,opening_costs FROM app_tenant,app_superadmin,app_login,PUBLIC;
            GRANT SELECT,INSERT ON inventory_values,opening_costs TO app_tenant;
            ALTER TABLE inventory_values ENABLE ROW LEVEL SECURITY;
            ALTER TABLE inventory_values FORCE ROW LEVEL SECURITY;
            ALTER TABLE opening_costs ENABLE ROW LEVEL SECURITY;
            ALTER TABLE opening_costs FORCE ROW LEVEL SECURITY;
            CREATE POLICY value_access ON inventory_values TO app_tenant USING (
                tenant_id=app.current_uuid('app.tenant_id') AND branch_id=app.current_uuid('app.branch_id')
                AND app.business_role() IN ('owner','manager'));
            CREATE POLICY opening_access ON opening_costs TO app_tenant USING (
                tenant_id=app.current_uuid('app.tenant_id') AND branch_id=app.current_uuid('app.branch_id')
                AND app.business_role() IN ('owner','manager')) WITH CHECK (
                tenant_id=app.current_uuid('app.tenant_id') AND branch_id=app.current_uuid('app.branch_id')
                AND app.business_role() IN ('owner','manager') AND actor_id=app.current_uuid('app.user_id'));

            -- A missing row means unknown cost. Never turn unpriced opening stock into free stock.
            -- Carry totals in minor units, rounding only the value released by each movement.
            CREATE FUNCTION app.track_stock_value() RETURNS trigger LANGUAGE plpgsql
            SECURITY DEFINER SET search_path=pg_catalog AS $$
            DECLARE
                delta text := nullif(current_setting('app.movement_value',true),'');
                unit text := nullif(current_setting('app.movement_currency',true),'');
                prior bigint;
            BEGIN
                IF NEW.stock=OLD.stock OR app.current_uuid('app.checkout_id') IS NOT NULL THEN RETURN NEW; END IF;
                IF NEW.stock=0 OR delta='unknown' THEN
                    DELETE FROM public.inventory_values WHERE product_id=NEW.id;
                ELSIF delta IS NULL THEN
                    -- An ordinary count keeps the current unit cost.
                    UPDATE public.inventory_values SET amount=round(amount::numeric*NEW.stock/nullif(OLD.stock,0))
                        WHERE product_id=NEW.id;
                ELSE
                    SELECT amount INTO prior FROM public.inventory_values
                        WHERE product_id=NEW.id AND currency=unit FOR UPDATE;
                    IF OLD.stock=0 OR prior IS NOT NULL THEN
                        INSERT INTO public.inventory_values (product_id,branch_id,tenant_id,currency,amount)
                        VALUES(NEW.id,NEW.branch_id,NEW.tenant_id,unit,coalesce(prior,0)+delta::bigint)
                        ON CONFLICT(product_id) DO UPDATE SET amount=excluded.amount,currency=excluded.currency;
                    END IF;
                END IF;
                RETURN NEW;
            END $$;
            REVOKE ALL ON FUNCTION app.track_stock_value() FROM PUBLIC;
            CREATE TRIGGER track_stock_value AFTER UPDATE OF stock ON products
                FOR EACH ROW EXECUTE FUNCTION app.track_stock_value();

            CREATE FUNCTION app.invalidate_currency_values() RETURNS trigger LANGUAGE plpgsql
            SECURITY DEFINER SET search_path=pg_catalog AS $$
            BEGIN
                DELETE FROM public.inventory_values WHERE branch_id=NEW.branch_id AND currency<>NEW.currency;
                RETURN NEW;
            END $$;
            REVOKE ALL ON FUNCTION app.invalidate_currency_values() FROM PUBLIC;
            CREATE TRIGGER reset_values AFTER INSERT ON receipt_profiles
                FOR EACH ROW EXECUTE FUNCTION app.invalidate_currency_values();

            -- At this point checkout has decremented products.stock inside the same transaction.
            -- Keep financial data in sale_costs, never in customer-visible receipt lines.
            CREATE OR REPLACE FUNCTION app.sale_cost_snapshot() RETURNS trigger LANGUAGE plpgsql
            SECURITY DEFINER SET search_path=pg_catalog AS $$
            DECLARE
                item jsonb;
                pid uuid;
                qty integer;
                remaining integer;
                released bigint;
                line_values jsonb := '{}'::jsonb;
                total_cost bigint := 0;
            BEGIN
                FOR item IN SELECT * FROM jsonb_array_elements(NEW.lines) LOOP
                    pid := (item->>'id')::uuid;
                    qty := (item->>'qty')::integer;
                    SELECT p.stock,round(v.amount::numeric*qty/(p.stock+qty))::bigint INTO remaining,released
                        FROM public.products p JOIN public.inventory_values v ON v.product_id=p.id
                        WHERE p.id=pid AND p.branch_id=NEW.branch_id AND v.currency=NEW.currency FOR UPDATE OF v;
                    IF released IS NOT NULL THEN
                        IF remaining=0 THEN
                            DELETE FROM public.inventory_values WHERE product_id=pid;
                        ELSE
                            UPDATE public.inventory_values SET amount=amount-released WHERE product_id=pid;
                        END IF;
                    END IF;
                    line_values := line_values || jsonb_build_object(pid::text,released);
                    total_cost := total_cost + released;
                END LOOP;
                INSERT INTO public.sale_costs(sale_id,tenant_id,branch_id,cost,line_costs)
                    VALUES(NEW.id,NEW.tenant_id,NEW.branch_id,total_cost,line_values);
                RETURN NEW;
            END $$;
        SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Use a forward migration to preserve sale costs.');
    }
};
