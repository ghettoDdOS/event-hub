# Web

Дополняет корневой `AGENTS.md`. Next.js 16 App Router, React 19, TypeScript,
next-intl, TanStack Form/Zod, Tailwind, `@eventhub/ui` и `@eventhub/api-client`.
Точные версии — в `package.json` и корневом `bun.lock`; Node >=24.

## Структура

- `app/[locale]/` — тонкие Next routing adapters.
- `src/_app/` — инициализация, layout, глобальные стили и monitoring.
- `src/_pages/` — композиция страниц, их UI/model/API.
- `src/shared/` — общая инфраструктура env/API/i18n.
- FSD imports идут вниз по слоям и через публичные интерфейсы. `_app` и `_pages`
  отделены от зарезервированных Next `app`/`pages`; не создавай пустые
  `entities`, `features`, `widgets` до реальной потребности.
- Server Components — default; `'use client'` только для необходимой интерактивности.
  Сохраняй разделение server/browser entry points, не собирай их в общий barrel.

## API и безопасность

Browser обращается напрямую к Symfony через `@eventhub/api-client`;
не создавай BFF, собственную frontend DB или прямой CMS client без требования.
Better Auth, TanStack Query и Zustand не являются текущими паттернами приложения.

`src/shared/api/server.ts` создаёт client на каждый запрос, используя только
разрешённую `eventhub_session`. Не передавай все Cookie/Authorization/forwarded
headers и не храни mutable client пользователя глобально.
Персональные чтения — без общего кеша/static prerender; redirects credentials
запрещены. Не меняй эти гарантии ради оптимизации.
Гость без cookie не запрашивает CSRF при SSR; RSC не создаёт сессию, чей
Set-Cookie он не может передать. Не сериализуй SID, CSRF token или upstream diagnostics.
CSRF context сам по себе не означает authenticated identity.

Env читается через `src/shared/config/env/`: public и server модули разделены,
server entry защищён `server-only`. `NEXT_PUBLIC_API_URL` и `API_INTERNAL_URL`
обязательны и валидируются как HTTP(S) origin. Не обходи validation в build/CI.
Public URL фиксируется при build; изменение требует пересборки.
Дополнительные env отражай в schema и `.env.example`.

## UI, локализация и формы

- Используй публичные subpath exports `@eventhub/ui` и его CSS, не копируй primitives.
- Поддерживаются `ru`/`en`, default `ru`, prefix обязателен. Непрефиксный адрес
  уходит на RU независимо от Accept-Language/cookie; неизвестный locale — 404.
  Переключатель сохраняет маршрут и все query-параметры, включая повторяющиеся.
- Тексты интерфейса — в словарях `src/shared/i18n/messages/`, не в transport/UI-пакете.
- Формы — TanStack Form + Zod Standard Schema. При преобразованиях схемы получай
  parsed value явно перед отправкой; не дублируй API request schemas.
- Проверяй pending/disabled, focus, field errors, сохранение ввода при отказе,
  отмену запроса при unmount и безопасное локальное отображение Problem Details.
- Sentry опционален: без DSN SDK не должен загружаться и отправлять события.
  Не включай tracing/replay/user data или передачу секретов попутно.

## Команды и проверки

Из корня checkout, с env из `apps/web/.env.example`:

```sh
bun run --cwd apps/web dev --port 3218
bun run --cwd apps/web fmt:check
bun run --cwd apps/web typecheck
bun run --cwd apps/web test:unit
bun run --cwd apps/web test:browser
bun run --cwd apps/web build
bun run --cwd apps/web test:e2e
```

Выбирай свободные порты; E2E использует `WEB_E2E_PORT` и `WEB_E2E_API_PORT`.
App-local `test:e2e` требует предварительный production build, корневой
`bun run test:e2e` делает его сам. Unit suite не требует env или сети.

Unit — `tests/unit`, Browser Mode/Chromium — `tests/browser`,
Playwright production routes/RSC/hydration — `tests/e2e`.
Vitest projects: `web:unit`, `web:browser`; E2E fixture API не доказывает настоящий
Symfony CORS/CSRF/TLS. Для реальной границы есть корневой `test:product:https`.
Не добавляй fixture routes в production.

UI-поведение проверяй в настоящем браузере; routing/env/server изменения —
также production build/E2E. Dev и build/start одного checkout запускай
последовательно, не удаляй `.next` работающего сервера.
Generated `next-env.d.ts`, `.next` и test reports не коммить.
Запуск standalone и границы проверок — в `README.md`.

<!-- BEGIN:nextjs-agent-rules -->

## This is NOT the Next.js you know

This version has breaking changes — APIs, conventions, and file structure may all differ from your training data. Read the relevant guide in `node_modules/next/dist/docs/` (resolved from this file's directory; in monorepos the `next` package may not be visible from the repo root) before writing any code. Heed deprecation notices.

This block is written and re-added by `next dev` — verify at `node_modules/next/dist/server/lib/generate-agent-files.js`. Removing it from a diff only re-creates the uncommitted change; committing it with your work keeps the tree clean.

<!-- END:nextjs-agent-rules -->
