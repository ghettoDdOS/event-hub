#!/usr/bin/env bash
set -euo pipefail
umask 077
cd "$(dirname "${BASH_SOURCE[0]}")/../../../.."
state=$(realpath "${1:?Private acceptance state directory required}")
uuid=${2:?Seeded acceptance event UUID required}
port=${3:?Isolated HTTPS loopback port required}
phase=${4:-all}
[[ "$uuid" =~ ^[a-f0-9-]{36}$ && "$port" =~ ^[0-9]{4,5}$ ]]
[[ "$phase" == all || "$phase" == outage ]]
project=$(<"$state/project")
[[ "$project" =~ ^eventhub-scaffold-bitrix-cms-webcatalog-[a-z0-9]+$ ]]
export DEPENDENCY_NETWORK="${project}-deps_default"
dc=(docker compose --env-file "$state/product.env" --env-file "$state/cms.env" -p "$project"
  -f compose.product.yaml -f compose.product.prod.yaml -f compose.product.full.yaml -f compose.product.full.prod.yaml)
curl_https=(curl --noproxy '*' --silent --show-error --max-time 4 --cacert "$state/tls.crt")
web() {
  local path=$1
  "${curl_https[@]}" --connect-to "eventhub.example.test:8443:127.0.0.1:$port" \
    -o "$state/body" -w '%{http_code}' "https://eventhub.example.test:8443/$path"
}
api() {
  "${curl_https[@]}" --connect-to "api.eventhub.example.test:8443:127.0.0.1:$port" \
    -o "$state/api.json" -w '%{http_code}' "https://api.eventhub.example.test:8443/api/events/$uuid?locale=en"
}
save() {
  "${dc[@]}" exec -T -e EVENTHUB_CATALOG_ACCEPTANCE=yes cms-php \
    php -d short_open_tag=1 /app/tests/Support/catalog-web-acceptance.php "$1" | jq -er .savedAtMs
}
match() {
  local path=$1 fragment=$2
  [[ "$(web "$path")" == 200 ]] && rg -Fq "$fragment" "$state/body"
}
check() {
  local op=$1 locale expected path
  for locale in ru en; do
    path="$locale/events/$uuid"
    if [[ "$op" == withdraw ]]; then
      [[ "$(web "$locale")" == 200 ]] && ! rg -Fq "$uuid" "$state/body" || return 1
      [[ "$(web "$path")" == 200 ]] && rg -Fq noindex "$state/body" || return 1
      ! rg -q 'og:title|Acceptance (event|city|topic|speaker|venue)|Приёмка |Description (RU|EN)|Program (RU|EN)' "$state/body" || return 1
      continue
    fi
    case "$op" in
      baseline) expected='Same name' ;;
      reschedule) expected='2026-12-22T12:00:00' ;;
      recover)
        if [[ "$locale" == ru ]]; then expected='Приёмка restored RU'; else expected='Acceptance restored EN'; fi
        ;;
      *)
        if [[ "$locale" == ru ]]; then
          expected="Приёмка $op RU"
        else
          expected="Acceptance $op EN"
        fi
        ;;
    esac
    if [[ "$op" == venue || "$op" == speaker ]]; then
      match "$locale" "$uuid" || return 1
    else
      match "$locale" "$expected" || return 1
    fi
    match "$path" "$expected" || return 1
  done
}
wait_for() {
  local op=$1 start=$2 elapsed
  while true; do
    if check "$op"; then
      elapsed=$(( $(date +%s%3N) - start ))
      printf '%s: RU/EN complete at %d ms\n' "$op" "$elapsed"
      (( elapsed <= 30000 ))
      return
    fi
    (( $(date +%s%3N) - start < 30000 )) || { printf '%s: timed out\n' "$op" >&2; return 1; }
    sleep 0.5
  done
}

"${dc[@]}" exec -T api sh -c '
  printf "%s\n" "$$" > /tmp/catalog-acceptance-sync.pid
  exec php -d openssl.cafile=/tmp/catalog-cms-ca.crt -d curl.cainfo=/tmp/catalog-cms-ca.crt \
    bin/console app:content:sync --loop --time-limit=360
' > "$state/sync.log" &
sync_pid=$!
cleanup() {
  "${dc[@]}" exec -T api sh -c '
    pid=$(cat /tmp/catalog-acceptance-sync.pid) || exit 0
    if tr "\000" " " < "/proc/$pid/cmdline" | grep -q "app:content:sync --loop"; then kill "$pid"; fi
  ' || true
  kill "$sync_pid" 2>/dev/null || true
  wait "$sync_pid" 2>/dev/null || true
  "${dc[@]}" start cms-web api-http >/dev/null
}
trap cleanup EXIT
if [[ "$phase" == all ]]; then
  wait_for baseline "$(date +%s%3N)"
  for op in event city topic speaker venue reschedule withdraw; do
    wait_for "$op" "$(save "$op")"
  done
fi
wait_for recover "$(save recover)"

"${dc[@]}" stop cms-web >/dev/null
# Save while export is unavailable; the last accepted public data must remain live.
saved=$(save event)
sleep 13
tail -3 "$state/sync.log" | grep -q 'unavailable'
[[ "$(api)" == 200 ]]
jq -e '.visibility == "full" and .card.title == "Acceptance restored EN"' "$state/api.json" >/dev/null
check recover
printf 'During CMS outage: Symfony detail and both Web pages/locales returned 200 with accepted content.\n'
"${dc[@]}" start cms-web >/dev/null
wait_for event "$(date +%s%3N)"
printf 'Recovered an edit saved during the outage at %s ms since epoch.\n' "$saved"

"${dc[@]}" stop api-http >/dev/null
status=$(api)
[[ "$status" == 5?? ]]
printf 'During API outage: Symfony through the HTTPS proxy returned %s\n' "$status"
for locale in ru en; do
  for path in "$locale" "$locale/events/$uuid"; do
    status=$(web "$path")
    case "$locale:$path" in
      ru:ru) error='Не удалось загрузить события' ;;
      ru:*) error='Не удалось загрузить мероприятие' ;;
      en:en) error='Events could not be loaded' ;;
      en:*) error='Event could not be loaded' ;;
    esac
    [[ "$status" == 200 || "$status" == 5?? ]]
    rg -Fq ">$error<" "$state/body"
    printf 'During API outage: /%s returned %s and rendered its localized error\n' "$path" "$status"
  done
done
"${dc[@]}" start api-http >/dev/null
wait_for event "$(date +%s%3N)"
