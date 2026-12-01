#!/usr/bin/env bash
set -euo pipefail
umask 077
cd "$(dirname "${BASH_SOURCE[0]}")/../../.."
test_root="$(mktemp -d "${TMPDIR:-/tmp}/eventhub-product-https-XXXXXXXX")"
project="$(basename "$test_root" | tr '[:upper:]' '[:lower:]')"
deps="${project}-deps"
export DEPENDENCY_NETWORK="${deps}_default"
export API_IMAGE="${project}-api:local" WEB_IMAGE="${project}-web:local"
export APP_SECRET="$project" POSTGRES_PASSWORD="$project" RABBITMQ_PASSWORD="$project"
export DATABASE_URL="postgresql://eventhub:$project@postgres:5432/eventhub?serverVersion=17&charset=utf8"
export MESSENGER_TRANSPORT_DSN="amqp://eventhub:$project@rabbitmq:5672/%2f/technical"
export API_UID="$(id -u)" API_GID="$(id -g)"
export TLS_CERT_FILE="$test_root/tls.crt" TLS_KEY_FILE="$test_root/tls.key"
# The private key is disposable and only ever mounted into this project's edge container.
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -keyout "$TLS_KEY_FILE" -out "$TLS_CERT_FILE" \
  -subj /CN=eventhub.example.test \
  -addext 'subjectAltName=DNS:eventhub.example.test,DNS:api.eventhub.example.test,DNS:cms.example.test,DNS:payments.example.test' 2>/dev/null
chmod 600 "$TLS_KEY_FILE"
export HTTPS_PORT="${ACCEPTANCE_HTTPS_PORT:-18443}"
export WEB_ORIGIN="https://eventhub.example.test:8443"
export NEXT_PUBLIC_API_URL="https://api.eventhub.example.test:8443"
export CMS_API_URL="https://cms.example.test:8443"
export ACCEPTANCE_BROWSER_ARTIFACTS="$test_root/browser"
mkdir "$ACCEPTANCE_BROWSER_ARTIFACTS"
mkdir "$ACCEPTANCE_BROWSER_ARTIFACTS/webhooks"
export ACCEPTANCE_ACCOUNT_PASSWORD="$(openssl rand -hex 24)"
export NOTIFICATION_PROOF_ACTIVE_KEY=https-acceptance
export NOTIFICATION_PROOF_KEYS="{\"https-acceptance\":\"$(openssl rand -base64 32)\"}"
export GATEWAY_SHOP_ID=https-acceptance GATEWAY_SECRET="$(openssl rand -hex 32)"
export GATEWAY_PUBLIC_URL=https://payments.example.test:8443
export PAYMENT_WEBHOOK_SECRET="$GATEWAY_SECRET"
export PAYMENT_NOTIFICATION_URL=http://webhook-inbox:8080/webhooks/gateway
export API_HTTP_PORT=0 GATEWAY_PORT=0 PARTNER_PORT=0 MAILPIT_UI_PORT=0 SMTP_PORT=0 TOXIPROXY_API_PORT=0
dc=(docker compose --env-file apps/api/.env.product.example --env-file apps/api/.env.product-full.example
  -p "$project" -f compose.product.yaml -f compose.product.dev.yaml
  -f compose.product.full.yaml -f compose.product.full.prod.yaml
  -f apps/api/tests/Product/compose.acceptance.yaml)
dd=(docker compose --env-file .env.example -p "$deps" -f compose.yaml -f compose.override.yaml)
cleanup() {
  result=$?
  trap - EXIT
  "${dc[@]}" down --remove-orphans || result=1
  "${dd[@]}" down --remove-orphans || result=1
  rm -rf "$test_root"
  printf 'Stopped HTTPS projects; volumes retained: %s %s\n' "$project" "$deps"
  exit "$result"
}
trap cleanup EXIT
printf 'Isolated HTTPS projects: %s %s\n' "$project" "$deps"
"${dd[@]}" up -d --wait mailpit toxiproxy
"${dc[@]}" build api web payment-gateway
"${dc[@]}" up -d --wait postgres rabbitmq
"${dc[@]}" run --rm -T --no-deps api composer install --no-interaction --prefer-dist
"${dc[@]}" run --rm -T --no-deps api php bin/console doctrine:migrations:migrate --no-interaction
"${dc[@]}" run --rm -T --no-deps -e ACCEPTANCE_ACCOUNT_PASSWORD api php tests/Support/seed-https-booking.php
"${dc[@]}" up -d --wait payment-gateway
"${dc[@]}" up -d api api-http ssr-observer web edge webhook-inbox gateway-edge
curl_api=(curl --noproxy '*' --cacert "$TLS_CERT_FILE"
  --connect-to "api.eventhub.example.test:8443:127.0.0.1:$HTTPS_PORT" --silent --show-error)
for attempt in {1..60}; do
  if "${curl_api[@]}" --fail "$NEXT_PUBLIC_API_URL/health/ready" >/dev/null; then break; fi
  sleep 1
done
"${curl_api[@]}" --fail "$NEXT_PUBLIC_API_URL/health/ready" | jq -e '.status == "ready"'
for attempt in {1..90}; do
  if curl --noproxy '*' --cacert "$TLS_CERT_FILE" --connect-to "eventhub.example.test:8443:127.0.0.1:$HTTPS_PORT" \
    --silent --fail "$WEB_ORIGIN/en/technical" >/dev/null; then break; fi
  sleep 1
done
"${dc[@]}" run --rm --no-deps -T browser tests/browser.mts
"${dc[@]}" run --rm --no-deps -T -e ACCEPTANCE_ACCOUNT_PASSWORD browser tests/browser-catalog.mts
"${dc[@]}" run --rm --no-deps -T -e ACCEPTANCE_ACCOUNT_PASSWORD browser tests/browser-identity.mts
"${dc[@]}" run --rm --no-deps -T -e ACCEPTANCE_ACCOUNT_PASSWORD browser tests/browser-booking.mts
"${dc[@]}" run --rm --no-deps -T -e ACCEPTANCE_ACCOUNT_PASSWORD browser tests/browser-registration.mts request
"${dc[@]}" run --rm -T --no-deps api sh -ec '
  php bin/console app:background:setup --no-interaction
  # Earlier booking probes plus both registrations exceed one ten-message batch.
  for batch in 1 2; do
    php bin/console app:background:relay-once --no-interaction
  done
  for attempt in 1 2 3 4 5 6 7 8 9 10; do
    php bin/console app:notifications:consume --once --no-interaction
  done
  php bin/console dbal:run-sql "SELECT kind, stage, count(*) AS deliveries FROM notification_delivery GROUP BY kind, stage ORDER BY kind, stage" --no-interaction
'
"${dc[@]}" run --rm --no-deps -T -e ACCEPTANCE_ACCOUNT_PASSWORD browser tests/browser-registration.mts confirm
"${dc[@]}" run --rm --no-deps -T browser tests/browser-payment.mts request
"${dc[@]}" run --rm -T --no-deps api sh -ec '
  for batch in 1 2; do
    php bin/console app:background:relay-once --no-interaction
  done
  for attempt in 1 2 3 4 5 6 7 8 9 10; do
    php bin/console app:payments:consume --once --no-interaction
  done
'
"${dc[@]}" run --rm --no-deps -T browser tests/browser-payment.mts return
"${dc[@]}" run --rm -T --no-deps api sh -ec '
  for batch in 1 2; do
    php bin/console app:background:relay-once --no-interaction
  done
  for attempt in 1 2 3 4 5 6 7 8 9 10; do
    php bin/console app:payments:consume --once --no-interaction
  done
'
"${dc[@]}" run --rm --no-deps -T browser tests/browser-payment.mts confirm
# One cookie/token must work through both real FPM containers behind the API HTTP service.
"${curl_api[@]}" --fail -c "$test_root/cookies" -H "Origin: $WEB_ORIGIN" "$NEXT_PUBLIC_API_URL/api/csrf" > "$test_root/csrf.json"
token="$(jq -r .token "$test_root/csrf.json")"
"${curl_api[@]}" --fail -b "$test_root/cookies" -H "Origin: $WEB_ORIGIN" -H "X-CSRF-Token: $token" \
  -X POST "$NEXT_PUBLIC_API_URL/_test/session" | jq -e '.updated == true'
for attempt in {1..20}; do
  "${curl_api[@]}" --fail -b "$test_root/cookies" -D "$test_root/headers" "$NEXT_PUBLIC_API_URL/_test/session" | jq -e '.value == 1'
  awk 'tolower($1) == "x-acceptance-upstream:" {gsub("\r", "", $2); print $2}' "$test_root/headers" >> "$test_root/upstreams"
done
[[ "$(sort -u "$test_root/upstreams" | wc -l)" == 2 ]]
printf 'Session survived routing through two API instances.\n'
first_api="$("${dc[@]}" ps -q api)"
first_api="${first_api%%$'\n'*}"
[[ -n "$first_api" ]]
docker stop "$first_api" >/dev/null
"${dc[@]}" run --rm --no-deps -T browser tests/browser-after-failover.mts
"${curl_api[@]}" --fail --max-time 10 -b "$test_root/cookies" \
  -H "Origin: $WEB_ORIGIN" -H "X-CSRF-Token: $token" \
  -X POST "$NEXT_PUBLIC_API_URL/_test/session" | jq -e '.updated == true'
"${curl_api[@]}" --fail --max-time 10 -b "$test_root/cookies" \
  "$NEXT_PUBLIC_API_URL/_test/session" | jq -e '.value == 2'
printf 'Session and CSRF token survived stopping one API instance.\n'
# Stopping and recreating dependencies must not own the product session database.
"${dd[@]}" down
"${dd[@]}" up -d --wait mailpit toxiproxy
"${curl_api[@]}" --fail -b "$test_root/cookies" "$NEXT_PUBLIC_API_URL/_test/session" | jq -e '.value == 2'
"${dc[@]}" down
[[ "$(docker volume ls --filter "label=com.docker.compose.project=$project" --format '{{.Name}}' | wc -l)" == 2 ]]
"${dc[@]}" up -d --wait postgres rabbitmq
"${dc[@]}" up -d api api-http edge
"${curl_api[@]}" --fail --retry 20 --retry-delay 1 --retry-connrefused \
  -b "$test_root/cookies" "$NEXT_PUBLIC_API_URL/_test/session" | jq -e '.value == 2'
printf 'API control data survived dependency restart and ordinary product down/up.\n'
printf 'SSR forwarding and authenticated browser API passed; CMS remains a separate gate.\n'
