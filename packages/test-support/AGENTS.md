# Тестовая оснастка

Дополняет корневой `AGENTS.md`. Общие TypeScript helpers для integration/smoke
dependency-стенда, не runtime библиотека продукта.

## Изоляция — обязательный контракт

- `startEnvironment` создаёт уникальный `eventhub-test-*` project, temporary env/config
  и случайные loopback-порты. Не используй операторский `.env` или соседний runtime.
- Регистрируй cleanup до запуска ресурсов; ошибка подготовки тоже должна
  освобождать только ресурсы этого теста.
- Не допускай наследования чужих GATEWAY/PARTNER/MAIL/SMTP/TOXIPROXY/COMPOSE settings.
  Isolation должна сохраняться после тестового `make reset` и пересоздания env.
- После port remapping/restart обновляй URL через helper; не хардкодь опубликованные порты.
- Webhook receiver запускается контейнером в сети теста.
  Не используй host callback, host.docker.internal или firewall changes как prerequisite.
- Chaos: спокойный baseline, принудительные rate 0/1 и восстановление прежнего
  профиля в `finally`/cleanup; случайный успех не доказывает правильность.
- Для ожиданий используй bounded polling с понятным timeout, не бесконечный retry.
- `fixtures/*.mts` запускаются Node с native TS stripping; только стираемые types,
  без TS-loader, обязательного bundler или внешних runtime-пакетов.
- Не логируй реальные credentials, cookies или payload с персональными данными.
  Встроенные test credentials не являются production defaults.

## Проверки

Из корня:

```sh
bun run --cwd packages/test-support typecheck
bun run test:integration
make smoke
```

Собственного `test` script сейчас нет: поведение проверяется через потребителей
в `apps/*/tests` и `infra/tests`. Запускай соответствующие integration tests;
для изменения lifecycle/isolation нужен широкий прогон.
Docker обязателен. Cleanup при SIGKILL не гарантируется: остатки удаляются
только после проверки точного имени собственного project.
Подробнее — `../../docs/dependencies.md`.
