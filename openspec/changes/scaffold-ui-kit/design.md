# Design

## Context

UI-пакета и frontend ещё нет. Пользователь выбрал shadcn на Base UI, отдельный Storybook в `apps/docs-ui`, Vitest Browser Mode и отсутствие скриншотных тестов. См. `proposal.md`.

## Goals / Non-Goals

**Goals:** глубокие переиспользуемые компоненты с небольшим публичным интерфейсом, реальное повторное использование историй.

**Non-Goals:** библиотека бизнес-форм, привязка к next-intl/TanStack Form, полный shadcn registry, визуальные baseline, Chromatic и Playwright CT.

## Decisions

### Структура и распространение

```text
packages/ui/
  components.json
  src/components/
  src/lib/
  src/styles/
  tests/unit/
  tsconfig.json
apps/docs-ui/
  .storybook/
  vitest.config.ts
  tsconfig.json
```

Истории `.stories.tsx` живут рядом с компонентами в `packages/ui`. `apps/docs-ui` отвечает за Storybook-конфиг, декораторы и сборку; browser-сценарии взаимодействия оформляются в историях и выполняются его Vitest-проектом. Unit-тесты утилит остаются в UI-пакете. Общие сценарии не дублируются отдельными browser-тестами.

Пакет предоставляет source exports компонентов, `cn()` и стилей. React - peer dependency, приложение обеспечивает единственный совместимый экземпляр. Не вводить отдельный bundler UI-пакета, пока Next.js/Storybook могут потреблять source workspace. Публичные subpath exports ограничивают доступ к внутренностям.

### Компоненты и стили

Использовать shadcn CLI с явно выбранной Base UI основой. Перед добавлением проверить реальные версии/CLI и документацию компонентов. Не смешивать Radix/React Aria с Base UI. Начальный набор: Button, Input, Field и Dialog; необходимые подкомпоненты добавляются вместе с ними.

Общие семантические CSS-токены и Tailwind utilities, `cn()` на clsx/tailwind-merge, иконки lucide-react при необходимости. Токены должны позволять будущее расширение темы; переключатель тёмной темы сейчас не нужен.

Поля принимают подписи/описания/ошибки, компоненты не импортируют next-intl или API-клиент. TanStack Form интегрируется в web через публичные props и доступные field primitives, без универсального самописного form framework.

### Каталог и тесты

Storybook на React/Vite: каталог не использует Next.js runtime и не требует API/CMS. Подключить общие стили и истории UI-пакета. Включить controls/docs и проверку доступности; не ставить плагины, не нужные стартовым компонентам.

Проверить совместимость `@storybook/addon-vitest` с существующим Vitest 5.1.0 и Vite/React перед фиксацией версий. Основной путь - запуск interaction stories в Vitest Browser Mode через Playwright/Chromium. Если выбранные версии не совместимы, не понижать Vitest и не переходить на CT молча: использовать поддерживаемую комбинацию либо зафиксировать конкретный блокер до интеграции.

Проверки: Input/Field label+error, disabled Button, Dialog accessible name, вход/удержание/возврат фокуса, Escape и клавиатурное управление. Автоматический a11y-аудит дополняет, а не заменяет эти сценарии. Скриншотных assertions нет.

## Risks / Trade-offs

- Общий barrel может протащить client-компоненты в server boundary: использовать отдельные публичные exports и корректные client directives.
- Tailwind может не увидеть workspace исходники: проверить сканирование UI source и реальные стили в Storybook и Next.js.
- Catalog может скрыть дефект интеграции Next.js: реальное использование UI-пакета и production E2E принадлежат web change.

## Migration Plan

Создать UI-пакет и каталог параллельно API/CMS. Поставить exports до web-интеграции. Root config/lockfile согласовать с владельцем tooling. Откат удаляет только новые workspace packages и их регистрации, не меняя данные продукта.
