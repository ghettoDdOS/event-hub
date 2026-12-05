#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
action="${1:?Expected config/build/up/down/ps/logs/migrate/reset}"
mode="${MODE:-dev}"
stack="${PRODUCT_STACK:-full}"
project="${PRODUCT_PROJECT:-eventhub-product}"
dependency_project="${DEPENDENCY_PROJECT:-eventhub-dependencies}"
env_file="${PRODUCT_ENV_FILE:?Set PRODUCT_ENV_FILE to a product env file}"
[[ "$project" != "$dependency_project" ]] || { echo 'Product and dependency projects must differ.' >&2; exit 2; }
case "$mode" in dev|prod) ;; *) echo 'MODE must be dev or prod.' >&2; exit 2 ;; esac
export DEPENDENCY_NETWORK="${DEPENDENCY_NETWORK:-${dependency_project}_default}"
dc=(docker compose --env-file "$env_file" -p "$project" -f compose.product.yaml -f "compose.product.$mode.yaml")
case "$stack" in
  api) ;;
  full)
    cms_env_file="${CMS_ENV_FILE:?Set CMS_ENV_FILE to the owner-supplied private runtime env}"
    dc+=(--env-file "$cms_env_file" -f compose.product.full.yaml -f "compose.product.full.$mode.yaml")
    if [[ -n "${TLS_CA_FILE:-}" ]]; then
      dc+=(-f compose.product.full.ca.yaml)
    fi
    ;;
  *) echo 'PRODUCT_STACK must be api or full.' >&2; exit 2 ;;
esac
validate() {
  if [[ "$stack" == api ]]; then
    "${dc[@]}" config --quiet
    return
  fi
  "${dc[@]}" config --format json | jq -e '
    .services.edge.environment as $edge |
    .services.api.environment as $api |
    .services.web.environment as $web |
    ($api.WEB_ORIGIN | ltrimstr("https://" + $edge.WEB_HOST)) as $suffix |
    ($edge.WEB_HOST | test("^eventhub\\.[a-z0-9]+([.-][a-z0-9]+)*\\.[a-z0-9]+$")) and
    ($edge.API_HOST == ("api." + $edge.WEB_HOST)) and
    ($edge.CMS_HOST == ("cms." + ($edge.WEB_HOST | ltrimstr("eventhub.")))) and
    ($api.SESSION_COOKIE_DOMAIN == $edge.WEB_HOST) and
    ($api.WEB_ORIGIN | startswith("https://" + $edge.WEB_HOST)) and
    ($suffix | test("^(:[0-9]{1,5})?$")) and
    ($web.NEXT_PUBLIC_API_URL == ("https://" + $edge.API_HOST + $suffix)) and
    ($api.CMS_API_URL == ("https://" + $edge.CMS_HOST + $suffix))
  ' >/dev/null || {
    echo 'Product hosts/origins must use cms.<domain>.<zone>, eventhub.<domain>.<zone>, api.eventhub.<domain>.<zone> and one HTTPS port.' >&2
    return 2
  }
}

content_generation() {
  "${dc[@]}" run --rm -T --no-deps api php bin/console app:content:status |
    jq -er '.generation | select(type == "number" and . >= 0 and . == floor)'
}

verify_demo_event() {
  local title=$1 price=$2 query=${1// /%20}
  "${dc[@]}" exec -T api-http wget -q -T 5 -O - \
    "http://127.0.0.1:8080/api/events?locale=en&q=$query" |
    jq -e --arg title "$title" --argjson price "$price" \
      'any(.items[]; .title == $title and .priceMinor == $price)' >/dev/null
}

import_content() {
  local before generation output result sync_status=0
  if ! before=$(content_generation); then
    echo 'Content import failed: cannot read the previous generation.' >&2
    return 1
  fi
  output=$("${dc[@]}" run --rm -T --no-deps api php bin/console app:content:sync) || sync_status=$?
  result=$(jq -er '.result | strings' <<<"$output") || result=
  if ! generation=$(content_generation); then
    echo 'Content import failed: cannot verify the accepted generation.' >&2
    return 1
  fi
  if (( generation == 0 || generation < before )); then
    echo 'Content import failed: no accepted generation or the generation regressed.' >&2
    return 1
  fi
  if [[ "$sync_status" == 1 && "$result" == upstream_unavailable ]] && (( before > 0 )); then
    printf 'Content import: degraded (CMS unavailable; serving accepted generation %s).\n' "$generation" >&2
    return 0
  fi
  if [[ "$sync_status" != 0 || ( "$result" != applied && "$result" != unchanged ) ]]; then
    echo 'Content import failed: synchronization did not confirm a fresh snapshot; retry after checking app:content:status.' >&2
    return 1
  fi
  if [[ "${EVENTHUB_INSTALL_FIXTURES:-no}" == yes ]] && (( before == 0 )); then
    if ! verify_demo_event 'Engineering workshop' 150000 || ! verify_demo_event 'Open meetup' 0; then
      echo 'Content import failed: paid and free events were not confirmed in the demo catalog.' >&2
      return 1
    fi
  fi
  printf 'Content import: fresh (accepted generation %s).\n' "$generation"
}

case "$action" in
  config) validate ;;
  build) validate; "${dc[@]}" build ;;
  up)
    validate
    if [[ "$stack" == full ]]; then
      # A product start must not initialize or re-install the licensed CMS.
      for volume in cms-database cms-core cms-upload cms-state; do
        docker volume inspect "${project}_${volume}" >/dev/null 2>&1 || {
          echo "Missing ${project}_${volume}; request an initialized restore set from the CMS owner." >&2
          exit 2
        }
      done
      "${dc[@]}" run --rm -T --no-deps --entrypoint php cms-php -r '
        if (!is_file("/var/lib/eventhub-cms/ready")
          || is_file("/var/lib/eventhub-cms/install-started")
          || !is_file("/var/www/html/bitrix/.settings.php")) {
          fwrite(STDERR, "CMS restore set is not ready; contact the CMS owner.\n");
          exit(2);
        }'
    fi
    if [[ "${EVENTHUB_STACK_DEPENDENCIES_READY:-no}" != yes ]]; then
      PROJECT="$dependency_project" ENV_FILE="${DEPENDENCY_ENV_FILE:-.env}" MODE="$mode" bash scripts/dependencies.sh up
    fi
    images=(api)
    if [[ "$stack" == full ]]; then
      images+=(web cms-php)
    fi
    "${dc[@]}" build "${images[@]}"
    "${dc[@]}" up -d --wait postgres rabbitmq
    if [[ "$mode" == dev ]]; then
      "${dc[@]}" run --rm --no-deps api composer install --no-interaction --prefer-dist
    fi
    "${dc[@]}" run --rm --no-deps api php bin/console doctrine:migrations:migrate --no-interaction
    if [[ "${EVENTHUB_INSTALL_FIXTURES:-no}" == yes ]]; then
      "${dc[@]}" run --rm --no-deps -e EVENTHUB_INSTALL_FIXTURES -e EVENTHUB_FIXTURE_PASSWORD \
        api php bin/console app:fixtures:install
    fi
    "${dc[@]}" run --rm --no-deps relay php bin/console app:background:setup --no-interaction
    "${dc[@]}" up -d --no-build api worker api-http relay booking-expiry-scheduler booking-expiry booking-reschedules participant-csv-cleanup payments notifications
    if [[ "$stack" == full ]]; then
      "${dc[@]}" up -d cms-db cms-php
      "${dc[@]}" up -d --wait cms-web
      "${dc[@]}" up -d web edge
      if [[ "${EVENTHUB_INSTALL_FIXTURES:-no}" == yes ]]; then
        "${dc[@]}" exec -T -e CMS_ALLOW_DEMO_CONTENT=yes -e EVENTHUB_INSTALL_FIXTURES=yes \
          cms-php php -d short_open_tag=1 /app/bootstrap/migrations.php demo || {
          status=$?
          printf 'CMS demo content failed (exit %d); no initial import attempted.\n' "$status" >&2
          exit "$status"
        }
      fi
      import_content
    fi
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
