# Runtime-утилиты двойников

Дополняет корневой `AGENTS.md`. `common.js` — общий CommonJS runtime для payment,
partner и mail-chaos. Только стандартная библиотека Node.js;
не добавляй framework, ESM migration или runtime-зависимости без отдельной задачи.

## Границы и совместимость

- Здесь env parsing, JSON logging, HTTP errors/body/router/server, chaos и JsonStore.
  Сервисные правила платежей/билетов остаются в приложениях.
- Экспортируемые функции — общий интерфейс всех трёх приложений.
  Перед правкой проверь вызовы и совместимость потребителей.
- JSON request допускает объект, не array/primitive/null; сохраняй body limit
  и текущий формат HTTP-ошибок двойников.
- Невалидный chaos patch не должен частично менять активный профиль.
  Reset возвращает env defaults, не последний patch.
- JsonStore сохраняет через временный файл/rename, отложенную запись и shutdown.
  Не обещай устойчивость к SIGKILL/повреждению диска.
- Общий shutdown должен сохранять state; таймеры и sockets освобождаются корректно.
  Не делай helpers зависимыми от product API, CMS или тестовой оснастки.

## Проверки

Из корня:

```sh
bun run --cwd packages/mock-support typecheck
bun run --cwd packages/mock-support test
```

Unit-тесты — `tests/unit/common.test.ts`, root project `unit`.
Для изменения общего поведения добавь unit-регрессию и запусти релевантные
Docker integration всех затронутых приложений, при широкой правке — `make test-doubles`.
Новые тесты/оснастка пишутся на TypeScript, существующий runtime остаётся JS.
