#!/usr/bin/env bash
set -euo pipefail
umask 077

app=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
repo=$(git -C "$app" rev-parse --show-toplevel)
source_project=${CMS_PROJECT_NAME:?Choose the existing CMS runtime project explicitly}
restore_project=${2:?Supply a new eventhub-scaffold-bitrix-cms-recovery-SUFFIX project}
[[ "$source_project" =~ ^eventhub-scaffold-bitrix-cms-runtime[a-z0-9-]+$ ]] || {
    echo 'Refusing a source outside the existing CMS test runtime namespace' >&2; exit 1;
}
[[ "$restore_project" =~ ^eventhub-scaffold-bitrix-cms-recovery-[a-z0-9]+$ ]] || {
    echo 'Refusing a target outside the CMS recovery namespace' >&2; exit 1;
}
backup=$(realpath -m "${1:?Supply a new private backup directory outside the checkout}")
[[ "$backup" != "$repo" && "$backup" != "$repo/"* && ! -e "$backup" && ! -L "$backup" ]] || {
    echo 'Refusing an existing backup path or a path inside the checkout' >&2; exit 1;
}
: "${CMS_ENV_FILE:?Supply the existing private test runtime configuration}"
exec 9>"/tmp/$source_project.bootstrap.lock"
flock -n 9 || { echo 'Source bootstrap/recovery is already running' >&2; exit 1; }
exec 8>"/tmp/$restore_project.bootstrap.lock"
flock -n 8 || { echo 'Target bootstrap/recovery is already running' >&2; exit 1; }

image=quay.io/bitrix24/php@sha256:dd20f8d4cd02252c245e865bb1cc96b8fafae3592d3903c6df84c35e8acec7e2
database_image=quay.io/bitrix24/percona-server@sha256:2f479009a32b200e02687cc5343b4ac05926980a0f8033a1d3d487a3cfc6aa38
volumes=(cms-database cms-core cms-upload cms-state)
cms() { CMS_PROJECT_NAME="$source_project" bash "$app/bin/cms.sh" "$@"; }
restored() { CMS_PROJECT_NAME="$restore_project" bash "$app/bin/cms.sh" "$@"; }
probe() { "$1" compose exec -T cms-php php -d short_open_tag=1 /app/tests/Support/probe-persistence.php verify; }
wait_ready() {
    for ((attempt=0; attempt<90; attempt++)); do
        if "$1" ready >/dev/null 2>&1; then return 0; fi
        sleep 2
    done
    echo 'CMS readiness did not recover; preserve all volumes and protected logs' >&2
    return 1
}
helper() {
    docker run --rm --pull never --network none --read-only --user 0:0 \
        --label eventhub.worktree=scaffold-bitrix-cms \
        --label "eventhub.cms.recovery=$restore_project" "$@"
}
snapshot() {
    helper --mount "type=volume,src=$1,dst=/snapshot,readonly,volume-nocopy" \
        --mount "type=bind,src=$app/tests/Support/snapshot-volume.php,dst=/probe.php,readonly" \
        --entrypoint php "$image" /probe.php "$2"
}
assert_unused() {
    [[ -z "$(docker ps -q --filter "volume=$1")" ]] || {
        echo 'A snapshot volume is still mounted by a running container' >&2; return 1;
    }
}
assert_source_mounts() {
    local db php
    db=$(cms compose ps -a -q cms-db)
    php=$(cms compose ps -a -q cms-php)
    [[ -n "$db" && -n "$php" ]]
    [[ "$(docker inspect --format '{{.Config.Image}}' "$db")" == "$database_image" ]]
    [[ "$(docker inspect --format '{{.Config.Image}}' "$php")" == "$image" ]]
    [[ "$(docker inspect --format '{{range .Mounts}}{{if eq .Destination "/var/lib/mysql"}}{{.Name}}{{end}}{{end}}' "$db")" == "${source_project}_cms-database" ]]
    for entry in 'cms-core:/var/www/html' 'cms-upload:/var/www/html/upload' 'cms-state:/var/lib/eventhub-cms'; do
        [[ "$(docker inspect --format "{{range .Mounts}}{{if eq .Destination \"${entry#*:}\"}}{{.Name}}{{end}}{{end}}" "$php")" == "${source_project}_${entry%%:*}" ]]
    done
}
[[ -z "$(docker ps -aq --filter "label=com.docker.compose.project=$restore_project")" ]] || {
    echo 'Refusing pre-existing recovery containers' >&2; exit 1;
}
for volume in "${volumes[@]}"; do
    [[ "$(docker volume inspect --format '{{index .Labels "com.docker.compose.project"}}' "${source_project}_$volume")" == "$source_project" ]]
    if docker volume inspect "${restore_project}_$volume" >/dev/null 2>&1; then
        echo 'Refusing pre-existing recovery volumes' >&2; exit 1
    fi
done
assert_source_mounts
for service in cms-db cms-php cms-web; do
    id=$(cms compose ps -q "$service")
    [[ -n "$id" && "$(docker inspect --format '{{.State.Running}}' "$id")" == true ]]
done
cms ready
probe cms
mkdir -m 700 "$backup"
log="$backup/acceptance.log"
source_needs_up=0
restore_started=0
finish() {
    local code=$? restore_stopped=1
    trap - EXIT
    if ((restore_started)); then
        if ! restored compose stop --timeout 120 >>"$log" 2>&1; then
            restore_stopped=0
            code=1
            echo 'Recovery stop failed; refusing to run the original alongside it' >&2
        fi
    fi
    if ((source_needs_up && restore_stopped)); then
        if cms up >>"$log" 2>&1 && wait_ready cms && probe cms >>"$log" 2>&1; then
            echo 'Original runtime ready again; password and control data retained'
        else
            echo 'Original runtime needs attention; no volumes removed; inspect protected logs' >&2
            code=1
        fi
    fi
    echo "Protected cold backup and diagnostics: $backup"
    exit "$code"
}
trap finish EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

source_needs_up=1
cms compose stop --timeout 120 >>"$log" 2>&1
for service in cms-db cms-php cms-web; do
    id=$(cms compose ps -a -q "$service")
    [[ "$(docker inspect --format '{{.State.Status}}:{{.State.ExitCode}}:{{.State.OOMKilled}}' "$id")" == exited:0:false ]]
done
{
    printf 'source_project=%s\nrestore_project=%s\n' "$source_project" "$restore_project"
    printf 'php_image=%s\ndatabase_image=%s\n' "$image" "$database_image"
    printf 'git_revision=%s\n' "$(git -C "$app" rev-parse HEAD)"
    printf 'own_module_tree=%s\n' "$(git -C "$app" rev-parse HEAD:apps/cms/local)"
    printf 'own_bootstrap_tree=%s\n' "$(git -C "$app" rev-parse HEAD:apps/cms/bootstrap)"
    printf 'composer_lock_sha256=%s\n' "$(sha256sum "$app/composer.lock" | cut -d ' ' -f 1)"
    printf 'snapshot_utc=%s\n' "$(date -u +%FT%TZ)"
} >"$backup/runtime.txt"
for volume in "${volumes[@]}"; do
    assert_unused "${source_project}_$volume"
    snapshot "${source_project}_$volume" "${volume#cms-}" >"$backup/$volume.json" 2>>"$log"
    helper --mount "type=volume,src=${source_project}_$volume,dst=/snapshot,readonly,volume-nocopy" \
        --entrypoint tar "$image" -czpf - -C /snapshot . >"$backup/$volume.tar.gz" 2>>"$log"
    assert_unused "${source_project}_$volume"
done
(
    cd "$backup"
    sha256sum cms-{database,core,upload,state}.{tar.gz,json} runtime.txt >SHA256SUMS
)
bash "$app/tests/Support/verify-recovery.sh" "$backup"
echo 'Complete offline four-volume backup verified before down or restore'

cms down >>"$log" 2>&1
for volume in "${volumes[@]}"; do
    docker volume inspect "${source_project}_$volume" >/dev/null
done
cms up >>"$log" 2>&1
wait_ready cms
assert_source_mounts
probe cms
echo 'Ordinary down/up retained all four original volumes and control data'
cms compose stop --timeout 120 >>"$log" 2>&1

bash "$app/tests/Support/verify-recovery.sh" "$backup"
for volume in "${volumes[@]}"; do
    assert_unused "${source_project}_$volume"
    if docker volume inspect "${restore_project}_$volume" >/dev/null 2>&1; then
        echo 'Recovery target appeared concurrently; refusing to overwrite it' >&2; exit 1
    fi
    docker volume create \
        --label "com.docker.compose.project=$restore_project" \
        --label "com.docker.compose.volume=$volume" \
        "${restore_project}_$volume" >>"$log"
    helper --interactive --mount "type=volume,src=${restore_project}_$volume,dst=/snapshot,volume-nocopy" \
        --entrypoint sh "$image" -c 'test -z "$(ls -A /snapshot)" && tar -xzpf - -C /snapshot' \
        <"$backup/$volume.tar.gz" >>"$log" 2>&1
    snapshot "${restore_project}_$volume" "${volume#cms-}" >"$backup/$volume.restored.json" 2>>"$log"
    cmp --silent "$backup/$volume.json" "$backup/$volume.restored.json"
done
echo 'Restored four empty volumes: content hashes, ownership, modes, mtimes and symlinks match'
restore_started=1
restored up >>"$log" 2>&1
wait_ready restored
for service in cms-db cms-php; do
    id=$(restored compose ps -q "$service")
    [[ "$(docker inspect --format '{{index .Config.Labels "com.docker.compose.project"}}' "$id")" == "$restore_project" ]]
done
restored verify-admin
probe restored
restored compose exec -T cms-php php -d short_open_tag=1 vendor/bin/pest tests/Runtime/HttpTest.php
echo 'Cold restore acceptance passed; restored project will remain stopped with its volumes retained'
