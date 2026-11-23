#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../../.."
for mode in dev prod; do
  docker compose --env-file apps/api/.env.product.example -p eventhub-backend-configcheck -f compose.product.yaml -f "compose.product.$mode.yaml" config --format json |
    jq -e --arg mode "$mode" '
      (.services | length == 5) and (.volumes | length == 2) and
      (.networks.product.internal == true) and (.networks.dependencies.external == true) and
      (.services.postgres.ports == null) and (.services.rabbitmq.ports == null) and
      (.services.api.environment | has("CMS_READ_KEY") and has("CMS_MEDIA_ORIGIN")) and
      (.services.worker.environment.CMS_READ_KEY == .services.api.environment.CMS_READ_KEY) and
      (.services.worker.environment.CMS_MEDIA_ORIGIN == .services.api.environment.CMS_MEDIA_ORIGIN) and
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
for mode in dev prod; do
  docker compose --env-file apps/api/.env.product.example --env-file apps/api/.env.product-full.example \
    -p eventhub-backend-configcheck -f compose.product.yaml -f "compose.product.$mode.yaml" \
    -f compose.product.full.yaml -f "compose.product.full.$mode.yaml" config --format json |
    jq -e --arg mode "$mode" --arg root "$PWD" '
      (.services | keys == ["api", "api-http", "cms-db", "cms-php", "cms-web", "edge", "postgres", "rabbitmq", "web", "worker"]) and
      (.volumes | keys == ["api-postgres", "api-rabbitmq", "cms-core", "cms-database", "cms-state", "cms-upload"]) and
      (.services.api.deploy.replicas == 2) and
      (.services["api-http"].ports == null) and (.services["cms-web"].ports == null) and
      (.services["cms-db"].networks | keys == ["cms"]) and
      (.services["cms-php"].networks | keys == ["cms"]) and
      (.services["cms-web"].networks | keys == ["cms", "edge"]) and
      (.networks.cms.internal == true) and
      (.services["cms-php"].volumes | any(.source == ($root + "/apps/cms/local") and .target == "/var/www/html/local" and .read_only)) and
      (.services["cms-php"].volumes | any(.source == ($root + "/apps/cms") and .target == "/app")) and
      (.services.web.environment.API_INTERNAL_URL == "http://api-http:8080") and
      (.services.edge.ports[0].host_ip == "127.0.0.1") and
      (if $mode == "prod" then
        .services.api.build.target == "production" and
        .services.api.environment.APP_ENV == "prod" and
        .services.api.volumes == null and
        .services.web.build.target == "production" and
        .services.web.volumes == null
      else
        .services.api.build.target == "development" and
        .services.web.build.target == "development" and
        (.services.web.volumes | any(.target == "/workspace/apps/web"))
      end)
    '
done
for mode in dev prod; do
  MODE="$mode" PRODUCT_ENV_FILE=apps/api/.env.product.example \
    CMS_ENV_FILE=apps/api/.env.product-full.example bash scripts/product.sh config
done
for invalid in \
  API_HOST=api.unrelated.test \
  CMS_HOST=cms.eventhub.example.test \
  SESSION_COOKIE_DOMAIN=.example.test \
  WEB_ORIGIN=https://eventhub.example.test.evil.test:8443 \
  NEXT_PUBLIC_API_URL=http://api.eventhub.example.test:8443; do
  if env "$invalid" PRODUCT_ENV_FILE=apps/api/.env.product.example \
    CMS_ENV_FILE=apps/api/.env.product-full.example bash scripts/product.sh config; then
    echo "Full product accepted inconsistent hosts/origins: ${invalid%%=*}" >&2
    exit 1
  fi
done
guard_project="eventhub-product-guard-$$"
guard_log="$(mktemp /tmp/eventhub-product-guard-XXXXXXXX)"
trap 'rm -f "$guard_log"' EXIT
if PRODUCT_PROJECT="$guard_project" PRODUCT_ENV_FILE=apps/api/.env.product.example \
  CMS_ENV_FILE=apps/api/.env.product-full.example bash scripts/product.sh up >"$guard_log" 2>&1; then
  echo 'Full product initialized a missing CMS restore set.' >&2
  exit 1
fi
rg -q "Missing ${guard_project}_cms-database" "$guard_log"
[[ -z "$(docker volume ls --filter "label=com.docker.compose.project=$guard_project" --format '{{.Name}}')" ]]
docker compose --env-file .env.example -f compose.yaml -f compose.prod.yaml config --format json |
  jq -e '(.services | keys == ["mail-chaos", "mailpit", "partner-api", "payment-gateway", "toxiproxy"]) and (.volumes | keys == ["gateway-data", "mailpit-data", "partner-data"])'
