#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."

if (($# != 1)) || [[ ! "$1" =~ ^sha256:[a-f0-9]{64}$ ]]; then
  echo "Usage: bash infra/acceptance/unleash-sdk.sh LOCAL_API_IMAGE_ID" >&2
  exit 2
fi

api_image="$1"
pg_image=postgres:17-alpine
unleash_image=unleashorg/unleash-server:8.3.1@sha256:025cd8b003a70cceb88427ca393c377ca6503a210d95fdee54d21610d51f7ed0
docker image inspect --format '{{.Id}}' "$pg_image" "$unleash_image" "$api_image"

umask 077
cache="$(mktemp -d /tmp/eventhub-unleash-sdk-XXXXXXXX)"
project="${cache##*/}"
project="${project,,}"
label="eventhub.acceptance.fixture=$project"
volume="$project-db"
db=""
unleash=""
cleanup() {
  local result=$?
  trap - EXIT
  if [[ -n "$unleash" ]]; then docker stop "$unleash" >/dev/null || result=1; fi
  if [[ -n "$db" ]]; then docker stop "$db" >/dev/null || result=1; fi
  printf 'Unleash SDK fixture: %s; DB volume retained; private cache: %s; exit %s\n' "$project" "$cache" "$result"
  exit "$result"
}
trap cleanup EXIT

if [[ -n "$(docker volume ls -q --filter "name=^${volume}$")" ]]; then
  echo "Refusing an existing fixture volume." >&2
  exit 2
fi
docker volume create --label "$label" "$volume" >/dev/null

export POSTGRES_PASSWORD="$(openssl rand -hex 32)"
export DATABASE_URL="postgresql://unleash:${POSTGRES_PASSWORD}@127.0.0.1:5432/unleash"
export INIT_ADMIN_API_TOKENS="*:*.$(openssl rand -hex 32)"
export UNLEASH_API_TOKEN="default:development.$(openssl rand -hex 32)"
export INIT_BACKEND_API_TOKENS="$UNLEASH_API_TOKEN"
export UNLEASH_TEST_ADMIN_TOKEN="$INIT_ADMIN_API_TOKENS"

db="$(docker run --rm -d --pull never --name "$project-db" --label "$label" --network none \
  --env POSTGRES_USER=unleash --env POSTGRES_DB=unleash --env POSTGRES_PASSWORD \
  --mount "type=volume,source=$volume,target=/var/lib/postgresql/data" "$pg_image")"
[[ "$(docker inspect --format '{{.HostConfig.NetworkMode}}' "$db")" == none ]]

wait_ready() {
  for ((attempt=0; attempt<40; attempt++)); do
    if "$@" >/dev/null 2>&1; then return; fi
    sleep 1
  done
  echo "The isolated service did not become ready." >&2
  return 1
}

wait_ready docker exec "$db" pg_isready -h 127.0.0.1 -U unleash -d unleash
unleash="$(docker run --rm -d --pull never --name "$project-unleash" --label "$label" --network "container:$db" \
  --env DATABASE_URL --env DATABASE_SSL=false --env INIT_ADMIN_API_TOKENS \
  --env INIT_BACKEND_API_TOKENS "$unleash_image")"
[[ "$(docker inspect --format '{{.HostConfig.NetworkMode}}' "$unleash")" == "container:$db" ]]
wait_ready docker exec "$unleash" wget -q --spider http://127.0.0.1:4242/health

php_probe=(docker run --rm --pull never --label "$label" --network "container:$db"
  --user "$(id -u):$(id -g)" --entrypoint php)
probe() {
  local mode="$1"
  shift
  "${php_probe[@]}" "$@" --env UNLEASH_API_URL=http://127.0.0.1:4242/api \
    --env UNLEASH_API_TOKEN --env UNLEASH_CACHE_DIR=/flag-cache \
    --mount "type=bind,source=$PWD/apps/api/tests/Support/unleash-flags.php,target=/app/tests/Support/unleash-flags.php,readonly" \
    --mount "type=bind,source=$cache,target=/flag-cache" \
    "$api_image" /app/tests/Support/unleash-flags.php "$mode"
}

probe configure --env UNLEASH_TEST_ADMIN_TOKEN
probe online
[[ -d "$cache/warm" && ! -e "$cache/cold" ]]
docker stop "$unleash" >/dev/null
unleash=""
"${php_probe[@]}" "$api_image" -r 'exit(false === @fsockopen("127.0.0.1", 4242, $errno, $errstr, 1) ? 0 : 1);'
# Age past the fresh TTL so the next process needs the persistent stale cache.
sleep 16
probe offline
