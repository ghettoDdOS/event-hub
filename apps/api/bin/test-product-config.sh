#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../../.."
for mode in dev prod; do
  docker compose --env-file apps/api/.env.product.example -p eventhub-backend-configcheck -f compose.product.yaml -f "compose.product.$mode.yaml" config --format json |
    jq -e --arg mode "$mode" '
      (.services | keys == [
        "api", "api-http", "booking-expiry", "booking-expiry-scheduler", "booking-reschedules",
        "notifications", "participant-csv-cleanup", "payments", "postgres", "rabbitmq", "relay", "worker"
      ]) and
      (.volumes | keys == (if $mode == "prod" then ["api-participant-csv", "api-postgres", "api-rabbitmq", "api-technical-logs", "api-unleash-cache"] else ["api-postgres", "api-rabbitmq"] end)) and
      (.networks.product.internal == true) and (.networks.dependencies.external == true) and
      (.services.postgres.ports == null) and (.services.rabbitmq.ports == null) and
      (.services.api.environment | has("CMS_READ_KEY") and has("CMS_MEDIA_ORIGIN")) and
      (.services.worker.environment.CMS_READ_KEY == .services.api.environment.CMS_READ_KEY) and
      (.services["booking-reschedules"].environment.CMS_READ_KEY == .services.api.environment.CMS_READ_KEY) and
      (.services["booking-reschedules"].environment.CMS_API_URL == .services.api.environment.CMS_API_URL) and
      (.services.worker.environment.CMS_MEDIA_ORIGIN == .services.api.environment.CMS_MEDIA_ORIGIN) and
      (.services.api.environment.PAYMENT_NOTIFICATION_URL | endswith("/webhooks/gateway")) and
      (.services.worker.environment.PAYMENT_NOTIFICATION_URL == .services.api.environment.PAYMENT_NOTIFICATION_URL) and
      (.services.api.stop_signal == null and .services.worker.stop_signal == "SIGTERM") and
      (.services as $services | [
        ["relay", "app:background:relay-once", "--loop"],
        ["booking-expiry-scheduler", "app:booking:schedule-expiry", "--loop"],
        ["booking-expiry", "app:booking:consume-expiry"],
        ["booking-reschedules", "app:booking:consume-reschedules"],
        ["participant-csv-cleanup", "app:booking:cleanup-participant-csv", "--loop"],
        ["payments", "app:payments:consume"],
        ["notifications", "app:notifications:consume"]
      ] | all(. as [$name, $command, $option] |
        $services[$name].command == (["php", "bin/console", $command] +
          (if $option == null then [] else [$option] end) + ["--no-interaction"]) and
        $services[$name].stop_grace_period == "45s" and
        $services[$name].stop_signal == "SIGTERM" and
        $services[$name].ports == null and
        $services[$name].environment.APP_ENV == $services.api.environment.APP_ENV and
        ($services[$name].environment | has("UNLEASH_API_TOKEN") | not) and
        (if $mode == "prod" then $services[$name].read_only and
          ($services[$name].volumes | map(select(.source != "api-participant-csv"))) == $services.worker.volumes else
          $services[$name].build.target == "development" end)
      )) and
      (if $mode == "prod" then
        .services.api.build.target == "production" and
        .services.api.environment.APP_ENV == "prod" and
        .services.api.environment.APP_DEBUG == "0" and
        (.services.api.volumes | any(.source == "api-technical-logs" and .target == "/app/technical-logs")) and
        (.services.api.volumes | any(.source == "api-unleash-cache" and .target == "/app/unleash-cache")) and
        (.services.api.volumes | any(.source == "api-participant-csv" and .target == "/app/participant-csv")) and
        (.services["booking-reschedules"].volumes | any(.source == "api-participant-csv" and .target == "/app/participant-csv")) and
        (.services.api.environment.PARTICIPANT_CSV_DIRECTORY == "/app/participant-csv") and
        (.services["booking-reschedules"].environment.PARTICIPANT_CSV_DIRECTORY == "/app/participant-csv") and
        (.services["participant-csv-cleanup"].environment.PARTICIPANT_CSV_DIRECTORY == "/app/participant-csv") and
        (.services["participant-csv-cleanup"].volumes | any(.source == "api-participant-csv" and .target == "/app/participant-csv")) and
        (.services["api-http"].volumes | all(.source != "api-participant-csv")) and
        (.services.worker.volumes | all(.source != "api-unleash-cache")) and
        (.services.worker.environment | has("UNLEASH_API_TOKEN") | not) and
        (.services.api.environment.API_TECHNICAL_LOG_DIR == "/app/technical-logs") and
        (.services.worker.environment.API_TECHNICAL_LOG_RETENTION_DAYS == .services.api.environment.API_TECHNICAL_LOG_RETENTION_DAYS) and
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
      (.services | keys == [
        "api", "api-http", "booking-expiry", "booking-expiry-scheduler", "booking-reschedules",
        "cms-db", "cms-php", "cms-web", "edge", "notifications", "participant-csv-cleanup", "payments", "postgres", "rabbitmq", "relay", "web", "worker"
      ]) and
      (.volumes | keys == (["api-postgres", "api-rabbitmq", "cms-core", "cms-database", "cms-state", "cms-upload"] +
        (if $mode == "prod" then ["api-participant-csv", "api-technical-logs", "api-unleash-cache"] else [] end) | sort)) and
      (.services.api.deploy.replicas == 2) and
      (.services["api-http"].ports == null) and (.services["cms-web"].ports == null) and
      (.services["cms-db"].networks | keys == ["cms"]) and
      (.services["cms-php"].networks | keys == ["cms"]) and
      (.services["cms-web"].networks | keys == ["cms", "edge"]) and
      (.networks.cms.internal == true) and
      (.services.edge.networks.cms.aliases == ["cms.example.test", "api.eventhub.example.test"]) and
      (.services.edge.networks.dependencies.aliases == ["cms.example.test", "api.eventhub.example.test"]) and
      (.services.edge.ports[0].target == 8443) and
      (.services["cms-php"].volumes | any(.source == ($root + "/apps/cms/local") and .target == "/var/www/html/local" and .read_only)) and
      (.services["cms-php"].volumes | any(.source == ($root + "/apps/cms") and .target == "/app")) and
      (.services.web.environment.API_INTERNAL_URL == "http://api-http:8080") and
      (.services.edge.ports[0].host_ip == "127.0.0.1") and
      (if $mode == "prod" then
        .services.api.build.target == "production" and
        .services.api.environment.APP_ENV == "prod" and
        (.services.api.volumes | any(.source == "api-technical-logs" and .target == "/app/technical-logs")) and
        .services.web.build.target == "production" and
        .services.web.volumes == null
      else
        .services.api.build.target == "development" and
        .services.web.build.target == "development" and
        (.services.web.volumes | any(.target == "/workspace/apps/web"))
      end)
    '
done
TLS_CA_FILE="$PWD/infra/docker/tls/private-ca.ini" EDGE_HTTPS_PORT=29343 HTTPS_PORT=29343 \
  docker compose --env-file apps/api/.env.product.example --env-file apps/api/.env.product-full.example \
  -p eventhub-backend-configcheck -f compose.product.yaml -f compose.product.prod.yaml \
  -f compose.product.full.yaml -f compose.product.full.prod.yaml -f compose.product.full.ca.yaml \
  config --format json |
  jq -e '(.services.edge.ports[0].target == 29343) and
    (.services | [.api, .worker, ."booking-reschedules", ."cms-php"] | all(
      .environment.PHP_INI_SCAN_DIR == ":/etc/eventhub-php" and
      (.volumes | any(.target == "/etc/eventhub-tls/ca.pem" and .read_only))
    ))'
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
