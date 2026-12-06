# Стенд внешних зависимостей

Здесь только предоставленные дублёры, не EventHub. Symfony, Next.js, Битрикс,
PostgreSQL, RabbitMQ и продуктовые API не устанавливаются.
Приёмка A-01..16 остаётся будущей работой; этот стенд относится к A-17.

## Инструменты и запуск

Нужны Docker Engine, Compose v2 с `up --wait` (или совместимая новая версия),
Make, Bash, curl и Node.js 22.12+ для команд управления и проверок, Bun для установки
workspace-зависимостей и запуска Redocly.
Хост должен иметь доступ к Docker daemon и реестрам образов. Runtime-приложения
используют только стандартную библиотеку Node, установка пакетов внутри образов не нужна.

```bash
bun install --frozen-lockfile
make up
make ps
make logs
make calm
make smoke
make test-doubles
make chaos-default
make down
```

`make up` создаёт **только отсутствующий** `.env` из `.env.example`, собирает три
независимых образа и ждёт готовности зависимостей. Повтор не перезаписывает `.env`.
Если порты заняты другим стендом, сначала скопируйте `.env.example` в `.env` и
измените пять `*_PORT` и отдельно `GATEWAY_PUBLIC_URL`.

`make down` сохраняет тома. `make reset` останавливает выбранный project и
**удаляет все его тестовые платежи, ключи идемпотентности, билеты и письма**.
После явного сброса нужен `make up`. Эта команда не предназначена для продукта.
Произвольные файлы оператора и исходный project `eventhub-doubles` не меняются.

Параметры Make: `PROJECT=eventhub-dependencies`, `ENV_FILE=.env`, `MODE=dev`.
Не направляйте `PROJECT` на чужой работающий стенд.

## Приёмочный режим

```bash
docker compose --env-file .env -f compose.yaml -f compose.prod.yaml config --quiet
docker compose --env-file .env -f compose.yaml -f compose.prod.yaml up -d --build --wait
make MODE=prod ps
make MODE=prod down
```

Используются **два явных `-f`**: так dev override не подмешивается автоматически.
Эквивалентный запуск с созданием отсутствующей конфигурации: `make MODE=prod up`.
Prod здесь также тестовый: реальные платежи и доставка отсутствуют. Контейнеры
получают read-only rootfs, без дополнительных capabilities; `/data` остаётся томом.

## Адреса и конфигурация

| Сервис                      | С хоста по умолчанию    | Из общей сети                 |
| --------------------------- | ----------------------- | ----------------------------- |
| Шлюз, API и тестовая оплата | `http://localhost:8081` | `http://payment-gateway:8080` |
| Партнёр                     | `http://localhost:8082` | `http://partner-api:8080`     |
| SMTP через Toxiproxy        | `127.0.0.1:1025`        | `smtp:1025`                   |
| Mailpit UI/API              | `http://localhost:8025` | `http://mailpit:8025`         |
| Toxiproxy API               | `http://localhost:8474` | `http://toxiproxy:8474`       |

Все опубликованные порты привязаны к `127.0.0.1` и в dev, и в prod.
Сеть по умолчанию `eventhub-dependencies_default`; при `PROJECT=my-project`
она называется `my-project_default`. Отдельное приложение подключается к ней
как к external network. Нельзя использовать внутреннее DNS-имя из браузера.

`GATEWAY_PUBLIC_URL` формирует **браузерную** ссылку. `GATEWAY_API_URL` и
`PARTNER_API_URL` в примере предназначены для будущего контейнерного клиента;
Compose сам их не использует. `GATEWAY_WEBHOOK_URL` доступен **из шлюза**:
на хосте это `http://host.docker.internal:8000/webhooks/gateway`, в сети контейнеров
нужен `http://имя-получателя:порт/путь`. В платеже можно указать `notification_url`.
`localhost` внутри контейнера не адресует хост. На Linux шлюз получает
`host.docker.internal:host-gateway`.

Автоматические проверки webhook используют receiver-контейнер в сети временного
Compose project. Шлюз отправляет события на `http://webhook:9090/events`;
тестовый процесс читает записи fixture через опубликованный loopback-порт.
Подпись, ID события, подтверждение, повторы и дубли проверяются без получателя
на хосте, входящих подключений к нему из Docker-сети или внешней сети,
root-доступа и изменения firewall.

```bash
make test-doubles
```

Доступность callback на хосте не входит в автоматическую приёмку; отдельного
host-теста или настройки его порта нет. Возможность вручную задать callback URL
и исходный default шлюза сохранены для совместимости, но тестовая оснастка
не использует этот host URL и не обращается к сервисам оператора.

`SMTP_PORT` задаёт публикацию на хосте, внутренний SMTP всегда 1025;
`SMTP_HOST=smtp`, `SMTP_INTERNAL_PORT=1025`. Отправка непосредственно в
`mailpit:1025` обходит тестовые сбои и не является корректной интеграцией.

Все исходные переменные и defaults сохранены в [.env.example](../.env.example).
`PORT=8080` и `STATE_FILE=/data/gateway.json` либо `/data/partner.json`
задаются контейнерам Compose. `TOXIPROXY_URL`, `MAIL_PROXY_NAME`,
`MAIL_PROXY_LISTEN`, `MAIL_PROXY_UPSTREAM` настраивают контроллер почты.
Если меняются имя или upstream proxy, нужно согласованно изменить и
`infra/docker/toxiproxy/toxiproxy.json`.
Секреты примера только тестовые. Настоящие значения не коммитятся.

## Готовность и диагностика

```bash
curl -fsS http://127.0.0.1:8081/health
curl -fsS http://127.0.0.1:8082/health
curl -fsS http://127.0.0.1:8025/api/v1/info
curl -fsS http://127.0.0.1:8474/version
docker compose logs --tail=100 mail-chaos
```

Node-процессы имеют JSON-логи. Mailpit/Toxiproxy сохраняют собственный формат.
HTTP-проверки шлюза и партнёра используют `/health`, Mailpit использует info.
Исходный Toxiproxy-образ не содержит shell/wget: контейнерный healthcheck
выполняет HTTP-запрос штатным `/toxiproxy-cli list`. Дополнительно стенд проверяется
через `/version`. Это не проверка одного лишь существования процесса.

У `mail-chaos` **нет** `/health` или собственного HTTP-сервера. Compose проверяет
запуск процесса; контроллер ждёт Toxiproxy и пишет `slow_configured`,
`slow_restored` или ошибки. Mailpit должен быть healthy до Toxiproxy,
Toxiproxy до запуска контроллера. Ошибка readiness останавливает `make up`.
Проверка восстановления toxic выполняется интеграционным тестом.

Не публикуйте эти сервисы целиком через внешний reverse proxy: `/_admin/*`
исходно не авторизованы и раскрывают тестовые данные. При внешней демонстрации
оплаты разрешайте только `GET /pay/{id}` и `POST /pay/{id}/confirm|decline`;
остальные пути должны остаться закрыты. Сам reverse proxy сюда не входит.

## Спокойный профиль и сбои

`make calm` останавливает контроллер, обнуляет управляемые HTTP-сбои, удаляет
toxic `slow` и включает SMTP proxy. Он не сбрасывает данные.
`make chaos-default` возвращает HTTP-настройки из окружения и пересоздаёт
контроллер с текущими настройками почты. Сам `.env` обе команды не меняют.

В исходном профиле шлюз имеет 1% ошибок и 1% таймаутов, партнёр 5% ошибок,
10% таймаутов и 30% повторного выпуска; SMTP имеет медленные соединения
и периодические отключения. Полная таблица находится в
[контракте источника](../openspec/changes/archive/2026-11-19-establish-eventhub-foundation/external-services.md).

Удаление `slow` вручную при работающем контроллере временно: он восстановит
его на очередном 10-секундном цикле. Обычный reconcile не включает вручную
отключённый proxy; **перезапуск контроллера** включает его при инициализации.
После перезапуска Toxiproxy toxic восстанавливает работающий контроллер.
SMTP без TLS и аутентификации допустим только в тестовом стенде.
При отключении proxy хост может получить обрыв до приветствия, контейнер
обычно отказ соединения. Успехом отправки считается SMTP `250` после DATA.

## Данные и восстановление

Тома: `gateway-data`, `partner-data`, `mailpit-data`, изолированные именем project.
JSON дублёров сохраняется с задержкой примерно 500 мс и при SIGTERM/SIGINT.
Штатный restart сохраняет платежи, ключи, возвраты, билеты и outbox. SIGKILL,
повреждение JSON и отказ диска не получают новых гарантий долговечности.
Mailpit хранит `/data/mailpit.db`, максимум 20 000 писем.
Исходные тома не импортируются и не очищаются.

## Проверки

```bash
bun run typecheck
bun run test:unit
bunx --no-install vitest run infra/tests/packaging.test.ts infra/tests/environment.test.ts
bun run --cwd apps/payment-gateway test
bun run --cwd apps/partner-api test
bun run --cwd apps/mail-chaos test
bunx --no-install vitest run --project integration infra/tests
make contracts-check
make smoke
make test-doubles
```

Smoke и интеграционные тесты создают отдельный `eventhub-test-*` project,
временный env-файл и случайные **loopback**-порты. Операторский `.env` и его
профиль не используются. При штатном завершении и исключении тесты удаляют
только свои контейнеры, сеть и тома. SIGKILL самого test runner не позволяет
выполнить `finally`; оставшийся project нужно определить через `docker compose ls`
и удалить явно, проверив имя.

Callback по умолчанию в тестах направлен на несуществующий путь loopback самого
контейнера шлюза, а не на сервис оператора. Проверки доставки явно задают адрес
своего временного получателя. Изоляция сохраняется при тестовых `make up/down/reset`,
даже если временный env-файл создаётся заново; обычные defaults стенда не меняются.

Ожидаются нулевой exit code, все тесты PASS и JSON `{"status":"ok",...}` от smoke.
Полный прогон занимает несколько минут: интервалы webhook 5/10/20 секунд
проверяются реально, а не заменяются ускоренным алгоритмом.

### Уровни Vitest

Новые файлы оснастки и скриптов, тесты и конфиг пишутся на TypeScript.
Существующие исходники дублёров сохраняют CommonJS JavaScript без изменения
поведения. Каждое приложение и пакет с TypeScript имеет собственный
`tsconfig.json`, локальный `include` и команду `typecheck`. Общий workspace-пакет
`@eventhub/typescript-config` содержит `base.json` и `node.json`; локальные
конфиги наследуют настройки через `extends`, а не из корня репозитория.
TypeScript и типы Node объявлены dev-зависимостями каждого такого workspace
с одинаковыми закреплёнными версиями.

`bun run typecheck` собирает проверки workspace-пакетов, затем проверяет
корневой tooling и инфраструктурные тесты. Корневой `tsconfig.json` включает
только `vitest.config.ts` и `scripts/**/*.ts`, `infra/tsconfig.json` —
только `infra/tests`. Например, отдельная проверка приложения:
`bun run --cwd apps/payment-gateway typecheck`.
Все проекты используют `strict` и `noEmit`; Node-профиль не подключает
браузерный DOM. Запуск Vitest не заменяет проверку типов.
Будущие unit/browser-тесты используют `.test.ts` или `.test.tsx`;
frontend задаст браузерные библиотеки в своём конфиге.

Для пакета OpenAPI-контрактов остаётся Redocly lint: TypeScript-кода в нём нет.
Пакет `typescript-config` содержит только JSON-настройки.
Пустые TS-проекты для этих двух пакетов не создаются.

Smoke, управление chaos и контейнерные fixtures запускают TypeScript напрямую
через `node --experimental-strip-types`. Скрипты используют только стираемые
типы; отдельная сборка и TS-loader для образов не нужны.

`vitest.config.ts` разделяет проекты:

- `unit`: чистая логика в `apps/*/tests/unit` и `packages/*/tests/unit`, среда Node.
  Проверки общего пакета находятся в `packages/mock-support/tests/unit`.
- `integration`: текущие HTTP/SMTP, Docker, упаковка и жизненный цикл.
  `make test-doubles` запускает этот проект; файлы и сценарии выполняются
  последовательно, без retries.
- `browser`: компоненты, DOM, фокус и пользовательские события в настоящем
  Chromium через `@vitest/browser-playwright`. Пути:
  `apps/*/tests/browser` и `packages/*/tests/browser`.

`bun run test` запускает все имеющиеся тесты. Для выбора уровня используются
`bun run test:unit`, `bun run test:integration`, `bun run test:browser`.

Если стандартный пул Docker-сетей исчерпан, только для изолированных тестов
можно задать `EVENTHUB_TEST_SUBNET` со свободной IPv4-подсетью в CIDR-формате.
Значение выбирает оператор после проверки Docker-сетей и маршрутов хоста.
Без переменной конфигурация сетей не меняется. Helper и тестовые
`make up/down/reset/calm/chaos-default` используют одинаковый override из
`packages/test-support/compose.subnet.yaml`, включая пересоздание env/config.
Dependency runner отклоняет эту настройку для обычного операторского project.
Integration-файлы выполняются последовательно; параллельным отдельным
прогонам нужны разные непересекающиеся подсети.

Для API `test:isolated` вместе с `EVENTHUB_TEST_SUBNET` задаются
`API_TEST_PRODUCT_SUBNET` и `API_TEST_EDGE_SUBNET`, также свободные и взаимно
непересекающиеся. Настройки не изменяют Docker daemon и не освобождают
занятые диапазоны. Cleanup этих тестов удаляет тома только созданных ими
уникальных projects; запуск требует согласования удаления временных данных.
Сохранённые product/CMS projects не подходят для такого прогона.

Frontend сейчас отсутствует: проект browser настроен, но тестов в нём нет.
Его отдельный запуск до появления тестов завершится ненулевым кодом,
а не ложным PASS; `passWithNoTests` не включён.

При появлении клиентских компонентов Next.js в их приложении добавляются
browser-тесты, React-настройка и установка браузера:
`bunx --no-install playwright install chromium`.
Vitest Browser Mode не подменяет полное приложение Next.js:
RSC, Server Actions, маршрутизация и гидратация проверяются отдельными
Playwright E2E на запущенной production-сборке. Next.js и фиктивные
browser-тесты в этот стенд не добавляются.

Для разовой отправки через хостовый proxy после `make calm`:

```bash
node --experimental-strip-types packages/test-support/fixtures/smtp-client.mts 127.0.0.1 1025 eventhub-manual-marker
```

HTTP-контракты OpenAPI: [платежи](../packages/contracts/payment-gateway/openapi/openapi.yaml),
[партнёр](../packages/contracts/partner-api/openapi/openapi.yaml).
SMTP описан в разделе почты выше; отдельного Markdown-контракта нет.
Фактические результаты: [отчёт проверки](dependencies-verification.md).
