#!/usr/bin/env bash
set -euo pipefail
umask 077

support=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
app=$(cd -- "$support/../.." && pwd)
repo=$(git -C "$app" rev-parse --show-toplevel)
action=${1:?Expected --check or --stage}
case "$action" in --check|--stage) ;; *) echo 'Unknown restore action; only offline operations exist' >&2; exit 1 ;; esac
backup=${2:?Supply the trusted private cold backup directory}
project=${3:?Choose a new product acceptance project}
[[ "$project" =~ ^eventhub-scaffold-bitrix-cms-product-acceptance-[a-z0-9]+$ ]] || {
    echo 'Refusing a target outside the product acceptance namespace' >&2; exit 1;
}
if [[ "$action" == --stage ]]; then
    [[ "${CMS_STAGE_RESTORE_CONFIRM:-}" == "$project" ]] || {
        echo 'Explicit offline stage confirmation must match the target project' >&2; exit 1;
    }
    diagnostics=$(realpath -m "${4:?Choose a new private diagnostics directory outside Git}")
    [[ "$diagnostics" != "$repo" && "$diagnostics" != "$repo/"* && ! -e "$diagnostics" && ! -L "$diagnostics" ]] || {
        echo 'Refusing existing diagnostics or a path inside the checkout' >&2; exit 1;
    }
    ancestor=$diagnostics
    while [[ ! -e "$ancestor" ]]; do
        ancestor=$(dirname -- "$ancestor")
    done
    if git -C "$ancestor" rev-parse --git-dir >/dev/null 2>&1; then
        echo 'Refusing diagnostics inside a Git worktree or repository metadata' >&2; exit 1;
    fi
    source_backup=$(realpath "$backup")
    [[ "$diagnostics" != "$source_backup" && "$diagnostics" != "$source_backup/"* ]] || {
        echo 'Choose diagnostics outside the source backup' >&2; exit 1;
    }
fi
bash "$support/verify-recovery-provenance.sh" "$backup"
backup=$(realpath "$backup")
image=quay.io/bitrix24/php@sha256:dd20f8d4cd02252c245e865bb1cc96b8fafae3592d3903c6df84c35e8acec7e2
volumes=(cms-database cms-core cms-upload cms-state)
assert_absent() {
    local containers existing
    containers=$(docker ps -aq --filter "label=com.docker.compose.project=$project")
    existing=$(docker volume ls --filter "name=${project}_" --format '{{.Name}}')
    [[ -z "$containers" && -z "$existing" ]] || {
        echo 'Refusing pre-existing product target containers or volumes' >&2; return 1;
    }
}
assert_absent
docker image inspect "$image" >/dev/null
if [[ "$action" == --check ]]; then
    echo "Offline restore prerequisites ready: $project; no resources created or CMS started"
    exit 0
fi
exec 9>"/tmp/$project.bootstrap.lock"
flock -n 9 || { echo 'Target bootstrap/recovery is already running' >&2; exit 1; }
assert_absent
mkdir -m 700 "$diagnostics"
log="$diagnostics/staging.log"
tag=$(printf '%s:%s' "$diagnostics" "$$" | sha256sum)
tag=${tag%% *}
finish() {
    local code=$?
    trap - EXIT
    if ((code)); then
        echo 'Offline stage failed; partial target and private diagnostics retained; do not start CMS' >&2
    fi
    echo "Private staging diagnostics: $diagnostics"
    exit "$code"
}
trap finish EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
helper() {
    docker run --rm --pull never --network none --read-only --user 0:0 \
        --label eventhub.worktree=scaffold-bitrix-cms \
        --label "eventhub.cms.staging=$tag" "$@"
}
for volume in "${volumes[@]}"; do
    docker volume create --label "com.docker.compose.project=$project" \
        --label "com.docker.compose.volume=$volume" --label "eventhub.cms.staging=$tag" \
        "${project}_$volume" >>"$log" 2>&1
    [[ "$(docker volume inspect --format '{{index .Labels "eventhub.cms.staging"}}' "${project}_$volume")" == "$tag" ]]
    helper --interactive --mount "type=volume,src=${project}_$volume,dst=/snapshot,volume-nocopy" \
        --entrypoint sh "$image" -c 'test -z "$(ls -A /snapshot)" && tar --numeric-owner -xzpf - -C /snapshot' \
        <"$backup/$volume.tar.gz" >>"$log" 2>&1
    helper --mount "type=volume,src=${project}_$volume,dst=/snapshot,readonly,volume-nocopy" \
        --mount "type=bind,src=$support/snapshot-volume.php,dst=/probe.php,readonly" \
        --entrypoint php "$image" /probe.php "${volume#cms-}" \
        >"$diagnostics/$volume.json" 2>>"$log"
    cmp --silent "$backup/$volume.json" "$diagnostics/$volume.json"
done
echo "Offline four-volume restore verified: $project; original untouched, CMS not started"
