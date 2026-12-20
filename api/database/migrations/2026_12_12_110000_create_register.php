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
            CREATE TABLE products (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                tenant_id uuid NOT NULL,
                branch_id uuid NOT NULL,
                name text NOT NULL,
                barcode text NOT NULL,
                category text NOT NULL,
                price bigint NOT NULL CHECK (price BETWEEN 1 AND 100000000),
                stock integer NOT NULL CHECK (stock BETWEEN 0 AND 1000000),
                revision integer NOT NULL DEFAULT 1,
                UNIQUE (branch_id, barcode),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches(tenant_id,id)
            );
            CREATE TABLE sales (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                tenant_id uuid NOT NULL,
                branch_id uuid NOT NULL,
                cashier_id uuid NOT NULL REFERENCES users(id),
                request_id uuid NOT NULL,
                fingerprint text NOT NULL,
                lines jsonb NOT NULL,
                total bigint NOT NULL CHECK (total > 0),
                cash bigint NOT NULL CHECK (cash >= total),
                created_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (branch_id, request_id),
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches(tenant_id,id)
            );
            CREATE INDEX sales_recent ON sales(branch_id, created_at DESC);
            REVOKE ALL ON products, sales FROM PUBLIC, app_tenant, app_superadmin, app_login;
            GRANT SELECT ON products, sales TO app_tenant, app_superadmin;
            GRANT INSERT, UPDATE ON products TO app_superadmin;
            GRANT UPDATE(stock, revision) ON products TO app_tenant;
            GRANT INSERT ON sales TO app_tenant;
            ALTER TABLE products ENABLE ROW LEVEL SECURITY;
            ALTER TABLE products FORCE ROW LEVEL SECURITY;
            ALTER TABLE sales ENABLE ROW LEVEL SECURITY;
            ALTER TABLE sales FORCE ROW LEVEL SECURITY;
            CREATE POLICY products_branch ON products FOR ALL TO app_tenant USING (
                tenant_id = app.current_uuid('app.tenant_id') AND branch_id = app.current_uuid('app.branch_id')
            );
            CREATE POLICY sales_branch ON sales FOR ALL TO app_tenant USING (
                tenant_id = app.current_uuid('app.tenant_id') AND branch_id = app.current_uuid('app.branch_id')
                AND cashier_id = app.current_uuid('app.user_id')
            );
            CREATE POLICY products_admin ON products FOR ALL TO app_superadmin USING (
                app.platform_admin_active(app.current_uuid('app.user_id'))
            );
            CREATE POLICY sales_admin ON sales FOR SELECT TO app_superadmin USING (
                app.platform_admin_active(app.current_uuid('app.user_id'))
            );
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TABLE sales, products');
        }
    }
};
