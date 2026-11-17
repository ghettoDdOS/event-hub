# Web: независимый фундамент

Next.js 16.4.5, React/React DOM 19.3.1, TypeScript 7.0.2, next-intl 4.14.9,
Tailwind 4.3.5, env-nextjs 0.13.11 и Zod 4.4.3. Проверены Node 26.13.1 и Bun 1.4.4;
app-local engines требует Node >=24. Next требует >=20.9, выбранные React и next-intl
входят в его peer ranges. Точные зависимости фиксирует локальный `bun.lock` worktree;
его объединение с остальными changes выполняется последовательно.

Реализованы только shell и локализация. `packages/ui`, `packages/api-client` и API
в этом checkout отсутствуют. Здесь нет их копий, заменяющих exports, транспорта,
форм, BFF, серверного чтения сессии или фиктивных API-маршрутов.

## Запуск на хосте

Из корня worktree:

```sh
bun install --frozen-lockfile
export NEXT_PUBLIC_API_URL=https://api.eventhub.example.test
export API_INTERNAL_URL=http://api:8080
bun run --cwd apps/web dev --port 3218
```

Открыть `http://127.0.0.1:3218/ru`. Поддерживаемые страницы: `/ru`, `/en`,
`/ru/technical`, `/en/technical`. Адрес без префикса перенаправляется на RU,
включая query. Header `Accept-Language` и cookie не выбирают язык.
Переключатель сохраняет путь и повторяющиеся query-параметры; используются обычные
ссылки с полноценной навигацией. Неизвестные языковые коды возвращают 404.

Оба адреса обязательны и проверяются как HTTP(S) origin при build/dev и production start:
без credentials, пути кроме `/`, query и fragment. Например, `http://api:8080`
и `https://api.eventhub.example.test/` допустимы, адрес с `/v1` — нет.
Это согласовано с проверенным интерфейсом `@eventhub/api-client`.
Адреса пока не используются для сетевых запросов. Публичный URL фиксируется при сборке;
при запуске указывать то же значение. Внутренний URL задаётся отдельно при запуске.
`public.ts` и `server.ts` — отдельные entry points; `server.ts` защищён `server-only`.
Не создавать общий barrel с серверными настройками для Client Components.
`.env.example` содержит пример значений, автоматического skip validation нет.

Production на хосте:

```sh
bun run --cwd apps/web build
PORT=3217 bun run --cwd apps/web start
```

`start` валидирует env до открытия порта, копирует static assets в standalone output
и запускает сгенерированный Next server. Валидация runtime отдельно собирается Bun
для Node, чтобы не зависеть от dev node_modules. При изменении исходников нужен новый build.
Dev и production проверки запускаются последовательно; не удалять `.next` у работающего dev.

## Проверки для tooling-владельца

Команды из корня checkout, env — как выше:

```sh
bun run --cwd apps/web fmt:check
bun run --cwd apps/web typecheck
bun run --cwd apps/web test:unit
bun run --cwd apps/web test:browser
bun run --cwd apps/web build
WEB_E2E_PORT=3217 bun run --cwd apps/web test:e2e
```

Unit-тестам не нужны env, сеть или сервер. Browser Mode использует Chromium и
app-local Vitest-конфиг; production E2E запускает standalone server самостоятельно,
не переиспользует занятый порт, retries выключены. Выбирать свободный `WEB_E2E_PORT`.
Установка браузера при необходимости: `bunx playwright install chromium`.
Скриншотных baseline нет. Корневые scripts/config/hooks и общая lint-политика
принадлежат quality; отдельный фиктивный lint script здесь не добавлен.

Vitest-проекты называются `web:unit` и `web:browser`; их root привязан к каталогу
конфига, а не к cwd. Из корня можно выполнить оба проекта напрямую:

```sh
bunx --no-install vitest run --config apps/web/vitest.config.ts
```

Из `apps/web` работают `bun run test:unit` и `bun run test:browser`.
Generated `next-env.d.ts`, `.next`, test results и отчёты раннеров исключены из Git;
Next-команды восстанавливают декларации типов при необходимости.

## Передача backend-интегратору

Контекст сборки — корень репозитория. Dockerfile и Dockerfile.dockerignore — app-local.

```sh
docker build -f apps/web/Dockerfile --target production \
  --build-arg NEXT_PUBLIC_API_URL=https://api.eventhub.example.test \
  --build-arg API_INTERNAL_URL=http://api:8080 \
  -t eventhub-web-local .
docker run --rm -p 127.0.0.1:3219:3000 \
  -e NEXT_PUBLIC_API_URL=https://api.eventhub.example.test \
  -e API_INTERNAL_URL=http://api:8080 eventhub-web-local
```

Для dev выбрать target `development`, задать те же env и порт контейнера 3000.
Production работает пользователем `node`; контейнер слушает `0.0.0.0:3000`.
`PORT` и `WEB_HOST` доступны для изменения listen address.
Smoke URL `/ru` проверяет только web runtime, не доступность будущего API.
Значения build args — адреса, не секреты. Общий Compose, HTTPS, сети и домены
интегрирует backend change в свою продуктовую модель, этот change их не меняет.

## Структура и последующая интеграция

`app/[locale]` — тонкие routing adapters; `src/_app` — layout и стили;
`src/_pages/technical` — композиция страницы; `src/shared` — env и i18n.
Public API страницы — `index.ts`, i18n — свой `index.ts`, env разделён по runtime.
Пустых `entities`, `features`, `widgets` нет. Шадсн-компоненты и токены здесь не
создаются: интеграция использует будущие реальные exports UI на Base UI.

После поставки зависимостей остаются задачи 2.1, 2.4, 3.1–3.5, 4.1–4.3 OpenSpec.
Формы должны использовать TanStack Form + Zod Standard Schema, с явным parse
при transforms. Browser обращается к API напрямую; сервер использует внутренний
origin и только allowlisted cookie текущего запроса. Общего mutable per-user
клиента и shared cache персональных ответов быть не должно. Эти гарантии ещё
нужно реализовать и проверить с настоящим клиентом/backend, включая двух
пользователей, гостя, credentialed CORS, CSRF и HTTPS sibling/nested hosts.
Sentry SDK пока не подключён. После UI-интеграции повторить layout/accessibility.
Полная готовность web и бизнес-сценариев этим фундаментом не подтверждается.

Интерфейс API-клиента из worktree `setup-contract-codegen` проверен только для чтения:
exports `.`, `/types`, `/schemas`, browser/server factories и compile-only consumer.
Это уведомление о готовности интерфейса, не его перенос или передача ownership.
Последовательная интеграция пакета, общего lockfile и проверка Next build с ним
остаются отдельным шагом. Три текущих GET-метода не заменяют test fixtures для
отправки данных формы и проверки персонального серверного контекста.
