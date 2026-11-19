#!/usr/bin/env bash
set -euo pipefail
: "${PREFLIGHT_DOCKER:?}" "${PREFLIGHT_TMP:?}" "${PREFLIGHT_PROJECT:?}"
if [[ "$#" == 3 && "$1" == volume && "$2" == inspect ]]; then
  case "$3" in
    "${PREFLIGHT_PROJECT}_cms-database"|"${PREFLIGHT_PROJECT}_cms-core"|\
    "${PREFLIGHT_PROJECT}_cms-upload"|"${PREFLIGHT_PROJECT}_cms-state") exit 0 ;;
  esac
fi
if [[ "$1" == compose ]]; then
  shift
  project=
  while [[ "$#" -gt 0 ]]; do
    case "$1" in
      --env-file|-f) shift 2 ;;
      -p) project="$2"; shift 2 ;;
      *) break ;;
    esac
  done
  if [[ "$project" == "$PREFLIGHT_PROJECT" ]]; then
    if [[ "$*" == 'config --format json' ]]; then
      cat "$PREFLIGHT_TMP/product.json"
      exit 0
    fi
    if [[ "${1:-}" == run ]]; then
      shift
      exec timeout --kill-after=5s 15s "$PREFLIGHT_DOCKER" compose \
        -p "$PREFLIGHT_PROJECT" -f "$PREFLIGHT_TMP/runtime.json" \
        run --pull never "$@"
    fi
  elif [[ "$project" == "${PREFLIGHT_PROJECT}-deps" &&
    "$*" == 'up -d --build --wait --wait-timeout 120' ]]; then
    touch "$PREFLIGHT_TMP/dependencies-reached"
    exit 73
  fi
fi
echo 'Unexpected Docker call; refusing to run any product/dependency lifecycle.' >&2
exit 99
