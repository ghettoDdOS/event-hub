#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../../.."
export JOURNEY_TMP JOURNEY_UID JOURNEY_GID JOURNEY_PASSWORD JOURNEY_GATEWAY_SECRET JOURNEY_PROOF_KEY JOURNEY_ACCOUNT_PASSWORD
JOURNEY_TMP="$(mktemp -d "${TMPDIR:-/tmp}/eventhub-journey-XXXXXXXX")"
mkdir "$JOURNEY_TMP"/{api-var,webhooks}
JOURNEY_UID="$(id -u)"
JOURNEY_GID="$(id -g)"
JOURNEY_PASSWORD="$(openssl rand -hex 32)"
JOURNEY_GATEWAY_SECRET="$(openssl rand -hex 32)"
JOURNEY_PROOF_KEY="$(openssl rand -base64 32)"
JOURNEY_ACCOUNT_PASSWORD="$(openssl rand -hex 32)"
project="${JOURNEY_TMP##*/}"
project="${project,,}"
dc=(docker compose -p "$project" -f apps/api/tests/Product/compose.business-journey.yaml)
if [[ -n "${JOURNEY_SUBNET:-}" ]]; then
  dc+=(-f apps/api/tests/Product/compose.business-journey.ipam.yaml)
fi
probe=("${dc[@]}" run --rm --no-deps -T api-probe)
cleanup() {
  "${dc[@]}" down >/dev/null 2>&1 || true
  find "$JOURNEY_TMP" -depth -delete
  printf 'Business journey project stopped; data volumes retained: %s\n' "$project"
}
trap cleanup EXIT
"${dc[@]}" up -d --wait api-db rabbitmq payment-gateway toxiproxy webhook-inbox
"${probe[@]}" php bin/console doctrine:migrations:migrate --no-interaction
"${probe[@]}" php bin/console app:background:setup
"${probe[@]}" php tests/Support/business-journey.php admit
"${dc[@]}" restart rabbitmq
"${dc[@]}" up -d --wait --no-recreate rabbitmq
"${probe[@]}" php tests/Support/business-journey.php settle
"${probe[@]}" php tests/Support/business-journey.php late
