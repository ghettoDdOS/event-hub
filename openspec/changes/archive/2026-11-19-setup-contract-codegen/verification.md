# Проверка реализации

Дата: 2026-11-17. Worktree: `feat/setup-contract-codegen`.
Обязательный базовый коммит `e19bfd7795f56ea92882b498fa54a7a87479a25d`
присутствует в истории (`git merge-base --is-ancestor`, exit 0).
Работа не переносилась в основной checkout. До разрешённого пользователем
checkpoint implementation-коммиты не создавались. Push и merge-коммиты
не выполнялись; синхронизация общей базы была только fast-forward.
Последующий локальный checkpoint описан в конце отчёта.

## Поставлено

- Новый многофайловый EventHub OpenAPI 3.1.1 и coverage требований,
  зарегистрированный как `eventhub@v1`. Контракты дублёров не изменены.
- Независимый пакет `@eventhub/api-client`: точные версии Kubb v5,
  локальный tsconfig, Fetch/types/Zod, публичные exports и README.
- Проверка отдельных generated схем по HTTP-статусу в исполняемом transport,
  явный browser/server контекст, безопасные ошибки, отсутствие retry записи.
- Read-only freshness через временную генерацию. Проверяется полный список
  и содержимое, включая скрытый `.kubb/` и лишние untracked-файлы.

## Воспроизводимые проверки

Из корня worktree:

| Команда                                                                                     | Результат                                  |
| ------------------------------------------------------------------------------------------- | ------------------------------------------ |
| `bun install --frozen-lockfile`                                                             | exit 0, lockfile не изменён                |
| `bun run typecheck`                                                                         | exit 0, все workspace и root/infra tooling |
| `bun run fmt:check`                                                                         | exit 0                                     |
| `bunx openspec validate setup-contract-codegen --strict`                                    | exit 0                                     |
| `git diff --check`                                                                          | exit 0                                     |
| `git diff --exit-code -- packages/contracts/payment-gateway packages/contracts/partner-api` | exit 0                                     |

Из `packages/contracts`:

| Команда                                                                                                         | Результат                                              |
| --------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------ |
| `./node_modules/.bin/redocly check-config`                                                                      | exit 0                                                 |
| `bun run lint`                                                                                                  | exit 0, все три API; прежние 17 ignored не расширялись |
| `./node_modules/.bin/redocly bundle eventhub@v1 --output /tmp/eventhub-contract-codegen-bundle.json --ext json` | exit 0                                                 |

Из `packages/api-client`, все команды README:

| Команда                  | Результат                                                     |
| ------------------------ | ------------------------------------------------------------- |
| `bun run generate`       | exit 0, штатная validation и генерация 23 файлов без warnings |
| `bun run generate:check` | exit 0                                                        |
| `bun run typecheck`      | exit 0                                                        |
| `bun run test:unit`      | exit 0, 40 тестов в трёх файлах                               |
| `bun run fmt:check`      | exit 0                                                        |

Два последовательных `generate` также проверены побайтными снимками всего
generated output и manual transport: результат идентичен, manual не изменён.
В `generation.test.ts` реальный генератор запускается в изолированных временных
копиях: свежий output принят; изменение, удаление и добавление скрытого файла
отклонены без исправления dirty source. Повторная генерация сохраняет manual.
В sandbox запуск вложенного Bun из Vitest дал `spawnSync bun EPERM`;
тот же suite вне sandbox проходит. Это не пропуск и не отключение теста.

`tests/consumer.ts` дополнительно скомпилирован как отдельный consumer в
`/tmp/eventhub-independent-consumer`, с package link через `node_modules`
и без Next.js:

```sh
./node_modules/.bin/tsc --ignoreConfig --noEmit --strict --skipLibCheck \
  --module ESNext --moduleResolution Bundler --target ES2023 \
  --lib ES2023,DOM,DOM.Iterable --types node \
  /tmp/eventhub-independent-consumer/consumer.ts
```

Exit 0. Imports Next.js в пакете отсутствуют. Дополнительный временный native
HTTP probe (`bun run /tmp/eventhub-native-transport-probe.ts`, exit 0)
проверил три операции, отклонение неверного тела, параллельные cookie,
отмену во время чтения ответа и redirect на второй loopback-сервер.
Второй сервер не получил ни одного запроса. Это fixture, не Symfony smoke.

## Уточнение Cache-Control

Backend подтвердил согласование технических операций и сообщил фактический
стандартный заголовок Symfony. Три новых transport-теста сначала воспроизвели
отказ прежнего `const: no-store`. После изменения только source OpenAPI и
штатной регенерации весь package suite прошёл.

Source требует самостоятельную директиву no-store, разрешая безопасные
сопутствующие директивы в любом порядке и регистре. Отсутствие директивы,
похожая подстрока, quoted value, public, положительный max-age и
must-understand отклоняются. Ручного дублирования regex в transport нет.
Стандартную обработку заголовка Symfony менять не требуется.

## Общий Suite

Полный `bun run test` выполнен вне sandbox до расширения Cache-Control
регрессий: **79 passed, 1 failed**, 13 test files, около 352 секунд.
Не прошёл существующий интеграционный тест
`apps/payment-gateway/tests/webhooks.test.ts`:
`host callback address is reachable from the gateway container`.
Сообщение: timeout host webhook `172.17.0.1:38551`; проверить host firewall.
Этот исход не объявляется доказанно устранённым или регрессией API-клиента.
Gateway, harness и настройки firewall не менялись.
После исправления Cache-Control локальный пакет повторно проверен полностью.

## Реальный Symfony Client Smoke

2026-11-17 выполнен `bun run /tmp/eventhub-symfony-client-smoke.ts` против
предоставленного backend-владельцем стенда `http://127.0.0.1:33547`: **exit 0**.
Использован публичный `createServerClient` этого worktree с native fetch,
без подмены responses, fixtures, ручных схем или отключения generated validation.

Проверены `getLiveness`, `getReadiness`, `getCsrfContext` и повторный
`getCsrfContext` с явно переданной текущей session cookie. Фактические статусы
четырёх запросов: **204, 200, 200, 200**. Все ответы приняты штатным transport,
включая проверку generated схем по статусу, media type, тела и response headers.
Во всех ответах присутствовал `X-Request-ID`. Фактический CSRF Cache-Control:
`max-age=0, must-revalidate, no-store, private`.

Стартовые запросы не передавали cookie. Backend выдал session cookie с
`Secure`, `HttpOnly`, `SameSite=Lax`; следующий запрос явно передал её через
server-конфигурацию и получил валидный CSRF response. Сырые cookie/token,
response body и исходные сетевые ошибки не выводились.

Первый запуск внутри sandbox дал `network`; запросы прошли после разрешённого
запуска вне sandbox. В промежуточной версии временного probe было лишнее
требование побайтного равенства CSRF token между запросами: три исходные
операции уже проходили, но эта дополнительная проверка не прошла.
Документация Symfony, полученная через Context7 (`/symfony/symfony-docs`,
`security/csrf.rst`, раздел compression side-channel attacks), подтверждает
случайную маску токена. Равенство wire token не требуется source OpenAPI;
probe исправлен, backend и клиент не менялись. Финальный запуск всех четырёх
запросов прошёл.

Это transport/client smoke, не HTTPS browser acceptance, не проверка CORS
и не доказательство серверной CSRF-проверки изменяющих операций.
Состояние readiness 503 не провоцировалось: зависимости не останавливались.
Project `eventhub-api-product-jolwxlch` и deps
`eventhub-api-product-jolwxlch-deps` не сбрасывались и не изменялись.
Выполнялись только контрактные GET к указанному стенду; обычное создание
guest session является поведением CSRF-операции.

### Независимый Node Fetch Smoke

2026-11-17 отдельно прочитаны backend-owned
`apps/api/bin/test-client-smoke.sh` и `apps/api/tooling/client-smoke.mjs`,
затем независимо выполнена предоставленная команда из cwd
`/home/user/orca/workspaces/event-hub/scaffold-backend`:

```sh
API_SMOKE_ORIGIN=http://127.0.0.1:33547 \
API_CLIENT_ENTRY=/home/user/orca/workspaces/event-hub/setup-contract-codegen/packages/api-client/src/index.ts \
bash apps/api/bin/test-client-smoke.sh
```

Результат **exit 0**, Node **v26.13.1**. Скрипт собрал временный Node-target
bundle нашего публичного entry в `/tmp` и удалил его после завершения.
Исходники backend, клиента, generated output и lockfile не менялись.
Никакие ресурсы стенда не перенастраивались.

Прошли liveness/readiness, browser-конфигурация CSRF и SSR CSRF с повторным
использованием выданной cookie. Для browser-конфигурации проверены
`credentials: include`, `cache: no-store`, echo `X-Request-ID` и фактические
credentialed CORS headers. Для SSR проверены `credentials: omit`, передача
только текущей session cookie без посторонней cookie и отсутствие повторного
`Set-Cookie`. Generated schema приняла стандартный Symfony Cache-Control.
Значения session cookie и CSRF token в успешный вывод не попали.
Это Node fetch с browser-конфигурацией, не запуск настоящего браузера.

Также независимо воспроизведено различие конструкторов `Request` без fetch:
при `credentials: "omit"` и явном Cookie Node v26.13.1 сохраняет `"omit"`,
а Bun **1.4.4** сообщает `"include"` уже до отправки запроса. Использовалась
только синтетическая `unrelated=probe`, не текущая session cookie.
Клиент по-прежнему явно задаёт `"omit"` для server; code workaround не добавлен.
Предыдущий Bun smoke доказывает wire/runtime validation, но не сохранение
значения `Request.credentials: omit`; последнее подтверждено Node smoke.

## Интеграционная Граница

Пути source OpenAPI, package exports, README/consumer и команды отправлены
существующим владельцам backend/web/quality через Orca, без запуска новых
агентов и без редактирования их worktree. Уведомления приняты терминалами;
это само по себе не подтверждение завершения работы получателями.
Backend отдельно подтвердил wire-согласование, включая обновлённый Cache-Control;
реальный Symfony client smoke выполнен, как описано выше. Окончательное
подтверждение web ещё ожидается. Зелёные результаты backend Pest/PHPStan,
production FPM/nginx/worker и dependencies переданы backend-владельцем;
они не объявляются повторно выполненными в этом worktree.

Незавершённые задачи не закрываются частичным результатом:

- 1.3: окончательное согласование потребителями после уточнения заголовка.
- 4.2: последовательная quality-интеграция и общий green gate.

Root scripts/hooks, другие приложения и foundation не изменены. Из tracked
файлов вне собственного change/package изменены только разрешённые `bun.lock`
и регистрация EventHub в `packages/contracts/redocly.yaml`.

## Checkpoint Синхронизации Базы

2026-11-17 по указанию координатора только ветка `feat/setup-contract-codegen`
обновлена командой
`git merge --ff-only 45e1660c98457a3b9091af9406b1b1cdd6dbdaa9`.
HEAD перешёл с `e19bfd7795f56ea92882b498fa54a7a87479a25d` на указанную
общую базу; implementation-коммиты и перенос кода соседних веток не выполнялись.

Backup вне репозитория: `/tmp/eventhub-contract-codegen-ff-QwCDo8`.
Сохранены все 57 исходных dirty/untracked файлов, SHA-256 и file modes,
исходный status и tracked diff. Пересекались только пять untracked файлов
собственного OpenSpec change; пересекающихся skills на диске не было.
Только эти пять файлов временно перемещены, затем восстановлены поверх
incoming планов. Incoming версии дополнительно оставлены в `incoming-base/`.

До добавления этой checkpoint-записи подтверждена побайтная сохранность
и file modes всех 57 исходных файлов. Текущие tasks/design/spec/proposal,
решение OAS 3.1.1, отчёты smoke и весь код сохранены; исходные планы master
не отменяют согласованные решения. `reset`/`clean`, push и изменения других
worktree не выполнялись. После фиксации checkpoint работа остановлена
до отдельного решения об интеграции.

Известный пробел для будущей quality-интеграции:
в `packages/api-client/vitest.config.ts` отсутствует `test.name`.
На момент синхронизации конфигурация и тесты не изменялись;
последующее исправление описано ниже.

## Checkpoint Локальных Коммитов

2026-11-17 пользователь отдельно разрешил промежуточные implementation-коммиты
в собственной feature-ветке. Слияния, push, изменения других worktree
и копирование соседних реализаций не выполняются. Спека не закрывается
и не архивируется; задачи 1.3 и 4.2 остаются открытыми, прогресс **11/13**.

Исправлены конфигурационные пробелы только локального Vitest config:
`test.name: "api-client:unit"` и явный package root через
`fileURLToPath(new URL(".", import.meta.url))`. До исправления имени
`bun run test:unit --project 'api-client:unit'` воспроизвёл
`No projects matched the filter "api-client:unit"`, exit 1. После исправления
тот же запуск прошёл: **40/40**, 3 файла, exit 0.

До добавления root прямой запуск из корня с package config воспроизвёл
`No test files found`, exit 1. После привязки root к каталогу конфига выполнены:

```sh
# Из packages/api-client:
bun run test:unit
# Из корня репозитория, без временного конфига:
bun run test --config packages/api-client/vitest.config.ts --project '*:unit'
```

Каждый запуск нашёл и выполнил **40/40** тестов в трёх файлах, exit 0.
Пустой suite не обходился через `passWithNoTests` или изменение include.
Дополнительный временный projects-конфиг из `/tmp` также дал 40/40.
Это подтверждает package/root discovery и wildcard-выбор имени, но не объявляет
фактическую quality-интеграцию выполненной: общий root config/scripts этой ветки
не менялись. Целевые тесты запускались вне sandbox, чтобы разрешить дочерний
Bun в тестах воспроизводимости генерации.

Свежие проверки перед коммитами:

| Проверка                                                                                        | Результат                                  |
| ----------------------------------------------------------------------------------------------- | ------------------------------------------ |
| Root `bun run typecheck`                                                                        | exit 0, все workspace и root/infra tooling |
| Root `bun run fmt:check`                                                                        | exit 0, 191 файл                           |
| Root `bun install --frozen-lockfile`                                                            | exit 0, no changes                         |
| Contracts `redocly check-config`                                                                | exit 0                                     |
| Contracts `bun run lint`                                                                        | exit 0, три API, прежние 17 ignored        |
| Contracts `redocly bundle eventhub@v1 --output /tmp/eventhub-checkpoint-bundle.json --ext json` | exit 0                                     |
| Client `bun run generate:check`                                                                 | exit 0, все 23 generated-файла актуальны   |
| `git diff --exit-code -- packages/contracts/payment-gateway packages/contracts/partner-api`     | exit 0                                     |
| `bunx openspec validate setup-contract-codegen --strict`                                        | exit 0                                     |
| `git diff --check` и staged `git diff --cached --check`                                         | exit 0                                     |

Проверены manual transport, тесты, source OpenAPI, package/config и lockfile diff.
Изменения lockfile относятся к новому пакету и его Kubb/Zod toolchain;
прежний Zod OpenSpec сохранён отдельной nested-записью.
В добавляемых файлах не обнаружены реальные credentials, ключи, session cookie
или CSRF token: совпадения token/cookie/secret в тестах являются синтетическими
fixtures проверок защиты. Просмотрены secret-pattern scan и список файлов;
node_modules, временные probes/bundles, логи и backup в коммиты не включаются.
Это scoped-проверка diff, не независимый dependency security audit.

Полный webhook suite повторно не запускался по явному указанию пользователя.
Его прежний timeout остаётся историческим результатом выше и не объявляется
исправленным. Общий integration gate ещё не подтверждён.

Созданы локальные Conventional Commits:

- `8b530d40bd435b84360bb31160ec9724e8e36db5`:
  `feat(contracts): добавить технический контракт EventHub OAS 3.1.1`.
- `a2de1778b29cac739e5cb444ae55b5b0514913ae`:
  `feat(api-client): добавить генерируемый клиент и защищённый транспорт`.

Актуальные tasks и этот verification фиксируются отдельным docs-коммитом.
Общий `prepare-commit-msg` hook сообщил об отсутствии lefthook config в этой
ветке; оба коммита завершились exit 0. Hook не отключался и не менялся;
это не доказательство выполнения будущих quality hooks. Целевые gates выше
были выполнены явно. После docs-коммита работа останавливается на checkpoint,
интеграцию через отдельный worktree выполняет координатор.

## Сверка общей интеграции, 2026-11-18

Проверена integration-база `98f236e87bf23e5b5afd4c6baad475023c598212`:
последняя секция `docs/boilerplate-integration-verification.md` за 17 ноября,
реальные consumers, тесты и финальные `/tmp`-логи. Прежнее ожидание
подтверждения Web и подключения root quality в разделах выше снято.

- **1.3:** source OpenAPI 3.1.1 содержит все три технические операции;
  Web использует публичный generated client для browser readiness и SSR CSRF,
  backend Node smoke вызывает все три операции с runtime validation.
  Финальные `/tmp/eventhub-integration-api-prod-20261117.log` и
  `/tmp/eventhub-integration-https-final-20261117.log` подтверждают production
  HTTP smoke и настоящую Web/API форму, SSR, CORS/CSRF/cookie boundaries.
  Сверены исполняемые `apps/api/tooling/client-smoke.mjs` и
  `apps/api/tests/Product/browser.mts`, без новой Markdown-копии контракта.
  `git diff --exit-code 45e1660..HEAD -- packages/contracts/payment-gateway
  packages/contracts/partner-api` вернул 0: контракты дублёров не изменены.
- **4.2:** root scripts подключают Redocly, workspace typechecks, unit и
  read-only freshness. Общий integration report подтверждает format/lint,
  typecheck, 100 unit tests, три Redocly API с прежними 17 ignores и актуальные
  23 generated-файла. Tests пакета проверяют transport/генерацию, не копию YAML.

Независимо 18 ноября выполнены focused root unit UI/API-client: 46/46 в пяти
файлах, включая все 40 client tests и negative freshness/reproducibility cases;
discovery нашёл три client unit-файла ровно по одному разу. Root
`bun run generate:check` прошёл: validation и все 23 generated-файла актуальны.
Эти прогоны не изменили tracked source/generated/lock. Docker/browser/HTTPS,
полный foundation и общий pre-push повторно не запускались.

Закрытие 4.2 подтверждает перечисленные package/JS/contract проверки по
отдельности, не зелёный `check:push`: его последний результат остаётся exit 1
на CMS `lint:php`. Полный `check`, CMS acceptance и foundation host-webhook
timeout остаются открытыми внешними gates. Коммиты/архивирование не выполнялись.
