# HTTP-контракты

Дополняет корневой `AGENTS.md`. Это YAML-only workspace с Redocly, без TS runtime.
Не добавляй фиктивный `typecheck` или unit-тесты, повторяющие OpenAPI schemas.

## Источники истины

`redocly.yaml` регистрирует три независимых API:

- `eventhub@v1` → `eventhub/openapi/openapi.yaml`.
- `payment-gateway@v1` → `payment-gateway/openapi/openapi.yaml`.
- `partner-api@v1` → `partner-api/openapi/openapi.yaml`.

Версию OAS читай в каждом source-файле; не выравнивай версии автоматически.
EventHub использует OAS 3.1.1 и Problem Details; двойники имеют собственные
форматы ошибок/auth. SMTP описан в корневом `docs/dependencies.md`, это не HTTP API.

## Изменения и проверки

- Сначала меняй source contract, затем backend/client/consumers и тесты.
  Пути и components остаются модульными через `$ref`.
- Сохраняй operationId и совместимость schemas/status/security, если задача
  явно не требует breaking change. Проверяй все references, не только один YAML.
- Не придумывай продуктовые endpoints по планам: текущий EventHub contract
  содержит технический API. CMS HTTP API пока не объявлен.
- Не дублируй wire-контракт Markdown-таблицами или рукописными TS типами.
  `eventhub/coverage.md` — traceability, не альтернативная wire-спецификация.
- Не отключай `recommended-strict`, `spec-strict-refs`, `no-unused-components`
  и не расширяй lint-ignore ради зелёного результата.

Из корня:

```sh
bun run --cwd packages/contracts lint
```

Команда проверяет все три API. После EventHub-изменения:

```sh
bun run --cwd packages/api-client generate
bun run generate:check
```

Проверь также реализацию и потребителей. Redocly не доказывает CORS, Secure
cookies, CSRF, bounded readiness или реальное соответствие сервера контракту:
это отдельные runtime-тесты.
