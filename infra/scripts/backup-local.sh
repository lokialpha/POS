#!/bin/sh
# Local development database only. Retain every archive until manually reviewed.
set -eu
cd "$(dirname "$0")/.."
umask 077
dir="$HOME/Library/Application Support/Ace POS/Backups"
mkdir -p "$dir"
day=$(date +%Y-%m-%d)
file="$dir/pos-$day.dump"
if [ "${1:-}" = "--snapshot" ]; then
  file="$dir/pos-$day-$(date +%H%M%S).dump"
fi
if [ -s "$file" ]; then exit 0; fi
tmp=$(mktemp "$dir/.pending-XXXXXX")
trap 'unlink "$tmp" 2>/dev/null || true' EXIT
docker compose exec -T postgres sh -ec 'test "$POSTGRES_DB" = pos; exec pg_dump -Fc -U "$POSTGRES_USER" -d "$POSTGRES_DB"' > "$tmp"
docker compose exec -T postgres pg_restore --file=/dev/null < "$tmp"
mv "$tmp" "$file"
echo "Database archive verified: $file"
