#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")"

profiles=()
orders=false
if [[ "${1:-}" == --orders ]]; then
  orders=true
  profiles=(--profile orders)
  shift
fi
if (($# != 4)) || { $orders && [[ ! "${RELEASE_GATEWAY:-}" =~ ^sha256:[a-f0-9]{64}$ ]]; }; then
  echo "Usage: RELEASE_GATEWAY=GATEWAY_IMAGE_ID bash infra/acceptance/release/rehearse.sh [--orders] BLUE_WEB BLUE_API GREEN_WEB GREEN_API" >&2
  exit 2
fi

for image in "$@"; do
  [[ "$image" =~ ^sha256:[a-f0-9]{64}$ ]] || {
    echo "Use full IDs of local images, not mutable tags." >&2
    exit 2
  }
  docker image inspect --format '{{.Id}}' "$image"
done
if $orders; then docker image inspect --format '{{.Id}}' "$RELEASE_GATEWAY"; fi
export RELEASE_BLUE_WEB="$1" RELEASE_BLUE_API="$2"
export RELEASE_GREEN_WEB="$3" RELEASE_GREEN_API="$4"

umask 077
RELEASE_DIR="$(mktemp -d /tmp/eventhub-pair-release-XXXXXXXX)"
RELEASE_SECRET="$(openssl rand -hex 32)"
export RELEASE_DIR RELEASE_SECRET RELEASE_UID="$(id -u)" RELEASE_GID="$(id -g)"
control="$RELEASE_DIR/control"
state="$RELEASE_DIR/state"
mkdir "$control" "$state"
project="${RELEASE_DIR##*/}"
project="${project,,}"
dc=(docker compose --env-file /dev/null --project-name "$project" -f compose.yaml "${profiles[@]}")

"${dc[@]}" config --quiet
if [[ -n "$(docker ps -aq --filter "label=com.docker.compose.project=$project")" ||
      -n "$(docker volume ls -q --filter "label=com.docker.compose.project=$project")" ||
      -n "$(docker network ls -q --filter "label=com.docker.compose.project=$project")" ]]; then
  echo "Rehearsal project already exists." >&2
  exit 2
fi

cleanup() {
  local result=$?
  trap - EXIT
  "${dc[@]}" down || result=1
  local file
  for file in "$control/tls.key" "$state/sessions-private.json"; do
    if [[ -f "$file" ]]; then unlink "$file" || result=1; fi
  done
  printf 'Rehearsal: %s; evidence: %s; volumes retained; exit %s\n' "$project" "$state" "$result"
  exit "$result"
}
trap cleanup EXIT

openssl req -x509 -newkey rsa:2048 -noenc -days 1 -subj /CN=eventhub.release.test \
  -addext 'subjectAltName=DNS:eventhub.release.test,DNS:api.eventhub.release.test' \
  -out "$control/ca.crt" -keyout "$control/tls.key" 2>/dev/null
chmod 0644 "$control/ca.crt"

write_slot() {
  printf 'default %s;\n' "$1" > "$control/slot.next"
  mv "$control/slot.next" "$control/slot.conf"
}

public_pair() {
  local slot="$1" web api
  local options=(--noproxy '*' --cacert "$control/ca.crt" --silent --show-error --fail --max-time 6
    --output /dev/null --write-out '%{http_code} %header{x-release-slot}'
    --header 'X-Release-Slot: green')
  web="$(curl "${options[@]}" --connect-to "eventhub.release.test:443:127.0.0.1:$port" \
    https://eventhub.release.test/en)" || return 1
  api="$(curl "${options[@]}" --connect-to "api.eventhub.release.test:443:127.0.0.1:$port" \
    https://api.eventhub.release.test/health/ready)" || return 1
  [[ "$web" == "200 $slot" && "$api" == "200 $slot" ]]
}

wait_for_public() {
  for ((attempt=0; attempt<30; attempt++)); do
    if public_pair "$1"; then return; fi
    sleep 1
  done
  echo "Public HTTPS did not serve both applications from slot $1." >&2
  return 1
}

probe() {
  "${dc[@]}" run --rm --no-deps -T probe node /probe/probe.mjs "$@"
}

sql() {
  "${dc[@]}" exec -T postgres psql -XqAt --set ON_ERROR_STOP=on -U rehearsal -d rehearsal "$@"
}

workers() {
  "${dc[@]}" up -d --no-deps --no-build --pull never "relay-$1" "payments-$1"
}

await_payments() {
  local count
  for ((attempt=0; attempt<30; attempt++)); do
    count="$(sql -c "SELECT count(*) FROM background_outbox o
      JOIN background_delivery d ON d.intent_id = o.id
      WHERE o.message_type = 'payment.create' AND d.consumer = 'payment' AND d.stage = 'completed'")"
    if [[ "$count" == "$1" ]]; then
      probe await
      return
    fi
    sleep 1
  done
  echo "Expected $1 completed payment deliveries." >&2
  return 1
}

stop_workers() {
  local service id code
  for service in "payments-$1" "relay-$1"; do
    id="$("${dc[@]}" ps -q "$service")"
    [[ -n "$id" && "$(docker inspect --format '{{.Config.StopSignal}}' "$id")" == SIGTERM ]]
    "${dc[@]}" stop "$service"
    code="$(docker inspect --format '{{.State.ExitCode}}' "$id")"
    printf 'SIGTERM: %s exit %s (after payment completion)\n' "$service" "$code"
    [[ "$code" == 0 ]]
  done
}

write_slot blue
"${dc[@]}" up -d --no-build --pull never --wait postgres rabbitmq
"${dc[@]}" run --rm --no-deps -T api-blue php bin/console doctrine:migrations:migrate --no-interaction
if $orders; then
  "${dc[@]}" run --rm --no-deps -T api-blue php bin/console app:background:setup --no-interaction
  "${dc[@]}" run --rm --no-deps -T seed php /probe/seed.php
  "${dc[@]}" up -d --no-build --pull never --wait gateway
fi
"${dc[@]}" up -d --no-build --pull never api-blue web-blue edge
binding="$("${dc[@]}" port edge 8443)"
[[ "$binding" =~ ^127\.0\.0\.1:([1-9][0-9]+)$ ]]
port="${BASH_REMATCH[1]}"
wait_for_public blue
echo "Both public origins serve blue on loopback port $port."

"${dc[@]}" run --rm --no-deps -T api-green php bin/console doctrine:migrations:migrate --no-interaction
"${dc[@]}" up -d --no-build --pull never api-green
if bash switch.sh green; then
  echo "Unready green pair was allowed through the switch gate." >&2
  exit 1
fi
public_pair blue
echo "Green without Web was rejected. Both public origins still serve blue."

"${dc[@]}" up -d --no-build --pull never web-green
for ((attempt=0; attempt<30; attempt++)); do
  if bash switch.sh --check green; then break; fi
  sleep 1
done
bash switch.sh --check green
public_pair blue
echo "Green passed private checks without receiving public traffic."

if $orders; then
  workers blue
  probe prime
  probe book blue
  await_payments 1
  stop_workers blue
fi
bash switch.sh green
wait_for_public green
if $orders; then
  probe verify green
  probe book green
  workers green
  await_payments 2
  stop_workers green
fi
bash switch.sh blue
wait_for_public blue
echo "Both public origins switched to green and returned to blue."
if $orders; then
  probe verify blue
  probe book blue
  workers blue
  await_payments 3
  probe verify blue
  sql < ../../../apps/api/tests/Product/release-ledger.sql > "$state/sql.json"
  probe reconcile
fi
