#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

action="${1:?Expected up/down/ps/logs/reset/calm/chaos-default}"
env_file="${ENV_FILE:-.env}"
project="${PROJECT:-eventhub-dependencies}"
mode="${MODE:-dev}"
test_override=()
if [[ -n "${EVENTHUB_TEST_SUBNET:-}" ]]; then
  if [[ ! "$project" =~ ^eventhub-test-[a-z0-9-]+$ && ! "$project" =~ ^eventhub-api-test-[a-z0-9-]+-deps$ ]]; then
    printf 'EVENTHUB_TEST_SUBNET is restricted to isolated test projects\n' >&2
    exit 2
  fi
  test_override=(-f packages/test-support/compose.subnet.yaml)
fi
case "$mode" in
  dev) override=compose.override.yaml ;;
  prod) override=compose.prod.yaml ;;
  *) printf 'Unknown MODE: %s\n' "$mode" >&2; exit 2 ;;
esac
if [[ "$action" == up && ! -e "$env_file" ]]; then
  cp -n .env.example "$env_file"
fi
[[ -f "$env_file" ]] || env_file=.env.example
dc=(docker compose --env-file "$env_file" -p "$project" -f compose.yaml -f "$override")
dc+=("${test_override[@]}")
if [[ -n "${TLS_CA_FILE:-}" ]]; then
  dc+=(-f compose.dependencies.ca.yaml)
fi

case "$action" in
  up) "${dc[@]}" up -d --build --wait --wait-timeout 120 ;;
  down) "${dc[@]}" down ;;
  ps) "${dc[@]}" ps ;;
  logs) "${dc[@]}" logs --tail=200 ;;
  reset)
    printf 'Deleting ALL test payments, tickets and messages in project %s\n' "$project"
    "${dc[@]}" down --volumes
    ;;
  calm|chaos-default)
    node --experimental-strip-types scripts/chaos.ts "$action" "$env_file" "$project" "$override" "${test_override[@]}"
    ;;
  *) printf 'Unknown command: %s\n' "$action" >&2; exit 2 ;;
esac
