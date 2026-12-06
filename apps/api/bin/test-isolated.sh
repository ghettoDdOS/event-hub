#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../../.."
if [[ -n "${EVENTHUB_TEST_SUBNET:-}${API_TEST_PRODUCT_SUBNET:-}${API_TEST_EDGE_SUBNET:-}" ]]; then
  : "${EVENTHUB_TEST_SUBNET:?Set all three isolated test subnets}"
  : "${API_TEST_PRODUCT_SUBNET:?Set all three isolated test subnets}"
  : "${API_TEST_EDGE_SUBNET:?Set all three isolated test subnets}"
fi
test_root="$(mktemp -d /tmp/eventhub-api-test-XXXXXXXX)"
project="eventhub-api-test-$(basename "$test_root" | tr '[:upper:]' '[:lower:]')"
deps="${project}-deps"
env_file="$test_root/product.env"
cp apps/api/.env.product.example "$env_file"
export DEPENDENCY_NETWORK="${deps}_default"
export API_IMAGE="${project}-php:local"
export APP_SECRET="$project" POSTGRES_PASSWORD="$project" RABBITMQ_PASSWORD="$project"
export DATABASE_URL="postgresql://eventhub:$project@postgres:5432/eventhub?serverVersion=17&charset=utf8&connect_timeout=3"
export TEST_DATABASE_URL="postgresql://eventhub:$project@postgres:5432/eventhub_test?serverVersion=17&charset=utf8&connect_timeout=3"
export MESSENGER_TRANSPORT_DSN="amqp://eventhub:$project@rabbitmq:5672/%2f/technical"
export MAILER_DSN=smtp://smtp:1025
export CMS_API_URL=https://cms.example.test WEB_ORIGIN=https://eventhub.example.test
export GATEWAY_API_URL=http://payment-gateway:8080 PARTNER_API_URL=http://partner-api:8080
export SESSION_COOKIE_DOMAIN=eventhub.example.test SESSION_LIFETIME=3600 SESSION_CLEANUP_BATCH_SIZE=1000
export API_HTTP_PORT=0 GATEWAY_PORT=0 PARTNER_PORT=0 MAILPIT_UI_PORT=0 SMTP_PORT=0 TOXIPROXY_API_PORT=0
export API_UID="$(id -u)" API_GID="$(id -g)"
dc=(docker compose --env-file "$env_file" -p "$project" -f compose.product.yaml -f compose.product.dev.yaml)
dd=(docker compose --env-file .env.example -p "$deps" -f compose.yaml -f compose.override.yaml)
if [[ -n "${EVENTHUB_TEST_SUBNET:-}" ]]; then
  dd+=(-f packages/test-support/compose.subnet.yaml)
  dc+=(-f packages/test-support/compose.api-subnet.yaml)
fi
cleanup() {
  result=$?
  trap - EXIT
  "${dc[@]}" down --volumes --remove-orphans || true
  "${dd[@]}" down --volumes --remove-orphans || true
  rm -rf "$test_root"
  exit "$result"
}
trap cleanup EXIT
"${dd[@]}" up -d --wait mailpit toxiproxy
"${dc[@]}" build api
"${dc[@]}" up -d --wait postgres rabbitmq
# Let this project's fault proxy reach its isolated broker.
docker network connect --alias rabbitmq "$DEPENDENCY_NETWORK" "$("${dc[@]}" ps -q rabbitmq)"
"${dc[@]}" exec -T postgres createdb -U eventhub eventhub_test
"${dc[@]}" run --rm -T --no-deps -e APP_ENV=test -e API_TEST_INFRASTRUCTURE=1 api sh -ec '
  composer install --no-interaction --prefer-dist --no-progress
  composer check-platform-reqs
  php -r '"'"'foreach (["amqp", "pdo_pgsql", "intl", "mbstring", "pcntl", "ctype", "dom", "xml", "xmlwriter"] as $extension) { if (!extension_loaded($extension)) { throw new RuntimeException("Missing extension: ".$extension); } }'"'"'
  # Exercise base-table rollback before applying migrations that extend them.
  php bin/console doctrine:migrations:migrate "DoctrineMigrations\Version20261123120000" --no-interaction
  php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261123120000" --down --no-interaction
  php bin/console doctrine:migrations:execute "DoctrineMigrations\Version20261117143000" --down --no-interaction
  php bin/console doctrine:migrations:migrate --no-interaction
  if [ "$#" -gt 0 ]; then
    composer cache:prod
    exec vendor/bin/pest "$@"
  fi
  composer test
  APP_ENV=dev php bin/console cache:warmup
  composer cache:prod
  composer analyse
  composer format:check
  composer tooling:negative
' sh "$@"
if (( $# > 0 )); then
  exit
fi
"${dc[@]}" run --rm -T --no-deps -e APP_ENV=test -e API_TEST_INFRASTRUCTURE=1 api \
  php tests/Support/background-broker-restart.php seed isolated
"${dc[@]}" restart rabbitmq
"${dc[@]}" up -d --wait --no-recreate rabbitmq
"${dc[@]}" run --rm -T --no-deps -e APP_ENV=test -e API_TEST_INFRASTRUCTURE=1 api \
  php tests/Support/background-broker-restart.php verify isolated
