#!/usr/bin/env bash
set -euo pipefail

app=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
fixture=$(mktemp -d /tmp/eventhub-cms-artifact-test.XXXXXX)
trap 'rm -f "$fixture/altered.tar.gz" "$fixture/output"; rmdir "$fixture"' EXIT
export CMS_ENV_FILE=/dev/null
export CMS_PROJECT_NAME=eventhub-scaffold-bitrix-cms-artifact-test

if bash "$app/bin/cms.sh" bootstrap "$fixture/missing.tar.gz" >"$fixture/output" 2>&1; then
    echo 'FAIL: missing artifact was accepted' >&2
    exit 1
fi
if ! grep -q 'artifact is not readable' "$fixture/output"; then
    echo 'FAIL: missing artifact was not diagnosed before Docker' >&2
    exit 1
fi
printf 'not an official distribution' >"$fixture/altered.tar.gz"
if bash "$app/bin/cms.sh" bootstrap "$fixture/altered.tar.gz" >"$fixture/output" 2>&1; then
    echo 'FAIL: changed artifact was accepted' >&2
    exit 1
fi
if ! grep -q 'SHA-256 mismatch; no containers or volumes changed' "$fixture/output"; then
    echo 'FAIL: changed artifact was not rejected before Docker' >&2
    exit 1
fi
echo 'Artifact input checks passed: missing and altered archives rejected before Docker'
