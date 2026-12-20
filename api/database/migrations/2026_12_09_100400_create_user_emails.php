<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * user_emails has no password. app_login cannot read it.
     * Down drops the table and does not grant broader access anywhere else.
     */
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE TABLE user_emails (
                user_id uuid PRIMARY KEY REFERENCES users (id) ON DELETE RESTRICT,
                email text NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE UNIQUE INDEX user_emails_email_unique ON user_emails (lower(email));

            INSERT INTO user_emails (user_id, email)
            SELECT user_id, lower(btrim(email))
            FROM user_credentials
            ON CONFLICT (user_id) DO UPDATE
                SET email = EXCLUDED.email,
                    updated_at = now();

            REVOKE ALL ON TABLE user_emails FROM PUBLIC, app_login, app_tenant, app_superadmin;
            GRANT SELECT ON TABLE user_emails TO app_tenant, app_superadmin;

            ALTER TABLE user_emails ENABLE ROW LEVEL SECURITY;
            ALTER TABLE user_emails FORCE ROW LEVEL SECURITY;

            CREATE POLICY user_emails_asserted_email ON user_emails
                FOR SELECT
                TO app_tenant, app_superadmin
                USING (
                    lower(email) = lower(nullif(btrim(current_setting('app.asserted_email', true)), ''))
                );
        SQL);
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('DROP TABLE IF EXISTS user_emails');
    }
};
