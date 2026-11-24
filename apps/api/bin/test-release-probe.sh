#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../../.."

profile="${1:-}"
case "$profile" in healthy|fault|release) ;; *) printf 'Usage: bash %s healthy|fault|release\n' "$0" >&2; exit 2 ;; esac
blue_revision="$(git rev-parse 'c54461e^{commit}')"
export RELEASE_TMP RELEASE_UID RELEASE_GID RELEASE_PASSWORD RELEASE_BLUE_IMAGE RELEASE_GREEN_IMAGE
RELEASE_TMP="$(mktemp -d /tmp/eventhub-release-XXXXXXXX)"
mkdir "$RELEASE_TMP"/{edge,state,blue-source}
RELEASE_UID="$(id -u)"
RELEASE_GID="$(id -g)"
RELEASE_PASSWORD="$(openssl rand -hex 32)"
project="${RELEASE_TMP##*/}"
project="${project,,}"
RELEASE_BLUE_IMAGE="$project-blue:probe"
RELEASE_GREEN_IMAGE="$project-green:probe"
dc=(docker compose -p "$project" -f apps/api/tests/Product/compose.release-probe.yaml)
cleanup() {
  result=$?
  trap - EXIT
  if [[ -n "${load_pid:-}" ]]; then
    docker stop "$project-load-driver" >/dev/null 2>&1 || true
    wait "$load_pid" || true
  fi
  "${dc[@]}" down >/dev/null 2>&1 || true
  for file in "$RELEASE_TMP"/edge/edge.key "$RELEASE_TMP"/state/{sessions,accepted}.json; do
    if [[ -f "$file" ]]; then unlink "$file"; fi
  done
  printf 'Project %s stopped; volumes and evidence retained: %s (exit %s)\n' "$project" "$RELEASE_TMP" "$result"
  exit "$result"
}
trap cleanup EXIT
printf 'Profile %s, project %s, evidence %s\n' "$profile" "$project" "$RELEASE_TMP"
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj /CN=api.eventhub.example.test \
  -addext 'subjectAltName=DNS:api.eventhub.example.test,DNS:preview.eventhub.example.test' \
  -keyout "$RELEASE_TMP/edge/edge.key" -out "$RELEASE_TMP/ca.crt" 2>"$RELEASE_TMP/openssl.log"
chmod 0644 "$RELEASE_TMP/ca.crt"

docker build --target production -t "$RELEASE_GREEN_IMAGE" apps/api
slot=green
if [[ "$profile" == release ]]; then
  git archive "$blue_revision" apps/api | tar -x -C "$RELEASE_TMP/blue-source"
  docker build --target production -t "$RELEASE_BLUE_IMAGE" "$RELEASE_TMP/blue-source/apps/api"
  slot=blue
fi
printf 'Green %s; blue commit %s\n' "$(docker image inspect --format '{{.Id}}' "$RELEASE_GREEN_IMAGE")" "$blue_revision"
if [[ "$profile" == release ]]; then docker image inspect --format 'Blue {{.Id}}' "$RELEASE_BLUE_IMAGE"; fi
docker info --format 'Docker host: {{.NCPU}} CPUs / {{.MemTotal}} bytes'

switch_slot() {
  printf 'default %s;\n' "$1" > "$RELEASE_TMP/edge/slot.next"
  mv "$RELEASE_TMP/edge/slot.next" "$RELEASE_TMP/edge/slot.conf"
}
console() {
  "${dc[@]}" run --rm --no-deps -T "$1" php bin/console "${@:2}" --no-interaction
}
probe() {
  "${dc[@]}" run --rm --no-deps -T client node release-probe.mjs "$@"
}
sql() {
  "${dc[@]}" exec -T postgres psql -XqAt --set ON_ERROR_STOP=on -U release -d release_probe "$@"
}
drain() {
  local id code
  id="$("${dc[@]}" ps -q "$1")"
  [[ -n "$id" ]]
  [[ "$(docker inspect --format '{{.Config.StopSignal}}' "$id")" == SIGTERM ]]
  "${dc[@]}" stop --timeout 45 "$1"
  code="$(docker inspect --format '{{.State.ExitCode}}' "$id")"
  printf 'SIGTERM drain: %s exit %s\n' "$1" "$code"
  [[ "$code" == 0 ]]
}
await_queued_payments() {
  local count=0
  for ((i=0; i<30; i++)); do
    count="$(sql -c "SELECT count(*) FROM background_outbox o
      WHERE o.message_type = 'payment.create' AND o.published_at IS NOT NULL
      AND NOT EXISTS (SELECT FROM background_delivery d WHERE d.consumer = 'payment' AND d.intent_id = o.id)")"
    if (( count > 0 )); then
      printf 'Published envelope v1 backlog before %s: %s\n' "$1" "$count"
      return 0
    fi
    sleep 1
  done
  return 1
}
switch_slot "$slot"
"${dc[@]}" config --quiet
"${dc[@]}" up -d --wait postgres rabbitmq gateway mailpit
console "$slot" doctrine:migrations:migrate
console "$slot" app:background:setup
"${dc[@]}" run --rm --no-deps -T seed php /probe/release-seed.php
"${dc[@]}" up -d --no-deps "$slot" edge "relay-$slot" "payments-$slot" notifications
probe ready
probe prime
"${dc[@]}" run --rm --no-deps -T --name "$project-load-driver" client node release-probe.mjs load "$profile" &
load_pid=$!
for ((i=0; i<30; i++)); do
  if [[ -s "$RELEASE_TMP/state/started.json" ]]; then break; fi
  kill -0 "$load_pid"
  sleep 1
done
[[ -s "$RELEASE_TMP/state/started.json" ]]

if [[ "$profile" == fault ]]; then
  sleep 35
  probe fault on
  sleep 12
  in_flight=''
  for ((i=0; i<40; i++)); do
    in_flight="$(sql -c "SELECT d.intent_id FROM background_delivery d
      JOIN background_outbox o ON o.id = d.intent_id JOIN payment_creation p ON p.id = o.reference_id
      WHERE d.consumer = 'payment' AND d.stage = 'processing' AND o.message_type = 'payment.create'
        AND p.stage = 'started' AND d.updated_at > clock_timestamp() - interval '1800 milliseconds' LIMIT 1")"
    if [[ -n "$in_flight" ]]; then break; fi
    sleep 0.25
  done
  [[ "$in_flight" =~ ^[0-9a-f-]{36}$ ]]
  drain payments-green
  [[ "$(sql -c "SELECT error_code FROM background_delivery WHERE consumer = 'payment' AND intent_id = '$in_flight'")" == external_outcome_unknown ]]
  printf 'In-flight payment stayed recoverable after SIGTERM with a committed provider timeout.\n'
  probe fault off
  "${dc[@]}" up -d --no-deps payments-green
elif [[ "$profile" == release ]]; then
  sleep 15
  console green doctrine:migrations:migrate
  "${dc[@]}" up -d --no-deps green
  probe ready preview
  sleep 20
  drain payments-blue
  await_queued_payments blue-to-green
  switch_slot green
  "${dc[@]}" exec -T edge nginx -s reload
  drain relay-blue
  "${dc[@]}" up -d --no-deps relay-green payments-green
  sleep 55
  probe ready
  drain payments-green
  await_queued_payments green-to-blue
  switch_slot blue
  "${dc[@]}" exec -T edge nginx -s reload
  drain relay-green
  "${dc[@]}" up -d --no-deps relay-blue payments-blue
fi
wait "$load_pid"
unset load_pid
probe replay
probe settle
for ((i=0; i<90; i++)); do
  if [[ "$(sql -c "SELECT count(*) FROM payment_refund WHERE stage = 'succeeded'")" == 3 ]]; then break; fi
  sleep 1
done
sql < apps/api/tests/Product/release-ledger.sql > "$RELEASE_TMP/state/sql.json"
jq -e --arg profile "$profile" \
  --slurpfile db "$RELEASE_TMP/state/sql.json" \
  --slurpfile provider "$RELEASE_TMP/state/ledger.json" \
  --slurpfile accepted "$RELEASE_TMP/state/accepted-ids.json" '
    $db[0] as $s | $provider[0] as $p |
    .visitors == 5000 and .startedWithinMs >= 179000 and .startedWithinMs < 181000 and
    .maxStartLagMs < 1000 and
    .accepted == 800 and .noSeat == 200 and .unexpected == 0 and
    .acceptedWithOldSession > 0 and .acceptedWithOldSession < .accepted and
    .serverErrors / .requests < 0.01 and
    ($profile != "release" or (.slots.blue > 0 and .slots.green > 0 and .acceptedAfterRollback > 0)) and
    $s.orders == 800 and $s.bookingReceipts == 800 and $s.distinctEmails == 800 and
    $s.active == 797 and $s.openPeriods == 797 and $s.unpublishedPaymentWork == 0 and
    $s.bookingNetworks == 1 and $s.unsupported == 0 and $s.outboxVersions == [1] and
    $s.acceptedIds == $accepted[0] and
    ($s.payments | length) == 800 and ($s.refunds | length) == 3 and
    $s.payments == ($p.payments | sort_by(.[0])) and $s.refunds == ($p.refunds | sort_by(.[0]))
  ' "$RELEASE_TMP/state/metrics.json"
printf 'PASS %s: SQL, provider ledger, receipts and capacity\n' "$profile"
jq -e '{
    catalogP95Ms: .latencyMs.catalog.p95,
    bookingP95Ms: .latencyMs.booking.p95
  } | select(.catalogP95Ms <= 1000 and .bookingP95Ms <= 2000)' "$RELEASE_TMP/state/metrics.json" ||
  { printf 'FAIL %s: local latency goals exceeded (catalog p95 <= 1000 ms, booking p95 <= 2000 ms)\n' "$profile" >&2; exit 1; }
printf 'PASS %s: local latency goals\n' "$profile"
