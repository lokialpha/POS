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
            CREATE TABLE suppliers (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                tenant_id uuid NOT NULL, branch_id uuid NOT NULL,
                name text NOT NULL, phone text, address text,
                active boolean NOT NULL DEFAULT true, revision integer NOT NULL DEFAULT 1,
                FOREIGN KEY (tenant_id,branch_id) REFERENCES branches(tenant_id,id),
                UNIQUE(tenant_id,branch_id,id)
            );
            CREATE UNIQUE INDEX supplier_name ON suppliers(branch_id,lower(name));
            CREATE TABLE purchases (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                tenant_id uuid NOT NULL, branch_id uuid NOT NULL,
                supplier_id uuid NOT NULL, supplier_name text NOT NULL,
                invoice text NOT NULL, actor_id uuid NOT NULL REFERENCES users(id), actor text NOT NULL,
                currency text NOT NULL CHECK(currency IN ('MMK','THB','USD')),
                total bigint NOT NULL CHECK(total>0), lines jsonb NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                FOREIGN KEY (tenant_id,branch_id,supplier_id) REFERENCES suppliers(tenant_id,branch_id,id)
            );
            CREATE UNIQUE INDEX supplier_invoice ON purchases(supplier_id,lower(invoice));
            CREATE INDEX purchase_history ON purchases(branch_id,id DESC);
            REVOKE ALL ON suppliers,purchases FROM PUBLIC,app_superadmin,app_tenant,app_login;
            GRANT SELECT,INSERT ON suppliers,purchases TO app_tenant;
            GRANT UPDATE(name,phone,address,active,revision) ON suppliers TO app_tenant;
            ALTER TABLE suppliers ENABLE ROW LEVEL SECURITY;
            ALTER TABLE suppliers FORCE ROW LEVEL SECURITY;
            ALTER TABLE purchases ENABLE ROW LEVEL SECURITY;
            ALTER TABLE purchases FORCE ROW LEVEL SECURITY;
            CREATE POLICY supplier_access ON suppliers FOR ALL TO app_tenant USING (
                tenant_id=app.current_uuid('app.tenant_id') AND branch_id=app.current_uuid('app.branch_id')
                AND app.business_role() IN ('owner','manager'));
            CREATE POLICY purchase_access ON purchases FOR ALL TO app_tenant USING (
                tenant_id=app.current_uuid('app.tenant_id') AND branch_id=app.current_uuid('app.branch_id')
                AND app.business_role() IN ('owner','manager'))
                WITH CHECK (tenant_id=app.current_uuid('app.tenant_id') AND branch_id=app.current_uuid('app.branch_id')
                AND app.business_role() IN ('owner','manager') AND actor_id=app.current_uuid('app.user_id'));
        SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve received stock and purchase history. Apply a forward migration.');
    }
};
