# Общий UI

Дополняет корневой `AGENTS.md`. React 19 source package, Tailwind 4,
shadcn `base-nova`/Base UI. Отдельной сборки нет: TSX/CSS обрабатывает потребитель.
React/ReactDOM остаются peer dependencies.

## Границы

- Публичные subpaths: `/button`, `/input`, `/field`, `/dialog`, `/cn`, `/styles.css`.
  Сохраняй явные exports; не добавляй wildcard/barrel, смешивающий все компоненты.
- `src/components/` — primitives, `src/lib/utils.ts` — `cn`,
  `src/styles/globals.css` — semantic tokens и Tailwind sources.
- Здесь нет Next.js, next-intl, API client или form library.
  Состояние формы, валидация, бизнес-правила и локализованные тексты — у приложения.
- Используй существующие Base UI/shadcn patterns, variants, `cn` и lucide icons.
  Не заменяй готовый focus/keyboard engine самописным.
- Новые public exports и стили проверяй на реальных consumers Web/Storybook.
  Tailwind должен сканировать workspace components, CSS остаётся side effect.

## Доступность и тесты

Input/Field связываются label/description/error через явные уникальные ID
и aria attributes со стороны потребителя. Dialog требует title и сохраняет
focus trap, Escape и возврат фокуса. Custom trigger/close компонуется через
Base UI `render`; встроенный Close можно скрыть для локализованной замены.

Unit tests — `tests/unit`, проект `ui:unit`. Истории `*.stories.tsx` лежат рядом
с компонентом и импортируют public exports. Interaction tests находятся в `play`
и выполняются через `apps/docs-ui`, axe errors не подавляются.
Не дублируй эти сценарии отдельным browser suite, не добавляй snapshot baselines
без требования.

Из корня:

```sh
bun run --cwd packages/ui typecheck
bun run --cwd packages/ui test:unit
bun run --cwd apps/docs-ui test:browser
bun run --cwd apps/docs-ui build
```

Root/app-local browser suites запускай последовательно.
Для изменения exports/CSS/SSR boundaries дополнительно проверь Web production build.
Обновляй истории для новых props/states; UI без keyboard/focus проверки не готов.
Подробности — `README.md` и `../../apps/docs-ui/README.md`.
