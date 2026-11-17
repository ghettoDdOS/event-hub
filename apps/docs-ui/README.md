# UI catalog

Автономный Storybook на React/Vite. API, CMS, Next.js и секреты не нужны.
Команды ниже выполняются из корня репозитория после `bun install`.

```sh
bunx playwright install chromium
bun run --cwd apps/docs-ui dev --port 6107 --host 127.0.0.1 --ci
bun run --cwd apps/docs-ui build
bun run --cwd apps/docs-ui typecheck
bun run --cwd packages/ui typecheck
bun run --cwd packages/ui test:unit
bun run --cwd apps/docs-ui test:browser
```

Порт выбирайте свободный. Каталог доступен по `http://127.0.0.1:6107`;
статическая сборка находится в `apps/docs-ui/storybook-static`.
Из `apps/docs-ui` те же проверки запускаются как `bun run test:browser`,
`bun run typecheck`, `bun run build`, `bun run dev --port 6107`.

Истории `*.stories.tsx` находятся рядом с компонентами в
`packages/ui/src/components`. Они импортируют публичные exports `@eventhub/ui`,
а preview подключает `@eventhub/ui/styles.css`. Controls/docs показывают props
и состояния. Сценарии ввода, disabled, клавиатуры и фокуса находятся в `play`;
addon-vitest выполняет те же истории в Vitest Browser Mode/Playwright Chromium.
Addon-a11y запускает axe с `test: "error"`, включая отдельную историю открытого
диалога. Не создавайте вторые browser suites для тех же сценариев.
Скриншотных assertions, Chromatic и визуальных baseline нет.

Совместимость проверена на Storybook/addons 10.6.7, Vitest и
`@vitest/browser-playwright` 5.1.0, Playwright 1.65.1, Vite 8.3.8,
React/ReactDOM 19.3.1. До добавления UI прошла отдельная interaction story
со счётчиком в Chromium. Проверка заменена историями реальных компонентов.

Root quality scripts/hooks интегрирует `setup-quality-tooling`. Локальные проекты
называются `ui:unit` и `docs-ui:storybook`, задают абсолютный `root` относительно
своего конфига и подходят под фильтры `*:unit` / `*:storybook`. Их можно проверить
из корня без изменения root-конфига:

```sh
bunx --no-install vitest run --config packages/ui/vitest.config.ts --project ui:unit
bunx --no-install vitest run --config apps/docs-ui/vitest.config.ts --project docs-ui:storybook
```

При интеграции корень подключает оба `vitest.config.ts` как отдельные проекты
и исключает принадлежащие им каталоги из fallback globs. До этого UI unit-тест
попадает в исходный root unit glob. Stories не должны попадать во второй browser
suite. Root и package browser-команды одного checkout запускайте последовательно;
ограничения повторной проверки описаны в [VERIFICATION.md](./VERIFICATION.md).

UI не подключает Next.js, next-intl, form libraries или API. Проверка UI
в Next.js production build/start остаётся задачей web-интеграции.
