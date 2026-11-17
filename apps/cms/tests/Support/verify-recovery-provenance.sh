#!/usr/bin/env bash
set -euo pipefail

app=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
backup=$(realpath "${1:?Supply the private cold backup directory}" 2>/dev/null) || {
    echo 'Unrecognized backup provenance; restore forbidden' >&2; exit 1;
}
expected=079a5fea4f72db8cfc1a79e22de0a288681672e55cee22063bfcce906584ae7a
actual=$(sha256sum -- "$backup/SHA256SUMS" 2>/dev/null) || {
    echo 'Unrecognized backup provenance; restore forbidden' >&2; exit 1;
}
[[ "${actual%% *}" == "$expected" ]] || {
    echo 'Unrecognized backup provenance; restore forbidden' >&2; exit 1;
}
bash "$app/tests/Support/verify-recovery.sh" "$backup"
git -C "$app" merge-base --is-ancestor e34b4fc HEAD || {
    echo 'Backup baseline is not an ancestor of this checkout' >&2; exit 1;
}
paths=("$app/local" "$app/bootstrap" "$app/composer.lock" "$app/compose.yaml" "$app/docker/nginx.conf")
git -C "$app" diff --quiet e34b4fc -- "${paths[@]}" || {
    echo 'CMS runtime code or storage/image contract changed; review compatibility first' >&2; exit 1;
}
untracked=$(git -C "$app" ls-files --others --exclude-standard -- "${paths[@]}")
[[ -z "$untracked" ]] || {
    echo 'Untracked CMS runtime code requires compatibility review' >&2; exit 1;
}
echo 'Pinned backup provenance and current CMS runtime code/image/settings contract verified'
