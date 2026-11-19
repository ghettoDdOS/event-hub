# Proposal

## Why

Frontend и Symfony должны опираться на один проверяемый HTTP-контракт, а не на вручную синхронизируемые типы. Нужен небольшой независимый от Next.js клиент с проверкой ответов во время выполнения.

## What Changes

- Добавить минимальный технический OpenAPI 3.1.x контракт EventHub и общую модель ошибок Problem Details RFC 9457.
- Подключить контракт к существующему Redocly без дублирующей Markdown-документации API.
- Создать `packages/api-client`: Kubb v5, TypeScript types, Fetch client, Zod schemas.
- Разделить генерируемые файлы и рукописный транспорт; поддержать явные browser/server настройки без глобальной пользовательской сессии.
- Коммитить generated output и проверять воспроизводимость генерации.
- Не добавлять TanStack Query, бизнес-endpoints, Faker/MSW или кодогенерацию для PHP.

## Capabilities

### New Capabilities

- `api-client`: контракт EventHub, генерируемый клиент, проверка ответов и безопасные настройки транспорта.

### Modified Capabilities

Нет: контракты payment-gateway и partner-api сохраняют существующее поведение.

## Impact

`packages/contracts/eventhub/`, регистрация API в Redocly, `packages/api-client/`. Backend реализует согласованный технический контракт, web использует публичные exports клиента. По явному решению пользователя от 2026-11-17 новый EventHub контракт использует OpenAPI 3.1.x вместо 3.2; контракты дублёров остаются на 3.2. Совместимость Kubb v5 с выбранной точной версией OpenAPI 3.1.x является обязательной входной проверкой, а не допущением. Результаты предыдущей проверки 3.2 сохранены в `kubb-compatibility.md`.
