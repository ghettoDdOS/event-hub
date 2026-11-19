# UI-каталог

Дополняет корневой `AGENTS.md`. Здесь автономный Storybook на React/Vite;
он не требует Next.js, API, CMS или секретов.

## Правила

- Истории лежат рядом с компонентами в
  `../../packages/ui/src/components/*.stories.tsx`, не копируй их в приложение.
- Истории используют публичные exports `@eventhub/ui`; preview подключает
  `@eventhub/ui/styles.css`. Стили и компоненты принадлежат UI-пакету.
- В `.storybook/main.ts` сохраняй Tailwind integration и React dedupe.
- Интерактивное поведение проверяется в story `play`; addon-vitest запускает
  те же истории в настоящем Chromium. Не создавай второй browser suite для них.
- Accessibility addon выполняет axe с `test: "error"`; сохраняй проверки
  keyboard/focus, disabled и открытого диалога. Не ослабляй их ради PASS.
- Проект Vitest — `docs-ui:storybook`; локальный root не должен зависеть от cwd.
  Не добавляй Chromatic, screenshot baselines или внешние сервисы без задачи.
- `storybook-static/` — build output, не редактировать и не коммитить.

## Команды

Из корня, после установки workspace dependencies и Chromium:

```sh
bun run --cwd apps/docs-ui dev --port 6107 --host 127.0.0.1 --ci
bun run --cwd apps/docs-ui typecheck
bun run --cwd packages/ui typecheck
bun run --cwd packages/ui test:unit
bun run --cwd apps/docs-ui test:browser
bun run --cwd apps/docs-ui build
```

Выбирай свободный порт. Root и app-local browser suites одного checkout запускай
последовательно. При изменениях UI проверяй и пакет, и каталог;
проверка Storybook не заменяет Next.js production integration.
Детали и ограничения — `README.md` и `VERIFICATION.md`.
