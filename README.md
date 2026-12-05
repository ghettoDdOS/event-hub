# EventHub

Текущий change переносит только внешние тестовые зависимости, не реализует продукт.

## Стенд

Для полного production-стенда с dependencies, API, workers, Web и CMS:

```bash
cp .env.example .env
# заполнить .env, включая CMS_START_ARTIFACT, CMS_COMPOSER_PHAR и TLS-файлы
make stack-up
```

Повторный `make stack-up` проверяет уже установленный CMS и повторно применяет
идемпотентные fixture-аккаунты, затем синхронизирует CMS snapshot в API
projection. Состояние и логи:

```bash
make stack-ps
make stack-logs
make stack-down
```

Для первого запуска требуется локальный официальный CMS install artifact,
закрытый Composer PHAR и согласие с лицензией в `CMS_ACCEPT_LICENSE=yes`.
Файлы и секреты не должны добавляться в Git.

```bash
bun install --frozen-lockfile
make up
make smoke
bun run typecheck
bun run test:unit
make test-doubles
make contracts-check
make down
```

Нужны Docker/Compose, Make, Bash, curl, Node.js 22.12+ и Bun для workspace-зависимостей
и проверки контрактов.
Тесты запускаются через Vitest: `unit`, `integration` и Browser Mode
с Playwright/Chromium для браузерных компонентов. Сейчас frontend отсутствует,
поэтому browser-тестов ещё нет.
Новый код оснастки, тесты и конфиг Vitest написаны на TypeScript;
`bun run typecheck` отдельно проверяет их в strict-режиме.
У приложений и пакетов с TypeScript свои `tsconfig.json` и команды `typecheck`,
общие настройки находятся в `packages/typescript-config`.
[Запуск, адреса, сбои и данные](docs/dependencies.md).
[Фактическая проверка](docs/dependencies-verification.md).
`make reset` явно удаляет тестовые данные; обычный `down` сохраняет их.

## Планирование

- [Предложение](openspec/changes/archive/2026-11-19-establish-eventhub-foundation/proposal.md)
- [Базовое ТЗ](openspec/changes/archive/2026-11-19-establish-eventhub-foundation/requirements.md)
- [Актуальные решения и уточнения ТЗ](docs/decisions.md), включая согласование заказчика, оценку и открытые вопросы; при расхождении с базовым ТЗ применяются эти решения
- [Архитектура исходного этапа](openspec/changes/archive/2026-11-19-establish-eventhub-foundation/design.md)
- [Контракты исходного стенда](openspec/changes/archive/2026-11-19-establish-eventhub-foundation/external-services.md)
- [Источники и решения исходного этапа](openspec/changes/archive/2026-11-19-establish-eventhub-foundation/decision-register.md)
- [Задачи переноса](openspec/changes/archive/2026-11-19-establish-eventhub-foundation/tasks.md)
- [Манифест происхождения](docs/sources/product-test/source-manifest.md)
