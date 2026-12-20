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
            CREATE TABLE tenants (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                name text NOT NULL,
                slug text NOT NULL,
                status text NOT NULL CHECK (status IN ('active', 'suspended', 'archived')),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT tenants_slug_unique UNIQUE (slug)
            );

            CREATE TABLE branches (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                name text NOT NULL,
                code text NOT NULL,
                status text NOT NULL CHECK (status IN ('active', 'archived')),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT branches_tenant_id_unique UNIQUE (tenant_id, id),
                CONSTRAINT branches_tenant_code_unique UNIQUE (tenant_id, code)
            );

            CREATE TABLE users (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                name text NOT NULL,
                status text NOT NULL CHECK (status IN ('active', 'disabled')),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE TABLE user_credentials (
                user_id uuid PRIMARY KEY REFERENCES users (id) ON DELETE RESTRICT,
                email text NOT NULL,
                password text NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE UNIQUE INDEX user_credentials_email_unique ON user_credentials (lower(email));

            CREATE TABLE roles (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                tenant_id uuid NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                key text NOT NULL,
                name text NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT roles_id_tenant_unique UNIQUE (id, tenant_id)
            );

            CREATE UNIQUE INDEX roles_system_key_unique ON roles (key) WHERE tenant_id IS NULL;
            CREATE UNIQUE INDEX roles_tenant_key_unique ON roles (tenant_id, key) WHERE tenant_id IS NOT NULL;

            CREATE TABLE permissions (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                key text NOT NULL UNIQUE,
                description text NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE TABLE role_permissions (
                role_id uuid NOT NULL,
                permission_id uuid NOT NULL REFERENCES permissions (id) ON DELETE RESTRICT,
                tenant_id uuid NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                created_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (role_id, permission_id),
                CONSTRAINT role_permissions_role_id_fk
                    FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE RESTRICT,
                CONSTRAINT role_permissions_role_tenant_fk
                    FOREIGN KEY (role_id, tenant_id) REFERENCES roles (id, tenant_id) ON DELETE RESTRICT
            );

            CREATE TABLE memberships (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                tenant_id uuid NOT NULL REFERENCES tenants (id) ON DELETE RESTRICT,
                user_id uuid NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
                role_id uuid NOT NULL,
                branch_id uuid NULL,
                status text NOT NULL CHECK (status IN ('active', 'invited', 'disabled')),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT memberships_tenant_user_unique UNIQUE (tenant_id, user_id),
                CONSTRAINT memberships_branch_fk
                    FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id) ON DELETE RESTRICT,
                CONSTRAINT memberships_role_tenant_fk
                    FOREIGN KEY (role_id, tenant_id) REFERENCES roles (id, tenant_id) ON DELETE RESTRICT
            );

            CREATE INDEX memberships_user_id_idx ON memberships (user_id);
            CREATE INDEX memberships_tenant_id_idx ON memberships (tenant_id);
            CREATE INDEX branches_tenant_id_idx ON branches (tenant_id);

            CREATE TABLE platform_admins (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                user_id uuid NOT NULL UNIQUE REFERENCES users (id) ON DELETE RESTRICT,
                status text NOT NULL CHECK (status IN ('active', 'disabled')),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE TABLE platform_audit_events (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                actor_user_id uuid NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
                action text NOT NULL,
                subject_type text NOT NULL,
                subject_id uuid NULL,
                occurred_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE INDEX platform_audit_events_actor_idx ON platform_audit_events (actor_user_id);
        SQL);
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS platform_audit_events, platform_admins, memberships, role_permissions, permissions, roles, user_credentials, users, branches, tenants CASCADE;
        SQL);
    }
};
