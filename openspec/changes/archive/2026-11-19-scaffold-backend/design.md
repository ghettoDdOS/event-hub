# Design

## Context

PHP-приложения отсутствуют; общий Compose пока содержит только дублёры/SMTP/Toxiproxy. Версии PHP 8.5/Symfony 8.1 заданы ТЗ, их совместимость с Composer-пакетами должна быть доказана. См. `proposal.md` и OPS/SEC requirements foundation.

## Goals / Non-Goals

**Goals:** запускаемый модульный монолит, безопасная session/HTTP-граница, проверки на реальной инфраструктуре.

**Non-Goals:** бизнес-регистрация, оплата, каталог PostgreSQL, SSO CMS, access/refresh-токены, Redis и готовая реализация transactional outbox.

## Decisions

### Стек и ownership

`apps/api`: PHP 8.5, Symfony 8.1, Doctrine ORM/Migrations, Validator/Serializer, HttpClient, Messenger AMQP, Mailer, Monolog, Symfony Security/CSRF, Pest, PHPStan с Symfony/Doctrine extensions, PHP CS Fixer. Зафиксировать совместимые версии в app-local composer.lock; проверка PHP/Pest/PHPUnit/extensions - первый шаг, не молчаливый downgrade.

Выбор для базового runtime - PHP-FPM с явным HTTP reverse proxy, без long-running worker mode для HTTP. Это инженерное предложение для простого жизненного цикла; Messenger работает отдельным процессом.

```text
src/Module/<Name>/
  Controller/
  Dto/
  Entity/
  Repository/
  Service/
  Provider/
src/Integration/
src/Shared/
tests/Unit/
tests/Integration/
tests/Http/
```

Создавать только реально нужные каталоги. Контроллер вызывает сервис; межмодульное обращение идёт через явный публичный интерфейс, не чужой Repository. Не вводить обязательные Domain/Application/Infrastructure или абстрактный общий Repository.

### HTTP

Реализовать технические операции из нового EventHub OpenAPI, а не создавать второй контракт в README. Liveness не обращается к БД/очереди и не стартует сессию. Readiness проверяет необходимые подключения и состояние миграций с ограниченным временем ожидания, возвращая только безопасный итог.

Один обработчик ошибок сериализует RFC 9457 и расширения по OpenAPI. Request ID валидируется/создаётся на границе и связывает ответ с Monolog; cookie, CSRF, Authorization, DSN и raw request bodies не логируются.

### Сессии и домены

Использовать `PdoSessionHandler` PostgreSQL, отдельную таблицу через Doctrine migration и документированную scheduled CLI-очистку просроченных сессий. Не полагаться только на случайную PHP garbage collection. Параметры session lifetime и очистки конфигурируются; данные сериализации и secret совместимы между экземплярами релиза.

```text
web: eventhub.<my_domain>.<zone>
api: api.eventhub.<my_domain>.<zone>
cms: cms.<my_domain>.<zone>
cookie domain: eventhub.<my_domain>.<zone>
```

HTTPS cookie: HttpOnly, Secure, SameSite=Lax, Path=/; имя не использует `__Host-`, несовместимый с Domain. Не задавать cookie для `<my_domain>.<zone>`. Host-local dev и отдельный HTTPS multi-host acceptance настраиваются явно, без ослабления production cookie.

Оба API-экземпляра используют одну session table. Проверить параллельные запросы и не удерживать session-lock на долгих сетевых операциях. Переход на новый релиз не должен требовать локальных session files.

### CORS и CSRF

Использовать штатные Symfony средства и готовую поддерживаемую CORS-интеграцию; не писать собственный CORS framework. Разрешать только точный настроенный origin сайта с credentials, необходимыми методами и заголовками; `Vary: Origin`. Preflight не требует сессии. CMS-origin не включается автоматически.

Для изменяющих browser-запросов - synchronizer CSRF token, связанный с сессией, передаваемый заголовком по OpenAPI, и проверка доверенного Origin. Получение токена создаёт/использует нужную сессию и имеет no-store. CORS/SameSite не считаются заменой CSRF. Webhooks будущих интеграций будут иметь отдельную аутентификацию и точечные правила, не глобальное отключение защиты.

### Зависимости и границы объёма

Backend change владеет отдельной продуктовой Compose-моделью: `compose.product.yaml` и явно выбираемые `compose.product.dev.yaml`/`compose.product.prod.yaml`. Она добавляет PostgreSQL и RabbitMQ с томами/healthchecks и включает app-local web/CMS настройки после поставки их владельцами. Существующие `compose.yaml`, `compose.override.yaml` и `compose.prod.yaml` остаются моделью ровно пяти внешних зависимостей и трёх их томов; тестовый harness и `scripts/dependencies.sh` продолжают выбирать только эти файлы.

Продукт имеет отдельное явное project name, не совпадающее с dependency project, и собственные volumes без общих явных volume names. API/worker подключаются к сети dependency-стенда как external network, как уже описано в `docs/dependencies.md`; СУБД продукта остаются в его внутренней сети. Новая команда полного запуска сначала поднимает зависимости, затем продукт с явным набором `-f`; reset дублёров не выбирает продуктовые файлы и не удаляет API/CMS volumes. Доступ к Docker для тестов остаётся тем же, новые продуктовые секреты и CMS artifact для doubles-suite не требуются.

CMS использует собственную СУБД/учётные данные, не API PostgreSQL. Не подключать frontend к БД. Продуктовые down и destructive reset - отдельные явные команды; обычный down сохраняет данные. Автообнаруживаемый dev override не должен попадать в prod.

Mailer использует существующий `smtp` через Toxiproxy; Messenger имеет техническую очередь, worker и корректное завершение процесса. Технический smoke не обещает атомарность DB+broker: при появлении бизнес-записей требуется отдельный durable outbox/relay change. Подключения CMS/payment/partner готовятся через env/HttpClient, но SDK-обёртки бизнес-провайдеров не создаются заранее.

Unleash сохраняется как требование отдельного сервиса с отдельной БД; его полноценная интеграция флагов относится к следующему интеграционному change, не считается выполненной установкой HTTP-клиента.

### Проверки

Pest: unit без ядра, integration на выделенной PostgreSQL DB, HTTP через Symfony test kernel. Сессионные и CSRF-fixtures загружаются только в test-окружении; production route collection не содержит тестовых инструментов.

PHPStan - максимальная практически поддерживаемая строгая конфигурация без исходного baseline ошибок собственного кода. CS Fixer имеет отдельные fix/check команды. Команды Composer доступны через app-local workspace scripts для hooks. Не подменять PostgreSQL SQLite.

## Risks / Trade-offs

- Cookie доступна всем поддоменам `eventhub.<my_domain>.<zone>`: эту зону держать доверенной; CMS размещена соседним host.
- Ограничение session-lock может сериализовать запросы пользователя: короткие сессии и проверка конкуренции.
- Параллельные changes затрагивают продуктовый Compose: одна интеграционная очередь, app-local файлы остальных владельцев; dependency-only модель не расширяется.
- Доступность демоверсии CMS не должна блокировать unit/HTTP API suites: зависимость CMS появляется только в целевых интеграционных suites.

## Migration Plan

Новая команда полного запуска поднимает dependency project, затем отдельный product project; применить миграцию session table до API/worker readiness. Установка пакетов и миграции не запускаются скрытно на каждом HTTP-запросе. На откате не удалять БД/тома; миграцию сессий откатывать только явно на одноразовом окружении. Проверить неизменный состав dependency-only модели, запуск doubles без CMS и сохранность продуктовых контрольных данных после dependency reset.
