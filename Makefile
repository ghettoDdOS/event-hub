PROJECT ?= eventhub-dependencies
ENV_FILE ?= .env
MODE ?= dev

.PHONY: up down ps logs reset calm chaos-default smoke test-doubles contracts-check
up down ps logs reset calm chaos-default:
	@PROJECT="$(PROJECT)" ENV_FILE="$(ENV_FILE)" MODE="$(MODE)" bash scripts/dependencies.sh $@

smoke:
	@bash scripts/smoke.sh

test-doubles:
	@bun run test:integration

contracts-check:
	@bun run --cwd packages/contracts lint
