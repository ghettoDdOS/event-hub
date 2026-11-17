#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
action="${1:?Expected config/build/up/down/ps/logs/migrate/reset}"
mode="${MODE:-dev}"
project="${PRODUCT_PROJECT:-eventhub-product}"
dependency_project="${DEPENDENCY_PROJECT:-eventhub-dependencies}"
env_file="${PRODUCT_ENV_FILE:?Set PRODUCT_ENV_FILE to a product env file}"
[[ "$project" != "$dependency_project" ]] || { echo 'Product and dependency projects must differ.' >&2; exit 2; }
case "$mode" in dev|prod) ;; *) echo 'MODE must be dev or prod.' >&2; exit 2 ;; esac
export DEPENDENCY_NETWORK="${DEPENDENCY_NETWORK:-${dependency_project}_default}"
dc=(docker compose --env-file "$env_file" -p "$project" -f compose.product.yaml -f "compose.product.$mode.yaml")
case "$action" in
  config) "${dc[@]}" config --quiet ;;
  build) "${dc[@]}" build ;;
  up)
    PROJECT="$dependency_project" ENV_FILE="${DEPENDENCY_ENV_FILE:-.env}" MODE="$mode" bash scripts/dependencies.sh up
    "${dc[@]}" build
    "${dc[@]}" up -d --wait postgres rabbitmq
    if [[ "$mode" == dev ]]; then
      "${dc[@]}" run --rm --no-deps api composer install --no-interaction --prefer-dist
    fi
    "${dc[@]}" run --rm --no-deps api php bin/console doctrine:migrations:migrate --no-interaction
    "${dc[@]}" up -d api worker api-http
    ;;
  migrate) "${dc[@]}" run --rm --no-deps api php bin/console doctrine:migrations:migrate --no-interaction ;;
  down) "${dc[@]}" down ;;
  ps) "${dc[@]}" ps ;;
  logs) "${dc[@]}" logs --tail=200 ;;
  reset)
    [[ "${CONFIRM_PRODUCT_RESET:-}" == "$project" ]] || { echo 'Set CONFIRM_PRODUCT_RESET to the exact product project name.' >&2; exit 2; }
    "${dc[@]}" down --volumes
    ;;
  *) echo 'Unknown product command.' >&2; exit 2 ;;
esac
