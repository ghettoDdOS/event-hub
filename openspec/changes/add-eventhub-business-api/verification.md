# Проверка Реализации

## 23 Ноября 2026: Общие Границы

Checkout: `feat/eventhub-business-api`, исходный commit `3401bf0`.
Схема OpenSpec: `spec-driven`. Исходный apply progress: `0/67`.
После проверки и отметки каждого checkbox повторный apply подтвердил
`3/67`: выполнены только 1.3, 1.4 и 1.5; остальные 64 задачи открыты.
CLI остаётся `ready`, а отсутствие разрешённого Content handoff является
зависимостью 1.1/1.2, не изменением CLI state.
CSV не реализуется. Commit/push, изменения master и Content worktree не выполнялись.

### Выполнено

- 1.3: общие правила будущих продуктовых операций закреплены в source
  [OpenAPI](../../../packages/contracts/eventhub/openapi/openapi.yaml).
  Существующий no-store header вынесен в общий `$ref` без изменения схемы.
  Новых endpoints или заявлений о готовности login/booking/payment нет.
- 1.4: CORS allowlist дополнен только `Idempotency-Key`.
  [HTTP tests](../../../apps/api/tests/Http/SessionSecurityTest.php) проверяют
  доверенный preflight, регистр имени заголовка, отсутствие cookie на OPTIONS,
  отказ произвольному дополнительному заголовку и чужому origin. Тот же ключ
  не обходит Origin/CSRF, а Secure/HttpOnly/SameSite/domain не изменились.
  [Client tests](../../../packages/api-client/tests/unit/transport.test.ts)
  проверяют явный повтор с исходными key/body/CSRF и status-aware 409 без retry.
  Production transport не изменялся.
- 1.5: [API README](../../../apps/api/README.md) содержит карту ответственности,
  фактическое отсутствие новых модулей в checkout, dependency/ownership gates
  и порядок contract → generate → failing test → implementation.
  Шесть относительных ссылок README проверены, отсутствующих targets нет.

### Окружение

Собственный Compose project: `eventhub-business-api-20261123-81c754e7`.
Локальная оснастка: `/tmp/eventhub-business-api-qANS3DKE/compose.yaml`.
Это временный test runtime, не product/full acceptance. В нём собственные
PostgreSQL 17 и БД `eventhub_business_api_test`, RabbitMQ, Mailpit/Toxiproxy,
FPM и nginx. Использован development image
`eventhub-scaffold-backend-php:8.5.12`; bind mount только API этого worktree.
БД, брокер и SMTP не публикуют host ports. Nginx получил свободный
`127.0.0.1:32770`. CMS не запускалась.

PHP/Composer/Pest/PHPStan/CS Fixer выполнялись только в PHP 8.5.12 Docker.
Тома сохраняются; reset/restore/license/core updates и удаление томов не выполнялись.
Runtime владельца Content и перечисленные пользователем чужие projects не использовались.

Для повторения проверок этого этапа в сохранённом test runtime:

```sh
docker compose -p eventhub-business-api-20261123-81c754e7 \
  -f /tmp/eventhub-business-api-qANS3DKE/compose.yaml \
  run --rm --no-deps -T api composer test
docker compose -p eventhub-business-api-20261123-81c754e7 \
  -f /tmp/eventhub-business-api-qANS3DKE/compose.yaml \
  run --rm --no-deps -T -e APP_ENV=dev api php bin/console cache:warmup --env=dev
docker compose -p eventhub-business-api-20261123-81c754e7 \
  -f /tmp/eventhub-business-api-qANS3DKE/compose.yaml \
  run --rm --no-deps -T -e APP_ENV=dev api composer analyse
docker compose -p eventhub-business-api-20261123-81c754e7 \
  -f /tmp/eventhub-business-api-qANS3DKE/compose.yaml \
  run --rm --no-deps -T api composer format:check
```

Не выполнять команды с общим `var/cache` параллельно.
Временная Compose-оснастка содержит только локальные test credentials и не
является разрешением использовать её для реального deployment.

### Результаты

| Проверка                                                                                     | Результат                                                                                                                 |
| -------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------- |
| `bun install --frozen-lockfile --ignore-scripts`                                             | PASS, lockfile/hooks не изменены                                                                                          |
| API Docker `composer install --no-interaction --prefer-dist --no-progress`                   | PASS, из app-local lock, без ignore-platform-reqs                                                                         |
| Doctrine migrations migrate на новой test БД                                                 | PASS, существующая session migration                                                                                      |
| RED preflight до изменения CORS                                                              | 3 ожидаемых FAIL: HTTP 400 вместо 200 для трёх вариантов регистра имени                                                   |
| Финальный API Docker `composer test`                                                         | PASS: 41 тест, 254 assertions, Unit/Integration/Http, включая настоящий RabbitMQ и Mailpit/Toxiproxy                      |
| API Docker dev cache warmup → `composer analyse`                                             | PASS, PHPStan level max, без ошибок                                                                                       |
| API Docker `composer format:check`                                                           | PASS, 37 файлов, 0 fixable                                                                                                |
| `bun run lint:contracts`                                                                     | PASS, все 3 зарегистрированных API; существующие 17 ignores не расширялись                                                |
| `bun run --cwd packages/api-client generate`                                                 | PASS, 23 файла; после formatter байты generated совпадают с baseline                                                      |
| `bun run generate:check`                                                                     | PASS, 23 файла, source/index не меняет                                                                                    |
| Node `node node_modules/vitest/vitest.mjs run --config packages/api-client/vitest.config.ts` | PASS: 42 теста; не Bun-only acceptance                                                                                    |
| `bun run --cwd packages/api-client typecheck`                                                | PASS                                                                                                                      |
| Web typecheck с example `NEXT_PUBLIC_API_URL`/`API_INTERNAL_URL`                             | PASS                                                                                                                      |
| oxlint изменённого TS test                                                                   | PASS                                                                                                                      |
| oxfmt изменённых YAML/TS/Markdown и `git diff --check`                                       | PASS                                                                                                                      |
| Настоящий nginx/FPM HTTP OPTIONS                                                             | PASS: trusted origin 200 с точным allow-origin и новым allow-header, чужой CMS origin без allow-origin; cookies не выданы |

Первый Node suite в sandbox не мог выполнить `spawnSync bun` (EPERM);
полный повтор вне sandbox прошёл, тесты не ослаблялись.
Первый полный Pest выявил ошибку только собственной временной оснастки:
Toxiproxy API слушал localhost внутри контейнера. Исправлен bind в test Compose,
повтор всего suite прошёл. Новый тест exposed header сначала сравнивал регистр
имени буквально; сравнение исправлено на case-insensitive без изменения production.
Первый Web typecheck без обязательного env отказал; повтор с example origins прошёл.

### Content Handoff И Открытые Gates

Владелец Content уведомлён о новом worktree через Orca. Получены сообщения
`msg_b19994ce8f20` и `msg_24fe54723275`; подтверждение минимального reader
handoff отправлено как `msg_ffe9046e4fbd`. Это согласование границ, не
проверка его кода и не разрешение копирования.

По отчёту владельца, `known/withLocked` и provider concurrency tests готовы,
но реализация остаётся незакоммиченной в его worktree. Bounded content reader
и append-only intent reader на момент ответа ещё не реализованы.
Согласованы page/event/batch, expected generation, явная смена generation и
intent continuation по `(generation,eventId)`, без чужого SQL/mapping.
Указана необходимость устойчивого source ID для D13. Окончательные сигнатуры,
получение реализации и consumer tests остаются открыты.

Задачи 1.1/1.2 не засчитаны. D6 сохраняет независимую `withLocked` transaction
на том же DBAL connection; D13 сохраняет generation-based registration periods,
не timestamp eligibility. Content migrations/producer/consumer не изменены.
Private CMS и оба double source contracts не затронуты.

IAM ↔ private CMS, Booking ↔ snapshot apply, CMS → Web ≤30 секунд,
настоящая browser HTTPS acceptance нового заголовка, нагрузка и deployment
compatibility этим этапом не проверены. HTTP smoke и test fixtures их не заменяют.
Background/Notification/Identity/Booking/Payment/Catalog product runtime
пока не реализован. Успех технического suite не означает готовности продукта.

## 23 Ноября 2026: Схема Фоновой Обработки (2.1)

- [Миграция](../../../apps/api/migrations/Version20261123120000.php)
  добавляет три пустые таблицы с unique keys и lease/fencing; существующие
  таблицы и чужие миграции не меняет. Это DBAL-managed схема без ORM mappings.
- На новой пустой БД `eventhub_business_api_migration_test` в том же собственном
  Compose project проверен цикл `migrate → execute --down` (сначала новая
  миграция, затем sessions) `→ migrate`. PostgreSQL `17.11`, Doctrine Migrations
  `3.9.8`, DBAL `4.6.0`. Та же последовательность теперь в `test-isolated.sh`;
  весь shell runner с удалением томов не запускался, `bash -n` прошёл.
- [Интеграционные тесты](../../../apps/api/tests/Integration/BackgroundMigrationTest.php):
  RED до DDL: 7 ожидаемых assertion failures из-за отсутствия таблиц.
  GREEN: 10 тестов / 40 assertions. Проверены уникальные ключи трёх таблиц,
  обязательный положительный fencing token для активного lease и отказ `down`
  при истории в каждой таблице отдельно с сохранением строки и схемы.
  Проверены типы колонок: UUID reference без тела в outbox, только ciphertext
  и его метаданные для proof в notification. Это проверка схемы, не работы
  шифрования, ротации или удаления секретов.
- Свежий `composer test`: 51 тест / 294 assertions. Dev cache warmup,
  PHPStan level max и CS Fixer (39 файлов, 0 исправлений) прошли в собственном
  PHP 8.5.12 Docker. HTTP/OpenAPI не менялись. Нет ручных правок generated.

## 23 Ноября 2026: Запись Outbox И Claim (2.2)

- [`Outbox`](../../../apps/api/src/Module/Background/Repository/Outbox.php)
  пишет намерение только внутри активной транзакции вызывающего на том же DBAL
  connection; claim выполняет отдельную короткую транзакцию PostgreSQL с
  `FOR UPDATE SKIP LOCKED`, batch limit, lease и инкрементом fencing token.
  Публикация в RabbitMQ, publisher confirms и отметка `published_at` не входят
  в этот этап.
- [Pest-тесты outbox](../../../apps/api/tests/Integration/OutboxTest.php):
  RED до реализации отсутствующего `Outbox`; GREEN: 4 теста / 29 assertions.
  Проверены общий rollback, реальный `SIGKILL` дочернего PHP-процесса после
  commit и восстановление intent, раздельные batches двух relay при удержании
  третьим connection row lock, возврат ранее заблокированного intent и reclaim
  с повышенным token. Тестовая бизнес-запись использует изолированную fixture
  в `sessions`; она не является Booking или Content counterpart.
- Воспроизведение: в том же собственном Compose runtime запустить
  `vendor/bin/pest tests/Integration/OutboxTest.php` на мигрированной тестовой БД,
  затем полные команды из раздела «Окружение». Свежий `composer test`: 55 тестов /
  323 assertions; dev cache warmup, PHPStan level max и CS Fixer
  (43 файла, 0 исправлений) прошли на PHP 8.5.12.
  HTTP/OpenAPI и внешние интеграционные gates не затрагивались.

## 23 Ноября 2026: Публикация В RabbitMQ (2.3)

- [`BackgroundAmqp`](../../../apps/api/src/Integration/Messaging/BackgroundAmqp.php)
  публикует persistent JSON envelope с версией схемы и стабильным `intentId`.
  Настроены direct exchange и три durable очереди. На зафиксированных
  Symfony AMQP bridge `8.1.11`, PHP ext-amqp `2.2.0` и RabbitMQ `4.3.5`
  проверено сочетание `AMQP_MANDATORY`, `basic.return` и publisher confirm.
  [`Relay`](../../../apps/api/src/Module/Background/Service/Relay.php)
  делает I/O вне DB-транзакции и фиксирует публикацию только при положительном
  confirm без return и всё ещё действующем lease и fencing token.
- [Интеграционные тесты](../../../apps/api/tests/Integration/BackgroundAmqpTest.php):
  RED до адаптера: 4 ожидаемых ошибки assertion; GREEN: 4 теста / 30 assertions.
  Отключённый binding даёт `amqp_unroutable`, задержанный Toxiproxy confirm
  даёт `amqp_confirm_timeout`, оба оставляют `published_at` пустым. После
  `SIGKILL` между confirm и SQL-отметкой подтверждено повторное сообщение
  с тем же ID и телом; прежний token не может записать `published_at`.
  Это доказательство повторной публикации, не dedup эффекта consumer.
- На реальном restart своего RabbitMQ проверено восстановление сообщения
  с нужным ID и содержимым во всех трёх очередях. Команды ниже повторяют
  эту проверку в сохранённом тестовом runtime. Том не удалялся.

```sh
dc=(docker compose -p eventhub-business-api-20261123-81c754e7 \
  -f /tmp/eventhub-business-api-qANS3DKE/compose.yaml)
"${dc[@]}" run --rm --no-deps -T -e APP_ENV=test api \
  php tests/Support/background-broker-restart.php seed durable-23
"${dc[@]}" restart rabbitmq
"${dc[@]}" up -d --wait --no-recreate rabbitmq
"${dc[@]}" run --rm --no-deps -T -e APP_ENV=test api \
  php tests/Support/background-broker-restart.php verify durable-23
```

- Свежий `composer test`: 59 тестов / 353 assertions; dev cache warmup,
  PHPStan level max и CS Fixer (50 файлов, 0 исправлений) прошли в своём
  PHP 8.5.12 Docker. `app:background:setup` и `bash -n` для изолированного
  runner прошли. Runner целиком с удалением собственных томов не запускался.
  HTTP/OpenAPI не менялись.
- Content owner сообщил в Orca `msg_c4e9abbd0870`, что bounded readers
  готовы и проверены в его worktree, подтвердил cursor по
  `(generation,eventId)` и `source = cms-content`. Получение подтверждено,
  Git handoff ещё не разрешён, код не переносился, 1.1/1.2 и реальные
  интеграционные gates остаются открытыми.

## 23 Ноября 2026: Получение, Повторы и Failure Queue (2.4)

- [`Delivery`](../../../apps/api/src/Module/Background/Repository/Delivery.php)
  фиксирует DB-only эффект вместе с completion внутри транзакции владельца.
  [Pest](../../../apps/api/tests/Integration/BackgroundDeliveryTest.php)
  проверил общий rollback, dedup, отказ старого fencing token при повторном
  claim с тем же owner и исчерпание лимита после шести брошенных lease.
  Будущий Booking вызывает completion внутри реального `withLocked`; fixture
  с записью в `sessions` не служит доказательством Content handoff.
- [`Consumer`](../../../apps/api/src/Module/Background/Service/Consumer.php)
  коммитит следующий срок и outbox retry атомарно до ack, сохраняет исходные
  `intentId`/`referenceId` и не запускает седьмую попытку. Интеграционный тест
  проверяет все пять интервалов и jitter, управляя сроками в тестовой БД,
  без ожидания 300 секунд. `external_outcome_unknown` остаётся видимым;
  работа с реальным provider ledger в scope следующих задач.
- [Consumer Pest](../../../apps/api/tests/Integration/BackgroundConsumerTest.php):
  RED на отсутствующих retry, обработке poison и worker loop; GREEN на своём
  RabbitMQ/PostgreSQL. Проверены unroutable failure без ack исходного сообщения,
  восстановление binding, quarantining неизвестной schema version без
  исходного тела, реальный `SIGKILL` между commit и ack с redelivery без второго
  эффекта и `SIGTERM` с завершением только текущей задачи. После restart
  RabbitMQ подтверждена сохранность трёх рабочих сообщений и диагностического
  failure envelope; повторить команды 2.3 с ID `durable-24`.
- [Расширение outbox](../../../apps/api/migrations/Version20261123123000.php)
  применено к выделенной PostgreSQL 17.11. Pest проверил обратимость внутри
  тестовой транзакции до retry history, сохранность исходной строки и отказ
  `down` при наличии позиций повтора. Общий API Pest: 67 тестов / 503 assertions;
  dev cache warmup, PHPStan max и CS Fixer (60 файлов, 0 исправлений) прошли в
  своём PHP 8.5.12 Docker. Публичные HTTP-контракты не менялись.

## 23 Ноября 2026: Общие Rate Limits (2.5)

- По Context7 сверены storage/lock и trusted proxy conventions; точная проверка
  сделана по закреплённым `RateLimiterFactory`, `StorageInterface`, `Window`,
  HttpFoundation `Request` и локальному DBAL. Composer добавил
  `symfony/rate-limiter` 8.1.11 и переместил неизменный
  `symfony/options-resolver` 8.1.10 из dev в production зависимости.
  [Общий лимит](../../../apps/api/src/Module/Operations/Service/RateLimit.php)
  использует транзакционный advisory lock до commit и таймаут ожидания;
  DB failure не засчитывается как разрешение.
- [Интеграционные тесты](../../../apps/api/tests/Integration/SharedRateLimitTest.php)
  проверили новое окно на реальной границе времени, bounded cleanup,
  сохранение квоты между независимыми PostgreSQL соединениями и ограниченное
  ожидание занятого lock без списания токена. Миграция применена на собственной
  PostgreSQL; Pest выполнил down/up внутри пробной транзакции и проверил
  отказ `down` при сохранённом bucket. Тест содержимого state и
  [trusted-proxy тест](../../../apps/api/tests/Unit/RateLimitKeyTest.php)
  подтвердили opaque ключи без исходных адресов, игнорирование поддельных
  заголовков от недоверенного peer и нормализацию IPv4-mapped IPv6.
- Два отдельных одноразовых API-контейнера в собственном Compose project
  запущены параллельно с одним test profile/key. Вызовы Symfony API kernel
  дали ровно `accepted` и `limited`. Это проверка инфраструктуры квоты,
  без реального HTTP-профиля login/booking; HTTP `Retry-After`, office NAT
  и production proxy chain остаются в 10.1.

```sh
dc=(docker compose -p eventhub-business-api-20261123-81c754e7 \
  -f /tmp/eventhub-business-api-qANS3DKE/compose.yaml)
"${dc[@]}" run --rm --no-deps -T -e APP_ENV=test api \
  php tests/Support/rate-limit-probe.php consume durable-25 &
first=$!
"${dc[@]}" run --rm --no-deps -T -e APP_ENV=test api \
  php tests/Support/rate-limit-probe.php consume durable-25
wait "$first"
"${dc[@]}" run --rm --no-deps -T -e APP_ENV=test api \
  php tests/Support/rate-limit-probe.php cleanup durable-25
```

- Свежий `composer test`: 72 теста / 538 assertions; dev cache warmup,
  PHPStan max и CS Fixer (67 файлов, 0 исправлений) прошли в своём
  PHP 8.5.12 Docker. Публичный OpenAPI и generated client не менялись.

## 23 Ноября 2026: Notification (2.6)

- [NotificationTest](../../../apps/api/tests/Integration/NotificationTest.php):
  RED на отсутствующих enqueue, sender и expiry cleanup. В GREEN на PostgreSQL
  повтор команды сохранил прежние locale/template version и снимок текста, rollback
  убрал доставку вместе с outbox, а RabbitMQ не получил ни proof link, ни адресата.
- На Toxiproxy задержан только ответ после SMTP DATA: Mailpit принял письмо,
  sender сохранил `external_outcome_unknown`. Retry прошёл под исходным `intentId`
  с предыдущим ключом уже после смены активного. В Mailpit были два физических
  письма с неизменным содержимым; в PostgreSQL осталась одна доставка без proof
  ciphertext. Новое намерение использовало новый ключ.
- Проверены bounded cleanup истёкших записей без брокера, пропуск просроченного
  письма без доступа к ключам, отказ отправки внутри запроса с сессией или
  открытой транзакции, отсутствие отправки при устаревшем lease. Проверка
  аутентифицированного шифрования отвергает неверный контекст и повреждённый payload.
- Миграция снимка шаблона применена только к своей тестовой PostgreSQL. Symfony
  Mailer 8.1.10 и Sodium из PHP 8.5.12 сверены с закреплёнными исходниками после
  Context7. Composer lock проверен; версии пакетов не менялись.
- Свежий `composer test`: 78 тестов / 612 assertions. Dev cache warmup,
  PHPStan max, CS Fixer (78 файлов, 0 исправлений) и `composer validate` прошли
  в собственном PHP 8.5.12 Docker. Рабочая команда `app:notifications:expire-proofs`
  проверена на выделенной тестовой БД. Продуктовые шаблоны и HTTP не менялись;
  этот сценарий не закрывает Identity, Booking, Content или Web gates.

## 23 Ноября 2026: Команды Фоновой Обработки (2.7)

- [Runbook](../../../apps/api/docs/background-runbook.md) описывает подготовку
  RabbitMQ, ограниченный проход relay, отдельно запускаемый Notification worker,
  очистку proof, grace period, retry, сверку и ротацию без вывода секретов.
  Ручной audited retry и финансовая сверка не заявлены как готовые.
- [BackgroundCommandsTest](../../../apps/api/tests/Integration/BackgroundCommandsTest.php)
  прошёл RED до добавления CLI, затем проверил реальные `app:background:setup`,
  `app:background:relay-once`, `app:notifications:consume --once` и три агрегатных
  запроса runbook. Для proof-письма временный ключ передан в окружение процесса:
  Mailpit принял письмо, PostgreSQL очистил proof payload, stdout/stderr команд
  и результаты диагностики не содержали адрес, ссылку, тело или ключ.
- Реальный долгоживущий `app:notifications:consume` получил `SIGTERM` после
  приёма первого письма Mailpit, до ответа SMTP через Toxiproxy. Worker закончил
  и подтвердил первое сообщение, не забрав второе из RabbitMQ.
- Финальный `composer test`: 80 тестов / 638 assertions. Dev cache warmup,
  PHPStan max и CS Fixer (81 файл, 0 исправлений) прошли в своём
  PHP 8.5.12 Docker. Публичный OpenAPI и generated client не менялись.

## 23 Ноября 2026: Контракт Identity (3.1)

- В [OpenAPI](../../../packages/contracts/eventhub/openapi/openapi.yaml) описаны
  регистрация, сессия, подтверждение и восстановление, выдача и отзыв прав.
  Состав полей закрыт; регистрация не принимает системные роли или employee.
  Контракт не объявляет реализацию HTTP. Почтовый GET не потребляет proof.
- [EmailAddress](../../../packages/contracts/eventhub/openapi/components/schemas/EmailAddress.yaml)
  фиксирует подтверждённую поддержку Unicode до `@`, IDNA и отдельный ключ
  сравнения. SMTPUTF8 и фактическая доставка требуют runtime-тестов; генерация
  их не подтверждает.
- [Тесты клиента](../../../packages/api-client/tests/unit/identity-contract.test.ts)
  сначала упали из-за отсутствия экспорта новых схем. После генерации проверены
  Unicode, неизменность переданных пароля и proof, отказ лишних привилегий
  и границы длины по кодовым точкам, в том числе символы вне BMP.
- Прошли `bun run lint:contracts`, штатная генерация и `bun run generate:check`
  (83 файла), API-client typecheck, format и 48 Vitest, Web typecheck
  с example origins и 51 Web unit test. Пять тестов codegen в sandbox
  получили `spawnSync bun EPERM`; полный повтор вне sandbox прошёл.
- Private CMS и контракты двойников не изменены. В полученном от владельца
  Content SHA `1cb9e424` прочитана исходная схема `OrganizerId`: проверены
  не-UUID, Unicode и граница в 128 кодовых точек. Публичный UUID `AccountId`
  её не переопределяет. SHA ещё не применялся, 1.1, 1.2 и реальные
  IAM ↔ CMS, Booking ↔ Content, CMS ↔ Web gates остаются открытыми.

## 23 Ноября 2026: Канонизация И Схема Identity (3.2, Частично)

- [Golden-тесты](../../../apps/api/tests/Unit/CanonicalEmailTest.php) прошли
  RED/GREEN: NFC и полное Unicode folding для ключа, IDNA без transitional
  mapping, исходный UTF-8 local-part для доставки, сохранение точек и суффикса,
  границы октетов и отказы неоднозначным или невалидным адресам.
- Сценарий [NotificationTest](../../../apps/api/tests/Integration/NotificationTest.php)
  использует реальный Mailpit за Toxiproxy. SMTP-клиент передал `SMTPUTF8`;
  после задержки ответа на DATA повтор сохранил исходный UTF-8 адрес, тему
  и содержимое. Это проверка тестового SMTP, не production relay или HTTP.
- [Миграция](../../../apps/api/migrations/Version20261123140000.php)
  применена в собственной `eventhub_business_api_test`. Она только добавляет
  новые таблицы. [Интеграционные тесты](../../../apps/api/tests/Integration/IdentityMigrationTest.php)
  проверили unique canonical key, хранение digest, допустимые роли и
  запрет удаления аккаунта с зависимостями. Попытка `down` с тестовой записью
  отвергнута транзакционно. Пустой `down` отдельно не запускался.
- Свежий `composer test`: 105 тестов / 726 assertions. Dev cache warmup,
  PHPStan max, CS Fixer (85 файлов, 0 исправлений) и Composer validate
  прошли в собственном PHP 8.5.12 Docker.
- Парольный hasher, HTTP-регистрация и атомарное создание первой RU/EN доставки
  ещё не реализованы. Checkbox 3.2 остаётся открытым.

## 23 Ноября 2026: Content Handoff (1.1, 1.2)

- С разрешения пользователя в `feat/eventhub-business-api` применён diff
  локального SHA владельца `1cb9e4241e933b850791259a5544a25b0121589e`.
  Общие example env, Symfony DI, OpenAPI и README объединены с местными
  изменениями. Content provider, storage и migrations сохранены как в SHA;
  generated output получен заново через Kubb. Index, master и исходный
  Content worktree не менялись.
- Миграции `20261123120500` и `20261123121000` применены только в
  `eventhub_business_api_test`; оба runtime владельца Content не использовались.
- [ContentHandoffTest](../../../apps/api/tests/Integration/ContentHandoffTest.php)
  подтвердил отказ активной внешней транзакции без вызова callback и
  `UnknownEvent`. В тесте sync и consumer работают в независимых процессах:
  наблюдатель удерживает второй UUID, PostgreSQL показывает ожидание sync
  и затем ожидание consumer на первом UUID. После commit синхронизации
  callback на том же DBAL connection в READ COMMITTED получает generation 2,
  новую цену, видимость и capacity. `ContentConditionsTest` проверяет rollback
  записи callback и обратный порядок гонки.
- `ContentReadProviderTest` и `RescheduleIntentReaderTest` проверяют
  `page/event/batch` с generation, неизвестный event, отклонение устаревшего
  продолжения, стабильный `(generation,eventId)` после restart и на пустом
  хвосте, переходы A→B→A и повторное чтение без ack. Согласованный `cms-content`
  остаётся source для D13; не добавлен второй SQL mapping.
- Точечный прогон четырёх suites: 12 тестов / 115 assertions. Полный
  `composer test`: 169 тестов / 1013 assertions. PHPStan max (66 файлов) и
  CS Fixer (125 файлов, 0 исправлений) прошли в PHP 8.5.12 Docker.
- `bun run lint:contracts` проверил 4 контракта; `generate` и `generate:check`
  прошли (95 файлов). Client typecheck и 48 Vitest, Web typecheck с example
  origins и 51 Web unit test прошли. Пять генераторных тестов в sandbox
  получили `spawnSync bun EPERM`; повтор всего client suite вне sandbox прошёл.
  Private directory operations не добавлены в публичные factories.
- Сценарии IAM ↔ CMS, Booking ↔ Content и CMS ↔ Web остаются открытыми:
  тесты использовали настоящие Content provider/storage и PostgreSQL,
  но fixture снимка вместо production CMS и тестовую запись вместо заказа.

## 23 Ноября 2026: Регистрация Участника (3.2)

- [RegistrationTest](../../../apps/api/tests/Http/RegistrationTest.php)
  сформулирован до HTTP-реализации: исходный маршрут вернул 404 вместо 202.
  Итог проверяет закрытый JSON, лимит тела, запрет mass assignment, точное
  хеширование длинного Unicode пароля, пустой 202 без входа и no-store/noindex.
  Symfony `NativePasswordHasher` проверен через Context7 и установленный
  pinned source `symfony/password-hasher v8.1.0`; выбран явный Argon2id.
- Два независимых HTTP workers с разными сессиями реально дождались
  PostgreSQL unique key для эквивалентных адресов. Оба вернули пустой 202;
  остались одна роль participant, один аккаунт, один proof и одна доставка.
  Последовательный повтор не поменял имя, пароль или адрес доставки.
- Для RU/EN проверены неизменяемые locale/subject, expiry, соответствие
  digest случайному proof и фрагмент HTTPS-ссылки в зашифрованном payload.
  Тестовый SQL-отказ при вставке доставки откатил аккаунт, роль и proof.
  Отсутствующий delivery key первоначально различал статусы 202/500;
  отдельный RED/GREEN подтвердил одинаковый отказ после проверки настройки
  до чтения аккаунта. SMTP не вызывается в HTTP-запросе.
- Точечный прогон: 7 тестов / 110 assertions. Полный `composer test` в
  PHP 8.5.12 Docker: 176 тестов / 1124 assertions. PHPStan max (69 файлов)
  и CS Fixer (130 файлов, 0 исправлений) прошли. Compose config в API dev
  и full prod проверен на example env без запуска CMS; проверено совпадение
  передачи fixture keyring в API/worker. Регистрация реализована по ранее
  проверенному OpenAPI; generated вручную не менялся.
- При переходе к задаче 3.3 выявили риск прежнего контракта: активация одним
  proof сохраняла бы пароль первого запроса регистрации, который могло задать
  третье лицо. Решение и результаты исправления записаны ниже.

## 23 Ноября 2026: Подтверждение Адреса И Повтор Письма (3.3, Частично)

- Согласовано, что владелец адреса при подтверждении задаёт свой пароль.
  Контрактный тест сначала упал, потому что прежняя схема принимала
  один `proof`. Source OpenAPI зафиксировал `proof` + `password`, Kubb
  перегенерировал клиент без ручных правок. Redocly (4 API),
  `generate:check` (95 файлов), client typecheck/48 Vitest и Web
  typecheck/51 Vitest прошли. `openspec validate --strict` прошёл.
- [HTTP-тесты](../../../apps/api/tests/Http/RegistrationTest.php) написаны
  до маршрутов: подтверждение и повтор письма сначала возвращали `404`.
  На собственном PostgreSQL проверены смена хеша и `credential_version`
  без новой сессии или ролей, отказ без CSRF, `405` на GET API, одинаковый
  `INVALID_PROOF`, повтор использованного proof и rollback consume при
  SQL-отказе в обновлении аккаунта.
- Независимые HTTP-процессы дождались настоящей блокировки аккаунта.
  Одинаковый и два разных proof дали ровно одно подтверждение. Proof,
  истёкший во время ожидания, отклонён без записи. Проверяется сохранённый
  хеш: он принимает пароль владельца и отвергает первоначальный; вход
  через реальную сессию относится к 3.4.
- В собственном SMTP-прокси воспроизведена недоступность. Регистрация и
  разрешённые повторы сохранили независимые digest и зашифрованные
  RU/EN намерения с записями outbox, не дожидаясь SMTP. Четвёртый запрос
  канонического адреса за окно не добавил письмо. Неизвестный,
  подтверждённый и подавленный адреса получили тот же пустой `202`.
  Прокси возвращён в рабочее состояние в `finally`.
- В собственном PHP 8.5.12 Docker: PHPStan max (74 файла) и CS Fixer
  (136 файлов, 0 исправлений) прошли. Итоговый `composer test`: 183 теста /
  1250 assertions. В первом полном прогоне существующий тест
  `BackgroundConsumerTest` не увидел повторную доставку RabbitMQ сразу
  после `SIGKILL`; отдельный повтор теста и повтор всего набора прошли
  без изменений Background.
- Checkbox 3.3 остаётся открыт: реальный Booking endpoint ещё отсутствует,
  поэтому запрет заказа до подтверждения не проверен. Для Web проверено
  только отсутствие GET consume в API; браузерный flow и сквозные
  IAM ↔ CMS, Booking ↔ Content и CMS ↔ Web не закрыты.

## 24 Ноября 2026: Вход, Текущий Аккаунт И Выход (3.4)

- [IdentitySessionTest](../../../apps/api/tests/Http/IdentitySessionTest.php)
  написан до реализации маршрутов: RED получил `404`. В GREEN проверены
  Origin/CSRF, ротация перехода из гостевой сессии и повторного входа в тот
  же аккаунт, отказ старым cookie и CSRF, удаление записи PostgreSQL
  при выходе и истечение cookie с исходными Domain, Path, Secure, HttpOnly
  и SameSite в HTTPS-запросе KernelBrowser. Выход работает и для гостя.
- Неизвестный, неактивный аккаунт и неверный пароль получают один
  `401 INVALID_CREDENTIALS`. Проверены точный пароль с пробелами,
  лимит канонического адреса с `Retry-After` и отказ незаявленным полям.
  Сессионный аутентификатор Symfony читает только ID/версию из браузерной
  сессии; актуальные роли, активность и версия загружаются из PostgreSQL.
  Тест подтверждения адреса через API теперь проверяет прежний и новый
  пароль через настоящий вход и отзыв прежней сессии.
- В двух независимых HTTP-процессах `pg_locks` подтвердил ожидание
  чтения `identity_account` в GET текущего аккаунта и POST входа,
  тогда как `FOR UPDATE NOWAIT` сразу получил строку сессии.
  Утрата старой сессии во время ожидания не позволяет завершить вход
  с её CSRF. Публичные health/CSRF endpoints не загружают аккаунт.
- Source OpenAPI и generated не потребовали изменений: lint четырёх API
  и `generate:check` (95 файлов) прошли. Документация авторизации прочитана
  через Context7 и сверена с установленным Symfony Security 8.1.11.
  Точечный прогон: 9 тестов / 104 проверки. PHPStan max (79 файлов)
  и CS Fixer (143 файла, 0 исправлений) прошли в своём PHP 8.5.12 Docker.
- После исправления очистки verify rate-limit buckets, созданных новым
  HTTP-тестом, полный `composer test`: 192 теста / 1357 проверок.
  Сразу после него `composer test:integration` без сброса базы:
  86 тестов / 700 проверок, включая отсутствие оставшихся тестовых buckets.
- Проверка HTTPS-политики cookie в KernelBrowser не заменяет сквозной
  браузерный Web/API HTTPS gate. Booking endpoint по-прежнему отсутствует,
  поэтому checkbox 3.3 остаётся открыт.

## 24 Ноября 2026: Восстановление Пароля (3.5)

- После согласования D4 и source OpenAPI закрепляют выдачу reset proof
  только активному аккаунту с подтверждённым адресом и повторную проверку
  на consume. Redocly проверил четыре API, Kubb перегенерировал клиент,
  `generate:check` подтвердил 95 файлов; прошли 48 client Vitest и строгая
  проверка OpenSpec.
- [HTTP-тесты](../../../apps/api/tests/Http/PasswordRecoveryTest.php) в RED
  получили `404` до реализации. GREEN: 6 тестов / 160 проверок. Известный,
  неизвестный, неподтверждённый, неактивный и подавленный адреса получают
  одинаковый пустой `202`. В PostgreSQL проверены три допустимых RU/EN
  намерения на сохранённый адрес с digest, зашифрованной ссылкой и записью
  outbox. SMTP в HTTP не вызывается. `IDENTITY_RESET_TTL` по умолчанию 3600
  секунд; отдельная Compose config-проверка подтвердила передачу override.
- Два независимых HTTP процесса дождались PostgreSQL-блокировки аккаунта
  с одним proof: только один изменил хеш и версию, второй получил
  `INVALID_PROOF`. Истечение во время блокировки проверяется свежим
  SQL-оператором. Тесты также проверили CSRF/Origin, предел тела,
  неверный purpose, деактивацию, неизменность даты подтверждения,
  запрет прежнего пароля и прежней сессии и вход с новым паролем.
- Свежий dev cache, PHPStan max (80 файлов), CS Fixer (145 файлов,
  без изменений) и полный `composer test` (198 тестов / 1519 проверок)
  прошли в собственном PHP 8.5.12 Docker без сброса БД. Web-форма
  восстановления и реальные интеграционные gates не засчитаны.

## 24 Ноября 2026: Роли И Операторские Команды (3.6)

- D4 и source OpenAPI закрепляют выдачу `admin`/`organizer` только
  активным аккаунтам с подтверждённой почтой. Redocly (четыре API), Kubb
  freshness (95 файлов), client typecheck и 48 Vitest прошли.
- RED: четыре теста получили отсутствие HTTP routes и CLI.
  [HTTP-тесты](../../../apps/api/tests/Http/AccountRoleTest.php) проверяют
  отказ участнику/employee, самоповышение, CSRF, неактивный или
  неподтверждённый аккаунт, идемпотентные повторы и отзыв в действующей
  сессии. PostgreSQL-барьер подтвердил повторную проверку роли после
  конкурирующего отзыва. При отказе записи аудита новая роль не сохраняется.
- [Операторские тесты](../../../apps/api/tests/Integration/IdentityOperatorTest.php)
  запускают настоящие Console-команды на disposable аккаунтах. Bootstrap
  выдаёт только первую роль администратора и не допускает повтор после
  отзыва; employee назначается конкретному UUID, не по домену и без выдачи
  ролей. Для CLI проверены Context7 Symfony Console 8.1 и установленный
  Symfony Console 8.1.11. Точечный GREEN: 6 тестов / 74 проверки.
- Миграция добавляет таблицу аудита, не меняя существующие Identity tables.
  В PostgreSQL проверены накатка, откат и повторное создание пустой таблицы
  внутри тестовой транзакции и защита отката при наличии истории. Первый
  полный прогон выявил незакрытый dollar-quote в `down`; после исправления
  прошли PHPStan max (89 файлов), CS Fixer (157 файлов), полный Pest
  (205 тестов / 1600 проверок) в собственном PHP 8.5.12 Docker.

## 24 Ноября 2026: Справочник Организаторов И Документация IAM (3.7–3.8)

- [Контрактные PHP-тесты](../../../apps/api/tests/Integration/OrganizerDirectoryTest.php)
  читают настоящий PostgreSQL. RED: публичного сервиса не было. GREEN:
  3 теста / 31 проверка. Проверены минимальная проекция без e-mail, границы
  размера страницы и запроса, продолжение с привязкой к запросу, точный
  opaque ID включая Unicode 128 символов и отличие регистра. Другая БД-сессия
  отзывает роль; следующий lookup не возвращает прежнее значение.
- Блокировка отдельным подключением даёт `OrganizerDirectoryUnavailable` в
  пределах тестового бюджета, после снятия блокировки отсутствующий ID
  даёт `null`. Проверка таймаута SQL не заменяет проверку полного HTTP
  deadline, включая подключение к БД и TLS.
- Пройдены PHPStan max (92 файла), CS Fixer (161 файл) и полный Pest
  (208 тестов / 1631 проверка) в собственном PHP 8.5.12 Docker.
- [API README](../../../apps/api/README.md) связывает lifecycle, proof TTL,
  лимиты, операторские команды, delivery key runbook и исходный OpenAPI.
  Bootstrap, enable/disable employee проверены через реальные CLI-команды
  на disposable аккаунтах в составе полного Pest. В примерах нет паролей,
  ключей или рабочих proof URLs.
- PHP-интерфейс готов для единственного backend receiver; новый HTTP
  adapter не создан, CMS worktree и runtime не затронуты. Попытка отправить
  handoff через Orca получила `terminal_not_found` для последнего
  известного mailbox владельца Content. Доставка и согласование receiver
  не подтверждены; реальные IAM ↔ CMS, Booking ↔ Content и CMS ↔ Web
  gates по-прежнему открыты.

## 24 Ноября 2026: Контракт Booking (4.1)

- [Создание](../../../packages/contracts/eventhub/openapi/paths/booking/orders.yaml)
  и [чтение заказа](../../../packages/contracts/eventhub/openapi/paths/booking/order.yaml)
  добавлены в исходный OAS 3.1.1. Пользователь подтвердил предел суммы одного
  платежа для всей группы: превышение отклоняется до занятия мест. Контракты
  CMS, private directory и двойников не изменены.
- [Клиентские тесты](../../../packages/api-client/tests/unit/booking-contract.test.ts):
  RED до контракта и подключения методов, GREEN по всем 32 сценариям.
  Проверены обе ветви создания и чтения, границы группы и ключа, намеренный
  повтор без изменения запроса, HTTP-статусы и Problem variants, новая цена
  на границе платёжного лимита, защита от произвольных Problem extensions,
  ошибочного срока, общего кеша и неизвестного действия.
- Прошли `bun run lint:contracts`, Kubb generate и `bun run generate:check`
  (119 файлов), API-client typecheck/format/Oxlint и весь Vitest (80 тестов).
  Web route typegen/TypeScript и 51 Web unit-тест прошли с искусственными
  origins, без запуска Web и использования private env.
- Это контракт и клиент, не доказательство работы Symfony endpoints, выделения
  мест или оплаты. `3.3`, IAM ↔ CMS, Booking ↔ Content и CMS ↔ Web не засчитаны.

## 24 Ноября 2026: Схема Booking (4.2)

- [Миграция](../../../apps/api/migrations/Version20261124100000.php) создаёт
  четыре пустые таблицы. Использует FK владельца, заказа и записи без cascade;
  event ID хранится без FK на заменяемые документы Content. Индексы
  обслуживают активные места, read-side по владельцу и e-mail, обход
  просроченных броней и курсор истории по событию и источнику.
- [BookingMigrationTest](../../../apps/api/tests/Integration/BookingMigrationTest.php):
  RED: 5 тестов упали на отсутствии таблиц. GREEN проверяет фиксированные
  копейки RUB и сумму группы, границу 900 секунд и внешние ключи, partial
  uniqueness активного e-mail без часов/`now()`, один незакрытый период,
  историю source/generation, ключи команд и отказ `down` с сохранением истории.
  SQL-строки теста проверяют ограничения схемы и не заменяют Booking-команду.
- В собственном Compose project на новой пустой БД
  `eventhub_business_api_booking_migration_test`: `doctrine:migrations:migrate`,
  `doctrine:migrations:execute 'DoctrineMigrations\Version20261124100000' --down`,
  затем `doctrine:migrations:migrate`, все с `--env=test --no-interaction`.
  Только Booking DDL откатан; тома и чужие БД не затронуты.
- В том же PHP 8.5.12 Docker прошли dev cache warmup, PHPStan max (93 файла),
  CS Fixer (163 файла, без правок) и полный Pest
  (213 тестов / 1683 проверки) на `eventhub_business_api_test`.

## 24 Ноября 2026: Транзакционная Команда Booking (4.3)

- [CreateBookingTest](../../../apps/api/tests/Integration/CreateBookingTest.php):
  RED: 14 сценариев остановились на отсутствии команды при рабочем
  snapshot apply. GREEN: 14 тестов / 88 проверок на PostgreSQL. Бесплатная
  группа из трёх коллег без аккаунтов подтверждается без участия owner;
  тот же owner оформляет ещё одну группу. Платная группа получает 900
  секунд без подтверждения оплаты. Проверены атомарные отказы по
  состоянию аккаунта и события, группе, цене, сумме и вместимости.
- Команда использует настоящий Content `withLocked` и тот же DBAL
  connection без внешней транзакции. IAM берёт account lock и проверяет
  current principal; затем Booking проверяет время и открывает периоды
  `cms-content` с принятой generation. Тест подаёт snapshot через
  Content consumer/store, но не заменяет приёмку с настоящей CMS.
- В собственном PHP 8.5.12 Compose project `composer check` после dev
  cache warmup: PHPStan max (96 файлов), CS Fixer (167 файлов, без
  правок) и полный Pest (227 тестов / 1771 проверка) прошли.
- Команда ещё не подключена к HTTP: endpoint требует атомарного receipt
  и повтора исходного результата. `3.3` и сквозные gates остаются открытыми.

## 24 Ноября 2026: Идемпотентность Booking (4.4)

- [CreateBookingTest](../../../apps/api/tests/Integration/CreateBookingTest.php):
  RED без receipt, сохранённого результата, проверки ключа и обработки
  блокировки claim. GREEN: 23 теста / 154 проверки. В отдельных PHP-процессах
  с PostgreSQL один процесс завершился после commit, не выдав результат;
  два других запроса с одинаковым ключом действительно одновременно ожидали
  event lock и получили один и тот же результат. Проверены SQL-постусловия:
  один receipt, один заказ и одна группа мест.
- Повтор после смены цены, скрытия и последующего изменения статуса заказа
  возвращает первоначальную цену, `serverNow`, статус `held` и тот же срок.
  Перестановка полей эквивалентна; изменение состава даёт
  `IDEMPOTENCY_KEY_REUSED`. Заблокированный claim возвращает
  `COMMAND_IN_PROGRESS`; принудительный отказ commit на отложенном FK
  не оставляет receipt, заказа, записей или периодов. После снятия препятствия
  тот же ключ применим.
- Context7 описывает общее семейство retryable exceptions; установленный
  DBAL 4.6.0 не преобразует PostgreSQL `55P03` в `LockWaitTimeoutException`.
  В claim проверяется точный SQLSTATE, как подтверждено тестом блокировки.
- В собственном PHP 8.5.12 Docker после dev warmup прошли PHPStan max
  (96 файлов), CS Fixer (168 файлов) и полный Pest (236 тестов / 1837 проверок).
  Исходный OpenAPI и generated client не менялись. Потерю ответа проверили
  на уровне команды, не на HTTP; `3.3` и сквозные gates остаются открытыми.

## 24 Ноября 2026: HTTP Оформление, Доступ И Бесплатная Запись

- [BookingOrderTest](../../../apps/api/tests/Http/BookingOrderTest.php):
  RED `404` без маршрута. После подключения `POST /api/orders` проверены
  `403 EMAIL_VERIFICATION_REQUIRED` без заказа и receipt, установка нового
  пароля, `401` для старой сессии, `201` после нового входа и побайтный
  повтор. Также проверены Origin/CSRF, ключ, предел тела, ошибки полей и
  `409 PRICE_CHANGED`. Вместе с предыдущим прогоном proof/SMTP это закрывает
  3.3 на уровне API. Действующий OpenAPI не менялся.
- [CreateBookingTest](../../../apps/api/tests/Integration/CreateBookingTest.php):
  две независимые PostgreSQL-сессии ждут event lock (`pg_locks`); гонки за
  последние места и за одинаковый канонический адрес оставляют одну целую
  группу без утечки данных. После таймаута event lock работает прежний ключ.
  Задача 4.5 пока открыта: ещё не проверены настоящие переходы оплаты,
  истечения и отмены.
- Проверены owner без собственного участия, коллега без аккаунта и после
  подтверждения адреса, неактуальная сессия, точная граница held доступа и
  batch counts. Период выделения создаётся с generation под event lock.
  Закрытие периода и повторное открытие относятся к задачам переходов.
- Без SMTP под event lock сохраняются RU/EN намерения подтверждения
  бесплатной записи. В выделенном Mailpit получено письмо коллеге без
  аккаунта. Смена языка по отношению к языку запроса, dedup owner/attendee,
  идемпотентный повтор и отсутствие подтверждения платной брони проверены.
- В собственном PHP 8.5.12 Docker: целевой Pest 46/490, dev warmup и
  `composer check`: PHPStan max (100 файлов), CS Fixer (173 файла, без
  правок), полный Pest 245/1940. Реальные IAM ↔ CMS, Booking ↔ Content
  snapshot apply и CMS ↔ Web gates остаются открыты.

## 24 Ноября 2026: Импорт Переносов (8.1)

- [RescheduleImportTest](../../../apps/api/tests/Integration/RescheduleImportTest.php):
  RED без команды. В GREEN реальный Content provider применил три поколения
  на выделенном PostgreSQL. Четыре отдельных CLI процесса прочли intent pages
  по одной записи, включая два события в одном поколении и A→B→A. Повтор
  после конца импортировал 0; исходный журнал через reader не изменился.
- SQL-отказ записи общего outbox откатил receipt; следующий запуск принял
  ту же страницу. Сверены ключ source/generation/event, оба времени и одна
  outbox задача на receipt. Рассылка и дальнейшее восстановление относятся к 8.2–8.5.
- Собственный PHP 8.5.12 Docker: миграция `Version20261124110000`, целевой
  Pest 5/55 и полный `composer check` после dev warmup (PHPStan max,
  CS Fixer, Pest 247/1963) прошли, без участия чужого runtime.

## 24 Ноября 2026: Контракт Каталога (5.1)

- Source OpenAPI 3.1.1 фиксирует локализованный список с фильтрами,
  venue-local календарные даты с включённым верхним днём, scoped cursor,
  детали и отдельное чтение остатков. Гость получает минимальный withdrawn
  stub без заголовка и media; `404` сохраняется для неизвестного UUID.
  Private CMS и double contracts не изменены.
- [Catalog contract tests](../../../packages/api-client/tests/unit/catalog-contract.test.ts):
  RED без generated схем. GREEN проверяет явный RU/EN, ограничения
  query/cursor, проекцию withdrawn, абсолютные сроки и неотрицательный остаток.
  `lint:contracts` (4 API), `generate`, `generate:check` (144 файла),
  client typecheck и полный Vitest (83 теста) прошли. Для тестов codegen,
  запускающих дочерний Bun, понадобился прогон вне sandbox (`EPERM` внутри).
- 5.2 и 5.5 не приняты: bounded Content provider пока не фильтрует перед
  пагинацией. Запрос владельцу через Orca вернул `terminal_not_found`; его
  код и миграции не изменены. Сквозное обновление CMS → Web не проверено.

## 24 Ноября 2026: Контракт Платежа (6.1)

- Source OpenAPI различает подготовку, неопределённый результат, допустимый
  redirect и проверенный результат. Callback использует существующий
  `/webhooks/gateway`, заголовки провайдера и `$ref` на его Notification;
  контракт платёжного двойника совпадает с `3401bf0`.
- [Payment contract tests](../../../packages/api-client/tests/unit/payment-contract.test.ts):
  RED без схем; GREEN проверяет статус без ложного redirect, отклонение
  неплатёжной ссылки, точные имена и формат заголовков и варианты notification.
  Проверка подписи и durable приём требуют реализации 6.4.
- `lint:contracts` (4 API), `generate`, `generate:check` (160 файлов),
  client typecheck и полный Vitest (85 тестов) прошли. Изолированный
  codegen fixture теперь переносит оба source-контракта. Guard scoped
  checks для gateway components: RED без генерации EventHub, GREEN все
  17 тестов check runner и typecheck tooling.

## 24 Ноября 2026: Неизменяемое Намерение Платежа (6.2)

- RED: у платного заказа не было operation/inbox, отказ очереди не откатывал
  заказ. GREEN: платная бронь, receipt, периоды, `payment_creation` и
  `payment.create` фиксируются вместе под существующим Content lock.
  Ни одного вызова шлюза из команды. Бесплатный путь не создаёт платёж.
- [CreateBookingTest](../../../apps/api/tests/Integration/CreateBookingTest.php)
  сравнивает точные JSON bytes, SHA-256, RUB, целую сумму, обе ссылки и ключ
  до 64 символов. Независимый процесс с другой конфигурацией получает тот
  же результат, bytes и единственную operation. SQL не допускает вторую
  creation на заказ или несовпадение bytes и digest. Отказ вставки outbox
  не оставляет заказ, участника, период, receipt или payment operation;
  прежний ключ можно повторить.
- [PaymentMigrationTest](../../../apps/api/tests/Integration/PaymentMigrationTest.php)
  проверил up/down/up на выделенной пустой схеме в тестовой транзакции и
  запрет down при существующей истории. `test-product-config.sh` проверил
  передачу callback URL. В собственном PHP 8.5.12 Docker: целевой Pest
  34/290; dev warmup и полный `composer check` (PHPStan max, CS Fixer,
  Pest 250/2004) прошли. Вызов шлюза и восстановление provider ID относятся
  к 6.3.

## 24 Ноября 2026: Подписанный Inbox (6.4)

- [GatewayNotificationTest](../../../apps/api/tests/Http/GatewayNotificationTest.php):
  RED `404` без маршрута. GREEN подтверждает `204` только после записи
  raw bytes и outbox, безопасный повтор, `409` при collision и отклонение
  неверной подписи, ID, формата и размера тела. Недоступность БД и отказ
  outbox дают `503` без подтверждения или частичной записи.
- Исключение CSRF проверяет реальный `POST`, точный маршрут и путь.
  Повторный прогон вместе с `SessionSecurityTest` в PHP 8.5.12 Docker:
  15 тестов / 113 проверок. Полный `composer check` на этом коде:
  PHPStan max, CS Fixer, Pest 253/2057. Доставка реальным шлюзом и
  применение финансовых переходов проверяются отдельно.

## 24 Ноября 2026: Фоновое Создание Платежа (6.3)

- [CreateBookingTest](../../../apps/api/tests/Integration/CreateBookingTest.php):
  RED без обработчика. GREEN проверяет пропуск первого запроса после
  expiry/отмены, точные bytes, разрешённый origin и отсутствие I/O под
  транзакцией. При захвате lease второй сессией PostgreSQL предыдущий
  обработчик не сохраняет provider ID.
- В собственном экземпляре `payment-gateway` POST завершился таймаутом
  после commit. В БД API ID отсутствовал; провайдеру был известен один
  платёж. После тестового перевода на стороне шлюза и истечения брони
  новый PHP-процесс повторил исходный POST, получил тот же ID и через
  отдельный GET сохранил `succeeded` без redirect и без изменения мест.
  Тестовый endpoint вызывался только из теста.
- Миграция `Version20261124130000` применена на выделенной БД. Для
  воспроизведения реального fault test задайте `API_TEST_PAYMENT_GATEWAY=1`
  и `GATEWAY_*` собственного шлюза в выделенном PHP-контейнере; запустите
  `vendor/bin/pest tests/Integration/CreateBookingTest.php`. Не направляйте
  тест с `/_admin/chaos` на общий шлюз.
- Целевой Pest 7/49; свежий `composer check`: PHPStan max (112 файлов),
  CS Fixer (189 файлов), Pest 260/2106. Product config check прошёл.
  Поток применения webhook/poll и включение продуктовых consumers остаются
  отдельными задачами.

## 24 Ноября 2026: Контракт Отмены (7.1)

- Source OpenAPI 3.1.1 описывает полную и выборочную отмену, серверную
  границу начала, порог возврата и точный `200` после освобождения мест.
  Неизменяемый ответ не выдаёт успешный возврат, даже если клиент позднее
  повторяет принятый запрос. Private CMS и double contracts не изменены.
- [Cancellation contract tests](../../../packages/api-client/tests/unit/cancellation-contract.test.ts):
  RED без generated schemas и метода, GREEN проверяет границы состава,
  разделение освобождения мест и финансового решения, явный повтор с
  прежним ключом и отклонение неверного success status.
- Прошли Redocly (4 API), генерация и freshness (167 файлов),
  client typecheck, полный Vitest (88 тестов) и Web typecheck на
  публичных fixture origins. Это контракт и transport, не проверка
  работающей отмены в Symfony или провайдерского возврата.

## 24 Ноября 2026: Готовность При Сбое CMS (10.4)

- Сохранено разделение существующих probe: liveness без БД, брокера и
  сессии; readiness проверяет PostgreSQL, схему и RabbitMQ с ограниченным
  ожиданием. URL, credentials и SQLSTATE наружу не выдаются.
- Новый тест принимает snapshot, сдвигает отметку его последнего успеха
  на двое суток назад и вызывает реальный HTTPS transport к недоступному
  порту внутри тестового контейнера. Диагностика показывает сохранённое
  generation, возраст и `upstream_unavailable`; реальный readiness
  остаётся `200`, платная бронь занимает места по этому поколению.
- Собственный PHP 8.5.12 Docker: сценарий stale Content 1/11,
  `HealthTest` и `ContentDiagnosticsTest` 10/48, включая реальный
  зависший PostgreSQL handshake. Публичный health contract не изменён.

## 24 Ноября 2026: Контракт Каталога В README (5.6)

- В API README описаны включительный местный календарный день, абсолютные
  сроки, cursor scope и граница кеширования. Пример одинаковых дат и
  различие локальной даты и абсолютного времени сверены с source OpenAPI
  и `catalog-contract.test.ts` (3 теста прошли).
- SEO, Telegram preview, SQL-фильтры и реальное обновление CMS → Web
  за 30 секунд не включены в доказательство этой задачи.

## 24 Ноября 2026: Контракт Кабинетов (9.1)

- Source OpenAPI 3.1.1 различает заказы оформляющего, собственные записи
  участника, списки текущего организатора или администратора и безопасный
  повтор прежней операции. Указаны bounded pages, привязка cursor,
  state filter и отсутствие HTTP-кеширования/индексации. Нет CSV,
  произвольной установки статусов или финансовых параметров retry.
- [Workspace contract tests](../../../packages/api-client/tests/unit/workspace-contract.test.ts):
  RED без схем; GREEN проверяет limits, раздельные состояния места и
  возврата, закрытые поля участника, capacity warning и `202` без обещания
  результата прежней операции.
- Прошли `lint:contracts`, генерация и freshness (189 файлов), формат и
  типы клиента, полный Vitest (91 тест) и Web typecheck с fixture origins.
  Наличие схем не доказывает текущие разрешения CMS или работу кабинетов.

## 24 Ноября 2026: Сверка Платежа И Подтверждение Мест (6.5)

- RED без обработчика inbox. GREEN: раннее событие до привязки ID
  остаётся неоднозначным. После восстановления по прежнему POST актуальный
  GET подтверждает группу, пока места ещё held. Вся группа, состояние платежа
  и completion delivery фиксируются под тем же event lock. Исходные
  generation-периоды остаются открытыми. Callback с другой суммой, валютой
  или order reference не меняет места. Старый canceled после succeeded
  сверяется через GET и не откатывает подтверждение.
- В выделенном RabbitMQ старый процесс действительно вышел после commit
  до AMQP ack. Новый процесс получил тот же envelope, подтвердил его по
  completion receipt без вызова handler. SQL проверил один `confirmed_at`
  для исходной группы, повторный poll очереди пуст. Это проверка обработки
  сохранённого inbox, не сквозная доставка провайдерского HTTPS callback.
- Целевой RabbitMQ Pest 1/14; свежий `composer check` PHP 8.5.12:
  PHPStan max (114 файлов), CS Fixer (191 файл), полный Pest 263/2166.
  Поздний успех после освобождения, expiry и refund обработка остаются
  открытыми. Продуктовый relay не включён.

## 24 Ноября 2026: Истечение Брони (6.6)

- RED: наступление сохранённого срока не создавало expiry intent. GREEN:
  scheduler больше не выбирает тот же заказ после атомарной записи intent;
  до полных 900 секунд задача не появляется. Неначатую операцию оплаты
  после deadline нельзя запустить. Неоднозначная начатая операция сохранена.
- После переноса expiry закрывает все исходные периоды текущим generation.
  Независимый PostgreSQL connection подтверждает группу во время GET,
  а worker не освобождает уже подтверждённые места. При таймауте выделенного
  шлюза CLI scheduler и consumer через настоящий RabbitMQ освобождают всю
  группу; тест затем восстанавливает настройки сбоя. Продажи могут занять
  освобождённые места без ожидания финансового результата.
- Целевой Pest 3/31; `composer check` в собственном PHP 8.5.12:
  PHPStan max (119 файлов), CS Fixer (196 файлов), Pest 266/2197.
  Не проверялась производственная задержка при backlog или полном отказе worker.

## 24 Ноября 2026: Поздняя Оплата (6.7)

- RED: первый verified success после освобождения возвращал `OutcomeUnknown`.
  GREEN: скрытое и архивное событие допускают восстановление всей группы,
  даже при изменившейся цене и закрытой регистрации. SQL проверяет исходную
  цену и новый открытый период на текущем generation для каждого места.
- Конфликт e-mail, недостаток мест, достижение `startsAt` и состояние
  добровольной отмены не восстанавливают места. Тест ветки добровольной
  отмены подготавливает состояние напрямую; HTTP-отмена проверяется отдельно.
  Повтор успеха и последующая смена условий не меняют сохранённое решение.
  Создаётся ровно один outbox intent на полную исходную сумму с allocation
  на все места и исходными байтами запроса. Сбой записи outbox откатывает
  вместе с ним финансовый переход.
- Два независимых PostgreSQL процесса ждут общего event lock: позднее
  восстановление и обычная продажа не занимают больше доступных мест.
  Новая миграция проверена down/up на пустой тестовой схеме в транзакции.
  Целевой Pest 10/89, полный `composer check` PHP 8.5.12: PHPStan max
  (121 файл), CS Fixer (198 файлов), Pest 275/2279. Refund worker и
  финансовое завершение входят в 7.4; продуктовый relay не включён.

## 24 Ноября 2026: Отмена И Возвраты (7.2–7.4)

- RED: HTTP-маршрут отмены отсутствовал. GREEN: HTTP проверяет CSRF,
  owner-only whole для неоплаченной брони и неизменный ответ после commit.
  Незнакомый участник и попытка отменить чужое место не получают доступ.
  Подтверждённый участник отменяет своё место, затем владелец освобождает
  остаток. В отдельном сценарии hidden + недоступная CMS отмена проходит
  по принятому generation; при наступлении начала новая отмена запрещена.
- Граница 86 400 секунд включительна; на одну микросекунду позже право
  на возврат отсутствует. Интеграционные тесты проверяют исходную цену без
  комиссии, перенос до нового решения и после принятого, отсутствие
  финансовой операции у бесплатной отмены и один allocation при гонке
  owner/attendee за то же место. Два PostgreSQL процесса действительно
  ждут одного event lock. Пустая схема отмены допускает down/up; с принятой
  отменой отказывается удалять историю.
- RED для refund worker без обработчика. В выделенном шлюзе подтверждены
  реальный `timeout_commit`, сохранение лимита у операции без известного
  ID, параллельные частичные возвраты и отсутствие второго эффекта после
  POST replay и отдельного GET. При поздней оплате реально отменённой
  брони шлюз один раз возвращает всю исходную сумму; мест больше нет.
  Ранний refund inbox без связанного ID не завершает операцию, после
  привязки повтор безопасен, другая сумма отклоняется. Это проверка inbox
  и выделенного шлюза, не приёмка внешнего HTTPS callback.
- Свежий `composer check` PHP 8.5.12: PHPStan max, CS Fixer и Pest 284/2415.
  Прежний SIGTERM-тест изредка зависел от порядка `UPDATE ... RETURNING`;
  теперь публикует первое и следующее сообщение по очереди и проверяет
  настоящий drain. Redocly, Kubb и freshness (189 файлов) прошли; полный
  Vitest клиента вне sandbox: 91 тест. Продуктовые workers не включены.

## 24 Ноября 2026: Сохранность Мест И Уведомления (4.5, 6.8, 7.5)

- Два независимых PostgreSQL процесса одновременно претендуют на последние
  места или один канонический адрес. Один полный заказ фиксируется, второй
  получает только безопасный код без чужого владельца. Таймаут ожидания
  event lock не оставляет receipt или изменений активной группы. При
  подтверждении, expiry, восстановлении и частичной отмене SQL проверяет
  состояние оставшихся записей и их generation-периоды.
- RED: не создавались RU/EN намерения expiry, подтверждения, компенсации
  и завершённого возврата. GREEN: локали владельца/участников сохранены
  в намерениях; отдельное письмо плательщику объясняет причину
  невосстановления. Для занятых мест проверяется точная тема
  «Место уже занято — деньги вернутся». Неоднозначный возврат не создаёт
  письмо о завершении, проверенный GET создаёт его однократно.
- Отмена в отдельном процессе с недоступными SMTP/RabbitMQ/шлюзом сразу
  освобождает группу и сохраняет уведомления. Повтор в восстановленном
  runtime возвращает прежний ответ, ключ шлюза, сумму и хеш запроса
  без нового эффекта. RU/EN pending тексты не обещают выполненный возврат.
- [Runbook](../../../apps/api/docs/background-runbook.md) описывает
  SQL-метрику `expiry_lag_seconds`, работу текущих CLI и безопасную сверку
  прежним ключом. Неоднозначный платёж не продлевает 900 секунд; ранее
  выполненные проверки процесса после таймаута и повтора POST доказывают
  восстановление прежней операции, не нового платежа.
- Целевой Pest 10/164; свежий `composer check` в собственном PHP 8.5.12:
  PHPStan max, CS Fixer (207 файлов), Pest 285/2450. Это не измерение
  независимости очередей при 20–30 секундах SMTP и не сквозной HTTPS gate.

## 24 Ноября 2026: Рассылка Переносов И Изоляция SMTP (8.2–8.5)

- `RescheduleImportTest` в собственном PHP 8.5.12 Docker: 3 теста /
  65 проверок. На принятом Content snapshot проверены A→B→A, задержка
  на несколько поколений, периоды регистрации до и после переноса,
  восстановление, rollback намерений и cursor, отдельный CLI worker
  продолжения через RabbitMQ при удерживаемом event lock из другого
  соединения. Получено 105 уникальных намерений RU/EN; смена языка не
  переписала первое письмо. Срок существующего hold и принятое решение
  отмены не изменились. Периоды и финансовые строки здесь подготовлены SQL;
  это не закрывает совместную приёмку CMS и Booking.
- Функциональный `BookingOrderTest`, фильтр `20 to 30 second`: доставка
  через Toxiproxy и Mailpit уложилась в заданный интервал 20–30 секунд.
  Пока уведомление оставалось `pending`, через HTTP принята и повторена
  одна отмена, RabbitMQ expiry освободил другое место, платёжный worker
  получил provider ID от собственного шлюза. Отдельные сценарии
  `NotificationTest` и `CreateBookingTest` проверяют неоднозначное
  подтверждение с возможным физическим дублем и коммит отмены при отказе
  SMTP/брокера/шлюза. Диагностика не выводит адреса и содержимое.
- Команды и read-only диагностика есть в
  [runbook](../../../apps/api/docs/background-runbook.md), проверены через
  CLI на принятых намерениях. Последний полный прогон до добавления
  SMTP-теста: PHPStan max и CS Fixer прошли, Pest 281/2372 с пятью
  сценариями, пропущенными без `API_TEST_PAYMENT_GATEWAY=1`.

## 24 Ноября 2026: Личные Кабинеты (9.2)

- RED: запрос `/api/me/orders` возвращал 404 владельцу. GREEN:
  отдельные проекции заказов и записей переоценивают текущий аккаунт.
  Функциональный тест подтверждает адрес коллеги после оформления,
  проверяет сессионный доступ, запрещает чужие детали и оплату по
  прямому UUID, подмену cursor и доступ к соседнему месту. Освобождение
  своего места не закрывает другое; ожидающий возврат виден отдельно.
- Source OpenAPI различает чтение истёкшего или отменённого заказа и
  исходный ответ команды. Redocly, Kubb, freshness 189 файлов, typecheck
  и 92 Vitest клиента прошли. Свежий `composer check` в собственном
  PHP 8.5.12 Docker с включённым тестовым шлюзом: PHPStan max,
  CS Fixer и 288 Pest / 2591 проверка, без пропусков.
- Это личная выдача, не проверка назначения организатора через CMS
  и не сквозная Web приёмка.

## 24 Ноября 2026: Карточка И Остаток (5.4, Часть 5.3)

- RED: маршруты карточки и остатка отсутствовали. GREEN: один локальный
  PostgreSQL snapshot для Content и Booking. HTTP проверяет уменьшение
  остатка после принятого заказа, минимальный ответ снятого мероприятия
  без title/media для гостя, полный ответ владельцу без участия, 404 для
  неизвестного UUID и снятие доступа в момент expiry и после отмены.
- Общий Symfony HttpCache получает сначала персональный ответ, затем
  запрос того же URL без сессии. Второй запрос получает только stub;
  оба ответа не попадают в Store. Context7 сверён с закреплённым
  Symfony HttpKernel 8.1.11. Это не продуктовый Web/CDN gate.
- Unit проверяет границы бесплатной и платной записи с микросекундами,
  ещё не открытую запись и нулевой остаток при превышении capacity.
  Booking и доступность используют одну проверку времени. `5.3` остаётся
  открытой до фильтра `onlyAvailable` до пагинации Content.
- `composer check` в собственном PHP 8.5.12 Docker на этой точке:
  PHPStan max, CS Fixer и 298 Pest / 2688 проверок без пропусков.

## 24 Ноября 2026: Общий Лимит Запросов (10.1)

- `BookingOrderTest`, фильтр `shares booking admission`: RED, второй
  процесс принимал лишний заказ. GREEN, два независимых процесса API
  учитывают один PostgreSQL bucket, подложный `X-Forwarded-For` не меняет
  ключ. Второй запрос того же аккаунта отвечает `429` с `Retry-After`,
  другой аккаунт из той же сети оформляет заказ, а точный replay
  возвращает предыдущий результат без расхода allowance.
- `API_RATE_LIMIT_PROFILES` настраивает персональные и сетевые бюджеты.
  Регрессии Identity проверяют нейтральные ответы resend/recovery и
  канонизацию адреса. Офисный сценарий проверяет изоляцию бюджетов, не
  заменяет нагрузку на 5000 посетителей и реальную цепочку прокси.
- Source OpenAPI описывает `429` для `POST /api/orders`; Redocly, Kubb и
  freshness 189 файлов прошли. Typecheck и 93 Vitest теста клиента,
  `test-product-config.sh` и свежий `composer check` в собственном
  PHP 8.5.12 Docker: PHPStan max, CS Fixer и 299 Pest / 2703 проверки,
  без пропусков.

## 24 Ноября 2026: Диагностика И Срок Хранения (10.3)

- RED: команды диагностики и cleanup отсутствовали, редактирование
  логов теряло безопасные идентификаторы заказа и фоновой операции.
  GREEN: CLI читает агрегаты PostgreSQL, фиксирует retry/failure,
  последнюю успешную публикацию и обработку, expiry lag и незавершённые
  операции. Непредусмотренный код сворачивается в `other`.
- Production kernel записал JSONL с корреляцией и правами `0600`, без
  чувствительных заголовков и query. HTTP заказа пишет request/order ID,
  но не proof или адрес участника. Операторская команда в production
  kernel удалила просроченный журнал и оставила текущий, audit, receipt,
  payment provider ID и запись возврата.
- `test-product-config.sh`, PHPStan max, CS Fixer и 302 Pest / 2754
  проверки без пропусков на собственном PHP 8.5.12 Docker. Команды,
  границы retention и различие технических журналов и ledger описаны
  в [runbook](../../../apps/api/docs/background-runbook.md).

## 24 Ноября 2026: Worker Runtime, Flags И Release Runbook

- `test-product-config.sh`, `test-product-preflight.sh` (четыре сценария)
  и production HTTP smoke прошли. На отдельном loopback запустились
  FPM/nginx, технический worker, relay, scheduler и четыре очереди.
  `app:operations:status` и cleanup успешно отработали в production image.
  После обычного `down` четыре тома сохранены; CMS не запускалась.
- RED: relay завершался с неизвестным `--loop` до публикации. GREEN:
  отдельный CLI публикует два раздельно принятых batches через реальный
  RabbitMQ и завершается по SIGTERM. Notification drain также прошёл.
  Проверка совместимости старого и нового production envelope/schema
  остаётся открытой (`10.5`); production smoke не является blue/green.
- `bash apps/api/bin/test-unleash.sh`: закреплённый реальный Unleash 8.3.1
  с отдельной PostgreSQL и credentials; PHP SDK 2.11.084. Проверены
  selected/employee/all/off/unknown и отдельные PHP процессы после
  остановки сервиса и истечения свежего кеша. Без сохранённой конфигурации
  включения нет. HTTP authorization и completion не подключены к флагам;
  отдельный совместный прогон описан ниже.
- [Release runbook](../../../apps/api/docs/release-runbook.md) описывает
  env names, привязку credentials, ротацию, backup и expand-first rollback.
  На собственной тестовой БД `pg_dump --format=custom` и `pg_restore --list`
  подтвердили наличие Booking, Payment и Refund в оглавлении. Private env
  не выводилось, восстановления не было. Проверки выпуска под трафиком,
  CMS/Web и сроки реального персонального хранения остаются отдельными.
- `composer check` на PHP 8.5.12 с тестовым шлюзом: PHPStan max, CS Fixer,
  304 Pest / 2761 проверка без пропусков. Redocly и freshness 189 файлов
  прошли без правок wire-контрактов на этом этапе.

## 24 Ноября 2026: Граница Web/API HTTPS (11.3)

- `ACCEPTANCE_HTTPS_PORT=18443 bash apps/api/bin/test-product-https.sh`
  завершился с кодом 0. Собственный проект собрал production Web и поднял
  два реальных PHP-FPM API за nginx HTTPS. Chromium из закреплённого
  образа Playwright v1.65.1 работает в собственной edge-сети; хостовые изменения
  Docker bridge больше не прерывают запросы браузера. Доверие хоста не менялось.
- Две независимые браузерные сессии и гость прошли форму и SSR. Проверены
  Secure/HttpOnly/SameSite, верный Origin, отказ CMS origin, отсутствие
  чужой cookie в SSR upstream, отсутствие SID, CSRF и пароля в HTML.
  SSR forwarding и CSRF пережили остановку одного API, обычный down/up
  и перезапуск зависимостей. Проекты остановлены, тома сохранены.
- В браузере успешный login сменил SID и CSRF. Старый токен дал `403`;
  Chromium CDP подтвердил фактический OPTIONS, точный origin, credentials
  и допуск `Idempotency-Key`. Два POST с тем же ключом вернули одинаковую
  исходную `201` acceptance. Клиентский transport не получил авто-повтор.
- Использованы подтверждённый тестовый аккаунт и принятый fixture snapshot.
  Проверка не закрывает создание аккаунта в Web UI, IAM↔CMS, реальный
  booking↔CMS apply или CMS→Web ≤30 с.

## 24 Ноября 2026: Административная Проекция (Часть 9.4–9.5)

- RED: `BookingOrderTest` получил `404` вместо ожидаемого `401` до
  реализации маршрута. GREEN: проверены две страницы, две действующие
  брони при вместимости один, фильтр без строк с тем же количеством мест,
  подмена фильтра и события, отзыв роли в уже открытой сессии, отсутствие
  выдачи без текущего admin. Публичный формат уже был в source OpenAPI.
- Организатор без live CMS verification получает `503` без обращения
  к snapshot ACL; матрица фактического доступа в API README.
- RED: запрос retry получил `404` вместо отказа для participant.
  GREEN: проверены администратор, отзыв роли, Origin/CSRF, запрет
  произвольного статуса, стабильный `202` replay, конфликт активной
  обработки и один audit. Receipt, новый delivery и audit коммитятся
  вместе, не меняя исходный payment intent и статус мест.
- Реальный тестовый шлюз выполнил возврат и потерял ответ. После
  моделирования исчерпанной доставки retry использовал новую доставку,
  но тот же resolver, provider key, тело и сумму; SQL и provider ledger
  зафиксировали один возврат для исходной операции. Целевой Pest:
  3 теста / 89 проверок. Live organizer и индивидуальное чтение стадии
  и истории операций всё ещё открыты.

## 24 Ноября 2026: Сверка D18 И Локальные Gates (11.5)

[Трассировка сценариев](scenario-evidence.md) сопоставляет восемь spec с
проверками и отдельно перечисляет непрошедшие gates. Успех локальной
проверки не означает приёмку всех перечисленных сценариев.

- `composer check`: PHP 8.5.12, PHPStan max без ошибок, CS Fixer без
  изменений на 236 файлах, 306 Pest / 2831 проверка, без пропусков.
- `bun run lint:contracts`: четыре контракта прошли Redocly с существующими
  исключениями. `bun run generate:check`: 189 generated файлов актуальны.
- `bun run --cwd packages/api-client test:unit`: 93 теста. Typecheck
  клиента и `apps/api/tests/Product/tsconfig.json` прошли.

Воспроизведение PHP gate на подготовленной собственной тестовой Compose
модели (см. раздел «Окружение» выше). `GATEWAY_SHOP_ID` и `GATEWAY_SECRET`
предварительно передаются в окружение из настроек только выделенного
тестового шлюза, не из настоящего магазина.

```sh
docker compose -p "$OWN_API_TEST_PROJECT" -f "$OWN_API_TEST_COMPOSE" \
  run --rm --no-deps -T -e API_TEST_INFRASTRUCTURE=1 -e API_TEST_PAYMENT_GATEWAY=1 \
  -e GATEWAY_API_URL -e GATEWAY_PUBLIC_URL -e GATEWAY_SHOP_ID -e GATEWAY_SECRET \
  api sh -ec 'APP_ENV=dev php bin/console cache:warmup --env=dev && composer check'
bun run lint:contracts
bun run generate:check
bun run --cwd packages/api-client typecheck
bun run --cwd packages/api-client test:unit
```

Не приняты настоящий IAM↔CMS, Booking↔snapshot apply, CMS→Web ≤30 с,
пользовательские Web UI/SEO, совместимость выпусков и нагрузочный
blue/green/rollback. CSV исключён из change.

## Unleash: Доступ И Завершение Заданий

`bash apps/api/bin/test-unleash.sh` прошёл в проекте
`eventhub-unleash-ntre8nj5`. Unleash 8.3.1 и PHP SDK 2.11.084 проверены на
когортах selected/employee/all/off, неизвестном флаге и warm/cold outage.
В обоих проходах флаг был включён при приёме заказа. Даже при включённом
флаге HTTP вернул `404` для чужого заказа и `403` для списка участников и
административного повтора. Первый проход выключил флаг через Admin API;
второй остановил Unleash и проверил cold false после истечения свежего
кеша. Реальные relay/worker обработали оба исходных задания через RabbitMQ.
SQL подтвердил сохранность operation ID, intent ID, provider key, суммы и
удержанного места; ledger шлюза подтвердил по одному ожидающему платежу
на заказ. Production-маршруты и workers не привязаны к тестовому флагу.

Собственный `composer check`: PHP 8.5.12, PHPStan max, CS Fixer 237 файлов,
306 Pest / 2831 проверка, без пропусков. Bitrix и чужие runtime не запускались;
после `down` тестовые тома остались.

## Сквозной RU/EN Fault Journey

`bash apps/api/bin/test-business-journey.sh` прошёл дважды, последний
раз в проекте `eventhub-journey-sjgevcnw`, стадии `admit` и `settle`.

- Два владельца зарегистрированы по HTTP, взяли одноразовые proof из
  Mailpit, установили свой пароль и вошли. При сетевом отказе обновления
  CMS оба заказа приняты по последнему снимку; `Idempotency-Key` повторил
  исходный ответ без дополнительной брони. После публикации двух
  `payment.create` перезапустили RabbitMQ; штатный consumer получил оба.
- Шлюз сохранил оба платежа до таймаута ответа. Пока SQL хранил
  `started` без provider ID и `retry_wait`, оба места оставались
  удержанными. После восстановления ответов исходные provider keys
  вернули те же provider IDs. Подлинные webhook о двух оплатах
  доставлены в обратном порядке; оба места подтверждены ровно один раз.
- При SMTP-диалоге длительностью от 20 до 31 секунды API принял две
  отмены и их повторы. Места освободились до обращения за возвратом.
  Worker обработал оба таймаута возврата с commit, пока почтовый worker
  ещё выполнялся. Reconciliation приняла `refund.succeeded` и запоздалый
  повтор `payment.succeeded`, не восстановив места.
- Итого в ledger шлюза: два платежа, два возврата по 199,00 RUB и
  совпадающие provider IDs. В PostgreSQL: две отмены, четыре receipt,
  четыре уникальных записи inbox и ни одного открытого registration
  period. В Mailpit: по четыре письма на адрес, с локализованными
  темами подтверждения адреса, оплаты, отмены и возврата.

Ни CMS, ни Web не запускались: исходный снимок тестовый; транспортный
отказ обновления воспроизведён реальным сетевым запросом API. Это
локальная приёмка API, не доказательство готовности связей с private CMS.

После добавления сценария собственный `composer check` на PHP 8.5.12:
PHPStan max без ошибок, CS Fixer 239 файлов без правок, 306 Pest /
2830 проверок без пропусков. Redocly, freshness 189 файлов, typecheck
и 93 Vitest клиента также прошли.

## Матрица Доступа И Граница CSV

Матрицу в [API README](../../../apps/api/README.md#доступ-к-кабинетам-и-спискам)
сверили с `BookingOrderTest`: владелец видит свой заказ, участник с
подтверждённым адресом только свою запись, действующий администратор имеет
ограниченный список и безопасный повтор; после отзыва admin HTTP закрывает
доступ в той же сессии. Для организатора проверяется текущий fail-closed
`503`, без утверждения о готовности живого назначения (`9.3`).
Поиск CSV в API source, миграциях, конфигурации, source OpenAPI и generated
client нашёл только Symfony env processor `csv` для trusted proxies.
CSV маршрутов, таблиц и workers нет. Индивидуальная история операций
остаётся открытой в `9.4`.

## Symfony Receiver Для CMS

Symfony-часть CMS `4.4` подключена к существующему `OrganizerDirectory`
без изменений OpenAPI и CMS adapter. Первые четыре HTTP-теста падали на
отсутствующем маршруте; полный `composer check` в собственном PHP 8.5.12
Docker после реализации дал PHPStan max без ошибок, CS Fixer 241 файл без
правок и 311 Pest / 3103 проверки без пропусков. Redocly, Kubb freshness
(189 файлов), typecheck и 93 Vitest прошли. Проверка Compose-конфигураций
и strict-проверки обоих changes также прошли.

В выделенном API project запросы прошли через настоящий HTTPS edge,
nginx/FPM и PostgreSQL. Проверены SAN и сертификат, Bearer challenge,
минимальный JSON без сессии или `Content-Encoding`, `Cache-Control: no-store`,
поиск, непрозрачный ID, немедленный эффект отзыва роли и разница между
`404` при отсутствии роли и `503` при блокировке базы. Отдельная проба
приостановила только собственный FPM: после настройки nginx клиент получил
безопасный Problem Details `503` менее чем за две секунды; затем FPM
возобновлён, обычная HTTPS-проба снова прошла.

Для локальных проверок использовался `probe-directory.sh`
в `/tmp/eventhub-business-api-qANS3DKE` (без аргументов или `fpm-timeout`);
для повторения после очистки требуется новое приватное provisioning.
Тестовый организатор: `c9a80000-0000-4000-8000-000000000002`.
Origin в выделенной клиентской сети: `https://iam.business-api.test:8443`.
Владельцу CMS достаточно клиентской сети и публичного тестового сертификата;
приватная сеть PostgreSQL/FPM и private env не передаются. Ключ согласуется
отдельно через приватное provisioning. CMS `4.4`, `7.1` и API `11.1`
на этапе этой проверки оставались открыты: локальная проба не проверяла
живой CMS-клиент или обратное назначение.

## Реальная Проверка CMS → IAM

24 ноября 2026 года владелец Content проверил штатные операции Битрикса
через отдельный одноцелевой TLS relay без публикации портов на хосте.
Обе стороны проверили SAN и совпадение SHA-256 DER сертификата живого
listener с локальным публичным сертификатом. TLS-проверки не отключались;
временный Bearer передан отдельно от отчёта и переписки.

- Без Bearer endpoint возвращал `401`. Поиск и проверка с Bearer нашли
  активного организатора. CMS сохранила привязку и назначение, а организатор
  штатно изменил вместимость демонстрационного события с 50 до 51.
- После штатного отзыва роли через IAM поиск исключил организатора, а
  проверка вернула `404 ORGANIZER_NOT_AVAILABLE`. При сохранённых привязке
  и назначении CMS отклонила проверку и запрос на изменение вместимости до
  52 с одновременным скрытием. Вместимость осталась 51, событие активно.
  После восстановления роли API вернул `200`, а CMS снова разрешила действие.
- Первое 30-секундное окно блокировки тестовой IAM-таблицы дало реальный
  `503`, но проба остановилась до проверки CMS. Во втором окне уже
  авторизованная CMS-сессия получила `503` и подтвердила отказ в проверке и
  в том же комбинированном запросе. Вместимость 51, активность события и
  назначение сохранились. Блокировка снялась штатно, роль не менялась;
  в 14:23:03 UTC локальная HTTPS-проба подтвердила восстановление `200`.
- CMS отдельно подтвердила восстановление штатного доступа, вернула
  исходные идентификатор, вместимость 50 и назначения события, удалила
  временную учётную запись, привязку, relay и локальное доверие к
  сертификату. `content-ready` прошёл. Владелец CMS закрыл свой `4.4`
  в локальном коммите `f46a0e62ca4b3acfa48639b7b3cdc2d57e069118`.
- На стороне Business API временный Bearer удалён из конфигурации FPM.
  Запрос со старым ключом через ещё работающий HTTPS edge вернул
  `401 SERVICE_AUTH_REQUIRED`, а штатный API ответил `200` на `/health/ready`.
  После этого удалены временные edge, клиентская сеть и приватные файлы
  передачи ключа. Тома не удалялись.

Это проверка направления CMS → IAM для CMS `4.4`. Обратное направление
разобрано ниже. Конкуренция заказов с реальным применением снимка
(API `11.1`, CMS `7.1`) и цепочка CMS → Symfony → Web (CMS `7.2`)
этим прогоном не проверялись.

## Локальная Проверка API → CMS (9.3)

HTTP-регрессия сначала выявила отсутствие проверки актуального назначения.
После подключения `CurrentOrganizerAssignments` API обращается к CMS при
каждом запросе списка участников от организатора, даже если назначение
сохранилось в снимке. Проверены отзыв назначения и роли в той же сессии, точное
сравнение непрозрачного ID, несовпадение UUID события, превышение лимита
ответа и ответы CMS `302`, `401` и `503`. Отсутствие назначения даёт `403`,
недоступный справочник даёт `503 CMS_ASSIGNMENT_UNAVAILABLE`. Только
действующий администратор получает список без обращения к CMS.

Локальный TLS-тест подтвердил, что тестовый CA действует только для
настроенного CMS origin: ни платёжный клиент, ни другой origin его не
принимают. Это проверка HTTP-клиента, не живого Битрикса.

`composer check` в собственном PHP 8.5.12 Docker на чистой выделенной БД:
PHPStan max без ошибок, CS Fixer 242 файла без правок, 313 Pest /
3165 проверок без пропусков. Redocly, Kubb freshness (189 файлов),
typecheck и 93 Vitest клиента прошли.

## Реальная Проверка API → CMS (9.3)

24 ноября 2026 года Symfony запрашивал назначения по HTTPS у настоящего
Битрикса через выделенные TCP relay и nginx/FPM. Обе стороны применили
раздельные временные ключи и проверяли CA/SNI; наружные порты не открывались.
Для выдачи списка использовались отдельная API БД, синтетический снимок
с UUID `eh-demo-paid`, импортированный через штатный Content pipeline,
и одна бесплатная регистрация, созданная по HTTP. Назначение проверялось
только живой CMS; синтетический снимок не доказывает совместную синхронизацию.

- Изначально CMS вернула пустой список, организатор получил `403`, admin
  `200`. После назначения через штатную форму Битрикса CMS вернула ровно тот
  же непрозрачный ID, что использует IAM; та же Symfony-сессия получила
  `200` и увидела подтверждённую запись.
- Штатное снятие назначения дало пустой список и `403` в той же сессии.
  SQL подтвердил, что старый ID остался в снимке поколения 1 и
  подтверждённая регистрация не изменилась. После возврата назначения
  организатор снова получил `200`.
- Администратор отозвал роль через штатный HTTPS endpoint IAM. При
  сохранённом назначении CMS и базовой роли участника та же сессия
  организатора получила `403`; после возврата системной роли снова `200`.
- Пауза только собственного TCP relay дала организатору
  `503 CMS_ASSIGNMENT_UNAVAILABLE` за 2029 мс с учётом HTTP/TLS, admin
  получил `200` за 33 мс. После возобновления relay организатор получил `200`.
- Отдельно владелец CMS на 25 секунд взял штатную Content-блокировку без
  изменений данных. Настоящий CMS HTTPS вернул `503 CONTENT_NOT_READY`;
  Symfony вернул организатору `503 CMS_ASSIGNMENT_UNAVAILABLE` за 129 мс,
  а admin получил `200` за 29 мс. После освобождения блокировки CMS снова
  вернула точное назначение, и тот же организатор получил `200` за 190 мс.
  Финальный SQL подтвердил поколение 1, старое назначение и одну
  подтверждённую запись. Штатный API ответил `200` на `/health/ready`.
- CMS штатно вернула пустое назначение, сохранив UUID, публикацию и
  вместимость 50. API убрал временные ключи из выделенного FPM, подтвердил
  `401 SERVICE_AUTH_REQUIRED` для прежнего IAM Bearer на живом TLS edge
  и удалил собственные временные контейнеры, сети и приватные файлы.
  Выделенная БД и тома сохранены, readiness штатного API остался `200`.
- Владелец CMS восстановил исходную конфигурацию и подтвердил `ready` и
  `content-ready`. При выключенном служебном чтении старый CMS read key
  больше не даёт данных: живой TLS вернул `503 CONTENT_NOT_READY`, а
  запрос без Bearer вернул `401`. Владелец удалил временные relay, edge
  и общий bridge; существующие БД и тома сохранены.

## 24 Ноября 2026: Список Каталога И Остатки (5.2, 5.3, 5.5)

- `CatalogListTest` проверяет RU/EN, отказ принимать снимок без
  обязательного перевода, поиск в локализованном тексте, город, тему и
  календарную дату в двух поясах площадок. Фильтры применяются до `LIMIT`;
  онлайн-вызовов CMS при выдаче нет. Для страниц из 1 и 100 мероприятий
  выполнено по два `SELECT`. `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)`
  проверил `Limit` в выборке Content и агрегирование занятости Booking.
- `BookingOrderTest` проверяет `onlyAvailable` перед пагинацией, новый
  остаток при повторном запросе через 5 секунд и нулевой остаток при
  снижении вместимости ниже двух действующих броней. Тесты окна
  регистрации проверяют момент открытия и точные paid/free сроки закрытия.
- `CatalogListTest` проверяет область и подпись cursor, отказ `409` без
  частичной страницы после смены поколения и продолжение после нового
  первого запроса. Новые название, площадка, город и тема возвращаются
  вместе. После перезапуска Symfony с сохранённой read-моделью и
  недоступной CMS `BookingOrderTest` проверяет список, `404` неизвестного
  UUID и новый заказ на прежнем поколении при двухдневном возрасте данных.
- `composer check` в собственном PHP 8.5.12 Docker на выделенной БД:
  PHPStan max без ошибок, CS Fixer 245 файлов без правок, 319 Pest /
  3287 проверок. Миграция `Version20261124190000` прошла up/down/up
  отдельно от остальных миграций; `doctrine:migrations:up-to-date` успешен.
  Redocly, Kubb freshness (189 файлов) и typecheck клиента прошли.
  OpenAPI и generated не менялись.

Эти проверки не закрывают цепочку CMS → API → Web и не заменяют
совместную проверку гонок Booking с реальными снимками CMS.

## 24 Ноября 2026: Локальная Подготовка К 11.1

`CreateBookingTest` отдельно меняет цену, публикацию и вместимость, по
два порядка блокировки на каждое изменение. `BookingSnapshotRace`
поднимает процессы заранее и проверяет точную цепочку ожидания через
`pg_blocking_pids` перед снятием барьера. Таймаут блокировки не считается
доказательством сериализации. SQL проверяет принятые receipts, старую
цену и generation заказа, открытые registration periods и число занятых
мест. Исходный заказ воспроизводится под прежним ключом, новые заказы
проверяют условия нового поколения.

Свежий `composer check` в том же PHP 8.5.12 Docker: PHPStan max без
ошибок, CS Fixer 246 файлов без правок, 325 Pest / 3356 проверок. Все
шесть сценариев гонки прошли. Vitest API-клиента: 93 теста.

Повторить на собственной предварительно мигрированной тестовой БД,
в PHP 8.5 Docker API:

```sh
vendor/bin/pest tests/Integration/CreateBookingTest.php \
  --filter 'serializes actual Booking'
```

Общий lock и записи Booking здесь настоящие, снимки синтетические. Для
приёмки нужен согласованный сеанс с владельцем CMS: отдельный HTTPS route,
новый служебный read key и локальный CA только для этого origin; CMS
публикует изменения по одному, API читает настоящие полные снимки. Не
увеличивать `lock_timeout` или бюджет sync ради прохождения проверки.

## 24 Ноября 2026: Реальный Прогон Booking ↔ CMS (11.1)

В совместном окне владелец Битрикса менял одно поле штатным CMS API и
проверял его обратным чтением. Symfony получал полный снимок реальными
POST manifest и GET page через временный TLS relay без опубликованных
портов, с отдельным read key и CA только для CMS origin. Работала только
выделенная PostgreSQL БД `eventhub_business_api_gate111`.

| Изменение         | Первым взял блокировку | Поколение | Занято до → после | Результат нового заказа после снимка |
| ----------------- | ---------------------- | --------- | ----------------- | ------------------------------------ |
| Цена 1500 →1750 ₽ | Snapshot apply         | 1 →2      | 2 →2              | `PRICE_CHANGED`                      |
| Цена 1500 →1750 ₽ | Booking                | 3 →4      | 4 →5              | `PRICE_CHANGED`                      |
| Снятие публикации | Snapshot apply         | 5 →6      | 7 →7              | `BOOKING_CLOSED`                     |
| Снятие публикации | Booking                | 7 →8      | 9 →10             | `BOOKING_CLOSED`                     |
| Вместимость 50 →1 | Snapshot apply         | 9 →10     | 12 →12            | `INSUFFICIENT_CAPACITY`              |
| Вместимость 50 →1 | Booking                | 11 →12    | 14 →15            | `INSUFFICIENT_CAPACITY`              |

- `BookingSnapshotRace` подтверждал точные связи waiter → blocker через
  `pg_blocking_pids` до снятия барьера. `SnapshotConsumer` завершал TLS
  загрузку до начала состязания блокировок; `SnapshotStore` применял
  проверенный снимок под штатной lease без изменения пятисекундного
  бюджета и лимита ожидания lock в одну секунду. `CreateBooking`
  использовал штатный `withLocked` на том же DBAL connection.
- Если первым был apply, гоночная команда получала тот же отказ, что
  новый заказ, без принятого receipt. Если первым был Booking, гоночный
  заказ занимал ровно одно место на поколении 3, 7 или 11. Сравнение
  SQL и повтор под исходным ключом подтвердили неизменные цену, сумму,
  состояние, срок удержания и периоды исходных заказов. При вместимости
  1 остаток был 0, существующие записи не отменялись.
- Между сценариями CMS восстанавливала исходные условия; API принимал
  восстановленный снимок до следующей правки. Итоговое поколение 13:
  `published`, 150000 коп., вместимость 50, даты и второе мероприятие
  неизменны. SQL подтвердил 9 принятых заказов и receipts, 15 занятых
  мест и открытых периодов с поколениями заказов, 0 неверных сумм.
- Все 9 платёжных намерений остались `planned` без provider ID. Нет
  начатых платежей, опубликованных outbox, уведомлений, gateway callbacks
  и маркеров переноса. Workers не запускались. API остановил и удалил
  только свой relay; тестовая БД сохранена для сверки.

Код прогона: `tests/Support/live-booking-snapshot.php` (`baseline` или
`race <price|publication|capacity> <apply-first|booking-first>`).
Базовый API HEAD `c54461e4fa01d4d868e37b13999c1d89cc5228cf`, blob
runner `b6d42adf445f61410329328883ccfbb9f18255d2`. Часть current revoke
проверена настоящим IAM/CMS HTTPS в `9.3` выше. Цепочка CMS → Web
в это окно не проверялась.

Владелец CMS подтвердил `CLEANUP_OK` (`msg_41c296d707f0`): исходная
конфигурация Compose восстановлена, `ready` и `content-ready` прошли,
оба мероприятия, даты, назначения и ACL сверены. Контейнеры CMS DB и
web, а также тома остались прежними. Без активных read keys прежний
временный Bearer получает `503 CONTENT_NOT_READY`, запрос без Bearer
получает `401`. CMS edge, общий bridge и временные ключи, CA и
конфигурация удалены владельцем CMS.

После добавления live runner полный `composer check` в выделенном
PHP 8.5.12 Docker, на отдельной от прогона тестовой БД, завершился
с кодом 0: PHPStan max без ошибок, CS Fixer без правок в 248 файлах,
Pest 325 тестов / 3354 проверки.

## 24 Ноября 2026: История Финансовой Операции (9.4)

`GET /api/admin/operations/{operationId}` использует актуальную серверную
роль без зависимости от CMS. Возвращает стадию подготовки платежа или
возврата, безопасный код и до 20 записей исходной доставки и принятых
операторских повторов. Это последние сохранённые состояния доставок, не
история каждого технического перехода. API не выбирает payload провайдера,
ключи, суммы или персональные данные. Неизвестный код приводится к `other`.
Добавочный индекс ограничивает чтение; GET не меняет бизнес-состояние.

- RED: до появления маршрута HTTP-тест получил `404` вместо `401`.
  После реализации проверены `401`, `403` до назначения и сразу после
  отзыва роли в прежней сессии, `400`/`404`, `no-store`/`noindex`, отсутствие
  утечки внутреннего значения, история реально принятого повтора,
  усечение истории и диагностика возврата. Повтор не меняет состояние и
  ключ исходной операции. Четыре целевых Pest-теста: 207 проверок.
- Полный PHP 8.5.12 `composer check`: PHPStan max, CS Fixer и 326 тестов
  Pest / 3402 проверки. Дополнительная проверка возврата прошла в целевом
  прогоне. Redocly для четырёх API, генерация и freshness (196 файлов),
  TypeScript и 94 теста клиента прошли; Vitest с дочерним Bun запускался
  вне sandbox после `EPERM` из sandbox.

## 24 Ноября 2026: Нагрузка И Откат (10.5, 11.4)

`test-product-config.sh`, четыре сценария `test-product-preflight.sh` и
производственный HTTP smoke прошли на отдельных проектах. Smoke поднял API,
relay, scheduler, expiry, reschedule, payment и notification workers; его
тома сохранены.

`apps/api/bin/test-release-probe.sh` запускает отдельный production HTTPS
стенд на профиль. Docker host: 12 CPU, 29 299 843 072 байта памяти. В каждом
профиле один адрес генератора, 5000 посетителей, из них 1000 оформляют заказ;
100 сессий получены штатным логином до нагрузки, остальные создаются в ходе
проверки. CMS недоступна; загрузка тестового снимка на 800 мест не является
новым доказательством CMS-интеграции.

| Профиль                  | Принято | Нет мест | Неожиданные ошибки / HTTP 5xx | Каталог p50 / p95 / p99 | Заказ p50 / p95 / p99 |
| ------------------------ | ------: | -------: | ----------------------------: | ----------------------: | --------------------: |
| Healthy (список)         |     800 |      200 |                         0 / 0 |           18 / 66 / 135 |        57 / 158 / 228 |
| Fault (список)           |     800 |      200 |                         0 / 0 |      1262 / 2680 / 2994 |    1252 / 2714 / 3057 |
| Повтор fault (список)    |     800 |      200 |                         0 / 0 |          20 / 158 / 425 |        65 / 234 / 533 |
| Первый release (детали)  |     800 |      200 |                         0 / 0 |           18 / 62 / 143 |        57 / 118 / 208 |
| Blue/green/blue (детали) |     800 |      200 |                         0 / 0 |      1819 / 3079 / 3560 |    1853 / 3155 / 3679 |
| Повтор release (детали)  |     800 |      200 |                         0 / 0 |          18 / 136 / 785 |        56 / 246 / 761 |

Задержки в миллисекундах. Healthy: 10 841 HTTP-запрос, включая 900 логинов
и 900 CSRF-контекстов. Последний посетитель стартовал на 179,964 с. SQL
проверил один booking-network bucket, точный набор 800 принятых заказов,
800 receipts и 800 уникальных записей. После трёх тестовых захватов оплаты,
отмен и возвратов осталось 797 активных мест с открытыми периодами.
Ledger сверил 800 payment IDs и три refund IDs, суммы, состояния и отсутствие
второго финансового эффекта. Артефакты: `/tmp/eventhub-release-3kcy9h2d/state`.

В первом release-прогоне на `c54461e` и текущем образе под трафиком применены
две добавочные миграции. Readiness green проверен перед switch, выполнен
возврат ingress на blue без отката БД, обе пары payment/relay остановились
с кодом 0, но этот прогон не проверял фактический сигнал. Приняты 480 заказов
на blue и 320 на green, 200 отказов по местам, неожиданных ошибок нет; SQL и
provider ledger совпали.
Десять оригинальных ключей с обеих версий повторены после rollback.
Логины и CSRF приёмка первого прогона не включала в счётчик запросов.
Артефакты: `/tmp/eventhub-release-AzN4Xs2k/state`. Уточнённый прогон
дополнительно фиксирует очередь опубликованных сообщений перед каждой
сменой consumers и число новых принятых заказов после rollback.

Первый fault-прогон (`/tmp/eventhub-release-Tx5LbWIa`) прервался на
остановке работающего payment worker, код 1, без итоговых процентилей.
Проверка своего образа показала базовый `STOPSIGNAL SIGQUIT`, а CLI-loop
ожидает SIGTERM. RED: проверка фактической Compose-модели отклонила отсутствие
`SIGTERM`. В production Compose и в стенде задан явный `stop_signal` для
CLI, API FPM сохраняет свой исходный сигнал. Проверка Compose стала зелёной.

Повторный fault-прогон (`/tmp/eventhub-release-ofsNf4NK/state`) подтвердил
SIGTERM с кодом 0 во время обработки: на исходной delivery остался
`external_outcome_unknown`, после восстановления шлюза ledger и SQL сошлись.
Получено 800 приёмов, 200 отказов из-за мест, 0 неожиданных ответов, один
booking-network bucket, те же количественные и финансовые постусловия, что
в healthy. Однако p95 каталога 2680 мс и заказа 2714 мс выше локальных целей.
Сразу после замера общая машина показывала load average 26,84 на 12 CPU
и активный swap. Эта корреляция не доказывает причину; прогон не считается
прошедшим по задержкам.

Следующий fault-прогон (`/tmp/eventhub-release-AZbhSzaW/state`) прошёл с
кодом 0 на том же Docker host. Повторно подтверждены потерянный ответ после
сохранённого платежа, SIGTERM во время обработки с кодом 0 и восстановление
исходного намерения после включения шлюза. 5000 посетителей стартовали
за 179,965 с; 80 из 800 заказов приняты в прежних сессиях, 200 отказов
из-за мест, 0 неожиданных ошибок и HTTP 5xx на 10 840 запросов. SQL сверил
точный набор принятых ID, 800 receipts и 797 активных мест с открытыми
периодами. Ledger сверил 800 платёжных и три возвратных операции.
Обе цели p95 достигнуты без изменения порогов. Причина задержек в
предыдущем прогоне не установлена.

Контрольный release-прогон (`/tmp/eventhub-release-Fus7dYPh/state`) показал
381 приём на blue и 419 на green, включая 109 новых приёмов после возврата
на blue. Из 800 приёмов 82 прошли в сессиях, созданных до переключения.
В обоих направлениях на момент смены workers оставалось по семь уже
опубликованных и ещё не взятых конвертов `v1`. Все четыре CLI-процесса
завершились после `SIGTERM` с кодом 0. SQL на расширенной схеме и ledger
сошлись после возврата к прежнему приложению: 800 receipts, 800 payment IDs,
три refund IDs, 797 активных мест и открытых периодов, без неопубликованных
payment intents и несовместимых конвертов. Десять ключей воспроизведены.
Blue и green использовали общий поддерживаемый формат `v1`, не новый
формат `v2`; совместимость установлена для реально развёрнутых версий
приложения и добавленной схемы БД. Конфиг, preflight и production smoke
повторены после исправления сигнала. Откат схемы и удаление томов не
выполнялись.

Итоговый локальный `composer check` после пересборки dev cache в PHP 8.5.12:
PHPStan max без ошибок, CS Fixer без правок в 252 файлах, 326 тестов Pest /
3411 проверок. Повторный lint четырёх OpenAPI и freshness 196 generated
файлов прошли; проверка типов Web выполнена без записи в его исходники.

Контрольный release-прогон не прошёл локальные цели задержки. На общей
машине во время этого прогона load average превышал 47 на 12 CPU. Нагрузочный
gate разбит на независимые утверждения о SQL/ledger и о задержках, но
пороговые значения не изменены.

Повторный release-прогон (`/tmp/eventhub-release-NCn7dUyG/state`) завершился
с кодом 0 на том же Docker host. Во время прогона load average за минуту
в двух точках наблюдения был 7,16 и 10,50; короткая выборка `vmstat` всё ещё
показывала чтение из swap. Сравнение не изолирует причину задержек.
Применены две миграции до `Version20261124191000` под трафиком blue.
После preview readiness выполнен blue → green → blue через тот же HTTPS
origin; перед сменой оставалось соответственно семь и один опубликованный
конверт `v1`. Все четыре worker/relay остановки по SIGTERM дали код 0.

5000 посетителей стартовали за 179,962 с. Принято 456 заказов на blue и
344 на green, включая 235 новых заказов после rollback и 80 заказов в
прежних сессиях. На 10 840 запросов получено 200 ожидаемых отказов по
местам, без неожиданных ошибок или HTTP 5xx. После rollback проверены
десять исходных команд, по пять с каждого релиза. SQL сверил точный набор
из 800 заказов и receipts, один NAT bucket, 797 оставшихся активных мест
и открытых периодов. Реестр шлюза и SQL совпали для 800 платежей и трёх
возвратов. Неопубликованных платёжных намерений, несовместимых конвертов
и двойного финансового эффекта нет. Обе цели p95 достигнуты; `11.4` закрыта
по healthy, повторному fault и повторному release. Это не проверка двух
форматов сообщений или новых маршрутов, отсутствующих в blue.

`10.5` закрыта по согласованному критерию D17 (handoff Orca
`msg_4d883d820d28`). Blue из `c54461e` и текущий green обрабатывали общий
`schemaVersion: 1` на расширенной схеме PostgreSQL. После переключений и
отката SQL и реестр провайдера подтвердили обработку оставшейся работы
без потерь и повторного финансового эффекта. Product config, preflight
и smoke прошли; все четыре остановки CLI по SIGTERM завершились штатно.
Формат сообщений в этом выпуске не менялся; `v2` не проверяли. При
реальной смене формата нужна проверка обоих форматов readers-first.
