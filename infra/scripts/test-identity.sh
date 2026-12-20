#!/bin/sh
# Requires the local roles and pos_test database. Fixtures replace data in pos_test.
set -eu
cd "$(dirname "$0")/.."
compose() {
  docker compose -f compose.yaml --profile test --profile migrate "$@"
}
compose run --rm --no-deps -T -e DB_DATABASE=pos_test migrate
compose up -d --no-build --wait login-test
trap 'compose stop login-test' EXIT
compose run --rm --no-deps -T test php vendor/bin/phpunit -c phpunit.pgsql.xml --exclude-group platform
compose run --rm --no-deps -T \
  -e TEST_ROUTES=platform -e DB_CONNECTION=pgsql_platform \
  -e APP_KEY_FILE=/run/secrets/platform_app_key \
  -e SANCTUM_STATEFUL_DOMAINS=127.0.0.1:3100,127.0.0.1:18081 \
  -e SESSION_COOKIE=pos_platform_session -e SESSION_PREFIX=pos:platform:session: \
  -e CACHE_PREFIX=pos:platform:cache: -e REDIS_USERNAME=platform \
  -e REDIS_PASSWORD_FILE=/run/secrets/redis_platform_password \
  -e LOGIN_AUDIENCE=platform -e LOGIN_REQUEST_PRIVATE_FILE=/run/secrets/login_request_platform_private \
  test php vendor/bin/phpunit -c phpunit.pgsql.xml --group platform
