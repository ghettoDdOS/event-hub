#!/usr/bin/env bash
set -euo pipefail

app=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
if [[ "${1:-}" == test:unit ]]; then
    docker run --rm --network none --user "$(id -u):$(id -g)" \
        --label eventhub.worktree=scaffold-bitrix-cms \
        -v "$app:/app" -w /app --entrypoint php \
        quay.io/bitrix24/php@sha256:dd20f8d4cd02252c245e865bb1cc96b8fafae3592d3903c6df84c35e8acec7e2 \
        vendor/bin/pest --testsuite Unit
    exit
fi
env_file=$(realpath "${CMS_ENV_FILE:?Set CMS_ENV_FILE to a private absolute env file}")
fingerprint=$(printf '%s' "$app" | sha256sum)
project=${CMS_PROJECT_NAME:-eventhub-scaffold-bitrix-cms-${fingerprint:0:10}}
export CMS_UID=${CMS_UID:-$(id -u)}
export CMS_GID=${CMS_GID:-$(id -g)}
if [[ "${CMS_EXTERNAL_PRODUCT_COMPOSE:-no}" == yes ]]; then
    product_env=$(realpath "${PRODUCT_ENV_FILE:?Set PRODUCT_ENV_FILE for product Compose}")
    compose=(docker compose --env-file "$product_env" --env-file "$env_file" -p "$project"
        -f "$PWD/compose.product.yaml" -f "$PWD/compose.product.prod.yaml"
        -f "$PWD/compose.product.full.yaml" -f "$PWD/compose.product.full.prod.yaml")
    if [[ -n "${TLS_CA_FILE:-}" ]]; then
        compose+=(-f "$PWD/compose.product.full.ca.yaml")
    fi
else
    [[ "$project" =~ ^eventhub-scaffold-bitrix-cms-[a-z0-9-]+$ ]] || { echo 'Refusing a project outside this CMS worktree namespace' >&2; exit 1; }
    compose=(docker compose --env-file "$env_file" -p "$project" -f "$app/compose.yaml")
fi
php=("${compose[@]}" exec -T cms-php php -d short_open_tag=1 -d opcache.revalidate_freq=0 -d memory_limit=512M)
command=${1:-help}
case "$command" in
    volume-state)
        [[ "${CMS_EXTERNAL_PRODUCT_COMPOSE:-no}" == yes ]] || { echo 'volume-state requires product Compose' >&2; exit 2; }
        volumes=$(docker volume ls --filter "name=^${project}_cms-" --format '{{.Name}}')
        count=0
        for volume in cms-database cms-core cms-upload cms-state; do
            if [[ $'\n'"$volumes"$'\n' == *$'\n'"${project}_${volume}"$'\n'* ]]; then
                count=$((count + 1))
            fi
        done
        case "$count" in
            0) echo empty ;;
            4) echo existing ;;
            *) echo 'Incomplete CMS volume set; preserve existing volumes and contact the CMS owner.' >&2; exit 2 ;;
        esac
        ;;
    core-ready)
        "${php[@]}" -r '
            if (!is_file("/var/lib/eventhub-cms/ready") || is_file("/var/lib/eventhub-cms/install-started")) {
                fwrite(STDERR, "Unconfirmed CMS installation; preserve volumes and contact the CMS owner.\n");
                exit(2);
            }'
        "${php[@]}" /app/bootstrap/cms.php ready
        ;;
    tools-ready)
        "${php[@]}" -r 'exit(is_file("/app/vendor/autoload.php") && is_file("/var/lib/eventhub-cms/composer.phar") ? 0 : 1);'
        ;;
    bootstrap)
        exec 9>"/tmp/${project}.bootstrap.lock"
        flock -n 9 || { echo 'Another bootstrap for this project is running' >&2; exit 1; }
        artifact_input=${2:?Usage: cms.sh bootstrap /path/to/verified/start_encode.tar.gz}
        [[ -f "$artifact_input" && -r "$artifact_input" ]] || { echo 'Start artifact is not readable; no containers or volumes changed' >&2; exit 1; }
        artifact=$(realpath "$artifact_input")
        expected=ac3e80ba2f02d00b9a14a5f74423832154f5517f9e72cca4818529fba1ad2f01
        actual=$(sha256sum "$artifact")
        [[ "${actual%% *}" == "$expected" ]] || { echo 'Start artifact SHA-256 mismatch; no containers or volumes changed' >&2; exit 1; }
        "${compose[@]}" up -d cms-db cms-php
        "${compose[@]}" exec -T -u 0 cms-php sh -c 'mkdir -p /var/lib/eventhub-cms/tmp /var/lib/eventhub-cms/settings; chown -R "$1:$2" /var/lib/eventhub-cms /var/www/html/upload' -- "$CMS_UID" "$CMS_GID"
        ready=0
        for ((attempt=0; attempt<60; attempt++)); do
            if "${php[@]}" -r 'try {mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT); new mysqli(getenv("CMS_DB_HOST"), getenv("CMS_DB_USER"), getenv("CMS_DB_PASSWORD"), getenv("CMS_DB_NAME"));} catch (Throwable) {exit(1);}' >/dev/null 2>&1; then
                ready=1
                break
            fi
            sleep 1
        done
        [[ "$ready" == 1 ]] || { echo 'CMS database unavailable after 60 seconds; existing data retained' >&2; exit 1; }
        state=$("${php[@]}" /app/bootstrap/cms.php preflight)
        if [[ "$state" == empty ]]; then
            "${compose[@]}" exec -T cms-php sh -c 'touch /var/lib/eventhub-cms/install-started; chmod 600 /var/lib/eventhub-cms/install-started'
            "${compose[@]}" cp "$artifact" cms-php:/var/lib/eventhub-cms/start.tar.gz
            "${php[@]}" /app/bootstrap/cms.php artifact /var/lib/eventhub-cms/start.tar.gz
            "${compose[@]}" exec -T -u 0 cms-php sh -c 'tar -xzf /var/lib/eventhub-cms/start.tar.gz --exclude=local --exclude=upload -C /var/www/html; chown -R "$1:$2" /var/www/html/bitrix; find /var/www/html -maxdepth 1 -type f -exec chown "$1:$2" {} +; chown "$1:$2" /var/www/html' -- "$CMS_UID" "$CMS_GID"
            complete=0
            for ((stage=0; stage<100; stage++)); do
                result=$("${php[@]}" /app/bootstrap/install-step.php)
                printf '%s\n' "$result"
                if [[ "$result" == CORE_INSTALL_STAGES_COMPLETE ]]; then
                    complete=1
                    break
                fi
            done
            [[ "$complete" == 1 ]] || { echo 'Partial installation: stage limit reached; volumes retained, explicit recovery required' >&2; exit 1; }
            "${compose[@]}" exec -T cms-php php -r 'unlink("/var/lib/eventhub-cms/install-started");'
        fi
        "${compose[@]}" exec -T cms-php php /app/bootstrap/finalize-files.php
        "${php[@]}" /app/bootstrap/cms.php configure
        "${php[@]}" /app/bootstrap/cms.php ready
        "${compose[@]}" exec -T cms-php sh -c 'touch /var/lib/eventhub-cms/ready'
        ;;
    up) "${compose[@]}" up -d ;;
    down) "${compose[@]}" down ;;
    stop) "${compose[@]}" stop ;;
    ready) "${php[@]}" /app/bootstrap/cms.php ready ;;
    content-ready) "${php[@]}" /app/bootstrap/cms.php content-ready ;;
    verify-admin) "${php[@]}" /app/bootstrap/cms.php verify-admin ;;
    fixtures)
        "${compose[@]}" exec -T -e EVENTHUB_FIXTURE_PASSWORD="${EVENTHUB_FIXTURE_PASSWORD:?Set EVENTHUB_FIXTURE_PASSWORD}" \
            cms-php php -d short_open_tag=1 /app/bootstrap/fixtures.php
        ;;
    migrations)
        shift
        "${compose[@]}" exec -T -e CMS_ALLOW_DEMO_CONTENT="${CMS_ALLOW_DEMO_CONTENT:-}" \
            -e EVENTHUB_INSTALL_FIXTURES="${EVENTHUB_INSTALL_FIXTURES:-}" cms-php \
            php -d short_open_tag=1 -d opcache.revalidate_freq=0 -d memory_limit=512M /app/bootstrap/migrations.php "$@"
        ;;
    test:unit|test:integration|test:runtime|test|lint|format:check|format)
        "${php[@]}" /var/lib/eventhub-cms/composer.phar "$command"
        ;;
    install-tools)
        composer=$(realpath "${2:?Supply a verified official composer.phar}")
        if [[ "${CMS_EXTERNAL_PRODUCT_COMPOSE:-no}" == yes ]]; then
            # Only dependency installation needs registry egress; CMS PHP stays internal.
            image=$("${compose[@]}" config --images cms-php)
            docker run --rm --network "${DEPENDENCY_NETWORK:?Set the product dependency network}" \
                --label "com.docker.compose.project=$project" --user "$CMS_UID:$CMS_GID" \
                --mount "type=bind,src=$app,dst=/app" \
                --mount "type=bind,src=$composer,dst=/tmp/composer.phar,readonly" \
                --env COMPOSER_HOME=/tmp/composer --entrypoint php --workdir /app "$image" \
                /tmp/composer.phar install --no-interaction --no-dev --prefer-dist
            "${compose[@]}" cp "$composer" cms-php:/var/lib/eventhub-cms/composer.phar
        else
            "${compose[@]}" cp "$composer" cms-php:/var/lib/eventhub-cms/composer.phar
            "${php[@]}" /var/lib/eventhub-cms/composer.phar install --no-interaction
        fi
        ;;
    reset)
        [[ "${2:-}" == "$project" ]] || { echo "Explicit destructive reset requires: cms.sh reset $project" >&2; exit 1; }
        "${compose[@]}" down --volumes
        ;;
    compose) shift; "${compose[@]}" "$@" ;;
    *) echo 'Commands: bootstrap ARTIFACT, up, ready, content-ready, verify-admin, migrations install|up|list|config|demo, stop, down, reset PROJECT, install-tools COMPOSER, test[:unit|:integration|:runtime], lint, format[:check], compose ARGS' ;;
esac
