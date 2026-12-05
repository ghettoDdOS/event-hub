#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."
project=${1:?Usage: check-fixture-cms-access.sh PROJECT HTTPS_PORT}
port=${2:?Usage: check-fixture-cms-access.sh PROJECT HTTPS_PORT}
env_file=${EVENTHUB_ENV_FILE:?Set EVENTHUB_ENV_FILE to the isolated stack env}
[[ $# == 2 && "$project" =~ ^eventhub-bootstrap[0-9]*-[a-z0-9-]+$ && "$port" =~ ^[0-9]{2,5}$ ]] || exit 2
set -a
# shellcheck disable=SC1090
source "$env_file"
set +a
if [[ "${PRODUCT_PROJECT:-}" != "$project" || "${DEPENDENCY_PROJECT:-}" != "$project-deps" ||
      "${EVENTHUB_INSTALL_FIXTURES:-}" != yes || "${CMS_DB_NAME:-}" != *_test ||
      "${CMS_HOST:-}" != cms.*.test || "${HTTPS_PORT:-}" != "$port" ||
      "${HTTPS_BIND:-127.0.0.1}" != 127.0.0.1 ]]; then
  echo 'Fixture ACL check requires an explicitly selected isolated bootstrap project and test database.' >&2
  exit 2
fi

service_id() {
  docker ps --filter "label=com.docker.compose.project=$project" \
    --filter "label=com.docker.compose.service=$1" --format '{{.ID}}'
}

cms=$(service_id cms-php)
db=$(service_id cms-db)
edge=$(service_id edge)
[[ "$cms" =~ ^[a-f0-9]+$ && "$db" =~ ^[a-f0-9]+$ && "$edge" =~ ^[a-f0-9]+$ ]]
docker inspect "$cms" "$db" "$edge" | jq -e --arg project "$project" --arg source "$PWD/apps/cms" --arg port "$port" '
  def owns($service; $volume; $path):
    any($service.Mounts[]; .Type == "volume" and .Name == ($project + "_" + $volume) and .Destination == $path);
  .[0] as $cms | .[1] as $db | .[2] as $edge |
  owns($cms; "cms-core"; "/var/www/html") and
  owns($cms; "cms-state"; "/var/lib/eventhub-cms") and
  owns($cms; "cms-upload"; "/var/www/html/upload") and
  owns($db; "cms-database"; "/var/lib/mysql") and
  ($cms.NetworkSettings.Networks | has($project + "_cms")) and
  ($edge.NetworkSettings.Networks | has($project + "_cms")) and
  any($cms.Mounts[]; .Type == "bind" and .Source == $source and .Destination == "/app") and
  ($edge.NetworkSettings.Ports | [.[][]? | {HostIp, HostPort}]) == [{"HostIp":"127.0.0.1", "HostPort":$port}]
' >/dev/null || {
  echo 'Fixture ACL check refused: unexpected mounts or listener.' >&2
  exit 2
}

docker exec -e EVENTHUB_FIXTURE_PASSWORD -e EVENTHUB_ACL_HTTPS_PORT="$port" "$cms" \
  php -d short_open_tag=1 /app/tests/Support/fixture-access-acceptance.php
