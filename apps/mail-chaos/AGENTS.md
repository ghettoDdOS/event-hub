# Почтовые сбои

Дополняет корневой `AGENTS.md`. Это CommonJS Node.js контроллер Toxiproxy перед
Mailpit, не HTTP-сервис. У него нет `/health`; не добавляй фиктивный endpoint.
Runtime использует стандартную библиотеку Node и `packages/mock-support`.

## Поведение

- SMTP приложения идёт через `smtp:1025`, не напрямую в `mailpit:1025`.
- Контроллер ждёт Toxiproxy, настраивает downstream latency toxic `slow` и
  периодически имитирует outage выключением proxy.
- Reconcile восстанавливает proxy/toxic после рестарта Toxiproxy, но не должен
  включать существующий proxy, выключенный вручную или outage loop.
  Начальная инициализация при старте контроллера включает proxy — это другое поведение.
- `make calm` останавливает контроллер, иначе удалённый `slow` будет восстановлен.
  `make chaos-default` возвращает профиль; операторский `.env` не переписывается.
- Не меняй вероятности, тайминги, env defaults или cleanup попутно.
  Существующий runtime сохраняет CommonJS JS, новые тесты/оснастка — TypeScript.

## Проверки

Из корня:

```sh
bun run --cwd apps/mail-chaos typecheck
bun run --cwd apps/mail-chaos test
```

Тест в `tests/mail-chaos.test.ts` — Docker integration с отдельным project,
проверяет рестарт и сохранение disabled state. Не запускай его на стенде оператора.
Изменения общего `mock-support` требуют проверки этого потребителя тоже.
Настройки и диагностика — `../../docs/dependencies.md`.
