#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../../.."
export PREFLIGHT_DOCKER
PREFLIGHT_DOCKER="$(command -v docker)"
export PREFLIGHT_TMP
PREFLIGHT_TMP="$(mktemp -d /tmp/eventhub-product-preflight-XXXXXXXX)"
export PREFLIGHT_PROJECT="eventhub-preflight-${PREFLIGHT_TMP##*-}"
PREFLIGHT_PROJECT="${PREFLIGHT_PROJECT,,}"
cleanup() {
  if [[ -f "$PREFLIGHT_TMP/runtime.json" ]]; then
    "$PREFLIGHT_DOCKER" compose -p "$PREFLIGHT_PROJECT" -f "$PREFLIGHT_TMP/runtime.json" \
      down --remove-orphans >/dev/null 2>&1
  fi
  rm -rf -- "$PREFLIGHT_TMP"
}
trap cleanup EXIT
image="${PREFLIGHT_PHP_IMAGE:-eventhub-scaffold-backend-php:8.5.12}"
"$PREFLIGHT_DOCKER" image inspect "$image" >/dev/null
printf 'Preflight project: %s; PHP image: %s\n' "$PREFLIGHT_PROJECT" "$image"
"$PREFLIGHT_DOCKER" compose --env-file apps/api/.env.product.example \
  --env-file apps/api/.env.product-full.example -p "$PREFLIGHT_PROJECT" \
  -f compose.product.yaml -f compose.product.dev.yaml \
  -f compose.product.full.yaml -f compose.product.full.dev.yaml \
  config --format json >"$PREFLIGHT_TMP/product.json"
mkdir -p "$PREFLIGHT_TMP/bin" "$PREFLIGHT_TMP/core/bitrix" "$PREFLIGHT_TMP/state"
chmod 755 "$PREFLIGHT_TMP/core" "$PREFLIGHT_TMP/core/bitrix" "$PREFLIGHT_TMP/state"
ln -s "$PWD/apps/api/tests/Product/docker-preflight.sh" "$PREFLIGHT_TMP/bin/docker"
# Keep the resolved CMS entrypoint, but never mount CMS volumes or run its installer.
jq --arg image "$image" --arg root "$PREFLIGHT_TMP" '
  {services: {"cms-php": {
    image: $image,
    entrypoint: .services["cms-php"].entrypoint,
    user: .services["cms-php"].user,
    network_mode: "none",
    read_only: true,
    volumes: [
      {type: "bind", source: ($root + "/core"), target: "/var/www/html", read_only: true},
      {type: "bind", source: ($root + "/state"), target: "/var/lib/eventhub-cms", read_only: true}
    ]
  }}}
' "$PREFLIGHT_TMP/product.json" >"$PREFLIGHT_TMP/runtime.json"
failures=0
for scenario in valid missing-ready missing-settings install-started; do
  rm -f "$PREFLIGHT_TMP/state/ready" "$PREFLIGHT_TMP/state/install-started" \
    "$PREFLIGHT_TMP/core/bitrix/.settings.php" "$PREFLIGHT_TMP/dependencies-reached"
  touch "$PREFLIGHT_TMP/state/ready" "$PREFLIGHT_TMP/core/bitrix/.settings.php"
  case "$scenario" in
    missing-ready) rm "$PREFLIGHT_TMP/state/ready" ;;
    missing-settings) rm "$PREFLIGHT_TMP/core/bitrix/.settings.php" ;;
    install-started) touch "$PREFLIGHT_TMP/state/install-started" ;;
  esac
  status=0
  PATH="$PREFLIGHT_TMP/bin:$PATH" MODE=dev PRODUCT_STACK=full \
    PRODUCT_PROJECT="$PREFLIGHT_PROJECT" DEPENDENCY_PROJECT="${PREFLIGHT_PROJECT}-deps" \
    PRODUCT_ENV_FILE=apps/api/.env.product.example \
    CMS_ENV_FILE=apps/api/.env.product-full.example DEPENDENCY_ENV_FILE=.env.example \
    bash scripts/product.sh up >"$PREFLIGHT_TMP/$scenario.log" 2>&1 || status=$?
  if [[ "$scenario" == valid ]]; then
    # The routing double stops before dependency startup, with its own exit code.
    if [[ "$status" == 73 && -f "$PREFLIGHT_TMP/dependencies-reached" ]]; then
      printf 'PASS %s: preflight allowed dependency stage\n' "$scenario"
      continue
    fi
  elif [[ "$status" == 2 && ! -f "$PREFLIGHT_TMP/dependencies-reached" ]] &&
    rg -q 'CMS restore set is not ready; contact the CMS owner.' "$PREFLIGHT_TMP/$scenario.log"; then
    printf 'PASS %s: PHP guard rejected restore set before dependencies\n' "$scenario"
    continue
  fi
  printf 'FAIL %s: wrapper exit %s\n' "$scenario" "$status" >&2
  cat "$PREFLIGHT_TMP/$scenario.log" >&2
  failures=$((failures + 1))
done
[[ "$failures" == 0 ]]
