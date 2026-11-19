# API-клиент

Дополняет корневой `AGENTS.md`. Framework-neutral TypeScript source package:
Kubb генерирует types/Zod/fetch из EventHub OpenAPI, рукописный transport
обеспечивает безопасный browser/server интерфейс. Next.js/env-зависимостей нет.

## Владение и публичный API

- Source of truth — `../contracts/eventhub/openapi/openapi.yaml`.
- `src/generated/`, включая скрытую `.kubb/`, полностью принадлежит генератору
  и хранится в Git. Не редактируй и не форматируй output отдельно от codegen.
- `src/transport/`, `src/index.ts`, scripts/tests — рукописные.
  Не расширяй очищаемую генератором область на эти файлы.
- Public exports: `.` — factories/errors, `./types`, `./schemas`.
  Raw generated operations не экспортируются: success union не заменяет
  проверку конкретного HTTP-статуса. Не обходи transport через deep imports.
- Выбор schema по статусу, media type, JSON и empty-body checks остаются
  в transport; wire-типы/схемы не дублируются вручную.

## Transport guarantees

`baseURL` — HTTP(S) origin без credentials/path/query/fragment.
Browser использует credentials include; server передаёт только одну разрешённую
`eventhub_session`, прочие cookies отбрасывает, дубли отвергает.
Не допускай Cookie через общий headers object.
Все запросы no-store, без automatic redirects/retries, с поддержкой AbortSignal.
Переданный fetch обязан сохранять Request semantics; финальный чужой origin запрещён.
Server client создаётся в контексте запроса, не как global per-user singleton.

Ошибки нормализуются в `ApiClientError` (`problem`, `network`, `abort`, `schema`).
Не раскрывай raw response, URL, cookie, CSRF или исходное exception message.
Upstream field messages считаются внешними данными, не готовыми UI-текстами.
Node и Bun могут различаться в Request.credentials; transport acceptance
под Node нельзя заменить успешным Bun-only тестом.

## Команды и тесты

Из корня:

```sh
bun run --cwd packages/api-client generate
bun run --cwd packages/api-client generate:check
bun run --cwd packages/api-client typecheck
bun run --cwd packages/api-client test:unit
bun run --cwd packages/api-client fmt:check
```

`generate` сначала lint'ит OpenAPI, затем генерирует и форматирует output.
`generate:check` работает во временном каталоге ОС и сравнивает полный набор файлов
и байты, включая hidden/untracked; он не должен изменять source или index.
Сохраняй защиту временного output в `kubb.config.ts`.

Unit project — `api-client:unit`; compile-only consumer — `tests/consumer.ts`.
Изменение контракта требует freshness, transport/schema тестов и проверок Web
consumer. Реальный API smoke и browser HTTPS проверяются отдельно, не fetch-моком.
Подробности — `README.md`.
