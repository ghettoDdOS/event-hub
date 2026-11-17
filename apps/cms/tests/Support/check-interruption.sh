#!/usr/bin/env bash
set -euo pipefail

app=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
project=${CMS_PROJECT_NAME:?Choose a new eventhub-scaffold-bitrix-cms-interruption-SUFFIX project}
[[ "$project" =~ ^eventhub-scaffold-bitrix-cms-interruption-[a-z0-9]+$ ]] || { echo 'Refusing a non-interruption project' >&2; exit 1; }
: "${CMS_ENV_FILE:?Supply private test configuration with a _test database}"
artifact=${1:?Supply the verified Start archive}
existing=$(docker volume ls --filter "label=com.docker.compose.project=$project" --format '{{.Name}}')
[[ -z "$existing" ]] || { echo 'Refusing pre-existing project volumes' >&2; exit 1; }
umask 077
logs=$(mktemp -d /tmp/eventhub-cms-interruption.XXXXXX)
cms=(bash "$app/bin/cms.sh")
trap '"${cms[@]}" stop >/dev/null 2>&1 || true' EXIT

code=0
BASH_ENV="$app/tests/Support/interrupt-bootstrap.bash" "${cms[@]}" bootstrap "$artifact" >"$logs/first.log" 2>&1 || code=$?
[[ "$code" == 143 ]] || { echo "Expected SIGTERM exit 143, got $code; protected logs: $logs" >&2; exit 1; }
grep -q '^TEST_INTERRUPT_AFTER_VENDOR_STEP$' "$logs/first.log" || { echo 'The expected stage boundary was not reached' >&2; exit 1; }
"${cms[@]}" compose exec -T cms-php php /app/tests/Support/probe-interrupted.php snapshot

code=0
"${cms[@]}" bootstrap "$artifact" >"$logs/repeat.log" 2>&1 || code=$?
[[ "$code" == 1 ]] || { echo "Expected safe bootstrap refusal, got $code" >&2; exit 1; }
grep -q 'Partial installation' "$logs/repeat.log"
if grep -q '^Installer:' "$logs/repeat.log"; then
    echo 'FAIL: vendor installer was restarted over partial data' >&2
    exit 1
fi
code=0
"${cms[@]}" ready >"$logs/ready.log" 2>&1 || code=$?
[[ "$code" == 1 ]] || { echo 'FAIL: interrupted CMS was reported ready' >&2; exit 1; }
grep -q 'Partial installation' "$logs/ready.log"
"${cms[@]}" compose exec -T cms-php php /app/tests/Support/probe-interrupted.php verify
echo "Interruption acceptance passed; volumes retained; protected logs: $logs"
