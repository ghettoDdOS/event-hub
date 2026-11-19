# Tasks

## 1. Runtime и инструменты

- [x] 1.1 Проверить доступность и совместимость PHP 8.5/Symfony 8.1/Composer/Doctrine/Pest/PHPUnit/extensions, создать `apps/api` и зафиксировать composer.lock; подтвердить установку без игнорирования platform requirements.
- [x] 1.2 Создать минимальную плоскую модульную структуру, PHP-FPM runtime и app-local конфиги; проверить boot контейнера Symfony и production cache warmup.
- [x] 1.3 Настроить app-local PHPStan Symfony/Doctrine extensions, CS Fixer fix/check и Pest Unit/Integration/Http; проверить собственный пример и отрицательные tooling fixtures без baseline новых ошибок.
- [x] 1.4 Документировать команды runtime, Composer scripts, тестовую БД и обязательные env; воспроизвести установку/запуск по инструкции.

## 2. База и зависимости

- [x] 2.1 Создать отдельно выбираемую product Compose-модель с PostgreSQL/RabbitMQ, собственным project/volumes и external dependency network, не расширяя существующую dependency-only модель; проверить Compose config, подключения API/worker без CMS и прежние пять сервисов/три тома дублёров.
- [x] 2.2 Подключить Doctrine ORM/Migrations и отдельную тестовую PostgreSQL DB; проверить apply/revert/apply начальной технической миграции на одноразовой БД.
- [x] 2.3 Подготовить Messenger AMQP transport и worker, покрыть integration-smoke технического сообщения и корректного завершения процесса; не маркировать outbox requirement выполненным.
- [x] 2.4 Подключить Mailer к существующему SMTP через Toxiproxy, проверить доставку технического письма в Mailpit и управляемый отказ без логирования содержимого.

## 3. Технический HTTP API

- [x] 3.1 Реализовать liveness/readiness по новому OpenAPI; HTTP-тестами подтвердить отсутствие session/DB-зависимости liveness и отказ readiness при недоступной БД без утечки DSN.
- [x] 3.2 Подключить Validator/Serializer и единый RFC 9457 exception mapping с request ID/Monolog redaction; покрыть HTTP-тестами validation/not-found/unexpected error и отсутствие секретов/stack trace.
- [x] 3.3 Подготовить HttpClient конфигурации внешних зависимостей через env без бизнес-провайдеров; проверить boot с валидными настройками и понятный отказ при отсутствии обязательных.

## 4. Сессии и защита

- [x] 4.1 Создать session table миграцией и настроить PostgreSQL PdoSessionHandler; integration-тестом подтвердить чтение одной сессии двумя экземплярами и отсутствие локальных session files.
- [x] 4.2 Добавить конфигурируемый lifetime и явную команду очистки с инструкцией расписания; проверить сохранение живой и удаление истёкшей сессии в отдельной БД.
- [x] 4.3 Настроить cookie Domain/HttpOnly/Secure/SameSite для согласованных hosts; HTTP-тестом проверить атрибуты и неиспользование родительского домена.
- [x] 4.4 Настроить exact-origin credentialed CORS и session-bound CSRF-контекст согласно OpenAPI; проверить допустимый preflight, trusted/untrusted Origin, отсутствующий и чужой токен без побочных эффектов.
- [x] 4.5 Добавить только test-окружению session/error fixtures для web E2E; проверить их отсутствие в production route collection и отсутствие raw cookie/CSRF в логах.
- [x] 4.6 Проверить конкурентные запросы одной сессии и освобождение session-lock до долгих внешних операций; подтвердить отсутствие потери контекста и межпользовательского смешивания.

## 5. Интеграция

- [x] 5.1 Принять app-local web/CMS конфиги в явно выбираемые product dev/prod Compose с HTTPS hosts и отдельной CMS DB; добавить документированную команду полного запуска двух projects и подтвердить отсутствие dev override в prod.
- [x] 5.2 С web-владельцем проверить настоящие браузерные CORS/CSRF/cookie и SSR через два API-экземпляра; подтвердить сохранение сессии при переключении без объявления полного zero-downtime выпуска готовым.
- [x] 5.3 Выполнить PHPStan/CS Fixer/Pest, HTTP/client smoke и интеграции DB/queue/SMTP; передать standalone-команды tooling-владельцу и сохранить фактические результаты.
- [x] 5.4 В одноразовом окружении проверить запуск doubles без продуктовых env/CMS artifact, неизменный состав dependency-only config и сохранность контрольных API/CMS данных после dependency reset; проверить, что обычный product down также сохраняет тома.

Сверка 2026-11-18 в `integration/boilerplate`: full dev/prod Compose config,
согласованные hosts, отдельная CMS DB и отсутствие dev override в prod проверены.
Настоящий Web client/SSR consumer интегрирован; exact SSR session fingerprints,
две реальные API replicas и сохранность сессии после остановки одной проверены.
5.4 закрыт после согласованного full-product CMS restore acceptance 18 ноября:
четыре новых тома сверены с cold inventory до запуска; ready, прежний admin password,
контрольные DB/upload/state, настройки и единственный модуль сохранились отдельно
после dependency reset и обычного product down/up. Предыдущие API persistence
и dependency-only проверки не выдаются за новые CMS результаты. Результаты:
`docs/boilerplate-integration-verification.md`.
