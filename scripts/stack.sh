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

: "${PRODUCT_PROJECT:=eventhub-product}"
: "${DEPENDENCY_PROJECT:=eventhub-dependencies}"
: "${PRODUCT_STACK:=full}"
: "${MODE:=prod}"

export PRODUCT_ENV_FILE="$root_env" CMS_ENV_FILE="$root_env" DEPENDENCY_ENV_FILE="$root_env"
export PRODUCT_PROJECT
export DEPENDENCY_PROJECT PRODUCT_STACK MODE
export CMS_PROJECT_NAME="${CMS_PROJECT_NAME:-$PRODUCT_PROJECT}"
export DEPENDENCY_NETWORK="${DEPENDENCY_NETWORK:-${DEPENDENCY_PROJECT}_default}"
export EDGE_HTTPS_PORT="${HTTPS_PORT:-8443}"
export EVENTHUB_INSTALL_FIXTURES="${EVENTHUB_INSTALL_FIXTURES:-yes}"

if [[ "$MODE" != prod || "$PRODUCT_STACK" != full ]]; then
  printf 'stack.sh is intentionally production/full only (MODE=prod, PRODUCT_STACK=full).\n' >&2
  exit 2
fi
if [[ ! "$PRODUCT_PROJECT" =~ ^[a-z0-9][a-z0-9_-]*$ ||
      ! "$DEPENDENCY_PROJECT" =~ ^[a-z0-9][a-z0-9_-]*$ ||
      "$PRODUCT_PROJECT" == "$DEPENDENCY_PROJECT" ]]; then
  printf 'Product and dependency projects must have valid, distinct Compose names.\n' >&2
  exit 2
fi
if [[ "$CMS_PROJECT_NAME" != "$PRODUCT_PROJECT" ]]; then
  printf 'CMS_PROJECT_NAME must match PRODUCT_PROJECT.\n' >&2
  exit 2
fi
if [[ "$DEPENDENCY_NETWORK" != "${DEPENDENCY_PROJECT}_default" ]]; then
  printf 'DEPENDENCY_NETWORK must belong to DEPENDENCY_PROJECT.\n' >&2
  exit 2
fi

product=(bash scripts/product.sh)
export CMS_EXTERNAL_PRODUCT_COMPOSE=yes
cms=(bash apps/cms/bin/cms.sh)

dependencies() {
  PROJECT="$DEPENDENCY_PROJECT" ENV_FILE="$DEPENDENCY_ENV_FILE" MODE=prod \
    bash scripts/dependencies.sh "$@"
}

stage() {
  local description=$1 status=0
  shift
  "$@" || status=$?
  if (( status != 0 )); then
    printf 'Stack stage failed: %s (exit %d).\n' "$description" "$status" >&2
  fi
  return "$status"
}

require_readable_file() {
  local variable=$1 path=${!1:-}
  if [[ ! -f "$path" || ! -r "$path" ]]; then
    printf '%s must point to a readable file.\n' "$variable" >&2
    exit 2
  fi
}

validate_bootstrap() {
  if [[ "${CMS_ACCEPT_LICENSE:-}" != yes ]]; then
    printf 'CMS_ACCEPT_LICENSE must be set explicitly to yes for CMS installation.\n' >&2
    exit 2
  fi
  require_readable_file CMS_START_ARTIFACT
  require_readable_file CMS_COMPOSER_PHAR
}

validate_fixtures() {
  local LC_ALL=C password=${EVENTHUB_FIXTURE_PASSWORD:-}
  case "$EVENTHUB_INSTALL_FIXTURES" in
    yes)
      if (( ${#password} < 16 )); then
        printf 'EVENTHUB_FIXTURE_PASSWORD must contain at least 16 bytes.\n' >&2
        return 2
      fi
      ;;
    no) ;;
    *) printf 'EVENTHUB_INSTALL_FIXTURES must be yes or no.\n' >&2; return 2 ;;
  esac
}

prepare_cms_content() {
  if ! "${cms[@]}" tools-ready; then
    require_readable_file CMS_COMPOSER_PHAR
    stage 'CMS install tools' "${cms[@]}" install-tools "$CMS_COMPOSER_PHAR"
  fi
  stage 'CMS install migrations' "${cms[@]}" migrations install
  stage 'CMS apply migrations' "${cms[@]}" migrations up
  if [[ "$EVENTHUB_INSTALL_FIXTURES" == yes ]]; then
    stage 'CMS fixtures' "${cms[@]}" fixtures
  fi
  stage 'CMS content readiness' "${cms[@]}" content-ready
}

case "$action" in
  up)
    validate_fixtures
    if [[ -n "${TLS_CA_FILE:-}" ]]; then
      require_readable_file TLS_CA_FILE
      TLS_CA_FILE=$(realpath "$TLS_CA_FILE")
      export TLS_CA_FILE
    fi
    stage 'product config' "${product[@]}" config
    cms_state=$(stage 'CMS volume state' "${cms[@]}" volume-state)
    case "$cms_state" in
      empty) validate_bootstrap ;;
      existing) ;;
      *) printf 'Unconfirmed CMS volume state; no installation attempted.\n' >&2; exit 2 ;;
    esac
    stage 'dependencies startup' dependencies up
    if [[ "$cms_state" == empty ]]; then
      stage 'CMS bootstrap' "${cms[@]}" bootstrap "$CMS_START_ARTIFACT"
    else
      stage 'CMS startup' "${cms[@]}" compose up -d --wait --wait-timeout 120 cms-db cms-php
      stage 'CMS core readiness' "${cms[@]}" core-ready
    fi
    prepare_cms_content
    EVENTHUB_STACK_DEPENDENCIES_READY=yes stage 'product startup' "${product[@]}" up
    ;;
  down)
    "${product[@]}" down
    dependencies down
    ;;
  ps|logs)
    status=0
    stage "dependencies $action" dependencies "$action" || status=$?
    stage "product $action" "${product[@]}" "$action" || status=$?
    exit "$status"
    ;;
  *)
    printf 'Usage: bash scripts/stack.sh {up|down|ps|logs}\n' >&2
    exit 2
    ;;
esac
