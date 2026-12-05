# EventHub

EventHub содержит Web, API, CMS и автономный стенд тестовых зависимостей.

## Стенд

Для полного стенда в production-режиме нужны Docker с Compose v2
(с поддержкой `!reset`), Make, Bash и `jq`. Команда запускает отдельные
проекты product и dependencies из одного доверенного файла в синтаксисе
Bash и Compose:

```bash
cp .env.example .env
# заполнить .env перед запуском
make stack-up
```

Для другого файла используйте `EVENTHUB_ENV_FILE=.env.acceptance` перед
каждой командой `make stack-*`. Задайте уникальные `PRODUCT_PROJECT` и
`DEPENDENCY_PROJECT` и свободные loopback-порты для HTTPS, шлюза, партнёра,
SMTP, Mailpit и Toxiproxy. Если задан `CMS_PROJECT_NAME`, он должен совпадать
с `PRODUCT_PROJECT`. Не используйте проекты и тома соседних checkout.

Перед запуском:

- Для чистой установки предоставьте проверенный официальный архив Битрикса
  (`CMS_START_ARTIFACT`), соответствующий контрольной сумме в CMS runner.
  Выставьте `CMS_ACCEPT_LICENSE=yes` только после принятия лицензии. Для
  первой установки инструментов нужен проверенный официальный
  `CMS_COMPOSER_PHAR`. Для установки пакетов из `composer.lock` нужен доступ
  к реестру или зеркалу. `stack-up` запускает Composer в отдельном временном
  контейнере с сетевым доступом; CMS PHP остаётся во внутренней сети.
- Задайте уникальные секреты и пароли вместо заглушек. Согласуйте пароли
  PostgreSQL и RabbitMQ с их DSN; `CMS_READ_KEY` и `CMS_CONTENT_READ_KEY`
  должны совпадать. Используйте отдельный `CMS_ORGANIZER_DIRECTORY_KEY`,
  а для `CMS_ORGANIZER_DIRECTORY_URL` укажите HTTPS origin API.
  Для сценариев писем с подтверждением нужна настроенная пара
  `NOTIFICATION_PROOF_ACTIVE_KEY` / `NOTIFICATION_PROOF_KEYS`.
- Укажите `TLS_CERT_FILE` и `TLS_KEY_FILE`. Имена `WEB_HOST`, `API_HOST`
  и `CMS_HOST` должны быть в SAN сертификата; origins должны использовать
  один `HTTPS_PORT`. Внутри Docker DNS-имена API и CMS указывают на edge
  в сетях этого стенда. Для частного CA задайте `TLS_CA_FILE` с доверенным
  PEM-bundle: раннер передаёт его PHP и платёжному шлюзу. На хосте и в
  браузере по-прежнему нужны разрешение имён и доверие CA. Для разовой
  проверки без системных изменений можно использовать `curl --resolve`
  и `--cacert`; не отключайте проверку TLS.
- Не добавляйте env, ключи, CMS-архив и другие частные артефакты в Git.

| Точка входа                | Адрес с настройками из шаблона                                 |
| -------------------------- | -------------------------------------------------------------- |
| Web                        | `https://eventhub.example.test:8443`                           |
| API, готовность            | `https://api.eventhub.example.test:8443/health/ready`          |
| CMS, вход                  | `https://cms.example.test:8443/bitrix/admin/`                  |
| Шлюз и партнёр, готовность | `http://127.0.0.1:8081/health`, `http://127.0.0.1:8082/health` |
| Mailpit и Toxiproxy        | `http://127.0.0.1:8025`, `http://127.0.0.1:8474/version`       |
| SMTP через Toxiproxy       | `127.0.0.1:1025`                                               |

`EVENTHUB_INSTALL_FIXTURES=yes` создаёт аккаунты и демо-контент. Для первого
входа задайте `EVENTHUB_FIXTURE_PASSWORD` (не менее 16 байт). В API логин
по e-mail: `fixture-participant@example.test`, `fixture-organizer@example.test`,
`fixture-admin@example.test`, `fixture-employee@example.test`. В CMS логины:
`fixture-participant`, `fixture-organizer`, `fixture-admin`, `fixture-marketer`.
CMS-организатор назначается на платное демо-событие, но не на бесплатное.
Фикстуры не расширяют административный file/module ACL Битрикса. Доступ
маркетолога и организатора к админ-страницам настраивает владелец CMS
по [инструкции CMS](apps/cms/README.md#роли-и-назначения-организаторов).
`EVENTHUB_INSTALL_FIXTURES=no` пропускает наполнение, но оставляет миграции и
импорт CMS. Уже созданные записи не удаляются, пароли и права не сбрасываются.

При начальном импорте с фикстурами `fresh` означает, что API принял поколение
и в каталоге найдены платное и бесплатное демо-события. При повторном запуске
`fresh` подтверждает синхронизацию, не требуя исходных заголовков. Если CMS
недоступна именно на этапе импорта, но есть ранее принятое поколение, выводится
`degraded`: API обслуживает последний принятый снимок. Без снимка или при
неподтверждённой синхронизации команда завершается ошибкой.

Диагностика и остановка обоих проектов:

```bash
make stack-ps
make stack-logs
make stack-down
```

`stack-down` сохраняет тома. При частичной установке ядра или неполном наборе
CMS-томов не удаляйте их и не запускайте мастер повторно: согласуйте
восстановление с владельцем CMS.

## Автономные зависимости

```bash
bun install --frozen-lockfile --ignore-scripts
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
с Playwright/Chromium для браузерных компонентов.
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
