# Proposal

## Why

Frontend и Symfony должны опираться на один проверяемый HTTP-контракт, а не на вручную синхронизируемые типы. Нужен небольшой независимый от Next.js клиент с проверкой ответов во время выполнения.

## What Changes

- Добавить минимальный технический OpenAPI-контракт EventHub и общую модель ошибок Problem Details RFC 9457.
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

`packages/contracts/eventhub/`, регистрация API в Redocly, `packages/api-client/`. Backend реализует согласованный технический контракт, web использует публичные exports клиента. Совместимость Kubb v5 с OpenAPI 3.2 является обязательной входной проверкой, а не допущением.
