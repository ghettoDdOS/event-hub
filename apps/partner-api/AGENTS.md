# Партнёрский двойник

Дополняет корневой `AGENTS.md`. CommonJS Node.js runtime без сторонних
runtime-зависимостей. Это тестовый внешний партнёр, не продуктовый API.
HTTP-контракт — `../../packages/contracts/partner-api/openapi/openapi.yaml`.

## Поведение

- Сохраняй `X-Api-Key` auth, форматы ошибок, ticket lifecycle и lookup по order.
- Повторная выдача может намеренно создать второй билет; не исправляй этот
  chaos-сценарий добавлением глобальной идемпотентности.
- Различай timeout до commit и после commit. Отсутствие ответа не означает
  отсутствие билета/отмены; тесты проверяют результат последующим чтением.
- JSON state переживает штатный restart; общие store/router/chaos утилиты —
  в `packages/mock-support/common.js`, не дублируй их здесь.
- `/_admin/*` не авторизованы и доступны только в изолированном тестовом стенде;
  не публикуй их наружу и не используй как продуктовые операции.
- Сохраняй CommonJS JS существующего runtime. Новые tests/tooling — TypeScript.

## Проверки

Из корня:

```sh
bun run --cwd apps/partner-api typecheck
bun run --cwd apps/partner-api test
bun run lint:contracts
```

`tests/partner.test.ts` — Docker integration, использующая
`packages/test-support`. Для новых fault-сценариев задавай rate 0/1 и восстанавливай
предыдущий профиль в cleanup, не маскируй отказы случайными retries.
Проверь auth/validation, выдачу/чтение/отмену, duplicates и оба timeout outcomes
при изменении соответствующей логики.
Подробнее — `../../docs/dependencies.md`.
