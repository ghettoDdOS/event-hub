# Повторная проверка Kubb v5 / OpenAPI 3.1

Последующее решение: пользователь явно разрешил продолжить с отдельными generated
Zod-схемами по HTTP-статусу в рукописном transport. Ниже сохранена история
первоначального отказа; актуальный результат этого решения приведён в конце.

Дата: 2026-11-17. Выбранная точная версия нового EventHub контракта:
**OpenAPI 3.1.1**. Входной gate снова не пройден: проблема штатного validator
3.2 снята, но дефект runtime validation вариантов 200/204 воспроизведён на 3.1.1.
Согласно задаче 1.1 реализация остановлена до создания реального контракта.

## Источники и окружение

Работа выполнялась в `feat/setup-contract-codegen`, worktree
`/home/user/orca/workspaces/event-hub/setup-contract-codegen`.
`git merge-base --is-ancestor e19bfd7795f56ea92882b498fa54a7a87479a25d HEAD`
завершился exit 0. Прочитаны все contextFiles после новых list/status/apply.

Context7 вне sandbox:

1. `npx ctx7@latest library OpenAPI "OpenAPI 3.1 latest patch version JSON Schema nullable type array"`
   — найден официальный `/oai/openapi-specification`, indexed version 3.1.1.
2. `npx ctx7@latest docs /oai/openapi-specification/3.1.1 "OpenAPI 3.1.1 document openapi version field Schema Object null type array and responses without content"`
   — exit 0, но snippets ссылались на старые 3.0 документы внутри репозитория.
   Они не использовались для вывода о nullable semantics 3.1.

Версия и JSON Schema 2020-12 semantics проверены непосредственно по
[официальной спецификации 3.1.1](https://spec.openapis.org/oas/v3.1.1.html),
sections 4.4 и 4.8.24. Выбранная 3.1.1 не объявляется самой новой patch-версией.
Quota-ошибок не было.

Повторно прочитаны Kubb config/output skills в основном checkout. Metadata
установленных пакетов повторно проверена; версии и engine/peer requirements
совпадают с таблицей исторического `kubb-compatibility.md`:

- Kubb/core/cli/adapter-oas 5.21.1;
- plugin-ts 5.5.5, plugin-fetch 5.13.2, plugin-zod 5.9.5;
- Zod 4.4.3, TypeScript 7.0.2;
- Node v26.13.1, Bun 1.4.4.

Compiler peer `@typescript/typescript6` по-прежнему отсутствует; typecheck не
выполнялся и не заявляется. Это не причина runtime failure: тест исполнялся
через Bun и дошёл до реального вызова generated operation.

## Воспроизведение

Отдельный временный каталог: `/tmp/eventhub-kubb31-smoke`. Через `apply_patch`
перенесены package.json, bun.lock, config, input и runtime probe предыдущего
smoke. В input изменена только строка `openapi: 3.2.0` на `openapi: 3.1.1`.
Имя временного package осталось прежним, оно не влияет на генерацию.
Установка использует прежний frozen lockfile. Реальный workspace lockfile
не затронут. Временные файлы сохранены для повторения в текущем окружении.

Команды из `/tmp/eventhub-kubb31-smoke`:

| Gate               | Command                                                                   | Exit | Evidence                                                 |
| ------------------ | ------------------------------------------------------------------------- | ---- | -------------------------------------------------------- |
| Установка          | `bun install --frozen-lockfile`                                           | 0    | 96 packages installed, те же точные версии               |
| Validator          | `KUBB_DISABLE_TELEMETRY=1 ./node_modules/.bin/kubb validate openapi.yaml` | 0    | 1 specification validated                                |
| Генерация          | `KUBB_DISABLE_TELEMETRY=1 ./node_modules/.bin/kubb generate`              | 0    | 9 files, 4 plugins включая auto barrel, без warnings     |
| Runtime validation | `bun run probe.ts`                                                        | 1    | Неверный ответ 200 принят                                |
| Сравнение output   | `diff -rq /tmp/eventhub-kubb32-smoke/generated generated`                 | 0    | Все generated файлы побайтно совпадают с результатом 3.2 |

SHA-256 inputs:

```text
c0019fee8aa60b9aea1e33f68b9915f5f489016d5066dc6529c2ad46c40683af  openapi.yaml
b0f747bc73ec1566050f637aabbb38a0d3b6ff5cea59e4dfea092fac2914c3ee  kubb.config.ts
9e4f6dbca8389d607f16efc931e2e3241e28192d08e4c06877fe1c20a928734c  bun.lock
3207fdedececb97dfc6bc324af097a64bfc79668e4df8720853e21668aa35212  probe.ts
```

## Дефект и граница вывода

Реальная generated operation вызывается с отдельным `createClient`,
`validator: 'zod'` и `throwOnError: false`. Подменён только fetch, который
возвращает локальные Response; сеть не используется, fetch восстанавливается.

Наблюдения совпадают с предыдущим smoke: корректные nullable 200, empty 204
и Problem Details 503 принимаются; некорректный Problem Details отклоняется;
**некорректный 200 принимается**. Probe завершён exit 1:

```text
FAIL: generated runtime accepted HTTP 200 with value: 42, but OpenAPI requires string|null
```

В `generated/schemas/getProbeSchema.ts` empty response сгенерирован как
`z.unknown()`, и общая success schema — union этой схемы со схемой 200.
`generated/client/getProbe.ts` передаёт общую schema в runtime без выбора
схемы по HTTP status. Поэтому наличие empty response разрешает любое тело
другого успешного статуса. Это воспроизведённый дефект конкретной комбинации,
а не утверждение о невозможности любого клиента на OAS 3.1.

Generated output не редактировался, validation не отключалась, варианты
response и ограничения input не удалялись, версии генератора не менялись.
Проверка тела по статусу в рукописном transport с generated status schemas
могла бы быть отдельным решением, но здесь не выдаётся за успешную работу
исходной связки и не реализуется поверх предписанного stop-condition.

## Итог

Задача 1.1 завершена проверкой и документированным отрицательным результатом.
Новый целевой patch — 3.1.1; совместимость runtime пока не подтверждена.
1.2–4.2 остаются unchecked. Реальный OpenAPI/Redocly alias, package, exports,
transport и integration не поставлены. Для продолжения требуется решение
о выявленном дефекте runtime validation или проверенная исправленная связка
Kubb v5; автоматический обход не применён.

## Одобренная проверка по статусу

После явного разрешения пользователя изменён только временный `probe.ts`:
из generated runtime импортирован `defaultTransport`, а отдельный client
получил transport, вызывающий его и выбирающий generated status200/status503
schema по `result.status`. Для 204 проверяется `undefined`.
Generated output не менялся; `validator: 'zod'` сохранён.

`bun run probe.ts` из `/tmp/eventhub-kubb31-smoke`: exit **0**.
Корректные 200/204/503 приняты, неверные 200/503 отклонены. Именно эта
проверка по статусу, дополненная контролем media type, пустого тела и безопасными
ошибками, должна входить в публичный transport. Исходный upstream-дефект не
объявляется исправленным. Разрешён переход к реализации с этой границей.
