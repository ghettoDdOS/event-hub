#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../../.."
for mode in dev prod; do
  docker compose --env-file apps/api/.env.product.example -p eventhub-backend-configcheck -f compose.product.yaml -f "compose.product.$mode.yaml" config --format json |
    jq -e --arg mode "$mode" '
      (.services | length == 5) and (.volumes | length == 2) and
      (.networks.product.internal == true) and (.networks.dependencies.external == true) and
      (.services.postgres.ports == null) and (.services.rabbitmq.ports == null) and
      (if $mode == "prod" then
        .services.api.build.target == "production" and
        .services.api.environment.APP_ENV == "prod" and
        .services.api.environment.APP_DEBUG == "0" and
        .services.api.volumes == null and
        .services.api.tmpfs == ["/tmp", "/app/var:uid=33,gid=33,mode=0750"] and
        .services.worker.tmpfs == ["/tmp", "/app/var:uid=33,gid=33,mode=0750"]
      else
        .services.api.build.target == "development" and
        .services.api.environment.APP_ENV == "dev" and
        (.services.api.volumes | length == 1)
      end)
    '
done
docker compose --env-file .env.example -f compose.yaml -f compose.prod.yaml config --format json |
  jq -e '(.services | keys == ["mail-chaos", "mailpit", "partner-api", "payment-gateway", "toxiproxy"]) and (.volumes | keys == ["gateway-data", "mailpit-data", "partner-data"])'
