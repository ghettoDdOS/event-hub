#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."

output="$(docker run --rm --pull never --network none --user "$(id -u):$(id -g)" \
  --env CMS_CONTENT_READ_KEY=fixture-authorization-canary-not-a-credential \
  --mount "type=bind,source=$PWD/apps/cms,target=/app,readonly" \
  --mount "type=bind,source=$PWD/infra/acceptance/fixtures/cms-fpm-request.php,target=/tmp/request.php,readonly" \
  --entrypoint sh \
  quay.io/bitrix24/php@sha256:dd20f8d4cd02252c245e865bb1cc96b8fafae3592d3903c6df84c35e8acec7e2 \
  -ec 'php-fpm -F -d short_open_tag=1 -d opcache.revalidate_freq=0 -d memory_limit=512M &
    fpm=$!
    trap "kill $fpm; wait $fpm" EXIT
    php /tmp/request.php' 2>&1)" || {
  echo 'Isolated CMS FPM requests failed.' >&2
  exit 1
}

matches="$(printf '%s\n' "$output" | rg -F -c '"message":"cms_assignment_request"' || true)"
[[ "$matches" == 1 ]] || { echo 'Expected exactly one CMS assignment diagnostic.' >&2; exit 1; }
printf '%s\n' "$output" | rg -q -F \
  '{"message":"cms_assignment_request","requestId":"0123456789abcdef0123456789abcdef","status":503}'
if printf '%s\n' "$output" | rg -q 'fixture-(authorization|cookie|query)-canary'; then
  echo 'An existing FPM log channel exposed a synthetic private input.' >&2
  exit 1
fi
echo 'CMS FastCGI: 503/401/400, one redacted assignment event in FPM stderr.'
