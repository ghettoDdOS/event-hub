# EventHub: инструкции для агентов

Этот файл задаёт правила всего монорепозитория. Перед изменением приложения или
пакета прочитай его локальный `AGENTS.md`: он уточняет правила своей области.
Команды ниже выполняются из корня checkout, если явно не указано другое.

## Карта проекта

EventHub — платформа мероприятий. Сейчас реализован технический scaffold;
наличие runtime и тестовых двойников не означает готовность бизнес-сценариев.

| Область             | Каталог                      | Назначение                                                         |
| ------------------- | ---------------------------- | ------------------------------------------------------------------ |
| API                 | `apps/api`                   | PHP 8.5, Symfony 8.1, Doctrine/PostgreSQL, RabbitMQ, сессии и HTTP |
| Web                 | `apps/web`                   | Next.js App Router, React, FSD, next-intl, TanStack Form/Zod       |
| CMS                 | `apps/cms`                   | Классический Битрикс, PHP 8.4, собственная Percona/MySQL           |
| UI-каталог          | `apps/docs-ui`               | Storybook/Vite, interaction и accessibility tests                  |
| Платёжный двойник   | `apps/payment-gateway`       | Тестовые платежи, возвраты и webhook                               |
| Партнёрский двойник | `apps/partner-api`           | Выпуск билетов и неоднозначные результаты запросов                 |
| Почтовые сбои       | `apps/mail-chaos`            | Контроллер Toxiproxy перед Mailpit                                 |
| HTTP-контракты      | `packages/contracts`         | Исходные OpenAPI EventHub и двойников, Redocly                     |
| API-клиент          | `packages/api-client`        | Kubb codegen и проверяемый browser/server transport                |
| Общий UI            | `packages/ui`                | React source package, Base UI/shadcn, Tailwind                     |
| Runtime двойников   | `packages/mock-support`      | Общие CommonJS-утилиты без внешних runtime-зависимостей            |
| Тестовая оснастка   | `packages/test-support`      | Изолированный Compose, HTTP/SMTP fixtures                          |
| TS-конфигурация     | `packages/typescript-config` | Общие JSON presets                                                 |

В каждом перечисленном каталоге есть собственный `AGENTS.md`.
`infra/` содержит инфраструктуру и сквозные тесты, `scripts/` — общие runner'ы,
`openspec/` — спецификации и changes.

## Источники истины

- Исполняемые команды и версии: `package.json`, app-local manifests/lockfiles,
  `Makefile`, `scripts/`, конфиги тестов и Compose.
- Актуальные продуктовые решения: `docs/decisions.md`. По перечисленным в нём
  вопросам он заменяет прежние правила базового ТЗ и архитектуры, но не означает
  реализацию требований. Остальные требования базового ТЗ сохраняются.
- Спецификации поведения и change workflow: `openspec/specs/` и относящийся к
  задаче change. Архив `openspec/changes/archive/` — история, не список
  незавершённых работ; не возвращай из него заменённые продуктовые правила.
- HTTP wire-контракты: исходники `packages/contracts/**/openapi/`.
- Проверки и prerequisites: `docs/development.md`, затем README нужной области.
- Разделение dependency/product окружений: `docs/dependencies.md`,
  `apps/api/README.md`; CMS recovery: `apps/cms/research/product-handoff.md`.
- История приёмки: `docs/boilerplate-integration-verification.md`. Читай итоговые
  разделы: ранние записи README и отчётов могут описывать уже пройденный этап.

Не выдавай планируемые auth, бизнес-модули, outbox или zero-downtime за реализованные.
При существенном расхождении требований и кода назови конфликт до изменения поведения.

## Общие правила работы

- Инструкции, документация и общение — на русском; код и идентификаторы — на английском.
  При правке существующих тестов и комментариев сохраняй локальный стиль.
- Читай затрагиваемый код и соседние тесты до правок. Предпочитай существующие
  реализации новым абстракциям и зависимостям.
- Меняй только область задачи. Не откатывай чужую работу, не форматируй монорепо
  целиком и не изменяй index, hooks или lockfiles без необходимости.
- Код должен объясняться именами, типами и тестами. Комментарии нужны для
  неочевидных ограничений, не для пересказа кода.
- Изменение поведения начинай с проверяемого теста; багфикс — с регрессионного.
  Чистая документация не требует запуска продуктового runtime.
- Одна сквозная фича оформляется согласованно для contracts/API/web/CMS.
  Если работа ведётся через OpenSpec, используй один change на фичу; не создавай
  отдельные несовместимые FE/BE-контракты. Общие root configs и `bun.lock`
  интегрируй последовательно между параллельными задачами.

## UI kit

- Собирай React-интерфейсы EventHub на shadcn/Base UI через общий UI kit
  `@eventhub/ui` (`packages/ui`). Правило действует и для прототипов.
- Сначала проверь, есть ли нужный UI-компонент в ките. Если нет, добавь его
  туда и опубликуй через subpath export. Только потом подключай его на
  экране. Не создавай локальные дубли и не подменяй недостающие
  компоненты браузерными контролами ради быстрого макета.
- Предметные компоненты и экраны собирай из компонентов кита; бизнес-логику
  и сценарии оставляй у потребителя.

## Contract-first

При изменении endpoint, payload, HTTP-статуса или авторизации:

1. Обнови исходный OpenAPI и проверь `bun run lint:contracts`.
2. Для EventHub перегенерируй клиент: `bun run --cwd packages/api-client generate`.
3. Согласуй реализацию API, потребителей и тесты.
4. Выполни `bun run generate:check` и проверки затронутых областей.

Не редактируй `packages/api-client/src/generated/` вручную. Не дублируй wire-схемы
в README или рукописных типах. Не меняй совместимость API без явного требования.
У EventHub Problem Details, у двойников собственные форматы ошибок — не унифицируй
их попутно и не переноси auth/error conventions из другого проекта.

## Окружение и безопасность

- Workspace manager — Bun, общий lockfile — `bun.lock`. Начальная установка:
  `bun install --frozen-lockfile --ignore-scripts`. Не создавай npm/yarn lockfiles.
  Для dependency tooling нужен Node 22.12+, для web — Node >=24.
- PHP/Composer/Pest/PHPStan/CS Fixer запускай только в соответствующем Docker
  runtime API или CMS. Версии PHP и app-local `composer.lock` у них разные.
- `make up/down/calm/chaos-default` управляют только dependency-стендом.
  Product запускается через `scripts/product.sh` с явными stack/project/env;
  не подменяй его dependency Compose-моделью.
- Для тестов нужны собственные project names, свободные loopback-порты и
  выделенные тестовые БД. Не используй контейнеры, сети или тома соседнего worktree.
- `down` сохраняет данные. Reset, удаление томов, CMS bootstrap/restore, остановка
  чужого runtime и принятие лицензии требуют явного согласования; не выполняй их
  как автоматическое исправление ошибки или подготовку обычной проверки.
- Не коммить реальные `.env`, credentials, cookies, CSRF tokens, CMS core/uploads,
  private settings или recovery artifacts; не печатай их в отчётах.
- Не меняй hosts, firewall или системное доверие сертификатам ради тестов.
  Webhook receiver находится внутри временной Docker-сети.

## Проверки и сдача

```sh
bun run fmt:check
bun run lint
bun run typecheck
bun run lint:contracts
bun run generate:check
bun run test:unit
bun run test:browser
```

Выбирай проверки по изменённой области. Pre-push выбирает проверки по всем
отправляемым коммитам/refs и зависимым потребителям; карта — `scripts/check-scope.ts`.
Ручной `bun run check:push` использует диапазон upstream..HEAD. Markdown не требует
PHP runtime. `bun run check` выполняет полный набор без фильтра, включая Docker
integration, product smoke/HTTPS и Web E2E. Их prerequisites перечислены в
`docs/development.md`; это не автономные JS-only команды.

Не добавляй пустые scripts, `--if-present`, `--passWithNoTests` или suppressions,
чтобы обойти обязательную проверку. Форматирование — oxfmt/CS Fixer, анализ —
oxlint/PHPStan; не вводи параллельный набор инструментов без требования.
Hooks устанавливаются отдельно и осознанно: они могут быть общими для worktree.
Коммиты проверяются Conventional Commits, русский subject разрешён; обязательных
тикетных trailers из БЧП здесь нет.

Перед сдачей проверь diff и перечисли фактически выполненные проверки.
Недоступный Docker, CMS runtime или env — ограничение проверки, не PASS.
Не называй fixture E2E доказательством реальной Web/API/CMS HTTPS-интеграции.

## Документация библиотек

Для задач, зависящих от API библиотеки, framework, SDK, CLI или cloud service,
проверяй актуальную документацию через Context7, даже для знакомых инструментов:

1. `npx ctx7@latest library <официальное имя> "<конкретный вопрос>"`
2. Выбери релевантный ID `/org/project` по имени, источнику и содержимому.
3. `npx ctx7@latest docs <ID> "<один конкретный аспект>"`

Не более трёх Context7-команд на вопрос; `library` обязателен перед `docs`, кроме
случая, когда пользователь уже дал ID. Для конкретной версии используй ID версии
из результата. Запускай Context7 вне default sandbox с необходимым разрешением.
При quota error сообщи об этом и предложи `npx ctx7@latest login` или
`CONTEXT7_API_KEY`, не подменяй проверку памятью. Не отправляй секреты в запросах.
Для чистой документации репозитория, рефакторинга без зависимости от API платформы
и общих программных концепций Context7 не нужен.
