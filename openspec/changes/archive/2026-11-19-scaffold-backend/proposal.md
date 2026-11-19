# Proposal

## Why

Нужен минимальный Symfony runtime с проверяемыми HTTP-ошибками, сессиями и инфраструктурными подключениями. Бизнес-модули должны развиваться внутри согласованного модульного монолита, без заранее созданных пустых слоёв.

## What Changes

- Создать `apps/api`: PHP 8.5, Symfony 8.1, Doctrine ORM/Migrations, PostgreSQL.
- Использовать плоские модули `src/Module/<Name>`, общие `Integration` и `Shared` только по необходимости.
- Подключить Validator/Serializer, HttpClient, Messenger, Mailer, Monolog; подготовить RabbitMQ и существующий SMTP-стенд.
- Реализовать технический OpenAPI-контракт, Problem Details и readiness.
- Настроить server-side сессии в PostgreSQL через `PdoSessionHandler`, cookie для сайта/API, CORS и CSRF.
- Настроить Pest, PHPStan и PHP CS Fixer.
- Не реализовывать аккаунты и бизнес-модули; не выдавать подключение Messenger за реализацию transactional outbox.

## Capabilities

### New Capabilities

- `api-runtime`: запускаемый API-каркас, инфраструктурные подключения и защищённая граница браузерной сессии.

### Modified Capabilities

Нет.

## Impact

`apps/api/`, контейнеры API и worker, PostgreSQL/RabbitMQ и отдельная продуктовая Compose-модель. Технический HTTP-контракт принадлежит `setup-contract-codegen`. Продуктовые Compose-файлы интегрируются одним владельцем; существующий dependency-only стенд и его reset не расширяются на продукт.
