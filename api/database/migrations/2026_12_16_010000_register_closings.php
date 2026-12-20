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
            CREATE TABLE register_closings (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                request_id uuid NOT NULL,
                tenant_id uuid NOT NULL,
                branch_id uuid NOT NULL,
                day date NOT NULL,
                currency text NOT NULL CHECK (currency IN ('MMK','THB','USD')),
                actor_id uuid NOT NULL REFERENCES users(id),
                actor text NOT NULL,
                opening bigint NOT NULL CHECK (opening >= 0),
                adjustment bigint NOT NULL,
                counted bigint NOT NULL CHECK (counted >= 0),
                expected bigint NOT NULL,
                note text NOT NULL,
                movements jsonb NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                FOREIGN KEY (tenant_id,branch_id) REFERENCES branches(tenant_id,id),
                UNIQUE (branch_id, request_id)
            );
            CREATE INDEX closings_by_day ON register_closings (branch_id, day, currency, id DESC);
            REVOKE ALL ON register_closings FROM PUBLIC, app_tenant, app_login, app_superadmin;
            GRANT SELECT, INSERT ON register_closings TO app_tenant;
            ALTER TABLE register_closings ENABLE ROW LEVEL SECURITY;
            ALTER TABLE register_closings FORCE ROW LEVEL SECURITY;
            CREATE POLICY close_read ON register_closings FOR SELECT TO app_tenant USING (
                tenant_id=app.current_uuid('app.tenant_id') AND branch_id=app.current_uuid('app.branch_id')
                AND app.business_role() IN ('owner','manager'));
            CREATE POLICY close_append ON register_closings FOR INSERT TO app_tenant WITH CHECK (
                tenant_id=app.current_uuid('app.tenant_id') AND branch_id=app.current_uuid('app.branch_id')
                AND app.business_role() IN ('owner','manager') AND actor_id=app.current_uuid('app.user_id'));
        SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Apply a forward migration to preserve closing records.');
    }
};
