#!/bin/sh
# Start the already provisioned local POS without seeding or resetting the database.
set -eu
cd "$(dirname "$0")/.."
for tool in docker pnpm curl; do
  command -v "$tool" >/dev/null || { echo "Missing $tool on PATH." >&2; exit 1; }
done
if ! docker info >/dev/null 2>&1; then
  echo "Start Docker Desktop first, then run this script again." >&2
  exit 1
fi
docker compose -f infra/compose.yaml up --no-build --wait -d api login platform
sh infra/scripts/backup-local.sh
set --
for app in pos console; do
  case "$app" in
    pos) port=3101; title='Ace POS' ;;
    console) port=3100; title='Ace POS · Console' ;;
  esac
  url="http://127.0.0.1:$port"
  if html=$(curl --noproxy '*' -s --max-time 3 "$url/"); then
    case "$html" in
      *"<title>$title</title>"*) echo "$title is running at $url"; continue ;;
      *) echo "Another app is using $url. It has been left running." >&2; exit 1 ;;
    esac
  fi
  if [ ! -e "frontend/$app/.env.local" ]; then
    cp "frontend/$app/.env.example" "frontend/$app/.env.local"
  fi
  if [ ! -s "frontend/$app/.next/BUILD_ID" ]; then
    pnpm --filter "@pos/$app" build
  fi
  set -- "$@" --filter "@pos/$app"
done
if [ "$#" -gt 0 ]; then
  echo "Keep this terminal open. Press Ctrl+C to stop the frontends started here."
  exec pnpm "$@" --parallel start
fi
