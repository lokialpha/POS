#!/bin/sh
set -eu
REDISCLI_AUTH=$(tr -d '\n\r' < /run/secrets/redis_tenant_password)
export REDISCLI_AUTH
redis-cli --user tenant ping | grep -q PONG
