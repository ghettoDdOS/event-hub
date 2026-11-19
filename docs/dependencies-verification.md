# Проверка переноса зависимостей

## Текущая Область Проверки

18 ноября 2026 года пользователь исключил проверку доступности callback-порта
на хосте. Автоматическая приёмка использует только receiver-контейнер
`webhook:9090` во временной Docker-сети, без входящих подключений к хосту,
изменения firewall или системной авторизации. Host-проверка заменена проверкой
подписанного события, ответа 204, внутреннего URL доставки и пустого outbox.
Остальные сценарии повторов, дублей и лимита попыток сохранены.

Все результаты с UFW, host-портом и `EVENTHUB_TEST_HOST_WEBHOOK_PORT` ниже —
история прежнего критерия, а не инструкция или действующий prerequisite.
Обычные defaults/API шлюза и пользовательская конфигурация не изменены.

### Результат После Изменения Критерия

Проверенный checkout: integration/boilerplate, база `ab2b1d3` с текущими правками.

- `bunx --no-install vitest run --project integration apps/payment-gateway/tests/webhooks.test.ts`:
  4/4 PASS, 65.88 с; signed container callback, повторы, лимит и дубль.
- `NEXT_PUBLIC_API_URL=https://api.eventhub.example.test API_INTERNAL_URL=http://api-http:8080 bun run test`:
  210/210 PASS, 33 файла, 342.04 с, без skips/retries; unit/integration/browser.
- `make smoke`: exit 0, `status: ok`, отдельный project `eventhub-test-6a6f48ca`.
- Workspace/tooling typecheck с теми же несекретными Web URL, oxlint,
  Redocly трёх API и strict validation семи OpenSpec changes: exit 0.
- После полного прогона и smoke списки тестовых контейнеров, сетей и томов
  `eventhub-test-*` пусты; четыре исходных контейнера `eventhub` healthy.

Ни firewall, ни маршруты, ни Docker daemon configuration не менялись.
В исполняемых tests/helpers/scripts нет host callback-проверки или переменной
`EVENTHUB_TEST_HOST_WEBHOOK_PORT`. В API/Compose проверяется только сохранённый
default URL, без обращения к нему; runtime-оснастка изолирует fallback callbacks.
Это полный Vitest-прогон, не полный `bun run check` с PHP/product/E2E.
Общий format-check и независимое review прошли, открытых P1/P2 нет.
Foundation 7.2/7.3 закрыты: 29/29. Change не архивирован.

## История Проверок

Дата: 17 ноября 2026 года, Europe/Moscow.
Change: `establish-eventhub-foundation`, схема `spec-driven`.
Статус: миграция на Vitest выполнена; полный прогон имеет один внешний
блокер — недоступный через UFW host-webhook. Полностью зелёный apply
после смены раннера пока не подтверждён.
Продуктовые A-01..16 не реализованы и не проверены.
A-17 относится только к стенду зависимостей, не к готовности EventHub.

## Окружение

| Инструмент                           | Фактически использован                      |
| ------------------------------------ | ------------------------------------------- |
| Хост                                 | Linux 7.2.15-1-omarchy, x86_64              |
| Docker Engine / CLI                  | 29.9.3                                      |
| Compose                              | 5.7.1                                       |
| Node на хосте                        | 26.13.1                                     |
| Node в исходном `node:22-alpine`     | 22.23.5                                     |
| Bun, workspace и команды lint/format | 1.4.4                                       |
| Mailpit                              | исходный `axllent/mailpit:v1.32.0`          |
| Toxiproxy                            | исходный `ghcr.io/shopify/toxiproxy:2.12.0` |

Проверки используют временные `eventhub-test-*`, отдельные env-файлы и тома,
автоматически назначаемые loopback-порты. Операторский корневой `.env` не создавался.
Исходный `/home/user/Work/product-test` не изменялся.

## Локальные TypeScript-проекты

Единый `tsconfig.test.json` заменён локальными конфигами по подходу Turborepo:
пять workspace с TS-кодом имеют `tsconfig.json`, `typecheck` и прямые
dev-зависимости общего `@eventhub/typescript-config`, TypeScript и типов Node.
В общем пакете находятся `base.json` и `node.json`. Корневой конфиг включает
только Vitest/скрипты, `infra/tsconfig.json` — инфраструктурные тесты.
Turbo не добавлялся; корневая команда агрегирует независимые проверки через Bun.
Пакеты только с JSON/YAML не получают пустых TypeScript-проектов.

Проверено после разделения:

- `bun run typecheck`: PASS во всех пяти workspace, корневом tooling и infra.
  `tsc --showConfig` подтвердил локальные `include`, `strict`, `noEmit`
  и отсутствие DOM во всех семи проектах.
- `bun run test:unit`: 13/13 PASS; packaging/environment: 5/5 PASS.
- `make smoke`: PASS, project `eventhub-test-4f32782c`.
  Одноразовая проверка собранного gateway-образа: в mock-support только
  `common.js` и `package.json`, общего пакета TS-конфигов нет.
- `bun install --frozen-lockfile`: PASS, 128 установок / 201 пакет,
  без изменений; strict OpenSpec validation и `git diff --check HEAD`: PASS.
- `bun run fmt:check`: PASS, 111 файлов. Независимое ревью: Approve,
  все TS/MTS-файлы охвачены локальными проектами. После smoke тестовых
  контейнеров, сетей и томов `eventhub-test-*` нет.

Полный HTTP/SMTP-набор при этой правке конфигурации не повторялся.
Ниже сохранён его последний результат 49/50 с прежним UFW-блокером;
задачи 7.2/7.3 не закрыты и apply остаётся 27/29.

## TypeScript для тестов и оснастки

По следующему замечанию пользователя все 10 файлов тестов перенесены
в `.test.ts`, конфиг — в `vitest.config.ts`. Общие helpers, SMTP-обёртка,
контейнерные fixtures и новые Node-скрипты smoke/chaos также используют
TypeScript. Предоставленные четыре CommonJS-файла дублёров не переписывались.
Добавлены TypeScript 7.0.2, `@types/node` 22.20.5, `tsconfig.test.json`
и `bun run typecheck`: strict, noEmit, только стираемые типы для native-запуска.
Shell и Docker запускают оснастку через `node --experimental-strip-types`;
дополнительного TS-loader или шага сборки нет.

Проверено после переноса на TypeScript:

- `bun run typecheck`: PASS; проверены тесты, конфиг, общая оснастка,
  fixtures и Node-скрипты.
- `EVENTHUB_TEST_HOST_WEBHOOK_PORT=18083 bun run test`: **49 PASS / 1 FAIL,
  50 тестов, без пропусков, 332.48 с**. Unit 13/13, integration 36/37.
  Единственный FAIL — прежний host-webhook: таймаут к `172.17.0.1:18083`.
  Firewall не менялся; сценарий не исключён и retries не включались.
- `bun run --cwd packages/mock-support test`: 13/13 PASS.
- `make smoke`: PASS, `status: ok`, project `eventhub-test-bc80c2db`.
  Это фактический native-запуск TypeScript smoke, helpers и SMTP-fixture.
- `bun run test:browser`: ожидаемый exit 1, `No test files found`.
  Browser-проект выбирает `.test.ts/.test.tsx`; frontend и его тестов пока нет.
- `bun install --frozen-lockfile`: PASS, 126 установок / 200 пакетов,
  без изменений; оба OpenAPI через Redocly и strict OpenSpec validation: PASS.
- Независимое ревью TS-миграции: Approve, открытых замечаний нет.
  Native-импорты оснастки и синтаксис скриптов дополнительно проверены
  на установленном Node 26; минимальный Node 22.12 отдельно не запускался.
- `bun run fmt:check`: PASS, 102 файла; `git diff --check HEAD`: PASS.
  После полного прогона и smoke тестовых контейнеров, сетей и томов
  `eventhub-test-*` нет; корневой `.env` не создан.

Весь набор не объявляется зелёным: задачи 7.2/7.3 остаются открытыми,
apply — 27/29. Далее сохранены результаты до переноса на TypeScript.

## Переход на Vitest до TypeScript

Vitest 5.1.0, `@vitest/browser-playwright` 5.1.0 и Playwright 1.65.1 —
dev-зависимости workspace. Настроены проекты unit/integration/browser.
Существующие сценарии перенесены на Vitest suites/hooks, а очистка общей
оснастки не зависит от конкретного раннера. Runtime-код дублёров не менялся.

Проверено после миграции:

- `bun install --frozen-lockfile`: PASS, 122 установки / 177 пакетов, без изменений.
- `bun run test:unit` и пакетный `bun run --cwd packages/mock-support test`:
  13/13 PASS. Проверяются JSON-валидация, числовая настройка, атомарность
  изменения chaos, reset и отложенное сохранение/восстановление состояния.
- `bunx --no-install vitest run --project integration infra/tests/environment.test.mjs infra/tests/packaging.test.mjs`:
  5/5 PASS.
- `bun run --cwd apps/partner-api test`: 7/7 PASS, 28.9 с.
- `make smoke` после исправлений MODE/teardown: PASS, project `eventhub-test-30ffd69a`.
- `bun run test:browser`: ожидаемый exit 1, `No test files found`.
  Browser Mode настроен, но frontend/React-компонентов в стенде нет;
  браузерные сценарии не выполнялись и не объявляются пройденными.
  React-настройка и установка Chromium добавляются вместе с будущим frontend.
  Полные Next.js/RSC/Server Actions/маршруты требуют отдельных Playwright E2E.

`EVENTHUB_TEST_HOST_WEBHOOK_PORT=18083 bun run test`: **49 PASS / 1 FAIL,
50 тестов, без пропусков, 330.97 с**. Unit: 13/13 PASS; integration: 36/37 PASS.
Единственный FAIL — `host callback address is reachable from the gateway container`:
таймаут к `172.17.0.1:18083`. Тест не исключён, retries не включались.
Для временного правила UFW требовалась системная аутентификация Polkit;
ожидавший подтверждения `pkexec` отменён с exit 130, разрешение не получено.
Firewall не отключался и его ограничения не обходились.

Первый миграционный прогон: 45/49 PASS, три lifecycle FAIL и ошибка afterAll
помимо того же host-webhook. Vitest передал `MODE=test` дочернему Make.
В оснастке теперь явно задаётся `MODE=dev|prod`; teardown использует базовый
Compose и `/dev/null`, а не потенциально удалённые временные env/config.
Новая регрессия teardown сначала дала ожидаемый FAIL, затем прошла в полном
прогоне: все 6 lifecycle-сценариев PASS. Оставшийся project первого неуспешного
прогона `eventhub-test-42a0fa34` удалён отдельно; чужие ресурсы не затрагивались.

Разница числа тестов не означает потери сценариев: пять родительских Node-тестов
стали suites, исходные 36 сценариев сохранены, добавлены 13 unit и одна
регрессия teardown. Независимое ревью миграции и обоих исправлений: Approve.
`bun run fmt:check` (101 файл), оба контракта через Redocly, strict OpenSpec
validation, `git diff --check HEAD` и повторная frozen-установка: PASS.
Исходные четыре JS и две копии Markdown повторно сравнены с форматированными
оригиналами: PASS. Тестовых контейнеров, сетей и томов `eventhub-test-*`
после прогона и smoke нет; корневой `.env` не создан.
Повтор полностью зелёного набора требует разрешённого host-webhook порта;
задачи 7.2/7.3 пока не отмечены выполненными, apply остаётся 27/29.

Ниже сохранён проверенный результат предыдущего этапа, до смены раннера.

## Проверка до перехода на Vitest

Все результаты ниже получены после разрешения общего форматирования и упрощения
проверки контрактов до Redocly lint. Интеграционные команды запускались вне
песочницы с доступом к Docker; пользовательские проекты не останавливались.

| Проверка               | Команда / результат                                                                                                                                                                                       |
| ---------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| HTTP-контракты         | `make contracts-check`: PASS, оба API, 17 точечных исключений                                                                                                                                             |
| Workspace              | `bun install --frozen-lockfile`: PASS, 70 установок / 94 пакета, без изменений                                                                                                                            |
| Webhook                | `EVENTHUB_TEST_HOST_WEBHOOK_PORT=18083 node --test --test-concurrency=1 apps/payment-gateway/tests/webhooks.test.mjs`: 5/5 PASS, 66.9 с                                                                   |
| Smoke                  | `make smoke`: PASS, `status: ok`, project `eventhub-test-0cf47836`                                                                                                                                        |
| Полный прогон          | `EVENTHUB_TEST_HOST_WEBHOOK_PORT=18083 make test-doubles`: 41/41 PASS, 0 skipped, 316.0 с, после исправлений финального ревью                                                                             |
| Compose dev/prod       | `docker compose --env-file /dev/null -f compose.yaml -f compose.override.yaml config --quiet` и аналогично с `compose.prod.yaml`: PASS                                                                    |
| Независимые образы     | `docker build -f apps/<app>/Dockerfile -t eventhub-foundation-<name>:verify .`: PASS для всех трёх приложений                                                                                             |
| Содержимое образов     | Одноразовые `docker run --rm --read-only --network none --entrypoint node ...`: только своё приложение и mock-support; нет `.env`, тестов и чужих исходников; UID 1000, Node 22.23.5; `node --check` PASS |
| Сравнение с источником | Четыре JS и две копии Markdown совпадают с форматированным через stdin результатом исходников; у трёх JS учтён только перенос импорта                                                                     |
| Формат                 | `bun run fmt:check`: PASS, 99 файлов; исходники и копии документов не исключены                                                                                                                           |
| OpenSpec               | `openspec validate establish-eventhub-foundation --strict --no-interactive --json`: PASS                                                                                                                  |
| Diff                   | `git diff --check`: PASS                                                                                                                                                                                  |
| Очистка                | `docker ps -a`, `docker network ls`, `docker volume ls` с фильтром `eventhub-test-`: пусто                                                                                                                |

Разовое сравнение с источником не добавлено в тесты и не требует побайтового
совпадения с неформатированными оригиналами. Хеши манифеста описывают происхождение
исходников на момент переноса.

Независимое финальное ревью обнаружило два P2: fallback callback тестового
шлюза мог обращаться к сервису оператора на хосте, а инструкция не содержала
Bun и установки workspace-зависимостей. Оба исправлены только в оснастке
и документации, без изменения исходного шлюза или обычных defaults.

Новая регрессия сначала завершилась ожидаемым FAIL: runtime-адрес имел
`host.docker.internal` вместо loopback контейнера. После исправления
`node --test --test-concurrency=1 infra/tests/lifecycle.test.mjs`:
6/6 PASS, 100.2 с. Проверены фактическая попытка доставки без `notification_url`
и изоляция после `make up/down/reset`, включая восстановление отсутствующего env.
Повторное независимое ревью: Approve, открытых замечаний нет.

## История проверок

### После замечаний к контрактам и размещению тестов

HTTP-контракты шлюза и партнёра заменены на OpenAPI 3.2, три дублирующих
Markdown-контракта удалены без переноса в docs. Тесты дублёров находятся
в `apps/*/tests`, сквозные проверки в `infra/tests`, общая оснастка в
`packages/test-support`. Команды ниже в исторической таблице отражают старые пути.

- Проверка контрактов упрощена до `redocly lint` через общий
  `packages/contracts/redocly.yaml`, подключающий оба API. Команда:
  `make contracts-check`: PASS, Redocly 2.79.0, оба API валидны.
  Дополнительные контрактные тесты, обёртка,
  coverage и отдельные отчёты удалены. Точечные исключения редакторских
  правил сохранены в `packages/contracts/.redocly.lint-ignore.yaml`;
  структурная проверка и `$ref` не отключены.
- `make smoke`: PASS, `status: ok`, project `eventhub-test-b5f3ab7c`.
- `make test-doubles`: 41 тест, 39 PASS / 2 FAIL, 347 секунд. Оба FAIL относятся
  к одному прежнему блокеру: `host callback address is reachable from the gateway
  container` и его родитель. Все остальные перенесённые проверки прошли.
  Сетевые настройки хоста не менялись, сценарий не исключён.
- После форматирования: packaging/environment 6/6 PASS, scoped format-check
  81 файла PASS, строгая OpenSpec validation PASS.
  Временных контейнеров, сетей и томов `eventhub-test-*` нет.
- Ревью выявило различие между JSON Schema `maxLength` и исходным `.length`
  в UTF-16. Точные ограничения явно отделены от стандартного schema bound;
  добавлены аннотации и HTTP-проверки границ. Повтор шлюза/партнёра: 20/20 PASS.

### История первоначального переноса

| Команда                                                                                   | Результат                                                                                                          |
| ----------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------ |
| `sha256sum` восьми исходников из реестра                                                  | Все восемь сумм совпали до переноса                                                                                |
| `sha256sum docs/sources/product-test/{assignment.md,README.md}`                           | Побайтовые снимки совпали                                                                                          |
| `node --test tests/doubles/packaging.test.mjs` до переноса                                | Ожидаемый FAIL; прямой запуск файла подтвердил ENOENT общего файла и манифеста приложения                          |
| `node --test tests/doubles/environment.test.mjs` до Compose                               | Ожидаемый FAIL: отсутствует `compose.yaml`                                                                         |
| `node --test tests/doubles/packaging.test.mjs` после переноса/форматирования              | PASS, 2 теста                                                                                                      |
| `docker build -f apps/payment-gateway/Dockerfile -t eventhub-foundation-payment:verify .` | PASS                                                                                                               |
| Аналогичные независимые сборки `partner-api` и `mail-chaos`                               | PASS                                                                                                               |
| `docker run --rm --entrypoint node eventhub-foundation-*:verify -e ...`                   | В каждом образе только своё приложение и общий файл; UID 1000, нет `.env`; `node --check` успешен                  |
| `docker compose config --quiet`                                                           | PASS                                                                                                               |
| `docker compose -f compose.yaml -f compose.prod.yaml config --quiet`                      | PASS                                                                                                               |
| `node --test tests/doubles/environment.test.mjs`                                          | PASS: dev/prod и изменённые порты, 4 теста в общем прогоне                                                         |
| `node --test --test-concurrency=1 tests/doubles/gateway.test.mjs`                         | PASS: в общем прогоне 12 тестов вместе с родительским                                                              |
| `node --test --test-concurrency=1 tests/doubles/partner.test.mjs`                         | PASS, 8 тестов                                                                                                     |
| `node --test --test-concurrency=1 tests/doubles/mail.test.mjs`                            | PASS, 4 теста                                                                                                      |
| `node --test --test-concurrency=1 tests/doubles/production.test.mjs`                      | PASS, 1 тест; реальный prod-запуск, read-only rootfs, платёж/возврат/SMTP                                          |
| `make smoke`                                                                              | PASS, JSON `status: ok`; платёж, оплата, возврат, билет и письмо в отдельном project                               |
| `make test-doubles`                                                                       | Последний полный запуск: FAIL, 40 тестов, 36 PASS / 4 FAIL, ~310 секунд; новый production-тест проверялся отдельно |

Четыре FAIL полного запуска включают два родительских теста и две конкретные
причины: недоступный host-webhook и слишком узкое сопоставление текста ошибки
ожидаемой неготовности. Compose вернул `application not healthy after 5s`,
тест ожидал только `unhealthy|timeout`. Сопоставление расширено на `not healthy`.
После исправления `node --test --test-concurrency=1 tests/doubles/lifecycle.test.mjs`
повторён: **5 тестов PASS**, включая отрицательную проверку готовности, ~99 секунд.
Полный suite после этого не объявляется зелёным: host-webhook остаётся блокером.

Успешный отдельный lifecycle-прогон до добавления отрицательной проверки готовности:
4 теста PASS. В общем прогоне первые три lifecycle-сценария также PASS:
restart с outbox, Make/down/up с сохранением конфигурации, профили/явный reset.

Финальные проверки: строгая
`openspec validate establish-eventhub-foundation --strict --no-interactive --json`
успешна, проверка формата 32 файлов переноса успешна, `git diff --check` успешен.
Повторный совместный запуск packaging/environment: **6 тестов PASS** после
форматирования. Восемь исходных SHA-256 повторно совпали в конце работы.
Это не закрывает открытые задачи общего прогона и финального ревью.

Промежуточно исправлены только упаковка и оснастка:

- В scratch-образе Toxiproxy нет wget/shell; healthcheck использует штатный
  `/toxiproxy-cli list`, который проверяет реальный HTTP API. `/version`
  дополнительно проверяется оснасткой.
- После restart Docker может переназначить опубликованный случайный порт.
  Оснастка перечитывает порты; тестовые HTTP-запросы закрывают соединение,
  чтобы не переиспользовать старый socket после синхронной Docker-команды.

Бизнес-логика четырёх перенесённых JS не исправлялась.

## Устранение host-webhook блокера

До изменения окружения изолированный host-webhook повторно завершился
`Timed out waiting for host webhook`. Проверка `pkexec ufw status verbose`
подтвердила активный UFW с `deny incoming` и отсутствующим разрешением
TCP к хостовому получателю. DNS `host.docker.internal` указывал на `172.17.0.1`.

С отдельным разрешением добавлено временное правило только для TCP из тестовой
подсети `172.18.0.0/16` к `172.17.0.1:18083`:

```bash
pkexec ufw allow in proto tcp from 172.18.0.0/16 to 172.17.0.1 port 18083 comment eventhub-temporary-verification
```

Тест поддерживает `EVENTHUB_TEST_HOST_WEBHOOK_PORT`; без неё по-прежнему
использует случайный порт. С правилом и выбранным портом callback пришёл за
213 мс, весь webhook-suite прошёл 5/5. Подпись, raw body, интервалы 5/10/20 с,
ограничение попыток и дубли проверены реальными HTTP-запросами.

После успешного webhook-suite временное правило удалено:

```bash
pkexec ufw delete allow in proto tcp from 172.18.0.0/16 to 172.17.0.1 port 18083 comment eventhub-temporary-verification
pkexec ufw status verbose
```

Получены `Rule deleted` и исходный список правил без порта 18083.
UFW остался активным с `deny incoming`; остальные правила, Docker daemon
и маршруты не менялись. После полного прогона тестовых контейнеров, сетей
и томов `eventhub-test-*` не осталось.
Тесты сами не вызывают UFW и не требуют привилегий администратора.
Условия для получателя на хосте описаны в `docs/dependencies.md`.

## Трассировка Delta-Spec

Имена сценариев сохранены из двух спецификаций. PASS ниже относится только
к указанной проверке, не к готовности EventHub.

| Спецификация / сценарий                                      | Доказательство / статус                                                                                                  |
| ------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------ |
| external: Create and inspect a payment                       | gateway: create/form/GET, PASS                                                                                           |
| external: Reject unauthorized requests                       | gateway: auth/validation, PASS                                                                                           |
| external: Concurrent identical payment requests              | gateway: 8 одинаковых запросов, состояние и summary, PASS                                                                |
| external: Reuse a key with another body                      | gateway: изменённый JSON и форматирование, PASS                                                                          |
| external: Concurrent excessive refunds                       | gateway: 200/409 и остаток 80.00, PASS                                                                                   |
| external: Simulated payment                                  | gateway: succeed без ключа, PASS                                                                                         |
| external: Expired payment                                    | gateway: временный TTL 0.01 минуты, PASS                                                                                 |
| external: Receiver rejects notification                      | webhooks: 500/500/500/204 и интервалы, PASS                                                                              |
| external: Duplicate notification                             | webhooks: forced duplicate, raw body/HMAC/ID, PASS                                                                       |
| external: Operation committed before timeout                 | gateway: платежи и возвраты, forced commit=1, PASS                                                                       |
| external: Operation not committed                            | gateway: платежи и возвраты, forced commit=0, PASS                                                                       |
| external: Existing active ticket without duplicate injection | partner: 409 с прежним ID, PASS                                                                                          |
| external: Forced duplicate ticket                            | partner: второй 201 и summary, PASS                                                                                      |
| external: Repeat cancellation                                | partner: canceled и повтор, PASS                                                                                         |
| external: Ticket issued without response                     | partner: forced timeout commit и поиск, PASS                                                                             |
| external: Send an observable test message                    | mail: SMTP через smtp и маркер Mailpit, PASS                                                                             |
| external: SMTP outage and recovery                           | mail: latency=150, toxicity=1, outage и возврат, PASS                                                                    |
| external: Restore latency after proxy restart                | mail: restart, slow_restored, ручной disabled сохраняется, PASS                                                          |
| external: Restart with pending notification                  | lifecycle: сохранённый outbox и повтор ключа, PASS                                                                       |
| external: Restart partner                                    | lifecycle: прежний билет после shutdown/start, PASS                                                                      |
| external: Reset fault configuration                          | lifecycle: reset chaos возвращает окружение, PASS                                                                        |
| external: Operational reset                                  | lifecycle: make reset и пустые тома после up, PASS                                                                       |
| environment: First startup                                   | lifecycle: отсутствующий временный env и make up, PASS                                                                   |
| environment: Repeat startup with custom settings             | lifecycle: неизменный SHA env; environment: порты/URL, PASS                                                              |
| environment: Build only payment gateway                      | независимая docker build и проверка содержимого, PASS                                                                    |
| environment: Payment URL from a container                    | gateway: контейнерный клиент, URL и host HTML, PASS                                                                      |
| environment: Container webhook receiver                      | Текущий сценарий — получатель в Docker; историческая проверка хоста ниже больше не входит в приёмку                      |
| environment: Webhook verification without host ingress       | Новый критерий от 18 ноября: callback только внутри временной Docker-сети, без host listener и firewall prerequisites    |
| environment: Default service bindings                        | environment/prod: только 127.0.0.1, PASS                                                                                 |
| environment: Public payment page                             | приватные публикации и инструкция allowlist; внешний reverse proxy не создавался и не проверялся                         |
| environment: Stop and start                                  | lifecycle: платежи/билеты/письмо после down/up, PASS                                                                     |
| environment: Dependency not ready                            | lifecycle: отрицательный тест readiness, повтор после исправления matcher PASS                                           |
| environment: Verify committed timeout                        | gateway: проверка состояния до повтора, PASS                                                                             |
| environment: Restore operator configuration after test       | отдельные env/project, finally/withChaos, fixture failure, PASS                                                          |
| environment: New maintainer                                  | README, dependencies.md, Bun/workspace install, OpenAPI, SMTP и smoke; firewall не является prerequisite текущей приёмки |

## Граница Результата

Нет гарантий crash-durability сверх исходных 500 мс/SIGTERM, реального
эквайринга, доставки почты адресатам, продуктовой оркестрации или публичного
reverse proxy. Проверки под Node 22 на хосте отдельно не выполнялись.
Общий `fmt:check` исключает только служебные `.agents/**` и `.codex/**`;
перенесённые JS, задание и README форматируются вместе с остальным проектом.
Исходные SHA-256 остаются историческими сведениями, не проверкой текущих файлов.

Независимое ревью кода завершено, открытых замечаний нет. Состояние проверки
после перехода на Vitest указано в начале отчёта: host-webhook остаётся
внешним блокером полного зелёного прогона.
Change не архивирован, новые коммиты в ходе apply не создавались.
