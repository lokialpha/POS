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
            ALTER TABLE products ADD UNIQUE (branch_id,id);
            CREATE TABLE purchase_returns (
                id uuid PRIMARY KEY DEFAULT uuidv7(), tenant_id uuid NOT NULL, branch_id uuid NOT NULL,
                request_id uuid NOT NULL, actor_id uuid NOT NULL REFERENCES users(id), actor text NOT NULL,
                purchase_id uuid NOT NULL, product_id uuid NOT NULL, qty integer NOT NULL CHECK (qty > 0),
                currency text NOT NULL CHECK (currency IN ('THB','USD','MMK')),
                value bigint NOT NULL CHECK (value > 0), credit bigint NOT NULL CHECK (credit BETWEEN 0 AND value),
                refund bigint NOT NULL CHECK (refund = value-credit), note text NOT NULL,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                UNIQUE (branch_id,request_id),
                FOREIGN KEY (tenant_id,branch_id) REFERENCES branches(tenant_id,id),
                FOREIGN KEY (branch_id,purchase_id) REFERENCES purchases(branch_id,id),
                FOREIGN KEY (branch_id,product_id) REFERENCES products(branch_id,id)
            );
            CREATE INDEX returns_by_purchase ON purchase_returns(purchase_id,product_id);

            CREATE TABLE stock_transfers (
                id uuid PRIMARY KEY DEFAULT uuidv7(), tenant_id uuid NOT NULL, branch_id uuid NOT NULL,
                destination uuid NOT NULL CHECK (destination <> branch_id), request_id uuid NOT NULL,
                actor_id uuid NOT NULL REFERENCES users(id), actor text NOT NULL,
                product_id uuid NOT NULL, target_id uuid NOT NULL, barcode text NOT NULL, name text NOT NULL,
                qty integer NOT NULL CHECK (qty BETWEEN 1 AND 1000000), note text NOT NULL,
                currency text NOT NULL CHECK (currency IN ('THB','USD','MMK')),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                UNIQUE(branch_id,request_id),
                FOREIGN KEY (tenant_id,branch_id) REFERENCES branches(tenant_id,id),
                FOREIGN KEY (tenant_id,destination) REFERENCES branches(tenant_id,id),
                FOREIGN KEY (branch_id,product_id) REFERENCES products(branch_id,id),
                FOREIGN KEY (destination,target_id) REFERENCES products(branch_id,id)
            );
            CREATE INDEX transfers_in ON stock_transfers(destination, id DESC);

            CREATE TABLE cashier_shifts (
                id uuid PRIMARY KEY DEFAULT uuidv7(), tenant_id uuid NOT NULL, branch_id uuid NOT NULL,
                actor_id uuid NOT NULL REFERENCES users(id), actor text NOT NULL, request_id uuid NOT NULL,
                currency text NOT NULL CHECK (currency IN ('THB','USD','MMK')), opening bigint NOT NULL CHECK(opening >= 0),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                UNIQUE (branch_id,request_id), UNIQUE (branch_id,actor_id,currency,id),
                FOREIGN KEY (tenant_id,branch_id) REFERENCES branches(tenant_id,id)
            );
            CREATE INDEX shifts_by_cashier ON cashier_shifts(branch_id,actor_id,id DESC);
            CREATE TABLE shift_closes (
                shift_id uuid PRIMARY KEY, tenant_id uuid NOT NULL, branch_id uuid NOT NULL,
                actor_id uuid NOT NULL, currency text NOT NULL, request_id uuid NOT NULL,
                counted bigint NOT NULL CHECK(counted>=0), adjustment bigint NOT NULL, expected bigint NOT NULL,
                note text NOT NULL, created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                UNIQUE (branch_id,request_id),
                FOREIGN KEY (tenant_id,branch_id) REFERENCES branches(tenant_id,id),
                FOREIGN KEY (branch_id,actor_id,currency,shift_id) REFERENCES cashier_shifts(branch_id,actor_id,currency,id)
            );
            ALTER TABLE sales ADD COLUMN shift_id uuid,
                ADD FOREIGN KEY (branch_id,cashier_id,currency,shift_id) REFERENCES cashier_shifts(branch_id,actor_id,currency,id);
            CREATE INDEX sales_by_shift ON sales(shift_id) WHERE shift_id IS NOT NULL;
        SQL);

        $scope = "tenant_id=app.current_uuid('app.tenant_id') AND branch_id=app.current_uuid('app.branch_id')";
        $own = "actor_id=app.current_uuid('app.user_id')";
        $management = "app.business_role() IN ('owner','manager')";
        foreach (['purchase_returns','stock_transfers','cashier_shifts','shift_closes'] as $table) {
            DB::statement("REVOKE ALL ON $table FROM PUBLIC,app_login,app_tenant,app_superadmin");
            DB::statement("ALTER TABLE $table ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE $table FORCE ROW LEVEL SECURITY");
            DB::statement("GRANT SELECT, INSERT ON $table TO app_tenant");
            $viewer = "$scope AND $management";
            $writer = $viewer;
            if ($table === 'stock_transfers') {
                $viewer = "tenant_id=app.current_uuid('app.tenant_id') AND app.current_uuid('app.branch_id') IN (branch_id,destination) AND app.business_role()='owner'";
                $writer = "$scope AND app.business_role()='owner'";
            } elseif ($table !== 'purchase_returns') {
                $writer = "$scope AND app.business_role() IN ('cashier','staff')";
                $viewer = "($viewer) OR ($writer AND $own)";
            }
            DB::statement("CREATE POLICY read_records ON $table FOR SELECT TO app_tenant USING ($viewer)");
            DB::statement("CREATE POLICY append_records ON $table FOR INSERT TO app_tenant WITH CHECK ($writer AND $own)");
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Use a forward migration to preserve stock and cashier records.');
    }
};
