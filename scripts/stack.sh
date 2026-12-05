#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

action="${1:-up}"
root_env="${EVENTHUB_ENV_FILE:-.env}"

if [[ ! -f "$root_env" ]]; then
  if [[ "$action" == up ]]; then
    cp .env.example "$root_env"
    printf 'Created %s from .env.example. Fill it in and run this command again.\n' "$root_env" >&2
  else
    printf 'Missing %s; copy .env.example and fill it in.\n' "$root_env" >&2
  fi
  exit 2
fi

set -a
# shellcheck disable=SC1090
source "$root_env"
set +a

: "${PRODUCT_ENV_FILE:=$root_env}"
: "${CMS_ENV_FILE:=$root_env}"
: "${DEPENDENCY_ENV_FILE:=$root_env}"
: "${PRODUCT_PROJECT:=eventhub-product}"
: "${DEPENDENCY_PROJECT:=eventhub-dependencies}"
: "${PRODUCT_STACK:=full}"
: "${MODE:=prod}"

export PRODUCT_ENV_FILE CMS_ENV_FILE DEPENDENCY_ENV_FILE PRODUCT_PROJECT
export DEPENDENCY_PROJECT PRODUCT_STACK MODE
export CMS_PROJECT_NAME="${CMS_PROJECT_NAME:-$PRODUCT_PROJECT}"
export DEPENDENCY_NETWORK="${DEPENDENCY_NETWORK:-${DEPENDENCY_PROJECT}_default}"
export EVENTHUB_INSTALL_FIXTURES="${EVENTHUB_INSTALL_FIXTURES:-yes}"

if [[ "$MODE" != prod || "$PRODUCT_STACK" != full ]]; then
  printf 'stack.sh is intentionally production/full only (MODE=prod, PRODUCT_STACK=full).\n' >&2
  exit 2
fi

product=(bash scripts/product.sh)
export CMS_EXTERNAL_PRODUCT_COMPOSE=yes
cms=(bash apps/cms/bin/cms.sh)

cms_compose() {
  "${cms[@]}" compose "$@"
}

cms_is_initialized() {
  "${cms[@]}" ready >/dev/null 2>&1
}

cms_bootstrap() {
  : "${CMS_START_ARTIFACT:?Set CMS_START_ARTIFACT in .env to the verified CMS start artifact}"
  [[ -f "$CMS_START_ARTIFACT" ]] || {
    printf 'CMS_START_ARTIFACT does not exist: %s\n' "$CMS_START_ARTIFACT" >&2
    exit 2
  }

  cms_compose up -d cms-db cms-php
  "${cms[@]}" bootstrap "$CMS_START_ARTIFACT"
  "${cms[@]}" install-tools "${CMS_COMPOSER_PHAR:?Set CMS_COMPOSER_PHAR in .env}"
  "${cms[@]}" migrations install
  "${cms[@]}" migrations up
  CMS_ALLOW_DEMO_CONTENT=yes "${cms[@]}" migrations demo
  "${cms[@]}" fixtures
  "${cms[@]}" content-ready
}

case "$action" in
  up)
    PROJECT="$DEPENDENCY_PROJECT" ENV_FILE="$DEPENDENCY_ENV_FILE" MODE=prod \
      bash scripts/dependencies.sh up

    if ! cms_is_initialized; then
      cms_bootstrap
    fi

    "${product[@]}" up
    ;;
  down)
    "${product[@]}" down
    PROJECT="$DEPENDENCY_PROJECT" ENV_FILE="$DEPENDENCY_ENV_FILE" MODE=prod \
      bash scripts/dependencies.sh down
    ;;
  ps)
    PROJECT="$DEPENDENCY_PROJECT" ENV_FILE="$DEPENDENCY_ENV_FILE" MODE=prod \
      bash scripts/dependencies.sh ps
    "${product[@]}" ps
    ;;
  logs)
    "${product[@]}" logs
    ;;
  *)
    printf 'Usage: bash scripts/stack.sh {up|down|ps|logs}\n' >&2
    exit 2
    ;;
esac
