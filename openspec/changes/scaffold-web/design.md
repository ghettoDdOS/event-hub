# Design

## Context

Frontend отсутствует. Пользователь выбрал Next.js 16, FSD, next-intl, TanStack Form + Zod, прямой browser -> Symfony и сессии в PostgreSQL. UI и API-клиент создаются соседними changes.

## Goals / Non-Goals

**Goals:** минимальная рабочая вертикаль интерфейс -> транспорт -> технический API, локализация и безопасный серверный контекст.

**Non-Goals:** BFF, база данных frontend, прямой доступ к CMS, TanStack Query/Zustand по умолчанию, бизнес-страницы и реальные аккаунты.

## Decisions

### Стек и структура

Next.js 16 App Router, совместимая React-версия, TypeScript, Tailwind, `next-intl`, `@tanstack/react-form`, Zod, `@t3-oss/env-nextjs`; `server-only` для server entry points. Публичные компоненты приходят из `packages/ui`, сетевой код - из `packages/api-client`.

```text
apps/web/
  app/[locale]/
  src/_app/
  src/_pages/
  src/shared/
  tests/unit/
  tests/browser/
  tests/e2e/
  tsconfig.json
```

Корневой `app` содержит Next routing adapters, FSD `_app` - инициализацию, `_pages` - композицию технической страницы, `shared` - env/API/i18n инфраструктуру. `_app`/`_pages` исключают конфликт с Next conventions. Не создавать пустые `entities`, `features`, `widgets`. Извлечение слоёв - по реальной переиспользуемости, imports только вниз и через публичные интерфейсы.

### Локализация

next-intl: `ru`/`en`, default `ru`, всегда языковой префикс. Автоопределение по браузеру не должно нарушать согласованный redirect непрефиксного адреса на русский. Переключатель сохраняет маршрут и query. Неподдерживаемый locale даёт not-found, assets/API-технические пути не становятся локализованными страницами.

Словари интерфейса принадлежат web; контентные переводы - CMS. Передавать клиентским компонентам только необходимые сообщения. Учесть язык HTML и форматирование дат/валют; timezone мероприятия не подменять системной зоной браузера при будущем выводе контента.

### Формы

Использовать TanStack Form, не React Hook Form. Zod подключается через Standard Schema. Валидация сама не гарантирует преобразованное значение: перед отправкой получить parsed payload явно, когда схема содержит преобразования. Не писать дубли API request-схем; UI-only поля и преобразования принадлежат форме.

Технический пример не создаёт пользователя или заказ. Он демонстрирует pending, validation и обработку Problem Details. Отказы моделируются fixture-upstream в тестах; production не получает endpoints искусственных ошибок.

### Env и серверная граница

Раздельные server/public env с проверкой Zod через env-nextjs. В браузер попадает только публичный API URL; внутренний адрес, секреты и server-only modules - только на сервере. Нет автоматического `SKIP_ENV_VALIDATION` для CI. Sentry browser/server SDK подключается опционально по DSN без обязательного собственного сервера; отсутствие DSN не ломает запуск.

Browser transport обращается к `api.eventhub.<my_domain>.<zone>` напрямую. Server transport использует внутренний API origin, передавая только разрешённую cookie текущего запроса, а не все входящие заголовки. Режим без общей mutable per-user конфигурации; credentialed redirects запрещены вне API.

Персональные чтения не используют общий кеш и не попадают в static prerender. Проверить cache/no-store semantics выбранного релиза Next, не включать экспериментальные cache/prefetch флаги ради шаблона.

### Тесты и запуск

Vitest unit - преобразования/env/error mapping; Browser Mode - форма и доступность. Next.js маршруты, redirects, RSC и изоляция сессий - Playwright E2E на production build/start. Скриншотных тестов нет.

Сначала E2E с контрактным fixture-upstream, затем browser -> настоящий Symfony и SSR -> тот же API в тестовом окружении. Тестовые сессии и контролируемые ошибки создаются средствами test-окружения API, не production-маршрутами. Web E2E владеет итоговой проверкой CORS/CSRF/cookie, backend - её серверными правилами.

Dev server поддерживает работу на хосте; Dockerfile и app-local конфиги допускают dev/prod Compose. Реальное HTTPS и cookie scope проверяются с адресами `eventhub.example.test`, `api.eventhub.example.test`, `cms.example.test`; тестовое доверие сертификату не переносится в production.

## Risks / Trade-offs

- RSC может случайно закешировать персональный результат: отдельный сценарий двух пользователей и гостя на production-сборке.
- Внутренний API URL может утечь через общий env export: разделённые entry points и аудит browser bundle.
- BCP содержит app-coupled транспорт: использовать только идею структуры, не его imports/auth/globals.
- UI/клиент ещё не поставлены: локальная разработка параллельна, интеграционный DoD ждёт их exports.

## Migration Plan

Поставить app-local каркас и package manifests, затем подключить реальные exports и API. Compose/root lockfile интегрируются владельцами backend/tooling. Полный выпуск без простоя и бизнес-релиз остаются отдельными задачами; smoke production start не выдаётся за доказательство zero-downtime.
