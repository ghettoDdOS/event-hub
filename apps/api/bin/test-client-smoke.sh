#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../../.."
: "${API_SMOKE_ORIGIN:?Set API_SMOKE_ORIGIN to the isolated API origin}"
: "${API_CLIENT_ENTRY:?Set API_CLIENT_ENTRY to the delivered client entry point}"
test_root="$(mktemp -d /tmp/eventhub-api-client-smoke-XXXXXXXX)"
trap 'rm -rf "$test_root"' EXIT
# Bundle outside the source tree, then exercise Node fetch semantics used by SSR.
bun build "$API_CLIENT_ENTRY" --target node --outfile "$test_root/client.mjs"
API_CLIENT_ENTRY="$test_root/client.mjs" node apps/api/tooling/client-smoke.mjs
