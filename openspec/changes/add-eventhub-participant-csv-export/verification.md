# Проверки реализации

## 4 декабря 2026 года

Первый контрольный срез (3/7, до продолжения ниже), не кандидат для выкладки: реализованы контракт,
приём запроса, чтение состояния и сериализация снимка. Worker, постоянное
хранилище, скачивание, аудит, очистка и Web ещё не реализованы.
В частности, публикация CSV-сообщений в действующий jobs consumer до задачи
2.2 не является поддержанным сценарием.

### Изолированное окружение

Использованы только собственные Compose projects `eventhub-csv-export-api`
(PostgreSQL и RabbitMQ) и `eventhub-csv-export-deps` (Mailpit и Toxiproxy).
Конфигурация синтетическая, находится вне репозитория.
Для AMQP timeout-теста собственный Toxiproxy подключён также к собственной
сети `eventhub-csv-export-api_product`. Чужие контейнеры, сети, тома и порты
не использовались; тома не удалялись.

Первый полный прогон на ранее использовавшейся тестовой БД завершился
с результатом 328 passed, 18 failed, 6 skipped. Он выявил оставшиеся
тестовые данные и недоступность RabbitMQ из сети Toxiproxy. CSV HTTP fixtures
теперь очищаются как до, так и после каждого теста, включая delivery.
Повтор выполнен на новой пустой БД `eventhub_csv_full_20261204`, без сброса
или удаления прежней БД.

### API

Целевой прогон через API Docker runtime:

```sh
env API_ENV_FILE=/tmp/eventhub-csv-export.env \
  API_DOCKER_NETWORK=eventhub-csv-export-api_product \
  bash apps/api/bin/runtime.sh vendor/bin/pest \
  tests/Integration/ParticipantCsvSnapshotTest.php \
  tests/Http/ParticipantCsvExportTest.php
```

Результат: **26 passed, 126 assertions**.

Проверены:

- атомарность command receipt, запроса и outbox, включая принудительный отказ записи;
- текущие роль и назначение организатора, недоступность CMS и обход CMS администратором;
- изоляция состояния по владельцу и событию, в том числе для другого администратора;
- повтор исходного запроса после завершения, конфликт изменённого payload,
  новая выгрузка с новым ключом и ограниченное ожидание конкурентной команды;
- field errors без создания receipt при неверном фильтре или лишних полях;
- все четыре статуса, московская дата подтверждения, сохранение даты при отмене
  и пустая дата у ни разу не подтверждённых записей;
- BOM, порядок колонок, кавычки, переносы, обратная косая черта, нейтрализация
  формул в имени и e-mail;
- ровно 15 000 строк, отказ вместо усечения на 15 001-й, фильтр до ограничения
  и стабильный порядок строк.

Контрольная инверсия условия защиты CSV-ячеек дала **9 failed**.
Условие восстановлено; приведённый целевой прогон выполнен после восстановления.

Полный API прогон выполнен штатным `composer test` после применения всех
21 миграций на новую БД в API Docker runtime. Локальный wrapper
`/tmp/eventhub-csv-full-suite.php` менял только имя тестовой БД в переданном DSN,
затем последовательно запускал миграции и `composer test`.

```sh
env API_IMAGE=eventhub-scaffold-backend-php:8.5.12 \
  DEPENDENCY_NETWORK=eventhub-csv-export-deps_default \
  docker compose --env-file /tmp/eventhub-csv-export.env \
  -p eventhub-csv-export-api \
  -f compose.product.yaml -f compose.product.dev.yaml \
  run --rm -T --no-deps \
  -v /tmp/eventhub-csv-full-suite.php:/tmp/eventhub-csv-full-suite.php:ro \
  -e APP_ENV=test -e API_TEST_INFRASTRUCTURE=1 \
  api php /tmp/eventhub-csv-full-suite.php eventhub_csv_full_20261204
```

Результат: **346 passed, 3396 assertions, 6 skipped**, exit code 0.
Шесть сценариев реального payment gateway пропущены штатными guards:
выделенный gateway с test controls не запускался. Это не результат их проверки.

`composer analyse` и `composer format:check` через API Docker runtime
завершились с exit code 0; PHPStan не обнаружил ошибок.

### Contracts и клиент

- `bun run --cwd packages/contracts lint`: четыре контракта валидны,
  17 существующих ignored problems.
- `bun run --cwd packages/api-client generate`: клиент перегенерирован.
- `bun run --cwd packages/api-client generate:check`: 207 файлов актуальны.
- `bun run --cwd packages/api-client typecheck`: exit code 0.
- `bun run --cwd packages/api-client test:unit`: **103 passed** вне sandbox.
  Исходная попытка внутри sandbox дала пять ошибок `spawnSync bun EPERM`;
  они не были засчитаны как PASS.
- `bun run --cwd packages/api-client fmt:check`: exit code 0.
- `bun run lint`: exit code 0.

### Границы проверки

HTTP-тесты используют настоящий Symfony и выделенный PostgreSQL, но проверка
назначения организатора подменяет только внешний CMS HTTP transport.
Это не HTTPS-приёмка реальных Web, Symfony и CMS.

Общий acceptance-стенд не изменялся. На первом срезе задачи 2.2, 2.3, 3.1 и 3.2 оставались
незавершёнными. Для 3.1 также требуется согласованная интеграция рабочего
списка из `add-eventhub-web-workspaces`; ветки самостоятельно не сливались.

## Продолжение: Worker, Выдача И Очистка

Реализованы и проверены задачи 2.2 и 2.3. Общий прогресс: **5/7**;
Web и реальная HTTPS-приёмка остаются открытыми.

### Целевой API Набор

```sh
env API_ENV_FILE=/tmp/eventhub-csv-export.env \
  API_DOCKER_NETWORK=eventhub-csv-export-api_product \
  bash apps/api/bin/runtime.sh vendor/bin/pest \
  tests/Integration/ParticipantCsvWorkerTest.php \
  tests/Integration/ParticipantCsvDownloadTest.php \
  tests/Integration/ParticipantCsvMigrationTest.php \
  tests/Integration/ParticipantCsvSnapshotTest.php \
  tests/Http/ParticipantCsvExportTest.php
```

Итоговый повтор после восстановления контрольной мутации:
**42 passed, 235 assertions**, exit code 0.

Добавлены и проверены:

- единый набор handlers общей jobs-очереди для переносов и CSV;
- повторная проверка назначения до обработки, отсутствие файла при отзыве,
  восстановление того же запроса после CMS 503 и временного отказа хранилища;
- отказ с безопасным `failureCode` при 15 001 строке и отображение терминального
  отказа после исчерпания штатных Background retries;
- эксклюзивная запись, fsync, атомарное переименование, права 0700/0600,
  fencing и неизменность готового файла/срока при повторе;
- реальный console worker и RabbitMQ: SIGKILL после записи файла, до commit,
  повторное получение сообщения новым процессом и одна опубликованная ссылка;
  оставшийся несвязанный артефакт не является вторым готовым результатом;
- приватная выдача с текущими правами, изоляция по автору/событию, отказ после
  отзыва назначения и при недоступности CMS, обход CMS владельцем-администратором;
- настоящий Symfony HTTP attachment с BOM и `no-store`; отказ 410 на точной
  границе 24 часов до очистки, согласованность состояния с микросекундной границей;
- аудит одного создания при replay и только разрешённых выдач: автор,
  событие, фильтр, request ID; содержимого CSV в аудите нет;
- повторная очистка просроченных и старых несвязанных `.csv`/`.part`,
  сохранение действующего файла независимо от mtime;
- сохранение ссылки при недоступном хранилище и успешный следующий проход;
  реальный cleanup CLI, остановка loop по SIGTERM, отсутствие строк участников
  и ключей файлов в выводе;
- up/down пустой схемы всех трёх миграций и отказ отката при наличии истории,
  артефактов или причин отказа, без потери метаданных.

Сначала зафиксированы RED для отсутствующего worker, проверок ошибок,
отсутствующих download/cleanup, создания аудита, HTTP-маршрута, terminal failure,
причины превышения лимита и очистки при отключённом хранилище.
Отдельно RED обнаружил раннее истечение при округлении timestamp до секунд;
сравнение теперь использует исходную точность PostgreSQL.
Контрольная инверсия условия обработки `preparing` дала ожидаемый FAIL
(`preparing` вместо `ready`); условие восстановлено до итогового прогона.

Первый CLI-прогон также обнаружил некорректный JSON синтетического
`NOTIFICATION_PROOF_KEYS` при передаче через Docker env-file: тестовый дочерний
процесс теперь явно получает `{}`. Это не было засчитано как успешная проверка.

### Полный Набор И Tooling

Полный штатный `composer test` выполнен тем же wrapper, что и на первом срезе,
но на новой БД `eventhub_csv_full_2026120402`. Прежние БД не сбрасывались.
Применены все 23 миграции.

```sh
env API_IMAGE=eventhub-scaffold-backend-php:8.5.12 \
  DEPENDENCY_NETWORK=eventhub-csv-export-deps_default \
  docker compose --env-file /tmp/eventhub-csv-export.env \
  -p eventhub-csv-export-api \
  -f compose.product.yaml -f compose.product.dev.yaml \
  run --rm -T --no-deps \
  -v /tmp/eventhub-csv-full-suite.php:/tmp/eventhub-csv-full-suite.php:ro \
  -e APP_ENV=test -e API_TEST_INFRASTRUCTURE=1 \
  api php /tmp/eventhub-csv-full-suite.php eventhub_csv_full_2026120402
```

Результат: **361 passed, 3494 assertions, 6 skipped**, exit code 0.
Шесть пропусков относятся к недоступному реальному payment gateway.
Тест отката CSV-миграций добавлен после этого полного прогона и включён
в приведённый выше финальный целевой набор.

- `composer analyse`: ошибок нет, dev container XML предварительно обновлён.
- `composer format:check`: 0 исправлений из 271 файла.
- `bun run lint:contracts`: все четыре контракта валидны, 17 прежних ignored problems.
- `bun run --cwd packages/api-client generate`, `bun run generate:check`:
  output актуален, 207 файлов; добавлен безопасный `failureCode`.
- `bun run --cwd packages/api-client typecheck`: exit code 0.
- `bun run --cwd packages/api-client test:unit`: **103 passed** вне sandbox.
- `bun run lint` и scoped `oxfmt --check`: exit code 0.
- `bash apps/api/bin/test-product-config.sh`: dev/prod и full layers прошли.
- `bash apps/api/bin/test-product-preflight.sh`: все четыре сценария прошли.
- `bash -n` изменённых shell runners и `openspec validate ... --strict`: exit code 0.

### Production Image И Границы Проверки

`bash apps/api/bin/test-product-smoke.sh` собрал отдельный production image
`eventhub-api-product-fifjv1qe-php:local`, создал только свои projects и применил
23 миграции, но **не прошёл полный smoke**: при создании своей edge-сети Docker
вернул `all predefined address pools have been fully subnetted`.
Скрипт остановил свои projects; все тома сохранены. Глобальный IPAM и чужие
сети не изменялись.

Отдельная проверка постоянного хранения использовала этот image без сети
и публичных портов: один контейнер записал синтетический CSV в свой сохранённый
том `eventhub-api-product-fifjv1qe_api-participant-csv`, второй новый контейнер
прочитал ровно те же байты. Подтверждены UID 33, каталог 0700 и файл 0600.
Probe находится в `/tmp/eventhub-csv-volume-probe.php`; том не удалялся.

Дополнительный `eventhub-csv-export-production-check` запускал только
production API, nginx, jobs и cleanup через временный overlay
`/tmp/eventhub-csv-production-existing-networks.yaml`.
Он подключался только к уже существовавшим собственным сетям
`eventhub-csv-export-api_product` и `eventhub-csv-export-deps_default`,
использовал свою тестовую БД и случайный loopback-порт 33161.
Новых подсетей не выделялось. Подтверждены:

- readiness 200 с `{"status":"ready"}`;
- CSV download без сессии: 401 Problem Details, `AUTHENTICATION_REQUIRED`,
  `no-store, private`, `noindex`, без выдачи файла;
- production cleanup CLI: exit code 0;
- все четыре контейнера running, restart count 0.

Затем только этот дополнительный project остановлен через `down`;
тома и существующие сети сохранены. Это ограниченная production-проверка,
не успешный полный штатный smoke и не HTTPS-приёмка реальных Web/API/CMS.

Для 3.1 согласованный готовый commit кабинетов ещё не предоставлен:
доступный ref `openspec/add-eventhub-web-workspaces` на момент проверки
указывал на базовый `c6f00c04d41605998c6247f7935b88d3aee1d9c4`.
Координатор подтвердил, что кандидат будет согласован после готовности кабинетов.
Соседние ветки и файлы не переносились. Общий acceptance deployment не изменялся;
browser E2E и задача 3.2 остаются невыполненными.

## Продолжение: Независимый Web-Контрол

По согласованию с координатором и владельцем `add-eventhub-web-workspaces`
подготовлен `ParticipantCsvExport` с публичным entry
`apps/web/src/features/participant-csv-export/index.ts`.
Предполагаемая точка подключения: панель фильтров на
`/{locale}/workspace/events/{eventId}/participants` после успешного
авторизованного чтения списка. Своя страница, route или дубликат списка не созданы.

Публичные props: `eventId`, текущий `status` из generated контракта
(`null` без фильтра), `messages` из RU/EN `ParticipantCsvExport`.
Необязательный `client` используется для клиентской композиции и тестов;
серверный родитель передаёт только сериализуемые props.
Курсор не принимается. Внешний список должен валидировать URL-фильтр через
generated `listEventParticipantsQuerySchema`.

Добавлены только CSV-методы рукописного API client и политика бинарного ответа
в существующем transport. JSON/Problem Details и прежние гарантии не обходятся.
Обновлённый control:

- получает CSRF текущей сессии по действию, фиксирует фильтр и idempotency key;
- при неизвестном исходе повторяет исходную команду даже после изменения фильтра;
- опрашивает состояние без блокировки соседних элементов; после сбоя чтения
  допускает явный повтор проверки, без второго POST;
- показывает состояния, локальные RU/EN ошибки, ограничение 15 000
  и новое формирование с новым ключом и актуальным фильтром;
- получает CSV через защищённый transport как Blob, не через публичную ссылку;
  временный object URL используется только для локального скачивания и освобождается;
- прекращает работу после unmount или смены мероприятия, не применяет старый
  ответ и не сохраняет поздно полученный файл;
- обрабатывает download 410 как истечение, 403 как потерю доступа;
  upstream diagnostics, CSRF и содержимое CSV не выводятся в DOM.

Дополнительно найдено расхождение download-контракта с настоящим Symfony:
`StreamedResponse` после установки `Cache-Control: no-store` фактически отдаёт
`no-store, private`. Это проверено диагностической командой в собственном
API Docker runtime с синтетическим пустым callback, без данных участников.
Прежний CSV success-header ссылался на `PrivateNoStore` с точным `const: no-store`,
поэтому проверенный transport отвергал правильный ответ.
Добавлены три RED-regression для безопасных companion directives.
Только CSV download переведён на существующий `NoStore` с обязательным
настоящим no-store и безопасными companions; общий `PrivateNoStore` и другие
endpoint не изменены. Клиент перегенерирован штатным codegen.
Browser download-fixture теперь воспроизводит `no-store, private`.

### Проверки Независимой Части

RED: 18 transport-тестов обнаружили отсутствие методов.
Для browser сначала не разрешался импорт отсутствующего feature; после
минимального пустого компонента все 8 исходных поведенческих сценариев дали FAIL
на отсутствующих действиях. Далее набор расширен проверками жизненного цикла.

Контрольная мутация `retry && intent` в `!retry && intent` дала ожидаемый FAIL
сценария неизвестного исхода: повтор с новым фильтром не вернул исходную выгрузку.
Условие восстановлено до финального полного browser-прогона.

```sh
bun run --cwd packages/api-client test:unit
bun run --cwd packages/api-client typecheck
bun run --cwd apps/web test:unit
bun run --cwd apps/web test:browser
env NEXT_PUBLIC_API_URL=https://api.fixture.test \
  API_INTERNAL_URL=http://api.fixture.test \
  bun run --cwd apps/web typecheck
bun run generate:check
bun run lint:contracts
bun run lint
```

Фактические результаты:

- API-client unit: **124 passed**, включая 21 CSV transport-сценарий.
- Web unit: **57 passed**.
- Web browser: **33 passed**, включая 12 CSV-сценариев в настоящем Chromium.
- Typecheck API client и Web: exit code 0 с указанными синтетическими origins.
- Generated freshness: **207 файлов**, exit code 0; output не перезаписывался.
- Contracts: четыре контракта валидны, 17 прежних ignored problems.
- Root lint: exit code 0.

Первый browser-запуск внутри sandbox остановился на `listen EPERM`.
Полный client unit suite внутри sandbox дал пять `spawnSync bun EPERM`
в generation-тестах. Эти попытки не засчитаны; приведённые успешные прогоны
выполнены вне sandbox. Первый Web typecheck без обязательного env остановился
на validation, затем повторён с синтетическими origins.

Проверены неизменные BOM/байты бинарного файла, выбор schema по статусу,
неверные media type/cache/noindex, безопасные Problems 401/403/404/409/410/503,
изоляция ресурсов, server session cookie, signal при чтении тела,
клавиатура, повтор после неизвестного исхода, смена фильтра/мероприятия,
отмена command/poll/download и отсутствие горизонтального overflow на 320px.
Скриншоты синтетического harness сохранены в игнорируемом
`apps/web/.vitest/attachments/csv-control-{desktop,mobile}.png`.
Они проверяют только независимый control, не готовый рабочий список.

### Оставшиеся Зависимости

Задача 3.1 остаётся открытой до согласованного переноса кабинетов, подключения
feature и browser E2E реального маршрута. Задача 3.2 требует отдельного
согласованного окна и собственного HTTPS-стенда с настоящими Web/API/CMS.
Независимые browser-тесты используют fetch fixtures и не доказывают
CORS/CSRF/TLS, авторизацию или аудит настоящего Symfony/CMS.
Product HTTPS runtime и общий acceptance-стенд на этом этапе не запускались
и не изменялись; выполнена только описанная диагностическая команда в собственном
API Docker. Чужие worktrees, Docker-сети, тома и порты не использовались.
Серверный portable-кандидат `/tmp/eventhub-csv-server-candidate-W4nd01.tar.gz`
оставлен неизменным срезом; новые Web/transport-правки и исправление download-header
в него не включены. При интеграции старого кандидата это исправление обязательно;
его прежний download-контракт не соответствует реальному заголовку Symfony.

## Совмещённый Web-Кандидат, 4 Декабря 2026

По поручению координатора интеграция выполнена только в самостоятельной копии
`/tmp/eventhub-csv-integration-OMYRbJ/repo`. Исходные product-файлы этого worktree,
другие worktrees и master не изменялись. База копии:
`c6f00c04d41605998c6247f7935b88d3aee1d9c4`.
Сначала применён кандидат рабочих кабинетов
`/tmp/eventhub-workspace-candidate.jON1Xp.patch`
(SHA-256 `66e56f5c9fc11093947413aa550921c29ea1e6598a186fa644d39cb570a8adda`),
затем CSV handwritten delta и исходный OpenAPI. Generated-клиент не совмещался
вручную: он заново создан из объединённого контракта, 221 файл.
Конфликт README разрешён сохранением разделов обеих возможностей.

CSV встроен только в `ready` списка с `event.data.eventId` и
`activeStatus ?? null`. Route E2E выявил потерю активной выгрузки при native
переходе по фильтру/пагинации. Эти ссылки переведены на Next Link через тонкий
`WorkspaceLink`, использующий стили общего UI kit и `prefetch={false}`.
Отдельный RED воспроизвёл смещение текста pager из-за scaffold `nav a`:
правило узко исключает `[data-slot="button"]`. Проверены геометрия текста,
десктопные скриншоты и RU/EN мобильные скриншоты, в том числе на 320px.

Согласованная координатором проверка отказа 403/503 различает текущий DOM
и исходный документ, сохраняющий прежний авторизованный inline RSC snapshot
после soft navigation. Проверяются удаление прежних строк, capacity и CSV
из `main`, новый denied RSC без PII/диагностики и свежий authenticated GET:
raw SSR HTML без PII/диагностики, с `no-store` и `noindex, nofollow`.
Проверка прямого чужого входа сохранена. Политика доступа не ослаблялась.

### Команды И Результаты

Команды выполнялись из `/tmp/eventhub-csv-integration-OMYRbJ/repo`:

```sh
env NEXT_PUBLIC_API_URL=https://api.eventhub.example.test \
  API_INTERNAL_URL=http://127.0.0.1:34727 bun run --cwd apps/web build
env WEB_E2E_PORT=34717 WEB_E2E_API_PORT=34727 bun run --cwd apps/web test:e2e
bun run --cwd apps/web test:browser
bun run --cwd apps/web test:unit
bun run --cwd packages/api-client test:unit
env NEXT_PUBLIC_API_URL=https://api.eventhub.example.test \
  API_INTERNAL_URL=http://127.0.0.1:34727 bun run --cwd apps/web typecheck
bun run --cwd packages/api-client typecheck
bun run lint:contracts
bun run generate:check
bun run lint
```

- Production build и оба typecheck: exit code 0.
- Полный app-local route E2E: **44 passed**, desktop/mobile, включая 8 CSV cases.
- Полный Web Browser Mode: **33 passed**; Web unit: **57 passed**.
- Полный API-client unit: **127 passed**.
- Contracts: четыре валидных контракта, 17 прежних ignored problems.
- Generated freshness: **221 файл**, exit code 0.
- Root lint, scoped oxfmt и `git diff --check`: exit code 0.
- Независимое read-only ревью CSV/Web integration: findings нет;
  reviewer runtime не запускал и не подтверждает HTTPS.

Неудачные промежуточные попытки не засчитаны: Turbopack отверг внешние symlinks
dependencies (заменены локальной копией); route fixture сначала требовала JSON
import attributes, правильный URL exports и exposed `X-Request-ID` для
cross-origin CSRF. Первый интегрированный route прогон обнаружил потерю job
при native navigation. Следующий показал четыре описанных выше расхождения
проверки старого document snapshot. Layout RED получил `display: block`;
после CSS-исправления слишком строгое ожидание `inline-flex` уточнено на
computed `flex` для flex item. Финальный полный route прогон: 44/44.

### Граница Готовности

Координатор подтвердил: 3.1 отмечается только в проверенном совмещённом
кандидате после финальной сверки патчей. Здесь 3.1 остаётся открытой до
контролируемого импорта, поскольку композиция рабочих кабинетов не перенесена
в исходный checkout. Задача 3.2 открыта везде. Fixture E2E не доказывает
настоящие Symfony/CMS, CORS/CSRF/cookies/TLS, файл и аудит.
Общий HTTPS-стенд оставлен без мутаций; окно согласуется отдельно.
PHP/Docker-проверки в этом интеграционном ходе не повторялись.

## Локальная Интеграционная Ветка 6 Декабря 2026

После отдельного разрешения пользователя создан самостоятельный checkout:
`.cache/csv-local-integration/repo`, ветка
`integration/csv-workspaces-20261206`. Это не detached-кандидат предыдущих
разделов. Исходные ветки CSV, кабинетов и master не изменялись, push и merge
не выполнялись.

Исходные ревизии:

- CSV: `3ebb0ed976313968c7882af4a50931cd92bc6e0b`.
- Общая база: `507261b44b7913845792c09b3b9071e6a8a7199f`.
- Согласованный агентом актуальный снимок кабинетов:
  `77a32585f0c0b36cd0fe2a4dd781c6d9d035056f`, включая 2.1/2.2.

Перенесён только зафиксированный снимок. Незакоммиченные правки другого
checkout не читались. Generated output не переносился: клиент заново создан
из объединённого контракта (221 файл). Единственный текстовый конфликт
API-client README разрешён сохранением обеих секций.
Шесть файлов композиции из прошлого glue проверены относительно нового SHA:
между `afe11c9` и `77a3258` они не менялись, `git apply --check` прошёл.
Это не использование `afe11c9` как актуальной базы.

Фактические проверки в новой ветке:

```sh
bun run lint:contracts
bun run --cwd packages/api-client generate
bun run generate:check
bun run --cwd packages/api-client typecheck
env NEXT_PUBLIC_API_URL=https://api.eventhub.example.test \
  API_INTERNAL_URL=http://127.0.0.1:44764 bun run --cwd apps/web typecheck
bun run test:unit
bun run --cwd apps/web test:browser
env NEXT_PUBLIC_API_URL=https://api.eventhub.example.test \
  API_INTERNAL_URL=http://127.0.0.1:44764 bun run --cwd apps/web build
env WEB_E2E_PORT=44763 WEB_E2E_API_PORT=44764 \
  NEXT_PUBLIC_API_URL=https://api.eventhub.example.test \
  API_INTERNAL_URL=http://127.0.0.1:44764 bun run --cwd apps/web test:e2e
```

PASS: четыре контракта (17 прежних ignored), freshness 221, оба typecheck,
полный JS unit 249/26 файлов, Web Chromium Browser Mode 45/9 файлов,
production build, полный fixture route E2E 80/80 desktop/mobile.
Из них восемь проверяют CSV. Порты 44763/44764 проверены свободными,
runtime не переиспользовался, Playwright завершил свои серверы.
Скриншоты EN desktop и RU mobile 320 просмотрены: CSV controls не
перекрываются, нет горизонтального переполнения; существующая узкая таблица
участников не перерабатывалась.

Дополнительно подготовлены настоящий browser probe `create/after-revoke/audit`,
параметризованный SQL metadata-only аудита и offline verifier с 17 тестами.
Для verifier зафиксирован RED (13 assertions failed до реализации), затем
GREEN 14/14; первый sandbox-запуск остановился на сетевых интерфейсах
Storybook, повтор вне sandbox воспроизвёл RED. Product probe прошёл
TypeScript/oxlint, но на этом этапе ещё не исполнялся на настоящем стенде.

Read-only ревью probe обнаружило два пробела в доказательствах: проверялся
код отказа, но не PII в теле, и не учитывались requestId повтора и реальные
количества экспортов/outbox intents. Добавлены регрессионные проверки:
RED 2 failed / 15 passed, после реализации полный root unit GREEN 249/249,
включая 17 verifier cases. Product TypeScript и scoped oxlint повторены,
exit code 0. SQL теперь выбирает семь requestId и считает реальные строки;
на PostgreSQL этот SQL пока не запускался.

В full CA overlay добавлен `booking-reschedules`: именно этот jobs consumer
обрабатывает CSV и обращается к CMS. Config regression сначала завершился
с exit code 1 из-за отсутствовавшего CA mount/env, затем после исправления
`bash apps/api/bin/test-product-config.sh` завершился с exit code 0.
Эта проверка не запускала контейнеры и не доказывает runtime TLS.

Предупреждения Node о `module.register`, Playwright о FORCE_COLOR и Next
об outer package.json не выдаются за ошибки или отсутствие предупреждений.
PHP suites и реальный HTTPS на этом этапе не повторялись.
Согласован новый собственный full HTTPS runtime с новой установкой из pinned
архива и отдельными томами; разрешение не означает фактический запуск.
Сначала проверяются кабинеты, затем CSV. 3.1/3.2 остаются открытыми
до окончательной сверки и соответствующих фактических подтверждений.
Переносимые combined/delta patches, порядок применения, SHA-256 и результат
проверки применимости фиксируются в отдельном manifest рядом с кандидатом.

## Дополнение: 6 Декабря 2026, Совмещённый Кандидат

Предыдущие разделы сохранены как история. По решению координатора
`msg_b301873930f5` задачи 3.1 и 3.2 выполнены в этом проверенном совмещённом
кандидате: **7/7**. Исходный checkout остаётся на **6/7**, с открытой 3.1
до контролируемого импорта композиции кабинетов. Импорт не выполнялся;
это дополнение не закрывает другие changes.

### Ревизии

- Исходный checkout: `3ebb0ed976313968c7882af4a50931cd92bc6e0b`.
- Продуктовый код реального HTTPS runtime:
  `5cef0b0463b3fe240a25007fc909113766a673bd`.
- Проверенный кандидат с расширением E2E RU/EN:
  `a0c4dcde5394b958b0ee960b50ad047eb531df23`, parent `5cef0b0`.
  Коммит меняет только `apps/web/tests/e2e/participant-csv-export.spec.ts`;
  runtime после него не обновлялся.

### Задача 3.1

Из этой интеграционной копии выполнены:

```sh
env NEXT_PUBLIC_API_URL=http://127.0.0.1:44962 API_INTERNAL_URL=http://127.0.0.1:44962 WEB_ORIGIN=http://127.0.0.1:44961 SENTRY_DSN= NEXT_PUBLIC_SENTRY_DSN= bun run --cwd apps/web build
bun run --cwd apps/web test:browser tests/browser/participant-csv-export.test.tsx
env WEB_E2E_PORT=44961 WEB_E2E_API_PORT=44962 NEXT_PUBLIC_API_URL=http://127.0.0.1:44962 WEB_ORIGIN=http://127.0.0.1:44961 SENTRY_DSN= NEXT_PUBLIC_SENTRY_DSN= bun run --cwd apps/web test:e2e tests/e2e/participant-csv-export.spec.ts
env NEXT_PUBLIC_API_URL=http://127.0.0.1:44962 API_INTERNAL_URL=http://127.0.0.1:44962 WEB_ORIGIN=http://127.0.0.1:44961 SENTRY_DSN= NEXT_PUBLIC_SENTRY_DSN= bun run --cwd apps/web typecheck
bun x oxlint --deny-warnings apps/web/tests/e2e/participant-csv-export.spec.ts
bun x oxfmt --check apps/web/tests/e2e/participant-csv-export.spec.ts
git diff --check
```

Production build и typecheck прошли. Browser Mode: **12/12**.
Исходный E2E: **8/8**; после расширения успешного скачивания на RU/EN:
**10/10**, без retries/skips. Scoped lint/format и diff-check прошли.

Матрица покрывает RU/EN и desktop/mobile: создание, preparing, ready,
байты и имя скачанного файла; отсутствие cursor в POST; смену страницы
и фильтра во время preparing без потери выгрузки или нового POST;
понятный отказ на лимите; download 410 и повтор с новым ключом.
Отдельно проверены скрытие CSV без разрешённого списка, клавиатура Tab/Enter,
мобильные bounds и отсутствие overflow на 320px. Снимки RU mobile
успешной выдачи и повторного формирования просмотрены, перекрытий нет.
Независимое read-only ревью не обнаружило findings; reviewer тесты не запускал.

Первая попытка Browser Mode в sandbox остановилась на bind `EPERM`,
без выполнения тестов; разрешённый повтор вне sandbox прошёл.
Первый typecheck без обязательного env остановился на validation;
повтор с указанным env прошёл без ослабления validation.
Next warning об outer package.json и Playwright `NO_COLOR/FORCE_COLOR`
не скрывались. Собственные порты 44961/44962 проверены свободными;
fixture-серверы завершились с runner. Это fixture E2E, не Symfony/CMS acceptance.

### Задача 3.2

Собственные проекты: `eventhub-csvfull-20261206c` и
`eventhub-csvdeps-20261206c`, HTTPS loopback edge 44843.
Ранний прогон создал исходную выгрузку, но Web отверг HTTP timestamp
с `+00:00`. Исправление `5cef0b0` отдаёт HTTP UTC `Z`, не меняя CSV,
московские даты, готовый файл или TTL. Промежуточный native-URL download
в иной baseline-сессии не засчитан как полная проверка задачи.

После отдельного разрешения `msg_1a0b9d36cbd6` выполнено ровно одно новое
создание штатной UI-кнопкой. Разрешение `msg_e83d549e04bf` позволило
временно снять только синтетическое CMS назначение в той же сессии
создания/скачивания и восстановить его. Роль API не менялась.

Команды выполнялись из исходного checkout:

```sh
node .cache/csv-local-integration/runtime-health.mjs
node .cache/csv-local-integration/runtime-assignment-check.mjs present
node .cache/csv-local-integration/runtime-csv-ui-evidence.mjs prepare
bun build .cache/csv-local-integration/acceptance-helper/runtime-csv-ui-once.mts --target=node --external=playwright --external=playwright/test --outfile=.cache/csv-local-integration/acceptance-helper/dist/runtime-csv-ui-once.mjs
node .cache/csv-local-integration/runtime-browser.mjs csv-ui-once /home/user/orca/workspaces/event-hub/add-eventhub-participant-csv-export/.cache/csv-local-integration/acceptance-helper/dist/runtime-csv-ui-once.mjs
node .cache/csv-local-integration/runtime-csv-ui-evidence.mjs audit
node .cache/csv-local-integration/runtime-csv-ui-evidence.mjs verify
bun build .cache/csv-local-integration/acceptance-helper/runtime-csv-creation-revoke.mts --target=node --external=playwright --external=playwright/test --outfile=.cache/csv-local-integration/acceptance-helper/dist/runtime-csv-creation-revoke.mjs
node .cache/csv-local-integration/runtime-browser.mjs csv-ui-once /home/user/orca/workspaces/event-hub/add-eventhub-participant-csv-export/.cache/csv-local-integration/acceptance-helper/dist/runtime-csv-creation-revoke.mjs preflight
node .cache/csv-local-integration/runtime-csv-creation-revoke-check.mjs
```

Это журнал одноразовых выполненных команд, не разрешение повторять мутации.
Фактические результаты, exit code 0:

- Настоящий EN Web login организатора без admin bypass, строгий TLS
  с частным CA без отключения проверки или изменения системного trust.
  Tab/Enter для создания и видимой продуктовой Download-кнопки.
- Один новый UI POST: `202/no-store`, `{status: null}`, без cursor;
  UI Ready и скачивание `200/attachment/no-store` в той же сессии.
- Файл проверен независимыми `csv-parse`, байтами и SHA-256:
  BOM, четыре колонки, порядок, две известные отменённые записи;
  пустая дата у никогда не подтверждённой и сохранённая московская
  дата у прежде подтверждённой совпали с эталоном.
- Read-only SQL: одна новая выгрузка, intent и completed delivery
  с одной попытки; два новых audit events create/accepted и download/allowed
  с правильными actor/event/filter/requestId. Всего две выгрузки и четыре audit rows.
- Preflight без нового login использовал сохранённую creation-session:
  session cookie hash совпал с сессией до создания и manifest выдачи.
  Identity та же, новая выгрузка ready, не истекла.
- Native CMS revoke подтверждён независимо обоими live endpoint.
  GET download/state/list новой выгрузки в creation-session вернули
  `403 ORGANIZATIONAL_ACCESS_REQUIRED`, Problem Details/no-store,
  без PII. Свежий SSR не содержит таблицы или CSV controls.
  Cookie hash и identity не менялись.
- В `finally` native CMS restore; оба endpoint снова present.
  Та же сессия получила таблицу и `200/ready` без нового POST,
  login или повторного download.
- После отказов аудит и полный read-only snapshot неизменны:
  обе export rows, точные TTL, хеши/размеры файлов на двух API-репликах,
  intents/deliveries, участники, заказы и возвраты.
  Три request ID отказанных GET не имеют issuance.
  Итоговые HTTPS readiness и gateway `chaos=0` прошли.

UTC 6 декабря: UI создание/выдача завершены 13:29:36,
preflight 13:38:43, отказы 13:39:55, восстановленная сессия 13:39:57,
итоговый аудит 13:39:58. Приватные доказательства находятся в исходном checkout:
`.cache/csv-local-integration/runtime/browser/csv-ui-once/`,
каталог 0700, файлы сессий/CSV/метаданных 0600. PII и секреты не публикуются.

Denied-create POST после отзыва не выполнялся по явному ограничению.
Request ID первого replay старой версии не сохранён и не восстановлен догадкой.
Эти ограничения не объявлены PASS; они не подменяют подтверждённую
цепочку точного текста 3.2. Назначение восстановлено, свой runtime
и persistent volumes сохранены, Docker-окно освобождено, runner завершены.
Другие worktrees, master, push, merge и archive не затронуты.

## Повторное Ревью И Gates Перед Публикацией, 6 Декабря 2026

Проверялся объединённый кандидат `096dd5e` с незакоммиченными исправлениями
в `.cache/csv-local-integration/repo`, ветка
`integration/csv-workspaces-20261206`. Реальный GitHub `master`
`507261b44b7913845792c09b3b9071e6a8a7199f` получен через fetch и является
предком кандидата. Origin исправлен только в этой самостоятельной копии.
Hooks установлены только в её собственный `.git`, не в исходный worktree.

Три независимых read-only reviewer проверили исправления и не нашли новых
P1/P2. Устранены замечания:

- Acceptance verifier разбирает весь независимый эталон через
  `csv-parse/sync`, принимает quoted header стандартного PHP writer,
  сохраняет полное сравнение байтов и не раскрывает ячейки в ошибке parser.
  Пакет `csv-parse@6.1.0` добавлен только в devDependencies API;
  lockfile обновлён Bun без lifecycle scripts.
- Browser probe больше не отключает TLS verification и входит через
  поддерживаемый login flow: sign-in, home, participants. Runbook описывает
  disposable NSS HOME и явно отделяет прежнюю реальную приёмку приватным
  helper от ещё не выполненного полного повторного tracked probe.
- Проверка terminal delivery при polling использует уникальный outbox
  `intent_key`, сохраняя ограничения типа сообщения, consumer и stage.
- CSV access denial скрывает весь защищённый блок участников, включая
  таблицу, capacity, фильтры и pager. Page-local client boundary получает
  серверные слоты; feature передаёт отказ callback, без зависимости от страницы.
- CMS PHPStan получает явный memory budget 512M вместо падения child process
  при 128M. Правила анализа и suppressions не ослаблены.

Команды выполнялись через приватный `publish-check.mjs`, который не входит
в Git и сохраняет stdout/stderr в приватных `runtime/publish-<stage>.log`.
Все PHP-команды выполнялись только в своих Docker runtime. Обычные проверки
использовали API tools image `eventhub-csvfull-20261206c-php-tools:diagnostics`,
без сети API; CMS lint использовал только свой ранее согласованный runtime.

Фактически подтверждено:

- Quoted-header regression: RED, 1 failed / 17 passed; после parser fix
  **18 passed**. Полный JS unit suite: **26 файлов, 254 passed**.
- Outbox lookup regression: RED, 1 failed / 3 passed; после fix **4 passed**.
  Полный API unit в штатном check:push: **74 passed**, CMS unit: **28 passed**.
- `bun run --cwd apps/web build`: PASS.
  CSV fixture E2E: **22 passed**, включая create/poll/download 403 в RU/EN
  desktop/mobile и удаление защищённых строк из текущего main.
- Полный Web fixture E2E: **94 passed**, без retries/skips:
  `env WEB_ORIGIN=https://eventhub.example.test bun run --cwd apps/web test:e2e`,
  отдельные loopback-порты 44961/44962, public/internal API 44962.
  Это не повтор реальной Symfony/CMS HTTPS-приёмки.
- Browser/Storybook в штатном check:push: **20 файлов, 70 passed**.
- Полный `bun run fmt:check`, format-check API/CMS, oxlint, PHPStan API/CMS,
  scoped typecheck и tooling typecheck, `lint:contracts`, `generate:check`
  (221 generated file fresh): PASS.
- Product helper typecheck:
  `bun x tsc --project apps/api/tests/Product/tsconfig.json --noEmit`: PASS.
- `bun run test:product:config` и `bun run test:product:preflight`: PASS
  в чистом env примеров, без подключения CMS volumes.
- `openspec validate add-eventhub-participant-csv-export --strict` и
  `git diff --check`: PASS. Apply остаётся `all_done`, **7/7**.

Неуспешные попытки не скрыты: первый root unit остановился на sandbox
`uv_interface_addresses`; повтор вне sandbox прошёл. Первая полная E2E
дала 92/94 из-за metadata origin тестового env. После исправления env
обнаружена гонка assertion единственного alert с промежуточным render:
ожидание списка alert заменено на retryable `toHaveText([message])`,
после чего 94/94. Первые config/preflight использовали загрязнённый runtime
env; чистый env примеров прошёл без изменений product validation.

**Публикация заблокирована, обязательный pre-push НЕ зелёный.**
Штатный `bun run check:push --stdin origin` прошёл этапы до integration,
но integration завершился: 7 failed files / 10 passed,
2 failed / 115 passed / 30 skipped. Docker не смог создать собственные
тестовые сети: `all predefined address pools have been fully subnetted`.
Чужие сети не удалялись, daemon network configuration не менялась.
Результат не считается успешным gate. Проверка выбирала scope из
коммитов до `096dd5e`, поэтому после будущего коммита с новым lockfile
нужен свежий штатный pre-push по окончательному диапазону.

Отдельный полный API `test:isolated` не запущен: он удаляет свои временные
тома при cleanup, а отдельного разрешения на это действие пока нет.
Его отказ в согласовании не обойдён другим запуском.
Нужны согласованная Docker-подсеть для тестов и решение о cleanup только
новых временных ресурсов. Сохранённый product/CMS runtime не менялся.

Новых commit/push/PR/merge не выполнялось. Исходный checkout и его private
untracked evidence не импортировались автоматически. Change не архивирован,
ручная приёмка кабинетов 3.2 не закрыта. GitHub protection API возвращает 403
из-за доступности функции на тарифе; это не подтверждение зелёных gates.

### Изолированные Подсети И Повтор API

После предыдущего отказа пользователь отдельно разрешил test-only настройку
свободных подсетей и cleanup только новых временных томов соответствующих
изолированных прогонов. Это не разрешение удалять старые сети или тома,
менять Docker daemon, сохранённый product/CMS runtime либо системные маршруты.

Добавлены opt-in Compose overlays в `packages/test-support`: переменная
`EVENTHUB_TEST_SUBNET` для dependency integration; API `test:isolated` требует
вместе с ней `API_TEST_PRODUCT_SUBNET` и `API_TEST_EDGE_SUBNET`.
Обычная конфигурация без переменных не меняется. Dependency runner
отклоняет opt-in для операторского project; helper, `recreate`, тестовые
Make lifecycle и chaos используют тот же override. Проверки полного набора
API-переменных выполняются до создания временного каталога.

Три диапазона `10.253.240.0/24`, `10.253.241.0/24` и `10.253.242.0/24`
проверены непосредственно перед запуском: пересечений с Docker-сетями
и IPv4-маршрутами хоста не найдено. Это параметры конкретной машины,
не новые defaults проекта.

Фактически подтверждено:

- Новые Compose/guard tests: RED 4 failed; затем GREEN 8 passed вместе
  с проверками неизменённой base configuration.
- Ранняя валидация API: RED 3 failed / 4 passed; затем GREEN 7 passed,
  с base configuration **11 passed**. Sentinel `mktemp` подтверждает
  отказ до аллокации ресурсов при отсутствии любой из трёх переменных.
- Повтор полного JS unit suite: **26 файлов, 254 passed**.
- Полный API `test:isolated`: **377 passed, 3702 assertions, 6 skipped**.
  Шесть пропусков относятся к существующим payment-gateway сценариям,
  которым нужен отдельный opt-in `API_TEST_PAYMENT_GATEWAY`; это не CSV.
  Пройдены rollback обеих базовых миграций, migrate latest, Composer/platform
  checks, dev/prod cache, PHPStan, format-check, tooling negative и проверка
  рабочих envelope после перезапуска собственного RabbitMQ.
- Приватные snapshots IDs всех контейнеров, сетей и томов до/после API
  совпали: существовавшие ресурсы сохранены, новые временные убраны.
- `fmt:check`, lint затронутой оснастки, tooling/test-support typecheck,
  `bash -n` обоих runner и `git diff --check`: PASS.

Первый полный opt-in integration дал **17 passed files / 1 failed,
153 passed tests / 1 failed**. Проблема исчерпанного network pool устранена,
но production fixture обнаружила прежний дефект изоляции `MAILPIT_UI_PORT`:
regex `MAIL_` не покрывал `MAILPIT_`, и дочерний Compose унаследовал
занятый порт сохранённого стенда. Независимый reviewer подтвердил P2.
Посторонние ресурсы не останавливались и не освобождались.

Детерминированная регрессия удерживает собственный случайный loopback-порт,
подставляет его как внешний `MAILPIT_UI_PORT` и восстанавливает env в `finally`.
RED: 1 failed на bind этого собственного listener. Минимальный fix добавляет
`MAILPIT_` только в очистку test child env. GREEN: **1 passed**.
Полный opt-in integration после fix: **18 файлов, 154 passed**, без skips
и retries. Пройдены `recreate`, `make reset/up`, chaos, production fixture
и teardown после удаления временных env/config. Независимый reviewer
закрыл P2 в коде; новых P1/P2 в оснастке не найдено.
Публикация и merge по-прежнему требуют зелёных итоговых pre-push/GitHub gates.
