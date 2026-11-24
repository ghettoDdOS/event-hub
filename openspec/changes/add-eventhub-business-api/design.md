# Design

## Context

Мотивация и scope: [proposal.md](proposal.md). Это проектирование, не отчёт о реализации.

Источники в порядке приоритета:

1. Прямое решение пользователя 23 ноября 2026 года: CSV вынести в отдельную спеку.
2. [Актуальные решения](../../../docs/decisions.md): заменяют прежние правила корпоративных аккаунтов, группы без лимита, отказа без CMS и безусловного возврата поздней оплаты.
3. [Базовое ТЗ](../archive/2026-11-19-establish-eventhub-foundation/requirements.md), [реестр Q1–Q64](../archive/2026-11-19-establish-eventhub-foundation/decision-register.md) и [исходное задание](../../../docs/sources/product-test/assignment.md) в незаменённой части.
4. Существующие `api-runtime`, `api-client`, source OpenAPI EventHub/CMS/шлюза и app-local manifests.
5. Параллельный [контентный change](../add-bitrix-content-module/design.md), его integration spec и handoff владельца.

### Наблюдаемое состояние

Есть PHP 8.5 / Symfony 8.1, Doctrine/PostgreSQL 17, FPM/nginx, PostgreSQL sessions, CSRF/Origin/CORS, HttpClient, технические Messenger/Mailer tests и Problem Details. В `security.yaml` пока только lazy firewall, полноценного IAM нет. Техническая очередь имеет `max_retries: 0`; она не обеспечивает бизнес-надежность. Текущий CORS ещё не разрешает заголовок идемпотентности, а глобальный CSRF subscriber пока не выделяет provider webhook.

Владелец `add-bitrix-content-module` параллельно пишет `Module/Content`: `EventConditionsProvider::known/withLocked`, `KnownConditions`, bounded snapshot consumer, sync lease/store и миграции read-модели. `withLocked` владеет независимой транзакцией на переданном DBAL connection и блокирует строку мероприятия перед callback. Callback не должен открывать внешнюю транзакцию, делать I/O, reconnect или commit. Эти интерфейсы ещё проходят gate; наличие файлов не означает завершения 6.*.

Намерения переноса сохраняются владельцем в `content_outbox` с ключом `(generation,event_id)`, прежним/новым началом и временем создания строки. `CURRENT_TIMESTAMP` не является точным временем commit; порядок относительно операций мест задаётся общим event lock и generation. В текущем виде это append-only журнал намерений без relay. Этот change не создаёт вторую read-модель, sync worker или источник условий.

### Основания технических решений

Context7 проверен для Symfony Security/Messenger и PostgreSQL; выдача Symfony ссылается на общую документацию ветки 7.4, поэтому конкретные механизмы дополнительно сверены с установленными source из lock: Security HTTP и AMQP/Messenger `v8.1.11`. Прочитаны `SessionAuthenticationStrategy`, `ContextListener`, `AmqpSender` и `Connection`: миграция сессии, refresh пользователя, persistent delivery и publisher confirms не считаются готовой продуктовой конфигурацией только из-за наличия пакета. PostgreSQL правила блокировок и partial unique index проверены для ветки 17. Зависимости в planning не обновлялись.

## Goals / Non-Goals

**Goals:**

- Один проверяемый путь пользователя от подтверждённого аккаунта до заказа, оплаты, допустимой отмены и восстановления после сбоя.
- Малые явные публичные интерфейсы модулей вместо доступа к чужим repositories.
- Одинаковая сериализация изменения условий и операций мест на том же PostgreSQL connection.
- Надёжное принятие фоновой работы без общей транзакции PostgreSQL/RabbitMQ/SMTP/провайдера.
- Разделение истории финансов, текущих мест, приватной выдачи и технического журнала.

**Non-Goals:**

- Проектирование ещё одного CMS-контракта, ручного каталога, микросервисов, event sourcing или универсального workflow engine.
- Реализация UI Next.js, общей мобильной авторизации или отдельной приёмки CSV.
- Подмена delivery guarantees словом exactly-once; SMTP допускает повторную физическую доставку.
- Объявление полного продукта готовым до Web/CMS integration, нагрузки и согласованного эксплуатационного handoff.

## Decisions

### D1. Один модульный API и одна очередь интеграции

Используем существующий модульный монолит. Не создаём отдельный сервис заказов, identity provider или вторую платёжную систему: они добавили бы распределённые транзакции к уже общему PostgreSQL, не решая требований.

| Модуль       | Владелец данных и публичный интерфейс                                                                 |
| ------------ | ----------------------------------------------------------------------------------------------------- |
| Identity     | Аккаунты, доказательства владения адресом, роли; текущий principal и ограниченный organizer directory |
| Content      | Владелец из другого change: принятый контент, условия, их lock и намерения переноса                   |
| Catalog      | Read-only выдача Content, локализованный поиск и скрытые представления; без записи контента           |
| Booking      | Заказы, участники, состояния мест, брони; создание, отмена и resolver участия/владения                |
| Payment      | Неизменяемые попытки создания платежа/возврата, provider IDs и проверенный inbox                      |
| Background   | Durable outbox, relay, delivery/attempts, retry и idempotent consumer bookkeeping                     |
| Notification | Шаблоны RU/EN, неизменяемые намерения и разрешение неоднозначного SMTP                                |
| Operations   | Привилегированная диагностика/повтор, feature flags, аудит и rate limit integration                   |

Это функциональные каталоги `src/Module/<Name>` с нужными Controller/Service/DTO/Entity/Repository, а не обязательными тремя архитектурными слоями. Контроллер только адаптирует HTTP. Booking не читает IdentityRepository; Catalog не читает таблицы участников; Payment не меняет запись произвольным SQL из своего controller.

Межмодульный вызов принимает проверенный principal или возвращает минимальный DTO. Команды с общей транзакцией выполняются на одном DBAL connection; Doctrine ORM, если используется, обязан быть связан с тем же connection, иметь явный flush до commit и не скрывать второй unit of work. Не хранить mutable EntityManager между сообщениями.

### D2. Ownership и зависимости двух changes

| Работа                                                           | Владелец                            | Условие сопряжения                                                             |
| ---------------------------------------------------------------- | ----------------------------------- | ------------------------------------------------------------------------------ |
| CMS producer, read-модель, sync, protocol lock, `content_outbox` | `add-bitrix-content-module` 6.1–6.6 | Итоговый handoff и реальные migration/concurrency tests                        |
| IAM public organizer interface и роли                            | Этот change                         | Контрактный integration с существующим private CMS-directory adapter           |
| HTTP adapter существующих private organizer endpoints            | `add-bitrix-content-module` 4.4     | Использует IAM public interface, не отдельную копию ролей                      |
| Общий relay и обработка переноса                                 | Этот change                         | Потребляет сохранённые intents через публичный adapter владельца Content       |
| Booking против применения новых условий                          | Оба владельца                       | Не fixture insert, а настоящая команда заказа против настоящего snapshot apply |
| CMS → Symfony → Web ≤30 секунд                                   | Совместный будущий gate             | Production Web consumer; API-only тест не закрывает 7.2                        |
| CSV                                                              | Будущий отдельный change            | В этот план не входят таблицы, endpoints, worker или формат файла              |

Миграции Content не переименовываем и не редактируем из этого change. Для передачи `content_outbox` требуется минимальный публичный reader владельца: ограниченное чтение по устойчивому ключу. Background хранит собственную уникальную отметку импорта и создаёт общий outbox в одной транзакции; append-only intent Content не удаляет и не помечает «доставлено» чужим SQL. Если reader ещё не предоставлен, сначала согласовать его с владельцем; не писать ORM mapping чужой таблицы. Интерфейс можно тестировать заранее, но реальное сопряжение остаётся отдельной задачей.

### D3. Contract-first без второго wire-описания

Все новые browser операции добавляем в существующий EventHub OpenAPI 3.1.1, модульными `$ref` и со стабильными operation IDs. Детальные пути, payload, status/media/header schemas авторятся только в `packages/contracts/eventhub/openapi`; Markdown не становится вторым API-контрактом.

Группы операций: identity lifecycle; каталог/фильтры/остатки; создание и чтение заказа; допустимая отмена; свои заказы/записи; организаторские/административные списки; безопасный повтор и диагностика; подписанный callback провайдера. До реализации каждой группы определяются точные пределы, ошибки, пагинация, no-store, auth и идемпотентность. Количество и формы успешных ответов проверяет существующий status-aware transport.

Для создания заказа и команд отмены обязателен `Idempotency-Key`. Добавить ровно этот заголовок в разрешённый browser CORS; cookie/CSRF/Origin остаются обязательными. Существующие private CMS routes, их receiver-specific credentials и форматы ошибок не меняются. Служебные ключи нельзя передавать browser factory.

Webhook получает точечное исключение из browser CSRF только по точному маршруту и методу с отдельной проверкой подписи. Это не исключение всех `/internal`, `/webhooks` по недоверенному заголовку и не ослабление login/logout CSRF.

Текущий client transport запрещает автоматические retries и redirects: сохраняем поведение. При обрыве клиент повторяет осознанно с тем же ключом. Future mobile использует те же бизнес-операции, но выдачу токенов/OAuth/JWT здесь не изобретаем.

### D4. Identity и единый адрес участника

Применяем Symfony Security/PasswordHasher и PostgreSQL session handler; сохраняем отдельный вход CMS. Вход мигрирует session ID и CSRF-контекст, выход инвалидирует сессию. Credential checks имеют одинаковый публичный отказ, ограниченный body и throttling. При каждом чувствительном обращении загружаем текущий активный аккаунт/роли; старый serialized principal не служит разрешением после отзыва.

Техническое предложение для первого релиза: e-mail trim + регистронезависимый canonical key, с отдельным сохранением адреса доставки. Не удаляем `+suffix` и точки и не пытаемся объединять разных почтовых провайдеров. Одинаковую canonicalization применяют регистрация, заказ, получение доступа, уникальность и позднее восстановление; правила Unicode/IDNA и пределы фиксируются в source contract и общих golden tests до таблиц. Самовольная смена подтверждённого адреса аккаунта не входит в этот change.

Внутренний account key может быть сгенерированным UUID, но внешний `OrganizerId` остаётся opaque string 1..128. Никогда не накладывать UUID parser на существующий CMS organizer контракт и не менять регистр/Unicode ID.

Для подтверждения и восстановления выбираем отдельную purpose-bound одноразовую запись доказательства с digest случайного секрета, `expires_at`, `consumed_at` и ссылкой на аккаунт. Использование атомарно. Предлагаемые настраиваемые сроки: подтверждение 24 часа, reset 1 час. Hash password и proof digest не сериализуем в публичный principal. После reset увеличиваем credential version: все прежние сессии теряют аутентификацию при следующем обращении. Повторно отправляемое письмо не должно выдавать новый срок уже принятой брони.

Восстановление доступно только активному аккаунту с подтверждённым адресом. Это условие проверяем и при выдаче, и при использовании proof под блокировкой аккаунта. Допустимый запрос известного, неизвестного, неактивного, неподтверждённого или подавленного лимитом по адресу получателя возвращает одинаковый пустой `202`. До подтверждения вместо восстановления можно повторно запросить письмо подтверждения и задать пароль по его ссылке. Reset не подтверждает адрес и не выполняет вход.

При первом подтверждении владелец адреса задаёт пароль в том же POST, что предъявляет proof. Одним commit потребляем proof, подтверждаем адрес, заменяем хеш, полученный при регистрации, и увеличиваем credential version. Знание пароля, заданного при регистрации, не даёт доступа после подтверждения. Само подтверждение не создаёт аутентифицированную сессию и не меняет роли.

Сырые proof secrets не сохраняются в обычном JSON outbox: минимальные данные доставки с токеном храним зашифрованно отдельным delivery key вне БД/Git, ограничиваем доступ worker, удаляем после завершения/истечения; key rotation учитывает незавершённые письма. Digest в Identity позволяет проверку без расшифрования. Полные ссылки не логируются и не передаются analytics/referrer; ссылка открывает Web flow, который подтверждает действие POST, а GET почтового сканера не потребляет proof.

Роли организатора/администратора выдаются административной командой API с аудитом и текущей авторизацией; новая регистрация получает только participant. Начального администратора создаёт явная operator command вне публичной регистрации. Employee задаётся вручную уполномоченной DB-процедурой/seed по решению команды, не по домену. Корпоративный e-mail сотрудника остаётся организационным условием; API не обещает подтверждение трудоустройства.

Выдача `organizer` и `admin`, в том числе назначение первого администратора, допустима только активному аккаунту с подтверждённым адресом. Отзыв доступен и для неактивного аккаунта. Текущая авторизация проверяется внутри транзакции изменений; эффективное изменение и его аудит фиксируются вместе. Администратор не может добавить себе новую роль; повтор уже выполненной выдачи допустим для подходящего аккаунта и не создаёт второй аудит.

Не создаём аккаунт за коллегу. Booking хранит адрес записи; подтверждённый аккаунт получает свою запись по canonical key через публичный resolver. Оформляющий видит свой заказ, коллега только свою часть. Это не совместное владение финансовым заказом.

### D5. Реляционная модель и ограничения

Имена ниже проектные, не готовый DDL. В apply используются Doctrine migrations и схема PostgreSQL 17, не SQLite. Финансы и история без автоматического удаления; FK по умолчанию RESTRICT/NO ACTION, не cascade-delete операций.

| Таблица                       | Назначение и критичные ограничения                                                                                                                                   |
| ----------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `identity_account`            | Неизменяемый внутренний ID, unique canonical e-mail, display name, password hash, confirmed/active, credential version, locale                                       |
| `identity_account_role`       | `(account_id,role)` unique; role не берётся из формы регистрации                                                                                                     |
| `identity_proof`              | Purpose/account/digest/expiry/consumed; digest unique; атомарное consume                                                                                             |
| `booking_order`               | ID, event UUID, owner ID, статус, held/confirmed/expired/cancelled timestamps, expiry, исходные цена/сумма/RUB, content generation и known startsAt                  |
| `booking_registration`        | ID, order ID, event UUID, name, delivery e-mail, canonical e-mail, locale, held/confirmed/cancelled/expired, исходная стоимость места, timestamps                    |
| `booking_registration_period` | История интервалов занятия места: registration ID, source, start generation, nullable end generation и effective timestamps; один незакрытый период на запись        |
| `payment_operation`           | Immutable kind/key/exact body/hash/amount/RUB/order, provider ID, stage, lease/fencing token, safe failure и attempts; unique intent key, unique provider payment ID |
| `payment_refund_allocation`   | Связь refund operation с отменёнными местами; одно место не относится к двум одинаковым компенсационным требованиям                                                  |
| `payment_inbox`               | Unique `(provider,event_id)`, body digest, проверенный ограниченный payload, время/стадия; разные байты под одним ID не перезаписываются                             |
| `command_receipt`             | Unique `(actor,operation,key)`, semantic request digest, исходный result reference/status; terminal business keys не удаляются по 30-дневному сроку логов            |
| `background_outbox`           | Unique intent key, type/schema version, минимальный payload/reference, availableAt и delivery lease; не хранит письмо со всеми участниками                           |
| `background_delivery`         | `(consumer,intent_id)` unique, стадия/fencing/attempts/result; для consumer deduplication и разрешения неизвестного исхода                                           |
| `content_intent_receipt`      | Unique `(source,generation,event_id)`; атомарный импорт Content intent и создание downstream outbox                                                                  |
| `notification_delivery`       | Unique `(cause,recipient,kind)`, locale, template version, stage; proof payload при необходимости encrypted                                                          |
| `operations_audit`            | Actor/target/action/result/request ID для выдачи прав и ручного повтора; без bodies и секретов                                                                       |
| `api_rate_limit`              | Bounded shared counters/buckets, expiry и cleanup; account/address keys минимизированы                                                                               |

Заказы имеют 1..3 registrations, ровно одного owner и одно мероприятие. Храним исходную цену места и сумму как BIGINT копеек, RUB отдельно; умножение с проверкой переполнения и контрактного максимума. Времена абсолютные `TIMESTAMPTZ`, вычисления UTC; IANA timezone берётся из Content для представления. `confirmed_at` записи для платного заказа означает подтверждённую оплату, для бесплатного успешное создание; формат будущего CSV здесь не определяется.

Согласованный максимум суммы группы соответствует одному платежу шлюза
([`BookingAmountMinor`](../../../packages/contracts/eventhub/openapi/components/schemas/BookingAmountMinor.yaml)).
Более дорогой известный заказ отклоняется до подтверждения новой цены,
занятия мест, принятия receipt и подготовки платежа. Контракты CMS и шлюза
от этого ограничения Booking не меняются.

Уникальный partial index `booking_registration(event_id,canonical_email) WHERE status IN ('held','confirmed')` защищает действующее место. В predicate нет `now()` или внешнего статуса заказа: истечение явно переводит строки в `expired` в общей транзакции. Нельзя выставить parent expired и забыть held children. На неизменяемый адрес/состав принятого заказа нет пользовательского PATCH; исправление e-mail не маскируется финансовой отменой.

Период занятия открывается при первом выделении либо позднем восстановлении и закрывается при отмене/освобождении, в той же транзакции и под тем же event lock. Переход held→confirmed сохраняет период. Generation читается из заблокированных known conditions; восстановление создаёт новый период, не переписывая старый. История позволяет определить адресатов принятого переноса без сравнения неточных commit timestamps (D13).

Лимит группы и сумма проверяются сервисом внутри одной команды; устойчивые row-level ограничения, FK и unique index обеспечиваются БД. Не создаём второй изменяемый счётчик мест без измеренной необходимости: занятость считается из активных строк. Индексы: event/status для counts, owner/createdAt/id и canonical e-mail/createdAt/id для кабинета, expiry/status для sweeping, state/availableAt/id для outbox и lease recovery. Внешние IDs индексируются по provider. На реальном наборе проверяем планы/длительность и только затем вводим обоснованную агрегацию.

`JSONB` ограничен существующими Content documents, versioned envelopes и ограниченными provider payload; participants, roles, refunds и история операций реляционные. Нет универсальной EAV, автоматического soft delete или партиционирования «на будущее».

### D6. Одна транзакционная точка условий и мест

Команда Booking вызывает публичный `Content::withLocked(eventId, callback)` без внешней транзакции. На том же connection и после acquire:

1. Получает актуальные known conditions и server time после ожидания lock.
2. При необходимости блокирует owner account для упорядочивания отзыва полномочий и проверяет current principal.
3. Атомарно регистрирует либо читает `command_receipt` по unique key. Если результат уже принят, возвращает его без переоценки цены и срока.
4. Проверяет publication/time, подтверждённую клиентом цену, 1..3 участников, занятость и e-mail.
5. Сохраняет order/registrations, исходные условия и expiry; для free сразу confirmed, для paid held.
6. Сохраняет receipt и outbox в той же транзакции, затем общий commit.

Не читаем вместимость до ожидания lock и не начинаем callback с reconnect. Booking вызывает только публичные Content interfaces; updates sync блокируют те же строки событий. При several-event служебной операции lock order по неизменяемому UUID. Внутри одного event: content row → account при необходимости → order → registrations → payment/refund intent → outbox/receipts. При изменении ролей Identity не берёт блокировки Content. Чужие workflows не захватывают order перед event; scheduler выбирает кандидатов без удержания business row lock.

Отмена, подтверждение, истечение и позднее восстановление используют ту же точку. Предварительный lookup order→event без lock только для маршрутизации; после acquire событие и заказ перечитываются. DB ожидания ограничены; конфликт или timeout возвращает контрактный retryable отказ, а не запускает неконтролируемую повторную транзакцию с новым ключом.

`READ COMMITTED` и row lock достаточно при соблюдении общего протокола и unique index. SERIALIZABLE для всех запросов увеличил бы abort/retry под нагрузкой, отдельный PHP mutex не координирует реплики. Isolation/provider callback contract сохраняем согласованными с финальным handoff Content.

При снижении capacity ниже занятости не проверяем ложный глобальный constraint `used<=capacity`: это разрешённое состояние. Новое выделение допускается только если `capacity-used >= groupSize`; остаток `max(0,capacity-used)`.

### D7. Идемпотентность намерения, а не попытки

Клиент генерирует один ключ на осознанное действие; сервер не создаёт новый ключ при таймауте. Scope ключа включает actor и operation. В digest входят нормализованное содержимое команды, состав и подтверждённая цена, но не CSRF/request ID. Атомарный claim обеспечивается unique constraint, не `SELECT` перед `INSERT`.

Receipt успешной команды записывается вместе с заказом/отменой. Если параллельный запрос ещё исполняется, ограниченно ждём DB claim и возвращаем различимый конфликт обработки при timeout; второй бизнес-путь не запускаем. Разное содержание под тем же ключом даёт конфликт. После принятия повтор возвращает исходную result reference, даже если цена или publication позже изменились. Новое подтверждение новой цены после отклонённого оформления является новым намерением с новым ключом.

Долговременный ledger успешных business/financial keys сохраняется вместе с историей; 24-часовой export TTL и 30-дневный log TTL к нему не применяются. Неуспешный до commit запрос не оставляет фиктивного принятого заказа. Не следует автоматически replay mutations существующим TS transport.

### D8. Payment operation до вызова провайдера

Деньги считает Booking, Payment получает только immutable intent и известный order. Создание платежа: записать operation и exact UTF-8 JSON bytes до I/O → worker claim с lease/fencing → проверить, что intent допустим → вызов шлюза вне session/business locks → сохранить результат → короткая бизнес-транзакция результата.

Для провайдера key длиной до 64 символов производен от неизменяемого operation ID, а не `now`, суммы или каждой попытки. Сохраняем исходные bytes, сумму, return/notification URL и body hash: смена конфигурации во время retry не должна изменить тело под прежним ключом. Shared origin и allowlist redirect защищают от произвольного внешнего payment URL.

Уникальная операция creation на order обеспечивает один provider payment. При timeout, 5xx с неопределённым эффектом либо worker crash повтор того же POST восстанавливает provider ID. Возвращённый replay snapshot создания **не является текущим статусом**: затем делаем GET и применяем проверенное состояние. Не используем тестовые succeed/cancel API в продукте.

После expiry/cancellation запрещаем _первый_ внешний запуск, если intent ещё не начат. Если request уже был claimed/мог уйти, cannot prove not executed: продолжаем resolving/replay того же intent и компенсируем обнаруженный платёж. Даже crash перед первым send не позволяет гарантировать отсутствие побочного эффекта; допустимый исход этой ветки явно проверяется. Нельзя «забыть» неоднозначную operation только из-за окончания брони.

### D9. Подписанный inbox и монотонное состояние

Callback не ждёт payment/refund handling. Проверяет bounded raw body, HMAC-SHA256 над точными байтами через constant-time comparison, header/body event ID, schema/type и origin provider config. В одной SQL-транзакции сохраняет unique inbox, digest и outbox обработки, затем отвечает 2xx. При недоступной БД не подтверждает принятие. Подпись не доверяет browser cookie; исключение CSRF точечное.

При повторе ID с теми же bytes возвращаем безопасный acknowledgement; с другими bytes фиксируем collision и не перезаписываем исходное событие. Не логируем raw body/Authorization/HMAC. Unknown provider payment не присоединяется к заказу только по client metadata: сохраняем до разрешения creation operation, проверяем provider ID/order reference, amount и RUB.

Webhook и poll используют один payment transition service. Старое canceled/pending после succeeded не откатывает подтверждение; противоречивые данные идут в сверку. Подписанный succeeded сам по себе не разрешает любое изменение мест: действует состояние заказа и D10. Refund webhook сверяется с исходной операцией, её суммой и payment ID.

### D10. Истечение и поздняя оплата

Срок брони хранится один раз от успешной команды, полные 900 секунд. Paid close = startsAt−900, free close = startsAt. Перенос не правит expiry. Пользователь не запускает новую оплату после expiry; старая provider link может списать деньги позже.

Expiry worker выбирает due candidates не реже раза в секунду, claim обработку технической lease и выполняет bounded provider lookup вне блокировки мест. Предлагаемые верхние ограничения здорового цикла: 3 секунды provider deadline, завершение освобождения до следующего 5-секундного обновления остатка без очереди backlog; под сбоями наблюдаем реальную задержку и не обещаем точный SLA без нагрузки. Достигнутый deadline запрещает пользователю новое начало оплаты, а переход held→expired освобождает места атомарно. До фиксации освобождения сервис консервативно не продаёт те же места, не продлевая в интерфейсе срок брони.

После проверки worker берёт event lock и перечитывает заказ. Уже обработанный webhook побеждает старое решение expiry. Подтверждённый успех при ещё held состоянии переводит всю группу в confirmed; если места уже были освобождены, выполняется поздняя ветка.

| Состояние при подтверждённой оплате                                          | Действие                                    |
| ---------------------------------------------------------------------------- | ------------------------------------------- |
| Held, ещё не освобождён                                                      | Подтвердить уже занятые места один раз      |
| Expired, now < current startsAt, capacity хватает на всех, e-mail свободны   | Восстановить всю группу одной транзакцией   |
| Expired, событие hidden/archived, остальные условия восстановления выполнены | Восстановить: скрытие не равно отмене       |
| Expired, нехватка мест/повтор e-mail/now ≥ startsAt                          | Никаких мест; один полный refund intent     |
| Voluntarily cancelled либо refund уже инициирован                            | Не восстанавливать; продолжить компенсацию  |
| Already confirmed/compensating/refunded                                      | Идемпотентный результат без второго эффекта |

Восстановление не переоценивает старый заказ по новой цене и не требует вновь открытой публичной регистрации; проверяет текущие known startsAt/capacity и отсутствие дублей. Снижение цены до нуля тоже не меняет сумму старого платежа. При конфликте хотя бы одного e-mail или места весь платёж компенсируется. Временные изменения publication, unavailable CMS и отсутствие истории каждой промежуточной CMS правки не блокируют разрешённое восстановление.

Webhook, expiry и обычное оформление сериализованы общим event lock. Late resolve может выполняться сколько нужно для сохранённой финансовой операции, но не удерживает истёкшие места до ответа сервиса. Полный worker outage виден как backlog/health fault, а не объявляется доказательством своевременного освобождения.

### D11. Отмена и возврат как разные состояния

Booking принимает отмену и освобождает активные registrations в одной транзакции. Проверяет actor, current startsAt и now после lock. Для held paid заказа только owner и только whole; для confirmed/free owner может отменить выбранные места, участник только своё. Запрос whole после частичной отмены применяется к ещё действующим местам.

Refund eligibility фиксируется при принятии отмены: `now <= currentStartsAt−86400` означает полную исходную стоимость мест; позже до начала только освобождение. После начала пользовательская отмена запрещена, даже если сдвинутое начало пришлось до expiry действующей брони. Race cancellation/payment упорядочивается: отмена held до успеха означает voluntary cancellation и компенсацию последующей оплаты, а отмена уже confirmed использует refund rule.

У возврата отдельный immutable intent и allocation отменённых мест/причины. Под lock payment/order сумма уже подтверждённых и зарезервированных возвратов плюс новая не превышает исходный платёж. Pending/unknown refund продолжает занимать финансовую allowance, иначе параллельный refund продублирует деньги. Общий unique key cancellation/compensation не допускает несколько refund intents одного основания.

Внешний refund выполняется без event lock. Повторы используют те же key/bytes; созданный без ответа refund разрешается replay и GET, а не новым ID. Провайдерские ограничения являются дополнительной защитой, не заменой ledger. Сбой не занимает место обратно. Уже принятый refund decision не пересчитываем при переносе/смене цены. Уведомление о «возврат обрабатывается» отличается от финансового succeeded.

### D12. Общий outbox, relay и обработчики

Общий `background_outbox` создаётся вместе с бизнес-эффектом. Relay короткой транзакцией claim limited batch через `FOR UPDATE SKIP LOCKED`, хранит lease owner/fencing/expiry, публикует persistent versioned AMQP envelope и ждёт publisher confirm вне бизнес-lock. После confirm помечает публикацию только если token ещё владелец. При crash/confirm timeout тот же intent может быть опубликован повторно; отметка delivery не равна completed business operation.

RabbitMQ durable queues и named exchange/routing проверяются на restart; unroutable publish должен давать диагностируемый отказ, не тихо отмечаться delivered. Настройку mandatory/return/confirm подтверждаем тестом на зафиксированном AMQP transport. Одного `dispatch()` и `doctrine_transaction` недостаточно для атомарного DB+broker commit.

Consumer key `(consumer,intent_id)` unique. DB-only handler завершает dedup и эффект одной транзакцией. Для обработчика Booking эта транзакция принадлежит `withLocked`: проверка/отметка business delivery выполняется внутри callback на том же connection, а не во внешней Messenger transaction, несовместимой с provider contract. Для шлюза и SMTP используются сохранённая external operation и lease/fencing; глобальная автоматическая транзакция Messenger не оборачивает долгий I/O. Устаревший worker после потери lease не коммитит результат без повторной проверки ownership и бизнес-состояния. Два внешних вызова шлюза всё равно безопасны одним provider key; для SMTP физический дубль возможен.

Отдельные transports/queues для payment/refund, notifications и остальных задач не позволяют SMTP20–30 секунд задержать освобождение мест. Retry bounded exponential backoff + jitter; permanent/schema failures сразу в failure transport, transient после ограниченного числа попыток также туда. Предлагаемая policy: 1/5/15/60/300 секунд, дальше ручной безопасный retry исходной operation; финансовые unknown остаются видимыми и доступны reconciliation, не становятся «провалено без эффекта».

Очередь ошибок также AMQP либо другой явно согласованный durable transport, не замена всего брокера PostgreSQL queue. Состояние/стадия/attempts/nextAt/errorCode остаются в PostgreSQL для диагностики после сбоя брокера. SIGTERM завершает текущую задачу в пределах grace period; авария вызывает redelivery. Не сбрасываем shared `var/cache` параллельно PHP tooling.

### D13. Последствия переноса и письма

Content import bridge читает append-only intents bounded batches, в общей транзакции создаёт уникальный receipt и outbox transition. Ключ включает source/generation/event, а не только новый startsAt: A→B→A разные принятые переходы. Если CMS во время outage вернулась к прежнему известному времени без принятого промежуточного поколения, ложного письма не создаётся.

Адресатов определяем на момент применения перехода Content, не на момент задержанного импорта или отправки. Для generation `g` подходят периоды того же source с `start_generation < g` и (`end_generation IS NULL` либо `end_generation >= g`). Общий event lock даёт точный порядок: открытие/восстановление после применения `g` уже имеет start≥g; отмена до применения имеет end<g; отмена после применения имеет end≥g. История не удаляется, поэтому последующие отмены и восстановления не меняют этот набор. Не используем `content_outbox.created_at` как точный commit boundary.

Owner адрес берётся из заказов с подходящими периодами; участник без аккаунта из записи. Создаём уникальное notification intention на `(source,generation,event,canonicalRecipient,kind)`, исключая дубль owner/attendee. Большие fanout выполняются bounded batches по неизменяемому ID периода с сохранённым cursor; каждое создание intentions и продвижение cursor атомарны. Event lock на весь fanout не удерживается, SMTP находится вне транзакции. Перед повторным использованием generation с другим источником требуется явный совместимый handoff, не сброс истории.

Перенос не обновляет confirmed price или expiry. Для будущей отмены Booking немедленно читает новый startsAt из Content, не ждёт Notification. Оформляющий без собственного участия и коллега без аккаунта получают необходимые письма. Дублирующий адрес owner/attendee одного заказа получает одно письмо соответствующего типа на переход.

Locale фиксируется при создании намерения: для известного аккаунта его явный выбор, для коллеги без аккаунта язык, переданный при оформлении; если не задан, язык оформления, для тестового аккаунта без выбора RU. Шаблоны RU/EN имеют одинаковую смысловую полноту; русская тема невосстановимой записи из-за занятых мест строго «Место уже занято — деньги вернутся». Письма содержат ссылки на защищённые flows, не обход проверки аккаунта.

### D14. Catalog и скрытые представления

Catalog получает accepted content через публичный read interface Content, не через второй CMS request в пользовательском GET. Для связанных сущностей и counts используем bounded batch interfaces, не N+1. Отдельная read-only индексируемая проекция для поиска допустима как производная текущего поколения, но не второе редактируемое хранилище; её атомарность с generation согласуется с Content owner.

Техническая семантика фильтра дат: календарная дата начала в часовом поясе площадки; интервал включает обе выбранные даты, внутри выполняется как `[fromDate,toDate+1day)`. Поиск регистронезависимый по локализованным названию и тексту, без внешнего search engine; ранжирование не является обещанием поиска по любой морфологии. Предлагаемые limits: page default20/max100, search≤200 символов. Cursor связывает locale, фильтры, sort и generation, не даёт переносить чужую область; истёкшее поколение требует нового первого запроса, не смешанной страницы.

Остатки считаются отдельным запросом по множеству event IDs из registrations held/confirmed. Catalog filter «есть места» использует те же counts, а не статический атрибут CMS. Один ответ читается согласованно по generation; повтор при смене generation bounded. Default backend content response no-store до доказанного cache budget; availability и всё персональное no-store всегда. Сервер возвращает serverNow/абсолютные сроки согласно source contract; browser clocks не источник решения.

Guest hidden/archived detail даёт HTTP200 с минимальной discriminated representation снятия, без названия, related docs и private media URLs; неизвестный UUID остаётся not found. Персональный resolver через Booking разрешает полное содержимое по действующему owner/attendee основанию: confirmed либо held до абсолютного expiresAt; техническое запаздывание expiry worker не продлевает доступ по неоплаченной брони. Организатор/администратор получают только отдельный защищённый organizational view. Один публичный URL не кеширует персональные headers/body; скрытые и кабинетные страницы имеют noindex. SEO HTML/meta/Telegram preview и конечный 30-секундный budget проверяет будущий Web change.

### D15. Организационные полномочия и кабинеты

Workspaces различает owner order projection и attendee registration projection. Минимальная выдача, bounded pagination, стабильная сортировка; роли и назначения не берутся из cursor. Списки состояний API фиксируются без решения, какие строки попадут в будущий CSV. CSV/export routes, tables и worker не добавляются.

Organizer access: current Identity principal + exact organizer ID + live CMS assignment check на каждое чувствительное обращение, deadline и fail closed. Не использовать snapshot organizers в read-модели как ACL. Admin EventHub с current role не требует назначения/ответа CMS для своих административных списков. Это не обход для обычного организатора и не автоматические права CMS admin.

Предлагаемые страницы default50/max100, filters по registration status и event scope. Ответ содержит только необходимые имя/e-mail/дату/состояние для работы со списком, не proof tokens, payload платежа или адреса всего чужого заказа. Подмена ID и cursor не ослабляет проверку.

Operational retry доступен только admin, повторно проверяет current role, пишет actor/operation/result audit и заново вызывает исходный resolver. Нет PATCH статуса payment/refund, ручного приёма денег, arbitrary seat restore либо «override capacity».

### D16. Rate limits и флаги

Без Redis используем существующую PostgreSQL для общих ограничений по namespaces. Предлагаемые настраиваемые начальные профили: login5/min на canonical address + мягкий общий IP threshold; recovery/resend3/15min на адрес; registration/account и booking/account отдельно от office-wide burst. Точные defaults и trusted proxy цепочка фиксируются до HTTP acceptance; они не продуктовые обещания «исключить всех ботов». На общем офисном профиле 5000 посетителей нельзя масштабировать account limit в жёсткий общий запрет по NAT.

Готовый Symfony limiter интегрируется с общим PostgreSQL-backed storage/lock adapter, без нового отдельного сервиса и без in-memory counters каждой replica. Выбор совместимого storage API проверяется на pinned source при apply; тест clock и две replica обязателен. Ключи IP/адреса минимизируем keyed digest, не помещаем адреса в метрики.

Unleash остаётся согласованным feature service с отдельными БД/credentials, не произвольным browser флагом. Из Identity берём явно employee/current account ID, контекст не включает e-mail или лишние PII. Выбранный PHP8.5 SDK и deployment pin проверяются до подключения; SDK/cache позволяет ранее включённой функции оставаться разрешённой при outage, первый неизвестный флаг false. Для выбранных аккаунтов и cohort employee создаём отдельные стратегии. Ни роль, ни ACL, ни финансовый state machine не зависят только от flag.

Флаг управляет доступностью нового входного действия, но не прекращает completion уже принятых платежей/возвратов/броней. Выключение не удаляет outbox или фактические данные. Unleash integration не доказывается одним HttpClient GET.

### D17. Эксплуатация, выпуск и приёмка

Existing liveness остаётся dependency-free и session-free. Readiness проверяет schema/runtime, не объявляет API неготовым только из-за старой CMS, иначе требование продолжения продаж нарушается. Отдельная защищённая диагностика показывает content age, expiry lag, unpublished outbox, retry/failure backlog, unresolved payments/refunds, latest success и safe reason. Никаких DSN, cookies, tokens или raw provider exceptions.

JSON logs с request/order/operation/intent IDs не содержат full payload/списков участников; технические журналы30 дней configurable. Provider payment/refund и business idempotency ledger относятся к истории финансов, не к очищаемым debug logs. Политика реального персонального хранения отдельно перед запуском, её не выдаём за юридическую готовность.

Миграции expand-first, bounded lock/statement timeout, новые tables/indexes; существующие финансы и Content не удаляем в rollback. Новая и старая API/worker версия понимают envelopes transition period; неизвестная версия сообщения → безопасная ошибка/очередь, не silent ack. Blue/green API и workers, readiness перед traffic switch, graceful drain, ограниченный overlap workers с idempotency. Под нагрузкой доказываем сохранность сессий, принятых команд и непрерывность продаж; одного `compose up` недостаточно.

Если формат сообщений не меняется, проверяем два реально развёрнутых релиза API/workers на общем формате и расширенной схеме БД, включая обработку оставшихся в очереди сообщений после переключения и rollback. При смене формата проверяем чтение обеих версий по схеме readers-first: потребители умеют читать оба формата до того, как производители начинают записывать новый. Новый формат не включаем, пока допустимый откат вернул бы потребителей, не умеющих его читать.

Нагрузочный сценарий: 5000 visitors/3min на800 мест, подтверждённые аккаунты, mix просмотра/availability/order, own NAT profile и повторы. Локальные engineering goals из baseline: catalog p95≤1с, order acceptance p95≤2с, unexpected5xx<1%; это не новое договорное согласование заказчика. Payment creation, webhook и SMTP вынесены из acceptance latency. No-seat conflicts отдельно от5xx. Итоговые counts сверяются с SQL и provider ledger, отчёт содержит ресурсы/версии/cache/error split. PDF входит в будущий deliverable нагрузки, не создаётся как подмена текущей реализации.

### D18. Трассировка и границы приёмки

| Требования                                    | Этот change / spec                         | Обязательное доказательство                                            |
| --------------------------------------------- | ------------------------------------------ | ---------------------------------------------------------------------- |
| IAM-01..07, SEC-02                            | `account-access`, `participant-workspaces` | HTTP/session/roles; реальный CMS-directory + текущий отзыв             |
| CMS-02..04, CAT-01..03, L10N-01..03, TIME-01  | `event-catalog`, Content dependency        | RU/EN/filter/cache/privacy; реальный Web SEO/30s отдельно              |
| REG-01..13 с заменами decisions               | `event-booking`, `order-payments`          | PostgreSQL last-seat/e-mail, limits1..3, same lock with real Content   |
| PAY-01..08 с заменённой late policy           | `order-payments`                           | Gateway timeout-with-commit, replay snapshot, webhook reorder/restart  |
| CAN-01..06                                    | `registration-cancellation`                | Clock boundaries24h/start, owner/attendee, concurrent refund allowance |
| JOB-01..05                                    | `durable-background-work`                  | SQL→AMQP crash, redelivery, SMTP20–30с/outage, Content intent consume  |
| EXP-01..02, EXP-05                            | `participant-workspaces`                   | Object access, live assignments, safe retry, no manual paid            |
| EXP-03..04, CSV уточнения                     | Отдельная будущая спека                    | Здесь явно deferred, не реализуется и не считается принятым            |
| SEC-01..03, OPS-05..08, DATA-01..02           | `api-product-operations`                   | Two replicas limits, flags, audit/redaction, restart/release/rollback  |
| PERF-01..03, A-16                             | API нагрузка + будущий общий отчёт         | Реальная занятость, ошибки/percentiles и отсутствие финансовых дублей  |
| UX-01..03, CAT-03 HTML, Sentry browser/server | Будущий Web scope                          | Не заменяется backend тестом, общий продукт ещё не принят              |
| OPS-02..04, OPS-09..10, A-13..15              | Existing runtime + общий handoff           | Clean full launch/CI platform/Web monitoring остаются общими gates     |

## Risks / Trade-offs

- [Scope велик относительно64 часов] → это согласованный общий бюджет, не новая оценка backend; этапы независимы по проверкам, непрошедшие gates явно остаются открытыми.
- [Content interfaces меняются параллельно] → один владелец, финальный handoff до интеграции, не переписывать provider/миграции; fixtures не закрывают race настоящих заказов.
- [Один hot event сериализует записи] → короткие SQL-транзакции без network I/O, индексы/count plans и целевая нагрузка; при неудаче менять реализацию, не ослаблять инварианты.
- [Неизвестный новый лимит в недоступной CMS] → принятый приоритет продажи по известному; возраст виден, после sync сохраняем старые заказы, не обещаем знание удалённой правки.
- [Expiry backlog временно задерживает доступность мест] → dedicated worker, bounded lookup, lag metrics и fault acceptance; не продлевать пользовательский срок и не продавать held место вторично.
- [Provider/SMTP исход неизвестен] → immutable intent/key, reconciliation; exactly-once SMTP не обещается, финансовые unknown не заметаются в terminal failed.
- [Отзыв доступа расходится со snapshot cache] → current Identity + live CMS assignment для organizer, персональное no-store, admin exception только по текущей роли.
- [Proof secret нужен для асинхронной почты] → encrypted delivery payload, отдельный key и short lifetime, digest verification, redaction и проверка backup/key rotation.
- [Небольшие персональные лимиты блокируют офис] → separate account/network budgets и реальный NAT profile до открытия продаж.
- [Unleash либо интеграционный стенд не готов] → конкретная integration задача остаётся незавершённой, настройки и тесты не подменяются memory fixture.
- [Изменения схемы/сообщений ломают rollback] → expand-first и compatibility window; destructive down не обычный откат.

## Migration Plan

1. Дождаться финального Content handoff, проверить provider lock contract и reader reschedule intents с владельцем. Не запускать и не останавливать его runtime.
2. Утвердить source OpenAPI для каждой вертикальной группы до backend code, lint/generate/freshness; исходные CMS/дублёры не менять.
3. Добавить миграции Identity, Booking, Payment и Background в собственном согласованном PostgreSQL runtime. Проверить up/down/up только на disposable DB; down отказывает при истории, которую уничтожит.
4. Поставить reliable background foundation до первых публичных команд; временно недоступный брокер не теряет принятый command.
5. Включить identity, catalogue и бесплатную запись; затем платные брони, payment/reconcile, cancellation/refund и workspace flows через явные release flags.
6. Провести реальные Content/IAM/booking/AMQP/gateway/SMTP gates, затем нагрузку и blue/green/rollback. Web цепочка и CSV отдельны и не препятствуют честной промежуточной сдаче API, но не означают готовность продукта.
7. Передать runbooks, команды scheduler/workers, причины отказов, безопасные retry и traceability фактических проверок. Данные, volumes, Content protection и исходные idempotency keys сохраняются при откате.

## Open Questions

Не блокируют этот design и не включаются молча в apply:

- Состав строк CSV и дата неподтверждённых записей решаются отдельной спекой по прямому указанию пользователя.
- Производственная политика персонального хранения согласуется перед реальным запуском; здесь только приёмочная политика.
- Численные performance цели используются как local engineering targets; отдельное договорное подтверждение заказчика в документах отсутствует.
- CI provider и боевые DNS/TLS/Unleash credentials задаёт владелец deployment; проектирование не создаёт их и не меняет системное доверие.
