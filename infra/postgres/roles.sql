-- Idempotent role bootstrap. Passwords come from session settings
-- pos.bootstrap.* supplied by the operator over stdin. This file has no secrets.
-- The PostgreSQL bootstrap superuser runs this script. HTTP services do not.

DO $body$
DECLARE
    tenant_pw text := current_setting('pos.bootstrap.tenant_password');
    login_pw text := current_setting('pos.bootstrap.login_password');
    platform_pw text := current_setting('pos.bootstrap.superadmin_password');
    migrator_pw text := current_setting('pos.bootstrap.migrator_password');
BEGIN
    IF tenant_pw = '' OR login_pw = '' OR platform_pw = '' OR migrator_pw = '' THEN
        RAISE EXCEPTION 'missing role password setting';
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_migrator') THEN
        EXECUTE format('CREATE ROLE app_migrator LOGIN BYPASSRLS PASSWORD %L', migrator_pw);
    ELSE
        EXECUTE format('ALTER ROLE app_migrator WITH LOGIN BYPASSRLS PASSWORD %L', migrator_pw);
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_tenant') THEN
        EXECUTE format('CREATE ROLE app_tenant LOGIN NOBYPASSRLS PASSWORD %L', tenant_pw);
    ELSE
        EXECUTE format('ALTER ROLE app_tenant WITH LOGIN NOBYPASSRLS PASSWORD %L', tenant_pw);
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_login') THEN
        EXECUTE format('CREATE ROLE app_login LOGIN NOBYPASSRLS PASSWORD %L', login_pw);
    ELSE
        EXECUTE format('ALTER ROLE app_login WITH LOGIN NOBYPASSRLS PASSWORD %L', login_pw);
    END IF;

    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_superadmin') THEN
        EXECUTE format('CREATE ROLE app_superadmin LOGIN NOBYPASSRLS PASSWORD %L', platform_pw);
    ELSE
        EXECUTE format('ALTER ROLE app_superadmin WITH LOGIN NOBYPASSRLS PASSWORD %L', platform_pw);
    END IF;
END
$body$;

DO $body$
BEGIN
    EXECUTE format(
        'GRANT CONNECT ON DATABASE %I TO app_migrator, app_tenant, app_login, app_superadmin',
        current_database()
    );
    EXECUTE format('GRANT CREATE ON DATABASE %I TO app_migrator', current_database());
END
$body$;

REVOKE CREATE ON SCHEMA public FROM PUBLIC;
GRANT USAGE, CREATE ON SCHEMA public TO app_migrator;
GRANT USAGE ON SCHEMA public TO app_tenant, app_login, app_superadmin;

ALTER DEFAULT PRIVILEGES FOR ROLE app_migrator IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO app_tenant;
-- Future migrator-owned tables grant DML to app_superadmin.
-- platform_admins is the exception and stays SELECT-only for that role.
-- Do not grant INSERT, UPDATE, or DELETE on platform_admins back to app_superadmin.
-- Appointment and revocation run as app_migrator through `php artisan platform:admin`.
ALTER DEFAULT PRIVILEGES FOR ROLE app_migrator IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO app_superadmin;
ALTER DEFAULT PRIVILEGES FOR ROLE app_migrator IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO app_tenant, app_superadmin;
ALTER DEFAULT PRIVILEGES FOR ROLE app_migrator IN SCHEMA public
    REVOKE ALL ON TABLES FROM PUBLIC;
ALTER DEFAULT PRIVILEGES FOR ROLE app_migrator IN SCHEMA public
    REVOKE ALL ON SEQUENCES FROM PUBLIC;
