#!/usr/bin/env bash
set -euo pipefail
umask 077

backup=$(realpath "${1:?Supply the private cold backup directory}")
volumes=(cms-database cms-core cms-upload cms-state)
[[ -d "$backup" && ! -L "$backup/SHA256SUMS" && -f "$backup/SHA256SUMS" ]] || {
    echo 'Incomplete cold backup: checksum manifest missing' >&2
    exit 1
}
[[ "$(stat -c %a "$backup")" == 700 ]] || {
    echo 'Cold backup directory must be private (0700)' >&2; exit 1;
}
[[ "$(stat -c %a "$backup/SHA256SUMS")" == 600 ]] || {
    echo 'Cold backup checksum manifest must be private (0600)' >&2; exit 1;
}
for volume in "${volumes[@]}"; do
    for file in "$volume.tar.gz" "$volume.json"; do
        [[ -f "$backup/$file" && -s "$backup/$file" && ! -L "$backup/$file" && "$(stat -c %a "$backup/$file")" == 600 ]] || {
            echo "Incomplete cold backup: $file missing or not a regular private artifact" >&2
            exit 1
        }
    done
done
[[ -f "$backup/runtime.txt" && -s "$backup/runtime.txt" && ! -L "$backup/runtime.txt" && "$(stat -c %a "$backup/runtime.txt")" == 600 ]] || {
    echo 'Incomplete cold backup: runtime metadata missing' >&2
    exit 1
}
expected=$(printf '%s\n' cms-{database,core,upload,state}.{tar.gz,json} runtime.txt | sort)
actual=$(sed -n 's/^[a-f0-9]\{64\}  //p' "$backup/SHA256SUMS" | sort)
[[ "$actual" == "$expected" && $(wc -l < "$backup/SHA256SUMS") == 9 ]] || {
    echo 'Unexpected cold backup checksum inventory' >&2
    exit 1
}
(
    cd "$backup"
    sha256sum --check --status SHA256SUMS
) || { echo 'Cold backup checksum mismatch; restore forbidden' >&2; exit 1; }
for volume in "${volumes[@]}"; do
    tar -tzf "$backup/$volume.tar.gz" >/dev/null
done
echo 'Cold backup verified: all four archives, inventories, metadata and SHA-256 checks'
