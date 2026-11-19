# Проверка scaffold-ui-kit

Проверено 2026-11-17 в worktree `feat/scaffold-ui-kit`, база
`e19bfd7795f56ea92882b498fa54a7a87479a25d`. Основной checkout только читался.
Planning artifacts перенесены побайтово; изменены только проверенные checkbox
в tasks. Root scripts/hooks, foundation и apps/web не изменялись.

Все команды ниже — из корня этого worktree, Bun 1.4.4, Node 26.13.1.

| Проверка            | Команда / результат                                                                                                                                                                                             |
| ------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Совместимость addon | До UI выполнена interaction story со счётчиком: 1/1 в Chromium, Vitest/provider 5.1.0, Storybook 10.6.7, без downgrade                                                                                          |
| Package unit        | `bun run --cwd packages/ui test:unit`: 1/1, около 0.14 s                                                                                                                                                        |
| Root unit           | `bun run test:unit`: 14/14 в двух файлах, около 0.30 s                                                                                                                                                          |
| Browser             | `bun run --cwd apps/docs-ui test:browser`: 11/11 в четырёх story-файлах, около 3 s, Chromium, retry 0, без skipped                                                                                              |
| Typecheck           | `bun run --cwd packages/ui typecheck`, `bun run --cwd apps/docs-ui typecheck`: exit 0                                                                                                                           |
| Format              | `node_modules/.bin/oxfmt --check packages/ui apps/docs-ui`: exit 0                                                                                                                                              |
| Lint                | `bunx --bun oxlint@1.94.0 --deny-warnings packages/ui/src packages/ui/tests packages/ui/vitest.config.ts apps/docs-ui/.storybook apps/docs-ui/vitest.config.ts`: exit 0; общий quality lint ещё не интегрирован |
| Build               | `bun run --cwd apps/docs-ui build`: exit 0, `storybook-static`                                                                                                                                                  |
| Dev                 | `bun run --cwd apps/docs-ui dev --port 6107 --host 127.0.0.1 --ci`: запущен на `http://127.0.0.1:6107`                                                                                                          |
| Runtime             | В браузере Orca открыты Docs всех четырёх компонентов, проверены controls и реальное изменение Button default → outline, CSS background/radius/height                                                           |
| React               | `createRequire` + realpath из UI и docs-ui разрешают одни и те же React 19.3.1 / ReactDOM 19.3.1                                                                                                                |
| Registry            | `bunx --bun shadcn@latest info --cwd packages/ui --json`: `base: base`, `style: base-nova`, корректные resolvedPaths, шесть установленных компонентов                                                           |

Требования и сценарии:

- Button: Enter/Space меняют счётчик; disabled-кнопка недоступна для Tab,
  действие не выполняется. Временная мутация `disabled={false}` вызвала
  падение Disabled; после восстановления весь browser-suite прошёл.
- Input: доступное имя и ввод; Field: label focus, описание + ошибка через
  `aria-describedby`, `aria-invalid`, видимая ошибка и исправление ввода.
- Dialog: доступный заголовок, Enter/Space, вход фокуса, Tab/Shift+Tab внутри
  модального окна, Escape, Cancel и возврат фокуса. Отдельная открытая история
  позволяет axe проверить portal, а не только закрытый trigger.
- `cn`: тест сначала падал без tailwind-merge на конфликтующих padding/hover
  utilities, после реализации прошёл. Скриншотных assertions нет.

Сначала были исправлены ошибки окружения (отсутствующий Chromium и workspace
resolution зависимостей probe) и преждевременные assertions во время
focus/animation переходов Dialog. Фиксированные задержки, retries и skip
не применялись. Итоговый browser-suite повторно прошёл после восстановления
мутации и после настройки controls.

Ограничения проверки:

- Axe в открытом Dialog: 0 violations, 24 passes, один inconclusive
  `aria-hidden-focus` для `#storybook-root` и двух focus guards Base UI.
  Keyboard/focus suite подтверждает удержание/возврат фокуса; правило не
  отключено. Screen reader аудит не проводился.
- Storybook build предупреждает о `use client` directives при сборке
  клиентского каталога и чанках >500 kB. Исходные directives сохранены для
  потребителя; Next.js production-проверка ими не заменяется.
- Node 26 выдаёт deprecation `module.register()` из tooling; в manager
  Storybook есть предупреждение о будущем ariaLabel в Storybook 11.
- Полные foundation/Compose/integration suites не запускались: они вне зоны
  этого change. Stryker score не заявляется; выполнена точечная мутационная
  проверка disabled и red/green unit-проверка cn.

Для владельца quality подготовлены оба package.json и локальный bun.lock.
При объединении lockfile следует пересоздать по объединённым manifests,
сохранив общий Vitest/provider 5.1.0. В lock появились также транзитивные Radix
зависимости manager Storybook; исходный UI импортирует только Base UI.

Интеграционная граница: подключить `packages/ui/vitest.config.ts` и
`apps/docs-ui/vitest.config.ts` отдельными проектами общих quality-команд.
Unit-тест UI уже подхватывает исходный root unit glob; при подключении локального
конфига исключить его каталог из fallback glob. Stories исполняются только
addon-vitest, отдельного browser-suite копии нет.
Проверить общие format/lint/typecheck/unit/browser команды после объединения.
Проверка Next.js production source exports/стилей/интерактивности ждёт web.
Задачи 3.4, 4.1 и итоговая передача/общая проверка 4.2 остаются unchecked.

## Повторная проверка после fork, 2026-11-17

Прочитаны актуальные `vitest.config.ts` и `docs/development.md` из соседнего
worktree `setup-quality-tooling`, без изменений в нём. Обнаружены два дефекта
локальных конфигов перед интеграцией:

- `ui-unit` и `ui-stories` не соответствовали фильтрам `*:unit` и `*:storybook`.
  Прямой запуск с этими фильтрами завершался `No projects matched`.
- Unit-конфиг без явного `root` при прямом запуске из корня возвращал
  `No test files found`. При проверке quality-конфигом UI-тест пропускался:
  выполнялись только 13 foundation unit-тестов.

Имена исправлены на `ui:unit` / `docs-ui:storybook`, в обоих конфигах `root`
определён через `fileURLToPath(new URL(".", import.meta.url))`.
Manifests, зависимости и lockfile в этом продолжении не менялись.

Для проверки интеграции создан временный конфиг
`/tmp/eventhub-ui-quality.vitest.config.mts`: он импортирует конфиг соседнего
quality-worktree, добавляет два UI-проекта и исключает их каталоги из fallback
projects по тому же соглашению discovery. Это проверка совместимости, а не
фактическое объединение веток или замена корневого конфига.

Результаты из корня текущего worktree:

| Проверка                 | Команда / результат                                                                                                                                                                                                   |
| ------------------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Package unit             | `bun run --cwd packages/ui test:unit`: 1/1, exit 0                                                                                                                                                                    |
| Прямой root-вызов пакета | `bunx --no-install vitest run --config packages/ui/vitest.config.ts --project '*:unit'`: 1/1, exit 0                                                                                                                  |
| Исходный root unit       | `bun run test:unit`: 14/14 в двух файлах, exit 0                                                                                                                                                                      |
| Quality unit probe       | `bunx --no-install vitest run --config /tmp/eventhub-ui-quality.vitest.config.mts --project unit --project '*:unit'`: 14/14 в двух файлах, 0.24 s; UI-тест не продублирован                                           |
| Package browser          | `bun run --cwd apps/docs-ui test:browser`: 11/11 в четырёх файлах, 2.72 s, exit 0                                                                                                                                     |
| Quality browser probe    | `bunx --no-install vitest run --config /tmp/eventhub-ui-quality.vitest.config.mts --project browser --project '*:browser' --project '*:storybook'`: 11/11 в четырёх файлах, 2.92 s, exit 0; истории не продублированы |
| Typecheck                | `bun run typecheck`: все семь TS-workspaces и root/infra, exit 0                                                                                                                                                      |
| Format                   | `bun run fmt:check`: 142 файла на момент запуска, exit 0                                                                                                                                                              |
| Scoped lint              | `bunx --bun oxlint@1.94.0 --deny-warnings packages/ui/src packages/ui/tests packages/ui/vitest.config.ts apps/docs-ui/.storybook apps/docs-ui/vitest.config.ts`: exit 0                                               |
| Статическая сборка       | `bun run --cwd apps/docs-ui build`: exit 0; предупреждения о директивах и размере чанков сохраняются                                                                                                                  |
| OpenSpec                 | `bunx openspec validate scaffold-ui-kit --strict`: exit 0; apply progress 9/12                                                                                                                                        |

При одновременном запуске package и quality browser-команд package-процесс
завершился с `VITEST_BROWSER_CONNECTION_CLOSED` во время `field.stories.tsx`:
10/11 tests, один unhandled error. Quality-процесс прошёл 11/11.
После завершения обоих процессов те же команды последовательно прошли 11/11
каждая. Возможная связь с конкурирующими Vite/browser-процессами не доказана;
сбой не скрыт успешным повтором. Retries, skip и таймауты не менялись.

В sandbox Storybook также завершался до тестов на `uv_interface_addresses`;
browser/build проверены вне sandbox. Общая root-команда `test:browser` этого
worktree пока не подключает Storybook, поэтому задача 3.4 остаётся открытой.
Задачи 4.1 и 4.2 также не отмечены: требуются web-интеграция и проверка общего
quality после объединения. Основной checkout, root scripts/hooks и `apps/web`
не изменялись; коммитов, push, merge и запуска субагентов не было.

## Проверка перед промежуточными коммитами, 2026-11-17

Текущая общая база: `45e1660c98457a3b9091af9406b1b1cdd6dbdaa9`.
Предыдущие разделы описывают историю проверок до синхронизации; этот раздел
фиксирует свежую проверку реализации после fast-forward. Область поставки:
`packages/ui`, `apps/docs-ui`, локальный `bun.lock` и UI `tasks.md`.

Проведено ручное ревью исходников компонентов, interaction stories, exports,
CSS и конфигов. Поиск характерных паттернов приватных ключей, AWS/GitHub/API
токенов, паролей и URL с credentials в поставляемых файлах совпадений не дал.
Это проверка исходников на очевидные секреты, не аудит уязвимостей зависимостей.
В UI/Storybook source нет imports Next.js, Radix или React Aria, обращений
к API и чтения env. `storybook-static`, caches, `node_modules` и build-артефакты
игнорируются; в коммиты передаются только исходники, конфиги и документация.

Свежие команды из корня worktree, Bun 1.4.4 / Vitest 5.1.0:

| Проверка        | Команда / результат                                                                                                                                                     |
| --------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Frozen install  | `bun install --frozen-lockfile --ignore-scripts`: exit 0, 302 installs / 451 packages, no changes                                                                       |
| Package unit    | `bun run --cwd packages/ui test:unit`: 1/1, exit 0                                                                                                                      |
| Unit из корня   | `bunx --no-install vitest run --config packages/ui/vitest.config.ts --project ui:unit`: 1/1, exit 0                                                                     |
| Root unit       | `bun run test:unit`: 14/14 в двух файлах, exit 0                                                                                                                        |
| Package browser | `bun run --cwd apps/docs-ui test:browser`: 11/11 в четырёх файлах, 3.21 s, Chromium, retry 0, без skipped и unhandled errors                                            |
| Typecheck       | `bun run typecheck`: семь TS-workspaces и root/infra, exit 0                                                                                                            |
| Format          | `bun run fmt:check`: 166 файлов на момент запуска, exit 0                                                                                                               |
| Scoped lint     | `bunx --bun oxlint@1.94.0 --deny-warnings packages/ui/src packages/ui/tests packages/ui/vitest.config.ts apps/docs-ui/.storybook apps/docs-ui/vitest.config.ts`: exit 0 |
| Storybook build | `bun run --cwd apps/docs-ui build`: exit 0, Vite build 2.09 s; лог `/tmp/eventhub-ui-precommit-build.log`                                                               |
| OpenSpec        | `bunx --no-install openspec validate scaffold-ui-kit --strict`: exit 0                                                                                                  |
| Whitespace      | `git diff --check`: exit 0                                                                                                                                              |

Browser и build запускались вне sandbox последовательно, без конкурирующего
второго browser-suite. Ранее наблюдавшийся обрыв browser connection в этом
прогоне не повторился. Предупреждения сборки о `use client`, чанках >500 kB
и Node `module.register()` сохраняются; они не скрывались.

В `bun.lock` ожидаемо присутствуют транзитивные Radix-зависимости Storybook
manager и внутренние assertion-зависимости Vitest 3.2.4. Штатный test runner
и browser provider остаются 5.1.0, UI primitives используют Base UI 1.9.0.
Lockfile не редактировался вручную; frozen install подтвердил соответствие
текущим manifests. При интеграции шести веток его нужно пересоздать по
объединённым manifests, а не выбирать одну локальную копию целиком.

Задачи 3.4, 4.1 и 4.2 остаются открытыми: штатные root quality-команды ещё
не объединены, Next.js production source exports/стили/интерактивность здесь
не проверены. Integration/Compose/E2E, скриншотные тесты, полный Stryker
и screen reader аудит в этом этапе не выполнялись. OpenSpec не закрывается
и не архивируется. Root tooling, Web и соседние worktree не изменялись.

Реализация зафиксирована локальным коммитом `572a4f2`
(`feat(ui): добавить компоненты Base UI и каталог Storybook`).
README, этот отчёт и текущие task-checkbox поставляются отдельным docs-коммитом.
Общий `prepare-commit-msg` hook сообщил об отсутствии Lefthook-конфига в этой
ветке и не препятствовал коммиту. Hooks не отключались и не перенастраивались;
их общие quality-проверки здесь не заявляются, команды выше выполнены вручную.
Push, merge и перенос Web не выполнялись. Дальнейшая сборка
`integration/boilerplate` принадлежит координатору.

## Исправление двух P2 review checkpoint, 2026-11-17

Проверено в `feat/scaffold-ui-kit` поверх `9406346`; до правок worktree чистый.
Оба замечания подтверждены исходниками установленного Base UI 1.9.0:
Separator выставляет `data-orientation`, а Button принимает строку либо
`className(state)` с `state.disabled`. Сверены versioned docs через Context7,
shadcn docs и официальный API Separator; registry-код не переустанавливался.

Исправления ограничены двумя компонентами: размеры Separator выбираются по
значению `data-orientation`; Button передаёт callback примитиву, объединяя
его результат после variant/size через `cn`. Строка и отсутствие consumer
классов сохраняют прежний контракт. Публичные exports и props не менялись.

Regression tests добавлены до production-правок, без моков:

- SSR `button.test.ts`: enabled/disabled callback, consumer override размера,
  сохранение variant/size/base, строковый className, undefined prop/result.
  До исправления два callback-теста падали на отсутствии consumer классов:
  package suite 2 failed / 4 passed.
- Chromium: горизонтальный Separator 240×1 px, вертикальный 1×80 px со
  stretch; FieldSeparator с текстом и без него, линия 240×1 px по центру;
  Button меняет классы и высоту 40 → 48 → 40 px при смене disabled.
  До исправления четыре новые stories падали: Separator имел нулевую
  толщину, FieldSeparator — 10 вместо 1 px, consumer class Button отсутствовал.
  Остальные 11 stories проходили.

Первый прогон после fix выявил две ошибки новых тестовых fixtures:
мгновенное измерение Button попадало в CSS transition, а aria-label на
generic div FieldSeparator нарушал axe `aria-prohibited-attr`. Добавлен
`waitFor` конечной высоты и test id для области поиска. Production CSS,
анимации и axe-правила не отключались; sleeps/retries/skip не добавлялись.
Форматтер исправил перенос в новой Field story.

Свежие итоговые проверки из корня worktree:

| Проверка         | Команда / результат                                                                                                                                                     |
| ---------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Package SSR/unit | `bun run --cwd packages/ui test:unit`: 6/6 в двух файлах, exit 0                                                                                                        |
| Root unit        | `bun run test:unit`: 19/19 в трёх файлах, exit 0                                                                                                                        |
| Browser + axe    | `bun run --cwd apps/docs-ui test:browser`: 15/15 в пяти story-файлах, 3.58 s, Chromium, exit 0; без skipped и unhandled errors                                          |
| Typecheck        | `bun run typecheck`: семь workspaces и root/infra, exit 0                                                                                                               |
| Format           | `bun run fmt:check`: 168 файлов, exit 0                                                                                                                                 |
| Scoped lint      | `bunx --bun oxlint@1.94.0 --deny-warnings packages/ui/src packages/ui/tests packages/ui/vitest.config.ts apps/docs-ui/.storybook apps/docs-ui/vitest.config.ts`: exit 0 |
| Storybook build  | `bun run --cwd apps/docs-ui build`: exit 0, Vite 1.67 s; лог `/tmp/eventhub-ui-review-fix-build.log`                                                                    |
| Whitespace       | `git diff --check`: exit 0                                                                                                                                              |

Browser и build выполнены вне sandbox последовательно. Предупреждения
`use client`, chunks >500 kB и Node `module.register()` остаются.
Ручное ревью diff и поиск характерных приватных ключей, AWS/GitHub/API tokens
и URL с credentials в изменённых исходниках совпадений не дали; это не аудит
зависимостей. Build/cache-артефакты игнорируются.

Корневые scripts/configs, manifests, `bun.lock`, Web, OpenSpec/tasks и соседние
worktree не изменялись. Задачи 3.4, 4.1, 4.2 остаются открытыми: общий quality,
Next.js production и итоговая интеграция проверяются координатором отдельно.
SSR здесь — `renderToStaticMarkup` в Node, не Next/RSC hydration/E2E.
Скриншотные тесты, screen reader аудит и полный Stryker не выполнялись.
Push, merge и закрытие/архивирование OpenSpec не выполняются.

## Сверка общей интеграции, 2026-11-18

Проверена integration-база `98f236e87bf23e5b5afd4c6baad475023c598212`.
Источники общей evidence: последняя секция
`docs/boilerplate-integration-verification.md` за 17 ноября и фактические логи;
прежнее ожидание поставки Web/root tooling в разделах выше снято.

- **3.4:** root Vitest подключает package configs и исключает их из fallback.
  Package-прогоны 6 unit / 15 stories описаны выше; общий integration-прогон
  содержит 100 unit и 23 browser/Storybook tests. Свежий discovery 18 ноября
  находит два UI unit-файла и пять stories ровно по одному разу, в проектах
  `ui:unit` и `docs-ui:storybook (chromium)`, без отдельной копии stories.
- **4.1:** Web импортирует публичные Button/Input/Field source exports и
  `@eventhub/ui/styles.css`. Production fixture E2E 14/14 проверяют ввод,
  ошибки, pending/retry, CSS, клавиатурный фокус и отсутствие page errors.
  Финальный `/tmp/eventhub-integration-https-final-20261117.log` подтверждает
  форму и request-scoped SSR настоящего production Web против реального API;
  `apps/api/tests/Product/browser.mts` проверяет успешное действие формы и
  отсутствие hydration/page errors. Это не подмена Next проверкой Storybook.
- **4.2:** общий integration report подтверждает root format/lint/typecheck,
  unit/browser, статические Storybook/Next builds и frozen install без изменения
  объединённого lockfile. Переданные manifests/зависимости уже в общей Git-базе.
  Лог `/tmp/eventhub-ui-review-fix-build.log` отдельно сохраняет package build.

Независимо 18 ноября выполнен только focused root unit для UI/API-client:
46/46 в пяти файлах, включая все 6 UI tests; discovery не запускает браузер.
Browser/build/HTTPS повторно не запускались. Общий `check:push` остаётся красным
на `lint:php` из-за CMS runtime; полный `check` не подтверждён. Закрытие UI-задач
не закрывает CMS acceptance или известный foundation host-webhook timeout.
Новые файлы, коммиты и изменения приложений/lock/hooks не создавались.
