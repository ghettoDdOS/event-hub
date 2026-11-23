# API Runtime

PHP 8.5 / Symfony 8.1, PHP-FPM и отдельный nginx. Версии пакетов фиксирует
собственный `composer.lock`. Плоские модули находятся в `src/Module`, общие
HTTP/session средства в `src/Shared`, транспортные подключения в `src/Integration`.
Модуль Content принимает закрытые CMS-снимки и сохраняет последние условия.
IAM, заказы, места, платежи, отправка бизнес-уведомлений и Unleash пока не реализованы.
Content outbox хранит только намерения переноса, без relay и доставки.

HTTP source принадлежит `setup-contract-codegen`:
`packages/contracts/eventhub/openapi/openapi.yaml`, alias `eventhub@v1`,
OAS 3.1.1 по решению пользователя. Границы описаны в его `coverage.md`.
Wire-описания не дублируются в этом README; generated output вручную не меняется.

## Изолированная Проверка

Из корня checkout, нужны Docker Compose v2, Bash, curl, jq, rg и доступ к Docker:

```sh
bash apps/api/bin/test-product-config.sh
bash apps/api/bin/test-product-preflight.sh
bash apps/api/bin/test-isolated.sh
bash apps/api/bin/test-product-smoke.sh
bash apps/api/bin/test-product-https.sh
```

`test-product-config.sh` проверяет явно выбранные dev/prod модели.
`test-isolated.sh` создаёт уникальные
product/dependency projects, отдельную PostgreSQL `eventhub_test`, применяет,
откатывает и повторно применяет миграцию, запускает Pest, dev/prod cache,
PHPStan, CS Fixer и отрицательные tooling fixtures. SMTP outage переключается
только в собственном Toxiproxy этого прогона. `test-product-smoke.sh` собирает production image
без dev-пакетов, поднимает настоящие FPM/nginx/worker, проверяет HTTP и сохранение
двух продуктовых томов после обычного down. Каждый скрипт удаляет только свои
одноразовые контейнеры, сети и тома; никакие общие reset не вызываются.

`test-product-preflight.sh` отдельно проверяет достижимый CMS restore guard в
`scripts/product.sh up`: valid set, missing ready, missing settings, install-started.
Нужны GNU timeout и уже собранный локальный PHP/FPM image
`eventhub-scaffold-backend-php:8.5.12` (либо `PREFLIGHT_PHP_IMAGE`).
CLI double подменяет только наличие четырёх томов и останавливает запуск перед
dependencies; PHP guard исполняет настоящий Compose с унаследованным CMS entrypoint.
Его контейнер не имеет сети, получает только пустые временные read-only mounts,
не скачивает image и не монтирует настоящие CMS данные. EXIT cleanup удаляет
только собственный уникальный project и временные файлы. Это проверка preflight,
не установка CMS и не подтверждение готовности настоящего restore set.

HTTPS smoke дополнительно требует OpenSSL, Node с native TS stripping, Bun-зависимости
из frozen lockfile и установленный Playwright Chromium. Он собирает настоящий Web
production image из общей Git-базы, поднимает две API FPM replica в test-окружении,
проверяет в браузере CORS/CSRF/cookie и API persistence после reset только своего
dependency project и обычного product down/up. Новые проекты получают уникальные
имена; EXIT trap удаляет только их контейнеры, сети и тома. Ключ и self-signed
сертификат живут во временном `/tmp`; системное доверие, hosts и firewall не меняются.
Порт по умолчанию `18443`, для занятого порта задать `ACCEPTANCE_HTTPS_PORT`.
CMS при этом не запускается: запрос на её host проверяет только cookie/CORS-границу,
не CMS acceptance. Browser test находится в `tests/Product/browser.mts`, runner:
`node --experimental-strip-types`; typecheck отдельно:

```sh
bunx tsc --project apps/api/tests/Product/tsconfig.json
```

`KEEP_PRODUCT_SMOKE=1 bash apps/api/bin/test-product-smoke.sh` оставляет успешный
стенд для client smoke и печатает URL с командами его удаления. Порт выбирается
Docker автоматически и публикуется только на loopback. Это HTTP transport smoke,
не доказательство браузерной HTTPS cookie-интеграции.

Для штатного клиента после поставки пакета (или read-only entry соседнего worktree):

```sh
API_SMOKE_ORIGIN=http://127.0.0.1:PORT \
  API_CLIENT_ENTRY=/absolute/path/to/packages/api-client/src/index.ts \
  bash apps/api/bin/test-client-smoke.sh
```

Нужны Bun для временного bundle и Node >=24 для fetch. Скрипт не устанавливает
пакеты, не меняет source/generated output/lockfile; bundle удаляется после прогона.
Он вызывает настоящие операции browser/server factories под Node, проверяет generated
валидацию ответа, CORS headers, request ID и повторное использование cookie.
Browser factory выполняется через настоящий fetch, но вне браузера: cookie
policy браузера и HTTPS остаются отдельным acceptance.

Не запускать integration/HTTP suites на общей или продуктовой БД: они изменяют
session/migration metadata. Mailer suite дополнительно требует
`API_TEST_INFRASTRUCTURE=1` и собственный SMTP/Toxiproxy. Самый простой
воспроизводимый путь для всего набора: `test-isolated.sh`.

## App-Local Инструменты

Для отдельных команд, без установки PHP на хост:

```sh
docker build --target development -t eventhub-scaffold-backend-php:8.5.12 apps/api
bash apps/api/bin/runtime.sh composer install --no-interaction --prefer-dist
bash apps/api/bin/runtime.sh composer check-platform-reqs
bash apps/api/bin/runtime.sh php bin/console cache:warmup --env=dev
bash apps/api/bin/runtime.sh composer analyse
bash apps/api/bin/runtime.sh composer format:check
bash apps/api/bin/runtime.sh composer tooling:negative
```

`runtime.sh` принимает `API_IMAGE`, `API_DOCKER_NETWORK`, `API_ENV_FILE`, запускает
контейнер от UID/GID пользователя и монтирует только `apps/api`. Примеры env
не содержат рабочих секретов. Composer не использует ignore-platform-reqs.

Команды Composer: `test`, `test:unit`, `test:integration`, `test:http`, `analyse`,
`format`, `format:check`, `tooling:negative`, `cache:prod`, `check`.
`test` и `test:http` сначала пересобирают production cache: prod route collection
не должна проверяться по старому кешу после изменения исходников.
`analyse` требует предварительно прогретый dev container XML.
`format` изменяет файлы; `format:check` и отрицательные проверки их не исправляют.
Не запускать одновременно команды, пересобирающие один bind-mounted `var/cache`.

Readiness ограничивает lazy DBAL PDO/PgSQL connect/startup через
`doctrine.dbal.options` (`PDO::ATTR_TIMEOUT`, 3 секунды), отдельно от SQL
`statement_timeout`. DBAL 4.6 не передаёт URL-параметр `connect_timeout` в PDO DSN;
PDO PgSQL 8.5 берёт connect timeout из constructor driver options.
Тест с принятым TCP-соединением и зависшим PostgreSQL startup проверяет настоящий
503 до закрытия сервера в test/prod. Это не общий deadline для DNS и нескольких hosts.

## Продуктовый Стенд

Базовые `compose.product.yaml` и `compose.product.dev|prod.yaml` сохраняют
самостоятельный API/worker/nginx/PostgreSQL/RabbitMQ runtime. Полная модель добавляет
явные `compose.product.full.yaml` и `compose.product.full.dev|prod.yaml`:
настоящий Web Dockerfile, CMS через `extends` её app-local Compose и общий nginx TLS
edge. Это два project: product и независимые doubles. CMS имеет отдельную Percona DB,
internal network и четыре собственных тома, без доступа к API PostgreSQL.

Подготовить отдельный ignored `PRODUCT_ENV_FILE` по `.env.product.example`.
Обязательны согласованные `APP_SECRET`, `POSTGRES_PASSWORD`, `DATABASE_URL`,
`RABBITMQ_PASSWORD`, `MESSENGER_TRANSPORT_DSN`, `WEB_ORIGIN`,
`SESSION_COOKIE_DOMAIN`, `CMS_API_URL`, `DEPENDENCY_NETWORK`. Пароли в DSN
должны соответствовать сервисам, специальные символы должны быть URL-encoded.
`TEST_DATABASE_URL` задаётся отдельно для тестов и никогда не указывает на product DB.
`MAILER_DSN`, `GATEWAY_API_URL`, `PARTNER_API_URL` задают внешние подключения.
`APP_SECRET` и session serialization должны быть совместимы между репликами.

Для самостоятельного API без CMS env, artifact и TLS:

```sh
export PRODUCT_STACK=api
export PRODUCT_ENV_FILE=apps/api/.env.product.local
export PRODUCT_PROJECT=eventhub-product-local
export DEPENDENCY_PROJECT=eventhub-dependencies-local
export DEPENDENCY_ENV_FILE=.env.example
export DEPENDENCY_NETWORK=eventhub-dependencies-local_default
export MODE=dev
bash scripts/product.sh config
bash scripts/product.sh up
bash scripts/product.sh ps
bash scripts/product.sh down
```

В API-режиме `up` сначала запускает отдельный dependency project, затем собирает runtime,
ожидает PostgreSQL/RabbitMQ, устанавливает dev dependencies только в dev,
применяет миграции и запускает API/worker/nginx. `API_HTTP_PORT` задаётся в
product env; по умолчанию URL `http://127.0.0.1:8083`.
Для prod явно выбрать `MODE=prod`: dev override не загружается, исходники
не bind-mounted, API/worker работают non-root с read-only root и tmpfs.
Production image получает настройки из окружения, без `.env` внутри образа.
Cookie остаётся Secure и на loopback HTTP; это не настройка браузерного dev.

### Полный HTTPS Runtime

В ignored product env добавить параметры из `.env.product-full.example`.
Примеры паролей не использовать на настоящем стенде. `WEB_HOST=eventhub.<domain>.<zone>`,
`API_HOST=api.eventhub.<domain>.<zone>`, `CMS_HOST=cms.<domain>.<zone>`.
`SESSION_COOKIE_DOMAIN` равен Web host, без родительского домена.
`WEB_ORIGIN`, `NEXT_PUBLIC_API_URL` и `CMS_API_URL` используют HTTPS и одинаковый
внешний порт (или все без порта для 443). Wrapper отклоняет несогласованные значения.
`API_INTERNAL_URL` для Web фиксирован как `http://api-http:8080`, не FPM `api:9000`;
публичный API URL одновременно передаётся как build arg и runtime env.
После изменения публичного origin Web image нужно пересобрать.

`TLS_CERT_FILE` и `TLS_KEY_FILE` должны указывать на существующие файлы сертификата
с тремя SAN и приватного ключа вне Git. Mount не создаёт отсутствующие пути.
По умолчанию HTTPS публикуется на `127.0.0.1:8443`; для production оператор явно
задаёт `HTTPS_BIND`/`HTTPS_PORT`, DNS и доверенный сертификат. ACME, установка CA,
изменение hosts/firewall не автоматизированы. Прямые HTTP-порты API/CMS в full
модели сняты. Cookie остаются Secure; CMS cookie host-only, без SSO.

До полного запуска CMS-владелец должен передать согласованное восстановленное
состояние **всех четырёх** томов выбранного нового product project:
`<project>_cms-database`, `<project>_cms-core`, `<project>_cms-upload`,
`<project>_cms-state`. DB credentials и приватные settings должны соответствовать
этому restore set. Нельзя подключать для теста живые тома другого project.
`CMS_ENV_FILE` предоставляет владелец вне Git; product wrapper не принимает лицензию,
не вызывает CMS bootstrap/configure и не меняет пароль администратора. При отсутствии
томов, ready marker/settings либо наличии install-started запуск останавливается.
После согласованного handoff:

```sh
export PRODUCT_STACK=full
export PRODUCT_ENV_FILE=/absolute/private/product.env
export CMS_ENV_FILE=/absolute/private/cms-runtime.env
export PRODUCT_PROJECT=eventhub-product-local
export DEPENDENCY_PROJECT=eventhub-dependencies-local
export DEPENDENCY_ENV_FILE=.env.example
export DEPENDENCY_NETWORK=eventhub-dependencies-local_default
export MODE=dev
bash scripts/product.sh config
bash scripts/product.sh up
bash scripts/product.sh ps
```

Для production повторить с `MODE=prod`: wrapper явно выбирает только prod layers,
Web/API source mounts отсутствуют, dev override автоматически не загружается.
API получает две replica с общей PostgreSQL session table. Сам по себе такой состав
не доказывает zero-downtime, SSR acceptance или готовность CMS restore.
FastCGI connect ограничен двумя секундами и двумя upstream attempts. Повтор POST
после его отправки не включён; зависшую бизнес-операцию автоматически не переигрываем.
Полный dev/prod up с настоящей CMS остаётся acceptance gate до её handoff.

`down` сохраняет product volumes и не останавливает зависимости.
`migrate`, `build`, `logs` доступны отдельно. Удаление продуктовых данных требует
`CONFIRM_PRODUCT_RESET`, точно равного `PRODUCT_PROJECT`, и явного `reset`.
`scripts/dependencies.sh` и старые dependency Compose-файлы не изменяются;
их reset не выбирает продуктовую модель.

## Сессии И Очистка

`PdoSessionHandler` хранит session data в PostgreSQL. `SESSION_LIFETIME` задаёт
TTL в секундах; в Symfony 8.1 `sess_lifetime` содержит абсолютный expiry epoch.
`SESSION_CLEANUP_BATCH_SIZE` ограничен диапазоном 1..10000, по умолчанию 1000.
Одна команда удаляет не более одного batch с SKIP LOCKED и DB timeouts:

```sh
docker compose --env-file "$PRODUCT_ENV_FILE" -p "$PRODUCT_PROJECT" \
  -f compose.product.yaml -f compose.product.prod.yaml \
  exec -T api php bin/console app:sessions:cleanup
```

В production scheduler запускать эту команду раз в минуту с указанным cwd/env;
наблюдать число удалений и размер backlog, при необходимости увеличивать частоту.
Не полагаться на вероятностный PHP GC: он отключён.

После CSRF-проверки session-lock освобождается до работы контроллера.
Если контроллер повторно читает/изменяет сессию, он обязан сохранить её перед
долгой внешней операцией. Test-only slow fixture и межпроцессный тест проверяют
именно этот порядок; это не автоматическое закрытие любых будущих сессий.
Session/error fixtures существуют только при `APP_ENV=test`, не входят в prod image.

## Интеграционные Границы

### Синхронизация Контента

Source wire-контракта: `packages/contracts/cms/openapi/openapi.yaml`.
В приватном API окружении нужны `CMS_API_URL` (только HTTPS origin без пути,
userinfo/query/fragment), `CMS_READ_KEY` и `CMS_MEDIA_ORIGIN`.
`CMS_READ_KEY` равен CMS `CMS_CONTENT_READ_KEY`, но не
`CMS_ORGANIZER_DIRECTORY_KEY`: это разные направления и полномочия.
Media origin должен совпадать с экспортируемым CMS origin.
CA задаётся доверенным хранилищем контейнера либо app-local `openssl.cafile` /
`curl.cainfo`; проверку TLS не отключать и системное доверие не менять ради тестов.
Product Compose передаёт эти настройки API и worker, но не запускает sync
автоматически вместо технического Messenger worker.

После добавочных Doctrine migrations, из корня checkout со своим product env/project:

```sh
docker compose --env-file "$PRODUCT_ENV_FILE" -p "$PRODUCT_PROJECT" \
  -f compose.product.yaml -f compose.product.prod.yaml \
  exec -T api php bin/console app:content:status
docker compose --env-file "$PRODUCT_ENV_FILE" -p "$PRODUCT_PROJECT" \
  -f compose.product.yaml -f compose.product.prod.yaml \
  exec -T api php bin/console app:content:sync
docker compose --env-file "$PRODUCT_ENV_FILE" -p "$PRODUCT_PROJECT" \
  -f compose.product.yaml -f compose.product.prod.yaml \
  exec -T api php bin/console app:content:sync --loop --time-limit=3600
```

Для dev выбрать `compose.product.dev.yaml`; для full runtime сохранить также
согласованные full layers. В app-local tooling те же команды выполняются через
`bash apps/api/bin/runtime.sh php bin/console ...` с собственными
`API_ENV_FILE` и `API_DOCKER_NETWORK`. Однократный запуск возвращает код 0 для
`applied`, `unchanged`, `busy`, иначе 1. Scheduler/supervisor запускает отдельный
sync process; loop опрашивает раз в 10 секунд от начала предыдущего цикла.
`--time-limit` ограничивает срок процесса (1..86400 секунд), а не возраст данных.
SIGTERM/SIGINT заканчивает текущий цикл; остановка sync не останавливает API,
CMS или продажи по последним условиям. Для обновления сначала остановить именно
sync process, применить совместимые добавочные миграции, затем возобновить его.

Consumer не следует redirects, передаёт Bearer и snapshot token только заголовками,
проверяет TLS, декодированные bytes/checksum, схему и граф до применения.
Manifest ограничен 1 МиБ, страница 4 МиБ, суммарный transfer 32 МиБ.
Общие 5 секунд включают загрузку и применение; staging использует временный файл,
SQL inserts пакетные. Нарушение бюджета, исчезновение принятого мероприятия,
смена вида UUID или снимок старше принятого сохраняют рабочее поколение.
JSONB-сравнение не создаёт поколение для изменения только форматирования JSON.

Session advisory lock PostgreSQL охватывает загрузку и применение, после crash
освобождается вместе с соединением; reconnect не даёт старому процессу применить
staging. Транзакция переключает документы, поколение и `content_outbox` вместе.
Первое появление события не создаёт перенос; изменение начала даёт ровно одно
намерение `(generation,event_id)`. `created_at` означает время SQL-транзакции,
не точное время commit и не критерий выбора получателей. Relay и Booking history
будут интегрированы отдельно; читать/изменять чужой outbox из будущих модулей нельзя.

`EventConditionsProvider::known()` возвращает `KnownConditions` без TTL и запроса
в CMS; неизвестный UUID вызывает `UnknownEvent`. Для будущей записи использовать
`withLocked($eventId, $callback)`: он открывает собственную READ COMMITTED
транзакцию, блокирует event row и только затем перечитывает условия.
Callback проверяет сроки/занятость и пишет через то же внедрённое DBAL connection;
не открывает вложенную транзакцию, не делает commit/reconnect или внешний I/O.
Ошибка callback откатывает запись вместе с условиями. Sync блокирует те же строки
в UUID-порядке. Интерфейс не является готовым Booking: настоящие allocation,
подтверждение новой цены и гонки с заказом остаются интеграционным gate.

`ContentReadProvider` даёт модулю Catalog внутреннее чтение, без HTTP и
дополнительного обращения к CMS:

- `page($kind, $limit = 100, $after = null, $expectedGeneration = null)`:
  `ContentReadResult` с `generation`, `documents` в UUID-порядке и `nextAfter`.
  Для продолжения передать UUID и поколение предыдущей страницы.
- `event($eventId, $expectedGeneration = null)`: `ContentEvent` с `generation`
  и `document`; отсутствующий или некорректный UUID даёт `UnknownEvent`.
- `batch($kind, $ids, $expectedGeneration = null)`: `ContentReadResult` со
  всеми найденными документами нужного вида, без дублей, в UUID-порядке.
  Для связей передать поколение исходного мероприятия или страницы.

Виды: `event`, `venue`, `city`, `speaker`, `topic`. Страница ограничена 1–100
строками; batch принимает список до 100 UUID, включая пустой. Неверный ввод
даёт `InvalidArgumentException`. Если ожидаемое поколение уже сменилось,
`GenerationChanged` требует начать чтение заново. Исторических поколений для
пагинации нет. Документы сохраняют RU/EN и могут содержать скрытый контент:
потребитель применяет правила доступа и строит разрешённую выдачу, не
сериализует внутренние документы в публичный HTTP как есть.

`RescheduleIntentReader::read(?RescheduleCursor $after = null, int $limit = 100)`
возвращает `ReschedulePage`: `items` в порядке `(generation, eventId)` и
`nextCursor`. Лимит 1–100; `null` начинает чтение с начала журнала. Сохранять
курсор после последнего успешно импортированного намерения; пустая порция
возвращает входной курсор, пригодный для следующего опроса.
`RescheduleIntent` содержит `source`, `generation`, `eventId`, `previousStart`
и `newStart` (абсолютные моменты в UTC). `RescheduleIntentReader::SOURCE`
идентифицирует единственный текущий поток поколений: его нельзя переиспользовать
для другой истории без согласованной передачи исходных данных и курсоров.
Потребитель владеет checkpoint, идемпотентным импортом и обработкой уведомлений.
Чтение ничего не изменяет и не подтверждает; это не отправка письма и не
источник данных для каталога или оформления.

Диагностика показывает последнюю попытку/успех, возраст, результат, длительность,
поколение и checksum, но не документы, DSN, keys или upstream body.
`upstream_unavailable`, `invalid_snapshot`, `budget_exceeded`, `lock_lost` и
`storage_unavailable` не очищают последние условия и не вводят TTL продаж.
После восстановления связи следующий цикл заново сверяет полный снимок:
ручного ремонта цены/лимита/публикации в read-модели нет.
Переносы за время сбоя сводятся к переходу от принятого начала к итоговому.

При ротации сначала выставить новый read key в CMS и прежний в её previous slot,
затем заменить API `CMS_READ_KEY` и перезапустить только собственный sync process
с новым окружением. Проверить успешную синхронизацию и убрать previous key в CMS
через согласованное пересоздание своего PHP service с прежними томами.
Не печатать env/config/headers. При restore CMS остановить sync до проверки
происхождения полного restore set и сверки защищённых UUID; отказ по времени
снимка не доказывает происхождение восстановленной БД.

Откат кода сохраняет PostgreSQL read-модель и outbox. `down()` разрешён только
до первого принятого поколения и при пустой истории; тот же advisory fence
исключает гонку с активным sync. Нельзя удалять таблицы/metadata ради повторного
запуска миграций. Для принятого контента использовать совместимый откат кода либо
добавочное исправление вперёд. CMS UUID/защитные маркеры также сохраняются.

Проверки Content: `ContentConsumerTest`, `KnownConditionsTest` (Unit),
`ContentMigrationTest`, `ContentReadModelTest`, `ContentReadProviderTest`, `ContentSyncTest`,
`ContentConditionsTest`, `ContentOutboxTest`, `ContentDiagnosticsTest`,
`RescheduleIntentReaderTest`, `ContentTransportTest` (Integration). Последний использует настоящий HTTPS,
локальный доверенный только тесту CA и реальный polling CLI, но не настоящую CMS.
Итоги и ограничения: [verification.md](../../openspec/changes/add-bitrix-content-module/verification.md).
IAM/Booking/Web и предел 30 секунд всей цепочки этими тестами не подтверждены.

### Остальные Границы

Browser smoke проверяет настоящий Web runtime и API boundary, но не подменяет
поставку Web consumer: текущая общая база ещё не содержит его новых client/SSR flows.
После их Git-интеграции нужны настоящий SSR session read через два API и CMS
HTTPS/admin/cookie/persistence acceptance на согласованном restore set.
Задачи 5.1/5.2/5.4 пока остаются открыты в непроверенной части.
Техническая очередь не даёт гарантии атомарного DB+broker
commit; Content сохраняет свой SQL intent, а общий бизнес-outbox/relay
и доставка остаются отдельной реализацией.
