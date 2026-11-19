# Tasks

## 1. Runtime и структура

- [x] 1.1 Проверить совместимые Next.js 16/React/Node и frontend-зависимости, создать `apps/web` с локальным tsconfig и минимальными FSD `_app`/`_pages`/`shared`; подтвердить build/typecheck без пустых доменных слоёв.
- [x] 1.2 Настроить env-nextjs с раздельными server/public entry points; покрыть unit-тестами отсутствующие/невалидные значения и проверить невозможность client-import server-only настроек.
- [x] 1.3 Добавить app-local dev/prod контейнерные файлы и короткую инструкцию запуска на хосте; подтвердить build/start и передать Compose-настройки backend-интегратору.

## 2. UI и локализация

- [x] 2.1 Подключить реальные exports/стили `packages/ui` в техническую страницу; проверить Next.js build и видимые стили без копирования компонентов.
- [x] 2.2 Настроить next-intl RU/EN с обязательными префиксами и default RU без browser language auto-redirect; проверить прямые URL, redirect с query, неподдерживаемый locale и язык HTML через production E2E.
- [x] 2.3 Добавить переключение языка с сохранением пути/query и начальные словари; проверить пользовательский переход и reload на обоих языках.
- [x] 2.4 Проверить мобильный и desktop layout, доступные имена/фокус/клавиатуру без screenshot baseline; зафиксировать наблюдаемые результаты browser-проверок.

## 3. Формы и API

- [x] 3.1 Добавить техническую форму на TanStack Form + Zod с явным parsed payload при transforms; покрыть unit/browser-тестами ошибки ввода, pending и сохранение значения после отказа.
- [x] 3.2 Подключить generated client и mapping Problem Details на ошибки полей/формы; проверить успех, validation error и временный отказ через fixture-upstream без новых production business endpoints.
- [x] 3.3 Реализовать отдельные browser/server factories клиента с публичным/внутренним адресом и allowlist сессионной cookie; проверить unit-тестом отсутствие глобального per-user состояния и передачи посторонних headers.
- [x] 3.4 Настроить server-only получение контекста без общего кеша; подтвердить production E2E двух параллельных пользователей и гостя с тестовым API fixture.
- [x] 3.5 Предусмотреть опциональный Sentry browser/server SDK без обязательного DSN; проверить build/start и тесты с выключенной интеграцией.

## 4. Runtime-интеграция

- [x] 4.1 После поставки backend выполнить production-web E2E против Symfony test-окружения по HTTPS на согласованных sibling/nested hosts; подтвердить прямой browser API, credentialed CORS, CSRF acceptance/rejection и отсутствие cookie на CMS.
- [x] 4.2 Проверить SSR текущей сессии против реального API и отсутствие session/error fixture routes в production-конфигурации сервисов; подтвердить изоляцию двух пользователей.
- [x] 4.3 Проверить browser bundle на отсутствие server secrets/internal URL, format/lint/typecheck/unit/browser/E2E и передать package-команды tooling-владельцу; результаты документировать без объявления business flows готовыми.

Сверка 2026-11-18 в `integration/boilerplate`: настоящий production Web,
Symfony test runtime по HTTPS, две API replicas, exact session fingerprints
при SSR и сохранение сессии после остановки одной replica проверены.
Production route collection отдельно проверена API isolated suite.
Полные результаты и границы: `docs/boilerplate-integration-verification.md`.
Готовность business flows, CMS runtime acceptance и zero-downtime не заявляется.
