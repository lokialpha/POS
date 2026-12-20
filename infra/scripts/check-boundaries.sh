#!/bin/sh
# Confirm secret mounts and database roles. Does not print secret contents.
set -eu
cd "$(dirname "$0")/.."

expect_secrets() {
  service="$1"
  expected="$2"
  actual="$(docker compose exec -T "$service" ls /run/secrets | tr '\n' ' ' | sed 's/[[:space:]]*$//')"
  if [ "$actual" != "$expected" ]; then
    printf 'secret mount mismatch for %s\n' "$service" >&2
    printf 'expected: %s\n' "$expected" >&2
    printf 'actual: %s\n' "$actual" >&2
    exit 1
  fi
  printf 'secrets %s ok\n' "$service"
}

current_user() {
  service="$1"
  expected="$2"
  actual="$(docker compose exec -T "$service" php -r '
    require "vendor/autoload.php";
    $app = require "bootstrap/app.php";
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    echo Illuminate\Support\Facades\DB::selectOne("select current_user as role")->role;
  ')"
  if [ "$actual" != "$expected" ]; then
    printf 'role mismatch for %s\n' "$service" >&2
    printf 'expected %s got %s\n' "$expected" "$actual" >&2
    exit 1
  fi
  printf 'role %s %s\n' "$service" "$actual"
}

expect_secrets api "app_tenant_password login_request_tenant_private login_response_public redis_tenant_password tenant_app_key"
expect_secrets login "app_login_password login_request_platform_public login_request_tenant_public login_response_private redis_login_password"
expect_secrets platform "app_superadmin_password login_request_platform_private login_response_public platform_app_key redis_platform_password"
current_user api app_tenant
current_user login app_login
current_user platform app_superadmin

if docker compose exec -T api php -r '
  require "vendor/autoload.php";
  $app = require "bootstrap/app.php";
  $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
  try {
    Illuminate\Support\Facades\DB::connection("pgsql_platform")->select("select 1");
    fwrite(STDERR, "platform connection was allowed\n");
    exit(1);
  } catch (Throwable $e) {
    exit(0);
  }
'; then
  printf 'tenant api platform connection blocked\n'
else
  exit 1
fi
