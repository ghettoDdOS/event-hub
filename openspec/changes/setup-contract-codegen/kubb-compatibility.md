# Проверка Kubb v5 / OpenAPI 3.2

Исторический отчёт. После этой проверки пользователь 2026-11-17 явно разрешил
переход нового EventHub контракта на OpenAPI 3.1. Решение отражено в proposal,
design, spec и tasks этого change. Результаты ниже относятся только к 3.2;
они не доказывают совместимость 3.1. Задача 1.1 открыта повторно для 3.1,
включая воспроизведение проверки runtime validation вариантов 200/204.

Дата: 2026-11-17. Результат: входной gate не пройден; реализация остановлена
по stop-condition задачи 1.1. Успешная генерация с предупреждением не является
подтверждением корректной runtime validation.

## Контекст

- Worktree: `/home/user/orca/workspaces/event-hub/setup-contract-codegen`.
- Ветка: `feat/setup-contract-codegen`.
- HEAD: `e19bfd7795f56ea92882b498fa54a7a87479a25d`.
- `git merge-base --is-ancestor e19bfd7795f56ea92882b498fa54a7a87479a25d HEAD`: exit 0.
- Пять исходных файлов change перенесены через `apply_patch`; до изменения
  checkbox их содержимое побайтно совпадало с основным checkout.
- Прочитаны все `contextFiles` из `openspec instructions apply`, а также design
  `scaffold-backend` / `scaffold-web` из основного checkout.
- Прочитаны Kubb skills основного checkout:
  `.agents/skills/config/SKILL.md`, `.agents/skills/output/SKILL.md`.

## Документация и версии

Три вызова `npx ctx7@latest library Kubb <query>` вне sandbox вернули Fabric
и/или сторонний FastMCP plugin, а не OpenAPI-генератор Kubb. Подходящего ID не
получено, поэтому `docs` с выдуманным ID не вызывался. Quota-ошибок не было.
Использованы официальный сайт и metadata опубликованных npm packages:

- [Kubb v5 introduction](https://kubb.dev/docs/5.x/introduction).
- [OpenAPI adapter](https://kubb.dev/extensions/kubb-labs/adapter-oas).
- [Fetch plugin](https://kubb.dev/extensions/kubb-labs/plugin-fetch).
- [Zod plugin](https://kubb.dev/extensions/kubb-labs/plugin-zod).
- [Configuration](https://kubb.dev/docs/5.x/reference/configuration).

Официальный сайт заявляет чтение OAS 3.2 адаптером. Это отдельно от поддержки
валидации, которая при реальном запуске оказалась недоступна.

Через `npm view <package> versions --json` выбраны последние опубликованные
стабильные v5 каждого пакета; prerelease/canary и v6 не выбирались.
Плагины имеют независимые версии: попытка запросить `plugin-ts@5.21.1` и
`plugin-zod@5.21.1` вернула E404; это не свидетельство несовместимости OAS.

| Package              | Проверенная версия | Engines / peers                                                                             |
| -------------------- | ------------------ | ------------------------------------------------------------------------------------------- |
| `kubb`               | 5.21.1             | Node >=22.22                                                                                |
| `@kubb/cli`          | 5.21.1             | Node >=22.22; adapter-oas, mcp, studio ровно 5.21.1                                         |
| `@kubb/adapter-oas`  | 5.21.1             | Node >=22.22; dependency `@readme/openapi-parser ^10.0.0`                                   |
| `@kubb/core`         | 5.21.1             | Node >=22.22                                                                                |
| `@kubb/plugin-ts`    | 5.5.5              | Node >=22.22; parser-ts ^5.21.1, typescript >=5.0.0, @typescript/typescript6 ^6.0.2         |
| `@kubb/plugin-fetch` | 5.13.2             | Node >=22.22; peers пусты; extension requires plugin-ts, optional plugin-zod; Kubb >=5.16.0 |
| `@kubb/plugin-zod`   | 5.9.5              | Node >=22.22; zod ^4.0.0                                                                    |

Runtime: Node v26.13.1, Bun 1.4.4. `bun install` во временном каталоге:
exit 0, 96 packages installed. Установлены Zod 4.4.3, TypeScript 7.0.2,
parser-ts/mcp/studio 5.21.1, openapi-parser 10.0.0. Bun не установил peer
`@typescript/typescript6`; typecheck не выполнялся и его успех не заявляется.
Наблюдаемые ниже validation/runtime failures получены при исполнении JS/TS,
независимо от отсутствующего compiler peer.

## Временный smoke

Изолированный каталог: `/tmp/eventhub-kubb32-smoke`. Production workspace и
его lockfile установкой не затронуты. В каталоге оставлены `package.json`,
`bun.lock`, `openapi.yaml`, `kubb.config.ts`, `probe.ts` и generated output
для повторения доказательства в текущем окружении.

Временный input объявляет ровно `openapi: 3.2.0`; одна операция проверяет
cookie apiKey security, nullable `type: [string, 'null']`, строгий object,
response header, варианты 200/204/503, `application/problem+json`, machine code,
request ID и field errors. Это probe, а не согласованный EventHub контракт.

Конфиг: `defineConfig` из `kubb/config`, три плагина TS/Fetch/Zod;
Fetch `validator: 'zod'`; отдельные `types`, `client`, `schemas`; clean только
временного `generated`. Валидация адаптера оставлена включённой.

SHA-256:

```text
52fd972bf73a3b1e44e08ed5fcfc737699c02d00106e8596a607f9d064249d2b  openapi.yaml
b0f747bc73ec1566050f637aabbb38a0d3b6ff5cea59e4dfea092fac2914c3ee  kubb.config.ts
9e4f6dbca8389d607f16efc931e2e3241e28192d08e4c06877fe1c20a928734c  bun.lock
```

Команды выполняются из временного каталога:

| Проверка      | Команда                                                      | Exit | Наблюдение                                                             |
| ------------- | ------------------------------------------------------------ | ---- | ---------------------------------------------------------------------- |
| Установка     | `bun install`                                                | 0    | Точные выбранные v5 установлены                                        |
| Валидация     | `./node_modules/.bin/kubb validate openapi.yaml`             | 1    | OAS 3.2 validator unsupported                                          |
| Генерация     | `KUBB_DISABLE_TELEMETRY=1 ./node_modules/.bin/kubb generate` | 0    | 9 файлов, 4 plugins включая auto barrel, 1 warning `KUBB_INVALID_SPEC` |
| Runtime probe | `bun run probe.ts`                                           | 1    | Неверный успешный ответ принят                                         |

Точное сообщение validator:

```text
The document was not validated: `@readme/openapi-parser` does not support OpenAPI 3.2 yet.
```

Генерация сообщает, что результат может быть неполным или неверным, и предлагает
отключить validation. Этот обход не применялся. Причина подтверждена кодом
установленного `@kubb/adapter-oas/dist/index.js`, `validateDocument`: для
`isOpenApi32(document)` выдаётся `invalidSpec`, а с `throwOnError` — exception.

## Наблюдение runtime validation

Сгенерированы `string | null`, cookie security descriptor и Problem Details
schema с integer bounds и record field errors. Но empty response 204 превращён
в `z.unknown()`, а общая success schema — в union с ним:

```ts
export const getProbeStatus204Schema = z.unknown();
export const getProbeResponseSchema = z.union([getProbeStatus200Schema, getProbeStatus204Schema]);
```

Сгенерированная `getProbe` использует именно эту общую response schema.
`probe.ts` вызывает реальную generated operation через отдельный `createClient`,
подменяя только `globalThis.fetch` на локальные `Response`; внешних запросов нет,
global fetch восстанавливается в finally. `throwOnError: false` позволяет
отдельно наблюдать validation ошибок без исключения на самом HTTP 503.

| Ответ probe                         | Отклонён runtime validator     |
| ----------------------------------- | ------------------------------ |
| 200, корректный nullable success    | Нет                            |
| 200, `value: 42` вместо string/null | **Нет — воспроизведён дефект** |
| 204, пустое тело                    | Нет                            |
| 503, корректный problem             | Нет                            |
| 503, некорректный problem           | Да                             |

Probe завершился exit 1 с сообщением:

```text
FAIL: generated runtime accepted HTTP 200 with value: 42, but OpenAPI requires string|null
```

Это доказательство конкретного дефекта комбинации response variants, а не
утверждение, что все OAS 3.2 конструкции невозможно сгенерировать. Оно вместе
с отказом штатного `kubb validate` не позволяет признать входной gate успешным.
Схемы и generated output вручную не исправлялись; версия OAS не понижалась,
ограничения не удалялись, генератор не заменялся.

## Граница остановки на момент проверки 3.2

Задача 1.1 завершена отрицательным результатом и предписанной остановкой.
Задачи 1.2–4.2 остаются unchecked. Реальный EventHub OpenAPI, Redocly alias,
api-client package, transport, freshness и runtime integration не создавались.
Существующие контракты, root scripts/hooks, foundation и приложения не менялись.
Реальный Symfony smoke по-прежнему требует backend; он не выполнялся.

На момент проверки для продолжения требовалось явное решение о выявленной несовместимости либо
исправленная допустимая связка Kubb v5, прошедшая этот gate. Автоматический
обход проверки или смена версии тогда не были разрешены. Последующее разрешение
перехода на 3.1 зафиксировано в начале отчёта; исправление runtime validation
и успешная проверка новой версии пока не подтверждены.
