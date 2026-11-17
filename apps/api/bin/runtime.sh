#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
image="${API_IMAGE:-eventhub-scaffold-backend-php:8.5.12}"
options=(--rm --user "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer -e 'APP_RUNTIME_OPTIONS={"dotenv_path":".env.example"}' -v "$PWD:/app")
if [[ -n "${API_DOCKER_NETWORK:-}" ]]; then options+=(--network "$API_DOCKER_NETWORK"); fi
if [[ -n "${API_ENV_FILE:-}" ]]; then options+=(--env-file "$API_ENV_FILE"); fi
docker run "${options[@]}" "$image" "$@"
