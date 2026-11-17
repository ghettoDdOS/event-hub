# Tasks

## 1. Контракт и совместимость

- [ ] 1.1 Проверить официальные Kubb v5 packages/engine/peer dependencies и генерацию используемых OpenAPI 3.2 конструкций на минимальном временном примере; сохранить конкретные результаты и остановиться при несовместимости без скрытой смены версии контракта.
- [ ] 1.2 Через навык openapi описать технический EventHub API, cookie/CSRF и RFC 9457 extensions в `packages/contracts/eventhub/openapi`; подключить root в существующий Redocly и подтвердить lint всех трёх API.
- [ ] 1.3 Согласовать технические operations с backend/web через сам OpenAPI, без Markdown-копии payload/path table; подтвердить наличие контрактов liveness/readiness/CSRF и неизменность контрактов дублёров.

## 2. Пакет и генерация

- [ ] 2.1 Создать `packages/api-client` с локальным tsconfig, exports и TypeScript-конфигом Kubb v5 для types/Fetch/Zod; подтвердить установку зависимостей и typecheck.
- [ ] 2.2 Сгенерировать и отформатировать output в отдельной generated-зоне, не затрагивая transport; подтвердить повторный запуск без diff и отсутствие Next.js imports в пакете.
- [ ] 2.3 Добавить read-only `generate:check` через временный output с проверкой списка файлов и содержимого; подтвердить успех на свежем output и отказ при изменении/удалении/добавлении generated-файла.
- [ ] 2.4 Документировать только команды генерации, границы generated/manual и публичное использование пакета в его README; воспроизвести команды из package cwd.

## 3. Транспорт

- [ ] 3.1 Реализовать явные browser/server настройки fetch, credentials/headers/AbortSignal без глобального per-user состояния; проверить Vitest-тестами параллельных сессий и отсутствие утечки cookie на redirect.
- [ ] 3.2 Подключить generated Zod validation в исполняемый путь клиента; покрыть корректный ответ, неправильную схему, невалидный JSON/Content-Type и предусмотренный empty response, подтвердить unit-suite.
- [ ] 3.3 Реализовать различимые ошибки Problem Details/network/abort/schema и отсутствие автоматического retry записи; проверить сохранение machine code/field errors/request ID и отсутствие raw secrets в ошибке.
- [ ] 3.4 Передать exports и transport-интерфейс web-владельцу; проверить независимый TS-consumer без Next.js runtime.

## 4. Интеграция

- [ ] 4.1 После поставки технического Symfony API выполнить клиентский smoke реальных liveness/readiness/CSRF responses и подтвердить runtime validation.
- [ ] 4.2 Подключить package-команды к quality change и проверить format/lint/typecheck/unit, Redocly и generate:check; не добавлять тесты, вручную повторяющие структуру OpenAPI.
