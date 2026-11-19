# API

Дополняет корневой `AGENTS.md`. Здесь PHP 8.5, Symfony 8.1, Doctrine/PostgreSQL,
RabbitMQ/Messenger, Mailer, Pest 5, PHPStan level max и CS Fixer.
Точные зависимости — в `composer.json` и `composer.lock`.

## Архитектура

- `src/Module/<Name>/` — плоские функциональные модули: Controller, Service,
  Entity, Repository, DTO, Provider по необходимости. Не создавай пустые слои
  Domain/Application/Infrastructure и общий абстрактный Repository.
- Контроллеры — HTTP adapters; правила и orchestration — в сервисах.
  Межмодульные обращения идут через явный публичный интерфейс, не чужой Repository.
- `src/Shared/` — общие HTTP/session/logging средства;
  `src/Integration/` — внешние подключения и messaging.
- Соблюдай `declare(strict_types=1)`, явные типы и constructor injection.
  Следуй существующим `final`/`readonly` классам, не ослабляй PHPStan suppressions.
- Используй Doctrine Migrations; не заменяй миграцию `schema:update --force`.
  Изменения схемы проверяй на отдельной БД, включая откат, когда он применим.
- Messenger сейчас обслуживает техническую очередь без retries. Это не атомарный
  DB+broker commit; бизнес-надежность требует отдельного outbox/relay решения.

## HTTP и сессии

Source of truth — `../../packages/contracts/eventhub/openapi/openapi.yaml`.
Ошибки — `application/problem+json` по Problem Details с `code`, `requestId` и
field errors согласно контракту. Не переноси `{error, details}` из БЧП.
Публичный ответ и логи не должны раскрывать exception text, DSN или credentials.

Сессии хранятся в PostgreSQL через PdoSessionHandler; Redis/JWT/Better Auth здесь нет.
`eventhub_session` и CSRF context не означают реализованную идентификацию аккаунта.
Browser mutations требуют согласованных Origin и CSRF; CORS разрешает точный
Web origin с credentials, не wildcard. Не ослабляй Secure cookie для HTTP smoke.
CMS имеет собственную сессию и не входит в область EventHub cookie.

Liveness не обращается к зависимостям и не создаёт сессию. Readiness имеет
ограниченное ожидание и безопасный итог. Освобождай session lock перед долгим I/O;
повторно открытую/изменённую сессию сохраняй до такой операции.
Fixture controllers доступны только в `APP_ENV=test` и не входят в production image.

## Команды

Из корня репозитория, PHP только в Docker:

```sh
bash apps/api/bin/runtime.sh composer install --no-interaction --prefer-dist
bash apps/api/bin/runtime.sh php bin/console cache:warmup --env=dev
bun run --cwd apps/api lint
bun run --cwd apps/api format:check
bun run --cwd apps/api test:unit
bun run --cwd apps/api test:isolated
```

Wrapper использует локальный image `eventhub-scaffold-backend-php:8.5.12`
или явный `API_IMAGE`, а также `API_ENV_FILE`/`API_DOCKER_NETWORK` при необходимости.
Подготовка образа и остальные команды — в `README.md`.
Не применяй `--ignore-platform-reqs`.
PHPStan требует свежий dev container XML. `test`/`test:http` пересобирают prod cache;
не запускай команды, изменяющие один `var/cache`, параллельно.

## Тесты и приёмка

- Pest: `tests/Unit`, `tests/Integration`, `tests/Http`; расширения Symfony TestCase
  централизованы в `tests/Pest.php`. Следуй функциональному стилю соседних тестов.
- Новое поведение проверяй через публичный интерфейс или HTTP, баг — регрессией.
- Integration/HTTP меняют session/migration metadata. Используй выделенную
  `TEST_DATABASE_URL`, никогда product DB. Полный безопасный путь —
  `test:isolated`: собственные Compose projects, DB/SMTP, миграции и tooling.
- Изменение API требует OpenAPI lint и client generation/freshness по корневым правилам.
- Compose/runtime изменения проверяются `test-product-config.sh`,
  `test-product-preflight.sh`, `test-product-smoke.sh`; реальная Web/API HTTPS
  граница — `test-product-https.sh` (скрипты в `bin/`).
- Product и dependency projects независимы. Общая full-модель подключает CMS
  только с согласованным полным restore set. Не вызывай installer/reset
  автоматически и не используй живые тома другого project.

Минимум для PHP-правки: format-check, PHPStan и релевантные Pest suites.
HTTP smoke не доказывает cookie policy браузера, а HTTPS runner без CMS —
полную CMS acceptance. Подробнее: `README.md` и корневой `docs/development.md`.
