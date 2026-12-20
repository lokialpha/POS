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
            CREATE TABLE customers (
                id uuid PRIMARY KEY DEFAULT uuidv7(), tenant_id uuid NOT NULL, branch_id uuid NOT NULL,
                name text NOT NULL, phone text NOT NULL, active boolean NOT NULL, revision integer NOT NULL DEFAULT 1,
                UNIQUE(branch_id,phone), UNIQUE(branch_id,id),
                FOREIGN KEY(tenant_id,branch_id) REFERENCES branches(tenant_id,id)
            );
            CREATE TABLE promotions (
                id uuid PRIMARY KEY DEFAULT uuidv7(), tenant_id uuid NOT NULL, branch_id uuid NOT NULL,
                code text NOT NULL, percent integer NOT NULL CHECK(percent BETWEEN 1 AND 99),
                active boolean NOT NULL DEFAULT true, UNIQUE(branch_id,code),
                FOREIGN KEY(tenant_id,branch_id) REFERENCES branches(tenant_id,id)
            );
            ALTER TABLE sales DROP CONSTRAINT sales_check;
            ALTER TABLE sales ADD COLUMN customer_id uuid, ADD COLUMN customer_name text,
                ADD COLUMN discount bigint NOT NULL DEFAULT 0 CHECK(discount>=0), ADD COLUMN promo text,
                ADD FOREIGN KEY(branch_id,customer_id) REFERENCES customers(branch_id,id),
                ADD CHECK(cash>=0 AND (cash>=total OR customer_id IS NOT NULL)), ADD UNIQUE(branch_id,id);
            ALTER TABLE purchases ADD COLUMN unpaid bigint NOT NULL DEFAULT 0 CHECK(unpaid BETWEEN 0 AND total),
                ADD UNIQUE(branch_id,id);
            CREATE TABLE account_entries (
                id uuid PRIMARY KEY DEFAULT uuidv7(), tenant_id uuid NOT NULL, branch_id uuid NOT NULL,
                actor_id uuid NOT NULL REFERENCES users(id), actor text NOT NULL, created_at timestamptz NOT NULL DEFAULT now(),
                kind text NOT NULL, currency text NOT NULL CHECK(currency IN ('MMK','THB','USD')),
                amount bigint NOT NULL CHECK(amount>=0), note text NOT NULL,
                sale_id uuid, purchase_id uuid,
                FOREIGN KEY(tenant_id,branch_id) REFERENCES branches(tenant_id,id),
                FOREIGN KEY(branch_id,sale_id) REFERENCES sales(branch_id,id),
                FOREIGN KEY(branch_id,purchase_id) REFERENCES purchases(branch_id,id),
                CHECK((kind IN ('refund','collection') AND sale_id IS NOT NULL AND purchase_id IS NULL)
                   OR (kind='payment' AND purchase_id IS NOT NULL AND sale_id IS NULL)
                   OR (kind='expense' AND sale_id IS NULL AND purchase_id IS NULL))
            );
            CREATE UNIQUE INDEX one_refund ON account_entries(sale_id) WHERE kind='refund';
            CREATE UNIQUE INDEX expense_ref ON account_entries(branch_id,lower(note)) WHERE kind='expense';
            CREATE INDEX entry_sale ON account_entries(sale_id);
            CREATE INDEX entry_purchase ON account_entries(purchase_id);
            CREATE INDEX entry_branch ON account_entries(branch_id,id DESC);
            CREATE TABLE sale_costs (
                sale_id uuid PRIMARY KEY, tenant_id uuid NOT NULL, branch_id uuid NOT NULL, cost bigint,
                FOREIGN KEY(branch_id,sale_id) REFERENCES sales(branch_id,id)
            );
            CREATE FUNCTION app.sale_cost_snapshot() RETURNS trigger LANGUAGE plpgsql
            SECURITY DEFINER SET search_path=pg_catalog AS $$
            BEGIN
                INSERT INTO public.sale_costs(sale_id,tenant_id,branch_id,cost)
                SELECT NEW.id,NEW.tenant_id,NEW.branch_id,
                    CASE WHEN count(latest.unit_cost)=count(*) THEN sum(latest.unit_cost*(item->>'qty')::integer) END
                FROM jsonb_array_elements(NEW.lines) item
                LEFT JOIN LATERAL (
                    SELECT (line->>'cost')::bigint AS unit_cost
                    FROM public.purchases p CROSS JOIN LATERAL jsonb_array_elements(p.lines) line
                    WHERE p.branch_id=NEW.branch_id AND p.currency=NEW.currency AND line->>'id'=item->>'id'
                    ORDER BY p.id DESC LIMIT 1
                ) latest ON true;
                RETURN NEW;
            END $$;
            REVOKE ALL ON FUNCTION app.sale_cost_snapshot() FROM PUBLIC;
            CREATE TRIGGER record_sale_cost AFTER INSERT ON sales FOR EACH ROW EXECUTE FUNCTION app.sale_cost_snapshot();
            REVOKE ALL ON customers,promotions,account_entries,sale_costs FROM PUBLIC,app_tenant,app_superadmin,app_login;
            GRANT SELECT ON customers,promotions,account_entries,sale_costs TO app_tenant;
            GRANT INSERT ON customers,promotions,account_entries TO app_tenant;
            GRANT UPDATE(name,phone,active,revision) ON customers TO app_tenant;
            GRANT UPDATE(active) ON promotions TO app_tenant;
            GRANT SELECT ON account_entries TO app_superadmin;
            CREATE POLICY admin_refunds ON account_entries FOR SELECT TO app_superadmin USING (
                kind='refund' AND app.platform_admin_active(app.current_uuid('app.user_id')));
        SQL);
        $scope = "tenant_id=app.current_uuid('app.tenant_id') AND branch_id=app.current_uuid('app.branch_id')";
        foreach (['customers','promotions','account_entries','sale_costs'] as $table) {
            DB::statement("ALTER TABLE $table ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE $table FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY branch_accounts ON $table FOR ALL TO app_tenant USING (
                $scope AND app.business_role() IN ('owner','manager'))");
        }
        foreach (['customers','promotions'] as $table) {
            DB::statement("CREATE POLICY checkout_options ON $table FOR SELECT TO app_tenant USING (
                $scope AND active AND app.business_role() IN ('cashier','staff'))");
        }
        DB::statement("CREATE POLICY own_refunds ON account_entries FOR SELECT TO app_tenant USING (
            $scope AND kind='refund' AND EXISTS(SELECT 1 FROM sales s WHERE s.id=sale_id
                AND s.cashier_id=app.current_uuid('app.user_id')))");
    }

    public function down(): void
    {
        throw new RuntimeException('Use a forward migration to preserve outstanding balances.');
    }
};
