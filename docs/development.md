# Проверки разработки

Установка зависимостей без запуска lifecycle scripts:
`bun install --frozen-lockfile --ignore-scripts`. Hooks устанавливаются явно
через `bun run hooks:install`, удаляются через `bun run hooks:uninstall`.
У Lefthook есть собственный postinstall, вызывающий `lefthook install`;
обычная установка с разрешёнными scripts может установить hooks автоматически.
До общей интеграции не запускайте его в связанном worktree: каталог hooks
может быть общим для всего репозитория.

## Соглашения команд

| Назначение                          | Корень                                                  | Новый TS-пакет                                                        | PHP-приложение                          |
| ----------------------------------- | ------------------------------------------------------- | --------------------------------------------------------------------- | --------------------------------------- |
| Исправить форматирование            | `bun run fmt`                                           | `fix`                                                                 | Composer `fix`                          |
| Проверить форматирование без записи | `bun run fmt:check`                                     | `check`                                                               | Composer `check`                        |
| Статический анализ                  | `bun run lint`                                          | `lint`                                                                | Composer `lint` (PHPStan)               |
| Проверить типы                      | `bun run typecheck`                                     | `typecheck`                                                           | PHPStan через `lint`                    |
| Тесты                               | `test`, `test:unit`, `test:browser`, `test:integration` | `test`, при наличии соответствующих suites `test:unit`/`test:browser` | Composer `test:unit`/`test:integration` |
| Проверить генерацию без записи      | после интеграции api-client                             | `generate:check` у api-client                                         | не требуется без генератора             |

Существующие `fmt` и имена suites сохраняются. Не создавать пустые команды,
`--passWithNoTests` или `--if-present` для обязательных проверок подключённого
приложения. Root typecheck требует script у каждого workspace с локальным tsconfig;
YAML-only contracts и пакет JSON presets не требуют фиктивного typecheck.
`bun run --cwd packages/contracts lint` проверяет все зарегистрированные OpenAPI.
Генерация клиента должна сравнивать состав и содержимое временного результата,
включая новые файлы, не менять dirty worktree.

Каждый новый TS-пакет содержит свой tsconfig, расширяющий
`@eventhub/typescript-config/base.json`, `node.json`, `react.json` или `next.json`.
React preset предназначен для библиотек/Vite; Next preset сохраняет JSX для Next.
Новые скрипты, тесты и JS-related конфиги пишутся на TypeScript.
Пакетный typecheck должен быть read-only: отключайте запись incremental cache
(`tsc --incremental false`) в командах, используемых pre-push.

Пакет с `vitest.config.ts` владеет discovery своих тестов целиком. Его проекты
называются `<package>:unit`, `<package>:browser` или `<package>:storybook`.
Корень подключает конфиги `apps/*/vitest.config.ts` и
`packages/*/vitest.config.ts`, исключая эти каталоги из fallback-проектов.
Локальный конфиг задаёт свой `root` и `include`; настройки root автоматически
не наследуются конфигом из файла. Истории UI выполняются только Storybook-проектом;
не дублировать их browser-тестами. Playwright E2E принадлежит web.

## Владельцы и интеграция

| Владелец               | Область                                                                                              |
| ---------------------- | ---------------------------------------------------------------------------------------------------- |
| setup-quality-tooling  | root scripts/package.json, Lefthook, commitlint, oxlint, общие TS/Vitest конфиги, финальный bun.lock |
| setup-contract-codegen | contracts EventHub, Redocly registration, packages/api-client                                        |
| scaffold-ui-kit        | packages/ui, apps/docs-ui                                                                            |
| scaffold-web           | apps/web и app-local runtime/E2E                                                                     |
| scaffold-backend       | apps/api, последовательная интеграция отдельного product Compose                                     |
| scaffold-bitrix-cms    | apps/cms, bootstrap и декларация сервисов/томов для backend                                          |

Root configs и bun.lock интегрируются последовательно после поставки реальных
пакетов. PHP-команды должны выполняться в собственном runtime API/CMS;
проверки ядра Битрикса и форматирование vendor не включаются.
До интеграции приложений полный охват hooks не заявляется.

Тяжёлые suites требуют Docker Engine/Compose, доступ к daemon и подготовленные
образы/браузер. Стенд зависимостей описан в [dependencies.md](dependencies.md).
Продуктовые DB/HTTP/E2E добавляются после поставки app-local команд их владельцами.
Пустой browser suite или недоступный Docker завершаются ошибкой.
Foundation остаётся 27/29; его host-webhook/UFW не исправляются настройкой hooks.

## Hooks и index

`bun run check:push` выполняет read-only fmt:check, lint, typecheck,
Redocly, unit и browser/Storybook. `bun run check` сначала требует доступный
Docker/Compose, затем запускает тот же набор и integration. Сейчас browser
проект пуст и честно возвращает ненулевой код. PHPStan, codegen freshness и
продуктовые E2E будут подключены на этапе 3; текущий набор их не подменяет.

Pre-commit последовательно вызывает те же `fmt`, `lint` и contracts lint.
Изменения в `packages/contracts/**`, включая Redocly config, запускают полный
Redocly lint всех API. Удалённые файлы не передаются форматтерам.
oxfmt сохраняет форматирование OpenAPI, generated и поддерживаемых конфигов;
новых исключений этих каталогов нет. PHP CS Fixer ждёт реальных app-local runtime.
Commit-msg использует conventional preset commitlint; русский subject разрешён,
например `feat: добавить проверку`. Сообщение не переписывается.

Lefthook закреплён на 2.2.2. Его штатная поддержка partial staging скрывает
unstaged hunks, `stage_fixed` добавляет форматирование staged-версии в index,
после чего Lefthook восстанавливает unstaged работу. Имена файлов с пробелами
передаются отдельными аргументами, formatter и lint не запускаются параллельно.
В командах `bun run fmt -- -- {staged_files}` и `bun run lint -- -- {staged_files}`
первый `--` поглощает Bun, второй завершает разбор опций formatter/linter:
даже имя `--check.ts` передаётся как путь, а не как CLI-флаг.

При отказе сначала прочитайте вывод. Если форматирование пересеклось с unstaged
hunk, Lefthook отклоняет hook и восстанавливает прежние index и worktree.
Не следуйте общему совету `git add -A`, если нужна выборочная подготовка.
Проверьте `git diff --cached` и `git diff`, исправьте синтаксис/lint или
подготовьте желаемые hunks через `git add -p`, затем повторите коммит.
Исправления форматтера при успешной команде могут остаться staged, даже если
следующая проверка отклонила коммит; просмотрите оба diff перед повтором.
Если процесс был аварийно прерван, сохраните копии изменённых файлов и проверьте
`git stash list` и `git rev-parse --git-path info/lefthook-unstaged.patch`;
не удаляйте резервные данные и не выполняйте reset/checkout поверх своей работы.

Воспроизведение штатного восстановления, установки/удаления hooks и отказов
без изменения текущего index:
`bunx --no-install vitest run --project integration infra/tests/quality-tooling.test.ts`.
Тесты создают одноразовые репозитории в системном temp и удаляют только их.
При ограничениях sandbox вложенным CLI может требоваться запуск вне sandbox.

Документация: [Lefthook stage_fixed](https://github.com/evilmartians/lefthook/blob/v2.2.2/docs/configuration/stage_fixed.md),
[регрессия восстановления при конфликте](https://github.com/evilmartians/lefthook/blob/v2.2.2/tests/integration/restore_unstaged_on_conflict_with_stage_fixed.txt).
