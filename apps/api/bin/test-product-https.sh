#!/usr/bin/env bash
set -euo pipefail
umask 077
mode="${1:-transport}"
[[ "$mode" == transport || "$mode" == booking ]] || exit 2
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
export ACCEPTANCE_ACCOUNT_PASSWORD="$(openssl rand -hex 24)"
export API_HTTP_PORT=0 GATEWAY_PORT=0 PARTNER_PORT=0 MAILPIT_UI_PORT=0 SMTP_PORT=0 TOXIPROXY_API_PORT=0
dc=(docker compose --env-file apps/api/.env.product.example --env-file apps/api/.env.product-full.example
  -p "$project" -f compose.product.yaml -f compose.product.dev.yaml
  -f compose.product.full.yaml -f compose.product.full.prod.yaml
  -f apps/api/tests/Product/compose.acceptance.yaml)
dd=(docker compose --env-file .env.example -p "$deps" -f compose.yaml -f compose.override.yaml)
if [[ "$mode" == booking ]]; then
  export GATEWAY_PUBLIC_URL=https://payments.example.test:8443
  export GATEWAY_SECRET="$(openssl rand -hex 24)" GATEWAY_SHOP_ID=booking-https
  export PAYMENT_WEBHOOK_SECRET="$GATEWAY_SECRET"
  export PAYMENT_NOTIFICATION_URL=http://browser:8090/webhooks/gateway
  export NOTIFICATION_PROOF_ACTIVE_KEY=acceptance
  export NOTIFICATION_PROOF_KEYS="{\"acceptance\":\"$(openssl rand -base64 32)\"}"
  export GATEWAY_LATENCY_MAX_MS=0 GATEWAY_ERROR_RATE=0 GATEWAY_TIMEOUT_RATE=0
  export GATEWAY_WEBHOOK_DELAY_MAX_SECONDS=0 GATEWAY_WEBHOOK_LATE_RATE=0 GATEWAY_WEBHOOK_DUPLICATE_RATE=0
  dc+=(-f apps/api/tests/Product/compose.booking-acceptance.yaml)
fi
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
if [[ "$mode" == booking ]]; then
  "${dd[@]}" up -d --wait payment-gateway
fi
"${dc[@]}" build api web
"${dc[@]}" up -d --wait postgres rabbitmq
"${dc[@]}" run --rm -T --no-deps api composer install --no-interaction --prefer-dist
"${dc[@]}" run --rm -T --no-deps api php bin/console doctrine:migrations:migrate --no-interaction
export ACCEPTANCE_EXPIRED_ORDER
ACCEPTANCE_EXPIRED_ORDER="$("${dc[@]}" run --rm -T --no-deps -e APP_ENV=test -e ACCEPTANCE_ACCOUNT_PASSWORD \
  -e "ACCEPTANCE_BOOKING_JOURNEY=$mode" api php tests/Support/seed-https-booking.php)"
"${dc[@]}" up -d api api-http ssr-observer web edge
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
if [[ "$mode" == booking ]]; then
  "${dc[@]}" run --rm -T --no-deps api php bin/console app:background:setup --no-interaction
  "${dc[@]}" up -d relay notifications payments booking-expiry-scheduler booking-expiry
  if "${dc[@]}" run --rm --no-deps --use-aliases -T -e ACCEPTANCE_ACCOUNT_PASSWORD \
    -e ACCEPTANCE_EXPIRED_ORDER browser tests/browser-booking.mts; then
    exit 0
  fi
  "${dc[@]}" ps -a relay notifications payments booking-expiry-scheduler booking-expiry
  "${dc[@]}" exec -T postgres psql -U eventhub -d eventhub -c \
    'SELECT kind, stage, error_code, count(*) FROM notification_delivery GROUP BY 1, 2, 3' || true
  exit 1
fi
"${dc[@]}" run --rm --no-deps -T browser tests/browser.mts
"${dc[@]}" run --rm --no-deps -T -e ACCEPTANCE_ACCOUNT_PASSWORD browser tests/browser-catalog.mts
"${dc[@]}" run --rm --no-deps -T -e ACCEPTANCE_ACCOUNT_PASSWORD browser tests/browser-identity.mts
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
