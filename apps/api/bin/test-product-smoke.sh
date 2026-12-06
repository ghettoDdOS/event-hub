#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../../.."
test_root="$(mktemp -d /tmp/eventhub-api-product-XXXXXXXX)"
project="$(basename "$test_root" | tr '[:upper:]' '[:lower:]')"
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
export API_HTTP_PORT=0 MAILPIT_UI_PORT=0 SMTP_PORT=0 TOXIPROXY_API_PORT=0
dc=(docker compose --env-file "$env_file" -p "$project" -f compose.product.yaml -f compose.product.prod.yaml)
dd=(docker compose --env-file .env.example -p "$deps" -f compose.yaml -f compose.override.yaml)
cleanup() {
  result=$?
  trap - EXIT
  if [[ "$result" == 0 && "${KEEP_PRODUCT_SMOKE:-0}" == 1 ]]; then
    printf 'Retained isolated projects: %s %s\n' "$project" "$deps"
  else
    "${dc[@]}" down --remove-orphans || true
    "${dd[@]}" down --remove-orphans || true
    printf 'Stopped isolated projects; volumes retained: %s %s\n' "$project" "$deps"
  fi
  rm -rf "$test_root"
  exit "$result"
}
trap cleanup EXIT
"${dd[@]}" up -d --wait mailpit toxiproxy
"${dc[@]}" build api
"${dc[@]}" up -d --wait postgres rabbitmq
"${dc[@]}" run --rm -T --no-deps api php bin/console doctrine:migrations:migrate --no-interaction
"${dc[@]}" run --rm -T --no-deps relay php bin/console app:background:setup --no-interaction
"${dc[@]}" up -d --no-build api worker api-http relay booking-expiry-scheduler booking-expiry booking-reschedules participant-csv-cleanup payments notifications
address="$("${dc[@]}" port api-http 8080)"
origin="http://$address"
curl --fail --silent --show-error --retry 20 --retry-connrefused --retry-delay 1 "$origin/health/ready" |
  jq -e '. == {"status":"ready"}'
status="$(curl --silent --show-error -D "$test_root/live.headers" -o "$test_root/live.body" -w '%{http_code}' "$origin/health/live")"
[[ "$status" == 204 && ! -s "$test_root/live.body" ]]
! rg -qi '^set-cookie:' "$test_root/live.headers"
! rg -qi '^x-acceptance-upstream:' "$test_root/live.headers"
rg -qi '^x-request-id: [A-Za-z0-9._-]+' "$test_root/live.headers"
curl --fail --silent --show-error -D "$test_root/csrf.headers" \
  -H 'Origin: https://eventhub.example.test' "$origin/api/csrf" |
  jq -e '.token | type == "string" and length > 0'
rg -qi '^cache-control:.*no-store' "$test_root/csrf.headers"
rg -qi '^set-cookie: eventhub_session=.*domain=eventhub.example.test.*secure.*httponly.*samesite=lax' "$test_root/csrf.headers"
rg -qi '^access-control-allow-origin: https://eventhub.example.test' "$test_root/csrf.headers"
rg -qi '^access-control-allow-credentials: true' "$test_root/csrf.headers"
status="$(curl --silent --show-error -o "$test_root/problem.json" -w '%{http_code}' "$origin/_test/session")"
[[ "$status" == 404 ]]
jq -e '.status == 404 and .code == "not_found" and (.requestId | length > 0)' "$test_root/problem.json"
"${dc[@]}" ps --format json |
  jq -se '
    map(select(.Service != "postgres" and .Service != "rabbitmq")) |
    (map(.Service) | sort) == ["api", "api-http", "booking-expiry", "booking-expiry-scheduler", "booking-reschedules",
      "notifications", "participant-csv-cleanup", "payments", "relay", "worker"] and
    all(.State == "running")
  '
for service in relay booking-expiry-scheduler booking-expiry booking-reschedules participant-csv-cleanup payments notifications; do
  [[ "$(docker inspect --format '{{.RestartCount}}' "$("${dc[@]}" ps -q "$service")")" == 0 ]]
done
"${dc[@]}" exec -T api php bin/console app:operations:status --no-interaction |
  jq -e '.background.unpublished == 0 and .booking.expiryLagSeconds == 0 and .finance.unresolvedPayments == 0'
"${dc[@]}" exec -T api php bin/console app:operations:logs-cleanup --no-interaction |
  jq -e '.removed == 0'
if [[ "${KEEP_PRODUCT_SMOKE:-0}" != 1 ]]; then
  "${dc[@]}" down
  [[ "$(docker volume ls --filter "label=com.docker.compose.project=$project" --format '{{.Name}}' | wc -l)" == 5 ]]
fi
printf 'Production HTTP smoke passed: %s\n' "$origin"
