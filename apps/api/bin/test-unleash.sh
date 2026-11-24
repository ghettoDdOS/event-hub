#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../../.."
export UNLEASH_TEST_CACHE UNLEASH_TEST_UID UNLEASH_TEST_GID UNLEASH_TEST_DB_PASSWORD UNLEASH_TEST_ADMIN_TOKEN UNLEASH_API_TOKEN
export FLAG_TEST_API_PASSWORD FLAG_TEST_GATEWAY_SECRET
UNLEASH_TEST_CACHE="$(mktemp -d /tmp/eventhub-unleash-XXXXXXXX)"
mkdir "$UNLEASH_TEST_CACHE/api-var"
UNLEASH_TEST_UID="$(id -u)"
UNLEASH_TEST_GID="$(id -g)"
UNLEASH_TEST_DB_PASSWORD="$(openssl rand -hex 32)"
UNLEASH_TEST_ADMIN_TOKEN="*:*.$(openssl rand -hex 32)"
UNLEASH_API_TOKEN="default:development.$(openssl rand -hex 32)"
FLAG_TEST_API_PASSWORD="$(openssl rand -hex 32)"
FLAG_TEST_GATEWAY_SECRET="$(openssl rand -hex 32)"
project="${UNLEASH_TEST_CACHE##*/}"
project="${project,,}"
dc=(docker compose -p "$project" -f apps/api/tests/Product/compose.unleash.yaml)
cleanup() {
  "${dc[@]}" down >/dev/null 2>&1 || true
  find "$UNLEASH_TEST_CACHE" -depth -delete
  printf 'Unleash test project stopped; data volumes retained: %s\n' "$project"
}
trap cleanup EXIT
"${dc[@]}" up --wait -d unleash
"${dc[@]}" run --rm --no-deps -T -e UNLEASH_TEST_ADMIN_TOKEN flags-probe php tests/Support/unleash-flags.php configure
"${dc[@]}" run --rm --no-deps -T flags-probe php tests/Support/unleash-flags.php online
"${dc[@]}" up --wait -d api-db rabbitmq payment-gateway
probe=("${dc[@]}" run --rm --no-deps -T api-probe)
"${probe[@]}" php bin/console doctrine:migrations:migrate --no-interaction
"${probe[@]}" php bin/console app:background:setup
"${probe[@]}" php tests/Support/unleash-booking.php accept off
"${dc[@]}" run --rm --no-deps -T -e UNLEASH_TEST_ADMIN_TOKEN flags-probe php tests/Support/unleash-flags.php disable
"${probe[@]}" php tests/Support/unleash-booking.php complete off
"${dc[@]}" run --rm --no-deps -T -e UNLEASH_TEST_ADMIN_TOKEN flags-probe php tests/Support/unleash-flags.php enable
"${probe[@]}" php tests/Support/unleash-booking.php accept outage
"${dc[@]}" stop unleash
# Go past the fresh window, so this exercises the SDK's persisted last valid response.
sleep 16
"${dc[@]}" run --rm --no-deps -T flags-probe php tests/Support/unleash-flags.php offline
"${probe[@]}" php tests/Support/unleash-booking.php complete outage
