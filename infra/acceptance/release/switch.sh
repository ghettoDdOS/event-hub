#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")"

check_only=false
if [[ "${1:-}" == --check ]]; then
  check_only=true
  shift
fi

slot="${1:-}"
if (($# != 1)) || [[ "$slot" != blue && "$slot" != green ]]; then
  echo "Usage: bash switch.sh [--check] blue|green" >&2
  exit 2
fi
[[ "${RELEASE_DIR:-}" =~ ^(/tmp|/var/tmp)/eventhub-pair-release-[a-zA-Z0-9]{8}$ &&
   ! -L "$RELEASE_DIR" && -O "$RELEASE_DIR" && -f "$RELEASE_DIR/control/slot.conf" ]]
project="${RELEASE_DIR##*/}"
dc=(docker compose --env-file /dev/null --project-name "${project,,}" -f compose.yaml)
if [[ -f "$RELEASE_DIR/ipam.yaml" ]]; then dc+=(-f "$RELEASE_DIR/ipam.yaml"); fi
control="$RELEASE_DIR/control"
exec 9>"$control/switch.lock"
flock -x 9

if ! "${dc[@]}" exec -T "web-$slot" node --input-type=module -e '
  const options = { redirect: "error", signal: AbortSignal.timeout(5000) };
  try {
    const api = await fetch(process.env.API_INTERNAL_URL + "/health/ready", options);
    if (api.status !== 200 || api.headers.get("x-release-slot") !== process.argv[1]
      || (await api.json()).status !== "ready") process.exit(1);
    const page = await fetch("http://127.0.0.1:3000/en", options);
    if (page.status !== 200 || !page.headers.get("content-type")?.startsWith("text/html")
      || !(await page.text()).includes("<html lang=\"en\"")) process.exit(1);
  } catch {
    process.exit(1);
  }
' "$slot"; then
  printf 'Private readiness check rejected slot %s.\n' "$slot" >&2
  exit 1
fi
if $check_only; then exit 0; fi

previous="$(<"$control/slot.conf")"
[[ "$previous" == 'default blue;' || "$previous" == 'default green;' ]]

write() {
  printf '%s\n' "$1" >"$control/slot.next"
  mv "$control/slot.next" "$control/slot.conf"
}

write "default $slot;"
if ! "${dc[@]}" exec -T edge nginx -t || ! "${dc[@]}" exec -T edge nginx -s reload; then
  write "$previous"
  "${dc[@]}" exec -T edge nginx -s reload || true
  echo "Edge rejected the new route; restored the previous configuration." >&2
  exit 1
fi
