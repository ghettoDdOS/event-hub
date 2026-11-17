#!/usr/bin/env bash
set -euo pipefail
umask 077

support=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
fixture=$(mktemp -d /tmp/eventhub-cms-recovery-guards.XXXXXX)
trap 'rm -rf -- "$fixture"' EXIT
mkdir -m 700 "$fixture/set" "$fixture/content"
printf 'synthetic recovery fixture\n' >"$fixture/content/control"
volumes=(cms-database cms-core cms-upload cms-state)
for volume in "${volumes[@]}"; do
    tar -czpf "$fixture/set/$volume.tar.gz" -C "$fixture/content" .
    printf '{}\n' >"$fixture/set/$volume.json"
done
printf 'synthetic=true\n' >"$fixture/set/runtime.txt"
manifest() {
    (cd "$fixture/set"; sha256sum cms-{database,core,upload,state}.{tar.gz,json} runtime.txt >SHA256SUMS)
}
reject() {
    local diagnostic=$1
    shift
    if "$@" >"$fixture/output" 2>&1; then
        echo "FAIL: accepted $diagnostic" >&2; exit 1
    fi
    if ! rg -q -- "$diagnostic" "$fixture/output"; then
        echo "FAIL: wrong refusal for $diagnostic" >&2; exit 1
    fi
}
verify() { bash "$support/verify-recovery.sh" "$fixture/set"; }
manifest
verify
chmod 644 "$fixture/set/SHA256SUMS"
reject 'checksum manifest.*private' verify
chmod 600 "$fixture/set/SHA256SUMS"
mv "$fixture/set/cms-state.tar.gz" "$fixture/saved.tar.gz"
reject 'cms-state.tar.gz missing' verify
mv "$fixture/saved.tar.gz" "$fixture/set/cms-state.tar.gz"
printf 'changed\n' >>"$fixture/set/cms-state.json"
reject 'checksum mismatch' verify
manifest
mv "$fixture/set/cms-state.tar.gz" "$fixture/saved.tar.gz"
printf 'not gzip\n' >"$fixture/set/cms-state.tar.gz"
manifest
reject 'not in gzip format' verify
mv "$fixture/saved.tar.gz" "$fixture/set/cms-state.tar.gz"
manifest
printf '%064d  unexpected\n' 0 >>"$fixture/set/SHA256SUMS"
reject 'Unexpected cold backup checksum inventory' verify
manifest
chmod 755 "$fixture/set"
reject 'directory must be private' verify
chmod 700 "$fixture/set"
verify
reject 'Unrecognized backup provenance' bash "$support/verify-recovery-provenance.sh" "$fixture/set"
reject 'product acceptance namespace' bash "$support/stage-product-restore.sh" --check "$fixture/set" foreign
reject 'Explicit offline stage confirmation' bash "$support/stage-product-restore.sh" --stage \
    "$fixture/set" eventhub-scaffold-bitrix-cms-product-acceptance-guards "$fixture/diagnostics"
reject 'Unknown restore action' bash "$support/stage-product-restore.sh" --up "$fixture/set" \
    eventhub-scaffold-bitrix-cms-product-acceptance-guards
reject 'diagnostics outside the source backup' env \
    CMS_STAGE_RESTORE_CONFIRM=eventhub-scaffold-bitrix-cms-product-acceptance-guards \
    bash "$support/stage-product-restore.sh" --stage "$fixture/set" \
    eventhub-scaffold-bitrix-cms-product-acceptance-guards "$fixture/set/new-diagnostics"
[[ ! -e "$fixture/diagnostics" ]] || { echo 'FAIL: refusal created diagnostics' >&2; exit 1; }
[[ ! -e "$fixture/set/new-diagnostics" ]] || { echo 'FAIL: refusal changed backup' >&2; exit 1; }

git -c init.defaultBranch=main init --quiet "$fixture/git-repo"
git -C "$fixture/git-repo" -c user.name='CMS guard fixture' \
    -c user.email=cms-guards@example.test -c commit.gpgsign=false \
    commit --quiet --allow-empty -m 'test: synthetic guard fixture'
git -C "$fixture/git-repo" worktree add --quiet --detach "$fixture/git-worktree"
[[ -f "$fixture/git-worktree/.git" ]]
for checkout in "$fixture/git-repo" "$fixture/git-worktree"; do
    mkdir -m 700 "$checkout/existing"
    reject 'diagnostics inside a Git worktree' env \
        CMS_STAGE_RESTORE_CONFIRM=eventhub-scaffold-bitrix-cms-product-acceptance-guards \
        bash "$support/stage-product-restore.sh" --stage "$fixture/set" \
        eventhub-scaffold-bitrix-cms-product-acceptance-guards "$checkout/existing/new/diagnostics"
    [[ ! -e "$checkout/existing/new" ]] || { echo 'FAIL: refusal changed a Git worktree' >&2; exit 1; }
done
reject 'inside the checkout' env \
    CMS_STAGE_RESTORE_CONFIRM=eventhub-scaffold-bitrix-cms-product-acceptance-guards \
    bash "$support/stage-product-restore.sh" --stage "$fixture/set" \
    eventhub-scaffold-bitrix-cms-product-acceptance-guards "$support/new-diagnostics"
reject 'Unrecognized backup provenance' env \
    CMS_STAGE_RESTORE_CONFIRM=eventhub-scaffold-bitrix-cms-product-acceptance-guards \
    bash "$support/stage-product-restore.sh" --stage "$fixture/set" \
    eventhub-scaffold-bitrix-cms-product-acceptance-guards "$fixture/outside/new-diagnostics"
[[ ! -e "$fixture/outside" ]] || { echo 'FAIL: refusal created external diagnostics' >&2; exit 1; }

reject 'source outside' env CMS_PROJECT_NAME=foreign CMS_ENV_FILE=/dev/null \
    bash "$support/check-recovery.sh" "$fixture/new" eventhub-scaffold-bitrix-cms-recovery-guards
reject 'target outside' env CMS_PROJECT_NAME=eventhub-scaffold-bitrix-cms-runtime1 \
    CMS_ENV_FILE=/dev/null bash "$support/check-recovery.sh" "$fixture/new" foreign
reject 'existing backup path' env CMS_PROJECT_NAME=eventhub-scaffold-bitrix-cms-runtime1 \
    CMS_ENV_FILE=/dev/null bash "$support/check-recovery.sh" "$fixture/set" \
    eventhub-scaffold-bitrix-cms-recovery-guards
echo 'Recovery guards passed: private complete set, corruption and namespace/path refusals'
