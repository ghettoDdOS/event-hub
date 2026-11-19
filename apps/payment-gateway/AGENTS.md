# Платёжный двойник

Дополняет корневой `AGENTS.md`. CommonJS Node.js runtime на стандартной библиотеке
и `packages/mock-support`. Реальных платежей здесь нет.
Контракт — `../../packages/contracts/payment-gateway/openapi/openapi.yaml`.

## Поведение

- Сохраняй Basic auth, wire-форматы денег и ошибок, payment/refund lifecycle.
  Расчёты ведутся в целых копейках; не заменяй их floating-point арифметикой рублей.
- Idempotency-Key связан с scope и исходным телом запроса; сохраняй проверку
  повторного ключа с другим payload и конкурентных запросов.
- Различай timeout до commit и после commit; потеря ответа не означает неуспех.
- Webhook имеет подпись, стабильную идентичность события, retries, дубли и задержки.
  Persisted outbox и idempotency state должны переживать штатный restart.
  Не ускоряй production алгоритм двойника ради тестов.
- `GATEWAY_PUBLIC_URL` — browser URL, callback URL должен быть достижим из
  контейнера. `localhost` контейнера не адресует хост.
- `/_admin/*` и `v1/test/*` — тестовые средства, не продуктовая интеграция.
  Не публикуй admin routes наружу.
- Существующий runtime остаётся CommonJS JS; новые tests/tooling — TypeScript.

## Проверки

Из корня:

```sh
bun run --cwd apps/payment-gateway typecheck
bun run --cwd apps/payment-gateway test
bun run lint:contracts
```

`tests/gateway.test.ts` и `tests/webhooks.test.ts` запускают Docker integration
с уникальными project names. Webhook receiver находится в их Docker-сети,
не на хосте оператора; firewall/hosts не меняются.
Fault profiles делай детерминированными через rate 0/1 и восстанавливай в cleanup.
Реальные backoff интервалы занимают время — это не повод включать retries тестов.
При изменении lifecycle/store проверяй persistence, concurrency и idempotency;
при изменении delivery — подпись, ack, повтор, duplicate и restart.
Подробнее — `../../docs/dependencies.md`.
