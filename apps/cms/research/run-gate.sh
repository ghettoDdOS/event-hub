#!/usr/bin/env bash
set -euo pipefail

# Disposable research, no reset or existing installation support.
suffix=${1:?Usage: run-gate.sh unique-suffix artifact.tar.gz external-env-file}
artifact=$(realpath "${2:?artifact required}")
env_file=$(realpath "${3:?external env file required}")
[[ "$suffix" =~ ^[a-z0-9-]+$ ]] || { echo 'Invalid project suffix' >&2; exit 1; }
project="eventhub-scaffold-bitrix-cms-$suffix"
research_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
compose=(docker compose --env-file "$env_file" -p "$project" -f "$research_dir/gate.compose.yaml")
expected=ac3e80ba2f02d00b9a14a5f74423832154f5517f9e72cca4818529fba1ad2f01
actual=$(sha256sum "$artifact")
[[ "${actual%% *}" == "$expected" ]] || { echo 'Start artifact SHA-256 mismatch' >&2; exit 1; }
if docker volume inspect "${project}_site" >/dev/null 2>&1 || docker volume inspect "${project}_database" >/dev/null 2>&1; then
    echo 'Gate requires a new project with absent site/database volumes; nothing was reset.' >&2
    exit 1
fi
"${compose[@]}" up -d
"${compose[@]}" cp "$artifact" php:/tmp/start_encode.tar.gz
"${compose[@]}" exec -T -u 0 php sh -c 'tar -xzf /tmp/start_encode.tar.gz -C /var/www/html && chown -R 979:979 /var/www/html'
ready=0
for ((attempt=0; attempt<60; attempt++)); do
    if "${compose[@]}" exec -T php php -r 'try {mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT); new mysqli("db", "cms_gate", getenv("CMS_GATE_DB_PASSWORD"), "cms_gate");} catch (Throwable) {exit(1);}' >/dev/null 2>&1; then
        ready=1
        break
    fi
    sleep 1
done
[[ "$ready" == 1 ]] || { echo 'Gate database did not become available' >&2; exit 1; }
complete=0
for ((stage=0; stage<100; stage++)); do
    result=$("${compose[@]}" exec -T php php -d short_open_tag=1 -d opcache.revalidate_freq=0 -d memory_limit=512M /research/probe-installer.php auto)
    printf '%s\n' "$result"
    if [[ "$result" == 'CORE_INSTALL_STAGES_COMPLETE' ]]; then
        complete=1
        break
    fi
done
[[ "$complete" == 1 ]] || { echo 'Installer did not finish within bounded stages' >&2; exit 1; }
"${compose[@]}" exec -T php php -d short_open_tag=1 -d opcache.revalidate_freq=0 -d memory_limit=512M /research/verify-core.php
"${compose[@]}" stop
