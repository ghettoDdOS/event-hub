# API Runtime

PHP 8.5 / Symfony 8.1, PHP-FPM и отдельный nginx. Версии пакетов фиксирует
собственный `composer.lock`. Плоские модули находятся в `src/Module`, общие
HTTP/session средства в `src/Shared`, транспортные подключения в `src/Integration`.
Бизнес-модулей, аутентификации аккаунтов, outbox и Unleash здесь пока нет.

HTTP source принадлежит `setup-contract-codegen`:
`packages/contracts/eventhub/openapi/openapi.yaml`, alias `eventhub@v1`,
OAS 3.1.1 по решению пользователя. Границы описаны в его `coverage.md`.
Wire-описания не дублируются в этом README; generated output вручную не меняется.

## Изолированная Проверка

Из корня checkout, нужны Docker Compose v2, Bash, curl, jq, rg и доступ к Docker:

```sh
bash apps/api/bin/test-product-config.sh
bash apps/api/bin/test-isolated.sh
bash apps/api/bin/test-product-smoke.sh
```

Первый скрипт проверяет явно выбранные dev/prod модели. Второй создаёт уникальные
product/dependency projects, отдельную PostgreSQL `eventhub_test`, применяет,
откатывает и повторно применяет миграцию, запускает Pest, dev/prod cache,
PHPStan, CS Fixer и отрицательные tooling fixtures. SMTP outage переключается
только в собственном Toxiproxy этого прогона. Третий собирает production image
без dev-пакетов, поднимает настоящие FPM/nginx/worker, проверяет HTTP и сохранение
двух продуктовых томов после обычного down. Каждый скрипт удаляет только свои
одноразовые контейнеры, сети и тома; никакие общие reset не вызываются.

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

Сейчас продуктовая модель включает только API/worker/nginx/PostgreSQL/RabbitMQ.
Web/CMS и общий HTTPS edge подключаются последовательно после приёмки app-local
конфигов их владельцев. CMS не использует API PostgreSQL.

Подготовить отдельный ignored `PRODUCT_ENV_FILE` по `.env.product.example`.
Обязательны согласованные `APP_SECRET`, `POSTGRES_PASSWORD`, `DATABASE_URL`,
`RABBITMQ_PASSWORD`, `MESSENGER_TRANSPORT_DSN`, `WEB_ORIGIN`,
`SESSION_COOKIE_DOMAIN`, `CMS_API_URL`, `DEPENDENCY_NETWORK`. Пароли в DSN
должны соответствовать сервисам, специальные символы должны быть URL-encoded.
`TEST_DATABASE_URL` задаётся отдельно для тестов и никогда не указывает на product DB.
`MAILER_DSN`, `GATEWAY_API_URL`, `PARTNER_API_URL` задают внешние подключения.
`APP_SECRET` и session serialization должны быть совместимы между репликами.

```sh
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

`up` сначала запускает отдельный dependency project, затем собирает runtime,
ожидает PostgreSQL/RabbitMQ, устанавливает dev dependencies только в dev,
применяет миграции и запускает API/worker/nginx. `API_HTTP_PORT` задаётся в
product env; по умолчанию URL `http://127.0.0.1:8083`.
Для prod явно выбрать `MODE=prod`: dev override не загружается, исходники
не bind-mounted, API/worker работают non-root с read-only root и tmpfs.
Production image получает настройки из окружения, без `.env` внутри образа.
Cookie остаётся Secure и на loopback HTTP; это не настройка браузерного dev.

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

Проверки двух PHP-процессов не заменяют browser/SSR acceptance двух релизов.
Остаются HTTPS hosts, настоящий web client, изоляция CMS cookie в браузере,
полная web/CMS Compose-интеграция и сохранность контрольных API/CMS данных
после dependency reset. Техническая очередь не даёт гарантии атомарного DB+broker
commit; для бизнес-записей нужен отдельный durable outbox/relay change.
