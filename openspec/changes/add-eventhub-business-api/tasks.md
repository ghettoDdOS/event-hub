# Tasks

Все пункты описывают будущую реализацию и остаются открытыми до фактической проверки. Основа: [design.md](design.md) и восемь delta specs. CSV полностью исключён; Web UI и его SEO не реализуются этим change. Изолированные fixtures не закрывают реальные интеграционные gates.

## 1. Публичные границы и contract-first

- [x] 1.1 Закрепить финальный Content handoff: `known/withLocked`, тот же DBAL connection, независимая транзакция, generation и порядок lock; проверить consumer contract tests против реального provider, включая отказ внешней транзакции и чтение условий после ожидания.
- [x] 1.2 Согласовать с владельцем Content публичные bounded interfaces чтения контента и append-only reschedule intents без чужих Repository/SQL mapping; проверить contract tests устойчивого продолжения, неизвестного события и повторного чтения. Недоступный counterpart оставить открытым, Content migrations не переписывать.
- [x] 1.3 Закрепить в source OpenAPI общие правила продуктовых операций: Problem Details, ограничения строк/тел, абсолютное время, no-store, cursor, cookie/CSRF и `Idempotency-Key`; выполнить `bun run lint:contracts`, генерацию клиента и `bun run generate:check`, проверить отсутствие изменений private CMS и double contracts.
- [x] 1.4 Добавить только `Idempotency-Key` в browser CORS allowlist без ослабления Origin/CSRF/cookie и без автоматического retry TS transport; проверить HTTP/preflight и status-aware client tests для доверенного и чужого origin.
- [x] 1.5 Обновить API README картой публичных модулей, dependency/ownership gates и последовательностью contract→generate→implementation; сверить ссылки с кодом и подтвердить отсутствие дублирующих wire-схем и обещаний готовности продукта.

## 2. Durable foundation до пользовательских команд

- [x] 2.1 Добавить миграции outbox/delivery/notification и lease/fencing на выделенной PostgreSQL 17 БД; проверить up/down/up на пустой disposable БД, отказ destructive down при истории, unique intent и отсутствие plaintext proof secrets.
- [x] 2.2 Реализовать транзакционное сохранение outbox через тот же DBAL connection и bounded relay claim с lease; проверить rollback business+intent, crash после commit до publish и конкуренцию двух relay без потери работы.
- [x] 2.3 Настроить durable AMQP transports и versioned persistent envelopes с publisher confirms и диагностикой unroutable; проверить реальным RabbitMQ restart, return/confirm timeout и crash после publish до отметки, без ложной доставки.
- [x] 2.4 Реализовать consumer dedup, retry с backoff/jitter, failure transport и восстановление lease с fencing; проверить redelivery после сохранения эффекта, stale worker, poison/unknown schema, bounded retries и SIGTERM/crash без silent ack.
- [x] 2.5 Реализовать shared PostgreSQL rate-limit storage/lock и trusted-proxy key resolution на совместимом pinned Symfony API; проверить clock tests, две API replica, spoofed forwarded headers и отсутствие персональных данных в bucket keys.
- [x] 2.6 Подготовить общий Notification sender с immutable locale/template version, отдельной очередью и encrypted proof delivery payload; проверить Mailpit/Toxiproxy timeout после возможного приёма, key rotation незавершённого письма, удаление истёкшего секрета и отсутствие SMTP под session/business lock.
- [x] 2.7 Описать команды relay/consumers, grace period, retry/reconciliation, key provisioning и безопасную диагностику в API runbook; проверить команды на собственном runtime и redaction примеров, не используя runtime владельца Content.

## 3. Identity и подтверждённый доступ

- [x] 3.1 Расширить source OpenAPI lifecycle аккаунта, сессии, proofs и управления ролями, фиксируя canonical e-mail/Unicode/IDNA, длины и допустимые поля; выполнить lint/generate/freshness и contract tests без UUID-ограничения существующего OrganizerId.
- [x] 3.2 Реализовать Identity migrations, единый canonicalizer, password hashing и регистрацию participant с durable подтверждением и RU/EN шаблонами; проверить конкурентный одинаковый адрес, запрет mass assignment ролей/employee и одинаковые публичные ответы без account enumeration.
- [x] 3.3 Обновить source OpenAPI для обязательного пароля при подтверждении, lint/generate/freshness. Реализовать atomic purpose-bound proof consume с заменой хеша и credential version, expiry и ограниченный resend; проверить параллельное использование, expiry boundary, подмену purpose, GET почтового сканера без consume, сохранение намерения при SMTP outage и недоступность заказа до подтверждения.
- [x] 3.4 Подключить Symfony Security login/current principal/logout к существующим PostgreSQL sessions; проверить session fixation, смену CSRF, current active/roles, HTTPS cookie, Origin/CSRF login/logout, одинаковые credential errors и освобождение session lock перед I/O.
- [x] 3.5 Реализовать recovery/reset с одноразовым proof, RU/EN письмами и credential version; проверить одинаковый ответ неизвестному адресу, два конкурентных reset, новые credentials и запрет прежних сессий при следующем обращении.
- [x] 3.6 Реализовать current roles, audited admin grant/revoke, явный bootstrap первого admin и ручную employee-процедуру без доменной эвристики; проверить запрет participant/self-elevation, отзыв в активной сессии и отсутствие organizer/admin прав от employee.
- [x] 3.7 Предоставить публичный IAM organizer directory для существующего private CMS adapter; проверить минимальную выдачу, bounded search, точный opaque ID 1..128, текущий отзыв роли и различие unavailable/not-found, не создавая второй HTTP adapter.
- [x] 3.8 Описать lifecycle/proof сроки, delivery key, bootstrap/employee, rate profiles и IAM handoff в API README/runbook; проверить указанные operator commands на disposable аккаунтах и ссылки на source contract без паролей или proof URLs.

## 4. Booking и бесплатное подтверждение

- [x] 4.1 Расширить source OpenAPI оформления, чтения заказа и price conflict, включая 1..3 участников, подтверждённую цену, idempotency и разрешённые действия; выполнить lint/generate/freshness и client tests всех заявленных success/error variants.
- [x] 4.2 Добавить Booking/command receipt/registration period migrations и индексы; проверить PostgreSQL up/down/up, FK/денежные пределы, partial unique active e-mail без `now()`, один открытый период на запись и запрет уничтожения существующей истории.
- [x] 4.3 Реализовать атомарную команду через Content lock с current principal, проверкой времени/публикации/цены/capacity и всей группы; проверить free confirmed, paid held 900 секунд, коллег без аккаунтов, owner без участия и отсутствие общего лимита заказов owner.
- [x] 4.4 Реализовать receipt claim и replay принятого результата в той же транзакции; проверить обрыв ответа после commit, concurrent same key, same key/different body и повтор после смены цены/публикации без новой брони или пересчёта результата.
- [x] 4.5 Проверить реальными параллельными PostgreSQL соединениями последние места, одинаковый canonical e-mail между заказами и lock timeout; доказать all-or-nothing, отсутствие лишних мест, утечки владельца чужого заказа и сохранность active children при переходах.
- [x] 4.6 Добавить публичный resolver owner/attendee/availability и периоды занятия на generation под event lock; проверить позднее появление подтверждённого аккаунта коллеги, неподтверждённый адрес, истёкший held доступ и отсутствие чтения чужого Repository.
- [x] 4.7 Добавить RU/EN намерения/шаблоны бесплатного подтверждения и описать state machine, 900 секунд, деньги и idempotency в API README; проверить письмо коллегам без аккаунта, отсутствие ложного paid confirmation и совпадение документации с тестами.

## 5. Catalog на принятом Content

- [x] 5.1 Расширить source OpenAPI каталога, фильтров, availability и безопасного hidden representation; закрепить venue-local inclusive date interval, RU/EN, page/search limits и cursor scope; выполнить lint/generate/freshness и typed client tests.
- [x] 5.2 Реализовать bounded Content read adapter и локализованные запросы с согласованным поколением без второго CMS вызова; проверить язык, отсутствие fallback обязательного перевода, города/темы/поиск/даты и отсутствие N+1 на наборе связанных сущностей.
- [x] 5.3 Реализовать availability и состояния записи по server time, current generation и Booking counts; проверить paid/free close boundaries, ещё не открытую запись, filter «есть места», обновление каждые 5 секунд и capacity ниже used без отрицательного остатка.
- [x] 5.4 Реализовать hidden/archived доступ через публичный Booking resolver и no-store/noindex; проверить HTTP200 stub без скрытого title/media, unknown404, owner без участия, held expiry, отменённую запись и отсутствие утечки через общий proxy cache.
- [x] 5.5 Проверить cursor generation/filter/locale и bounded restart при смене снимка, планы запросов и CMS outage после рестарта API; доказать отсутствие смешанных поколений и age-based запрета известных допустимых продаж.
- [x] 5.6 Описать в README семантику дат, cache budget и границу API/Web приёмки; сверить примеры с contract tests и явно оставить SEO/Telegram preview и реальную CMS→Web цепочку за пределами модульного результата.

## 6. Payment, expiry и поздний успех

- [x] 6.1 Расширить source OpenAPI payment preparation/status и точного provider callback, включая подпись и безопасные ошибки; выполнить lint/generate/freshness и проверить неизменность source договора платёжного двойника.
- [x] 6.2 Добавить Payment operation/inbox migrations и immutable creation intent до I/O; проверить unique creation per order, stable key≤64, exact bytes/hash/amount/RUB/URLs, replay при смене конфигурации и откат без внешнего запроса.
- [x] 6.3 Реализовать bounded creation worker с lease/fencing, safe redirect и GET после replay snapshot; проверить шлюзом timeout-with-commit, потерю provider ID, рестарт, отсутствие второго платежа и запрет продуктовых вызовов тестового succeed/cancel.
- [x] 6.4 Реализовать raw bounded HMAC inbox с точечным method+route CSRF exemption и atomic inbox+outbox до2xx; проверить invalid signature/schema/header ID, одинаковый duplicate, ID collision/different bytes, DB outage и сохранение защиты остальных browser routes.
- [x] 6.5 Реализовать единый transition/reconciliation service для webhook/poll; проверить early webhook до сохранения provider ID, mismatch суммы/валюты/принадлежности, reordered canceled после succeeded и crash/redelivery без повторного подтверждения мест.
- [x] 6.6 Реализовать отдельный expiry scheduler/worker с bounded lookup вне lock и атомарным освобождением всей группы; проверить 900 секунд, race с успехом, provider outage, отсутствие бессрочного held, сохранение истории и запрет первого создания payment после expiry.
- [x] 6.7 Реализовать позднее восстановление либо полный compensation intent через общий event lock; проверить whole group, hidden/archived, duplicate e-mail, exact start, insufficient capacity, voluntary cancel/refund и конкуренцию восстановления с обычной продажей. Финансовое завершение компенсации проверяется в7.4.
- [x] 6.8 Добавить RU/EN письма expiry/payment confirmation/невосстановления и обновить runbook разрешения unknown operations; проверить точную русскую тему о занятых местах, отсутствие продления TTL, восстановление исходного key после crash и документированную метрику expiry lag.

## 7. Отмена и возврат

- [x] 7.1 Расширить source OpenAPI whole/selected cancellation, refund processing и идемпотентного результата; выполнить lint/generate/freshness и client tests, явно различающие освобождение места и завершение финансовой операции.
- [x] 7.2 Реализовать отмену через Content lock и текущие owner/attendee полномочия с receipt/outbox/закрытием периода; проверить held whole owner only, confirmed/free selected, whole после частичной отмены, чужой участник, exact start и hidden/CMS outage.
- [x] 7.3 Добавить refund allocation ledger и immutable решение eligibility/суммы; проверить ровно24ч/менее24ч, исходную стоимость и нулевую комиссию, free без gateway, перенос до/после решения и конкурентную отмену одного места owner/attendee.
- [x] 7.4 Реализовать полный/частичный refund worker и compensation из6.7 с reserved allowance; проверить timeout-with-commit/replay/GET, два параллельных refund, unknown reserve, отсутствие over-refund и запрет восстановления voluntary cancel при поздней оплате.
- [x] 7.5 Добавить RU/EN cancellation/refund письма и runbook сверки/повтора; проверить, что broker/SMTP/gateway outage не откатывает освобождение, текст pending не обещает succeeded, а повтор сохраняет исходную отмену/ключ/сумму.

## 8. Сопряжение переноса и Notification

- [x] 8.1 Добавить Content intent receipt и bounded import через публичный reader владельца, атомарно с общим outbox; проверить реальные committed intents, повтор source/generation/event, restart между apply/import и отсутствие SQL updates чужого `content_outbox`.
- [x] 8.2 Реализовать bounded reschedule fanout по registration periods и stable cursor с атомарными intention+cursor; проверить A→B→A, отмену до/после apply, новую запись/восстановление между apply и worker, несколько поколений задержки и отсутствие lock на весь fanout.
- [x] 8.3 Добавить RU/EN reschedule шаблоны и recipient dedup owner/attendee с immutable locale; проверить owner без участия, коллегу без аккаунта, смену языка после intention и отсутствие пересмотра expiry/принятого refund.
- [x] 8.4 Проверить совместно Notification/financial queues при SMTP20–30с, SMTP outage и неоднозначном принятии; доказать отсутствие блокировки expiry/отмены/пользовательского запроса, unique business intention и честную диагностику возможного физического дубля.
- [x] 8.5 Описать import cursor/eligibility, delivery guarantees и reschedule recovery в runbook; проверить команды по сохранённым intents и явно отличить append-only marker, принятую задачу и доставленное письмо.

## 9. Кабинеты и текущие организационные полномочия

- [x] 9.1 Расширить source OpenAPI своих заказов/записей, organizational participant lists и admin safe retry; закрепить bounded pagination, fields/filters, no-store/noindex и отсутствие CSV; выполнить lint/generate/freshness.
- [x] 9.2 Реализовать раздельные owner/attendee projections и разрешённые действия; проверить IDOR прямого UUID, cursor scope, коллегу после подтверждения, owner без участия и отсутствие чужих адресов/payment URL в attendee выдаче.
- [x] 9.3 Реализовать organizer authorization через current IAM и live CMS assignment с bounded fail-closed, admin current role отдельно; проверить реальной private CMS API отзыв назначения/роли, outage, непрозрачный ID и отсутствие ACL fallback на Content snapshot.
- [x] 9.4 Реализовать participant lists, capacity warning, admin diagnostics и audited safe retry исходной операции; проверить event/cursor подмену, pagination/status filters, current admin revoke и отсутствие ручного paid/restore/capacity override.
- [x] 9.5 Описать матрицу owner/attendee/organizer/admin, unavailable policy и safe retry в API README; сверить с HTTP permission tests и убедиться, что CSV endpoints/таблицы/workers не появились.

## 10. Эксплуатационная защита и совместимый выпуск

- [x] 10.1 Применить shared rate-limit foundation к identity/resend/recovery/booking, закрепить configurable account/address/network profiles; проверить реальные две replica, Retry-After, общий офисный NAT и отсутствие обхода forwarded headers или блокировки всех разных аккаунтов.
- [x] 10.2 Подключить совместимый PHP8.5 Unleash SDK с явным dependency pin, отдельными БД/credentials и persisted cache; проверить реальным сервисом selected accounts/employee/all/off, cold unknown=false, warm outage и неизменность ACL/completion принятых операций.
- [x] 10.3 Добавить безопасные diagnostics/metrics, JSON correlation, audit и30-дневный configurable cleanup технических журналов; проверить secret/PII redaction, backlog/expiry lag/unknown finance и сохранность business/financial ledger после cleanup.
- [x] 10.4 Разделить liveness/readiness и деградацию CMS/внешних сервисов; проверить dependency-free session-free liveness, bounded readiness, видимый stale Content без глобального запрета допустимых продаж и безопасный error output.
- [x] 10.5 Добавить runtime commands/config для scheduler/relay/раздельных workers и expand-first release/rollback; проверить product config/preflight/smoke, graceful drain и совместимость двух релизов API/workers на расширенной схеме БД без destructive down или сброса volumes. Без смены формата проверить общий envelope; при смене формата проверить оба формата readers-first.
- [x] 10.6 Обновить API/development/deployment runbooks с env names без значений, ключами, flags, backup/rotation, release/rollback и текущими readiness gates; проверить команды на своём согласованном runtime, отсутствие доступа к чужому runtime и отсутствие объявленной юридической готовности хранения.

## 11. Сквозная приёмка API

- [x] 11.1 Пройти совместно с владельцем Content реальные IAM↔private CMS и booking↔snapshot apply gates: current revoke, price/publication/capacity races, generation и общий lock; подтвердить постусловия SQL, не закрывать gate fixtures или marker intents.
- [x] 11.2 Выполнить полный API journey RU/EN на PostgreSQL/RabbitMQ/gateway/Mailpit: verify/login→заказ→оплата→отмена→refund, CMS outage, потерянные ответы, reorder, restart и медленный SMTP; сверить места/уникальность/финансовые IDs после каждой аварии.
- [x] 11.3 Проверить реальную Web/API HTTPS границу browser/server transport: cookie/Origin/CSRF/CORS, новый idempotency header, login rotation и отсутствие private credentials; отдельно оставить CMS→Web≤30с и Web UI gate открытым, если production counterpart отсутствует.
- [x] 11.4 Выполнить отдельные healthy/fault load и compatible blue/green/rollback прогоны с5000 visitors/3min на800 мест, офисным NAT и новыми/прежними сессиями; сверить provider ledger/SQL, процентильные local goals, ожидаемые no-seat и неожиданные5xx, сохранение принятых команд и отсутствие двойного финансового эффекта.
- [x] 11.5 Выполнить API format-check/PHPStan/релевантные Pest suites только в своём PHP8.5 Docker, contracts lint/generate freshness и client tests; сопоставить результаты с D18 и каждым spec scenario, передать воспроизводимые команды/evidence и явно перечислить непрошедшие Web/CMS/deployment gates, не объявляя весь продукт готовым.
