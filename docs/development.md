# Проверки разработки

Установка зависимостей без запуска lifecycle scripts:
`bun install --frozen-lockfile --ignore-scripts`. Hooks устанавливаются явно
через `bun run hooks:install`, удаляются через `bun run hooks:uninstall`.
У Lefthook есть собственный postinstall, вызывающий `lefthook install`;
обычная установка с разрешёнными scripts может установить hooks автоматически.
До общей интеграции не запускайте его в связанном worktree: каталог hooks
может быть общим для всего репозитория.
`no_auto_install: true` запрещает штатный auto-sync при выполнении hooks;
явный `hooks:install` остаётся отдельным действием владельца репозитория.

## Соглашения команд

| Назначение                          | Корень                                                  | Новый TS-пакет                                                        | PHP-приложение                          |
| ----------------------------------- | ------------------------------------------------------- | --------------------------------------------------------------------- | --------------------------------------- |
| Исправить форматирование            | `bun run fmt`, `bun run fmt:php`                        | `fmt` или `fix`                                                       | app-local `format`                      |
| Проверить форматирование без записи | `bun run fmt:check`, `bun run fmt:php:check`            | `fmt:check` или `check`                                               | app-local `format:check`                |
| Статический анализ                  | `bun run lint`, `bun run lint:php`                      | `lint`                                                                | API Composer `analyse`, CMS `lint`      |
| Проверить типы                      | `bun run typecheck`                                     | `typecheck`                                                           | PHPStan через `lint`                    |
| Тесты                               | `test`, `test:unit`, `test:browser`, `test:integration` | `test`, при наличии соответствующих suites `test:unit`/`test:browser` | Composer `test:unit`/`test:integration` |
| Проверить генерацию без записи      | `bun run generate:check`                                | `generate:check` у api-client                                         | не требуется без генератора             |

Существующие `fmt` и имена suites сохраняются. Не создавать пустые команды,
`--passWithNoTests` или `--if-present` для обязательных проверок подключённого
приложения. Root typecheck требует script у каждого workspace с локальным tsconfig;
YAML-only contracts и пакет JSON presets не требуют фиктивного typecheck.
`bun run --cwd packages/contracts lint` проверяет все зарегистрированные OpenAPI.
Генерация клиента должна сравнивать состав и содержимое временного результата,
включая новые файлы, не менять dirty worktree.

Каждый новый TS-пакет содержит свой tsconfig, расширяющий
`@eventhub/typescript-config/base.json`, `node.json`, `react.json` или `next.json`.
React preset предназначен для библиотек/Vite; Next preset сохраняет JSX для Next.
Новые скрипты, тесты и JS-related конфиги пишутся на TypeScript.
Пакетный typecheck должен быть read-only: отключайте запись incremental cache
(`tsc --incremental false`) в командах, используемых pre-push.

Пакет с `vitest.config.ts` владеет discovery своих тестов целиком. Его проекты
называются `<package>:unit`, `<package>:browser` или `<package>:storybook`.
Корень подключает конфиги `apps/*/vitest.config.ts` и
`packages/*/vitest.config.ts`, исключая эти каталоги из fallback-проектов.
Локальный конфиг задаёт свой `root` и `include`; настройки root автоматически
не наследуются конфигом из файла. Истории UI выполняются только Storybook-проектом;
не дублировать их browser-тестами. Playwright E2E принадлежит web.

## Владельцы и интеграция

| Владелец               | Область                                                                                              |
| ---------------------- | ---------------------------------------------------------------------------------------------------- |
| setup-quality-tooling  | root scripts/package.json, Lefthook, commitlint, oxlint, общие TS/Vitest конфиги, финальный bun.lock |
| setup-contract-codegen | contracts EventHub, Redocly registration, packages/api-client                                        |
| scaffold-ui-kit        | packages/ui, apps/docs-ui                                                                            |
| scaffold-web           | apps/web и app-local runtime/E2E                                                                     |
| scaffold-backend       | apps/api, последовательная интеграция отдельного product Compose                                     |
| scaffold-bitrix-cms    | apps/cms, bootstrap и декларация сервисов/томов для backend                                          |

Root configs и bun.lock интегрируются последовательно после поставки реальных
пакетов. PHP-команды должны выполняться в собственном runtime API/CMS;
проверки ядра Битрикса и форматирование vendor не включаются.
Реальные API/CMS scripts и client freshness подключены к общим командам;
полный runtime/HTTPS охват ещё не подтверждён.

Тяжёлые suites требуют Docker Engine/Compose, доступ к daemon и подготовленные
образы/браузер. Стенд зависимостей описан в [dependencies.md](dependencies.md).
API HTTP smoke и Web fixture E2E уже доступны отдельно от общей HTTPS acceptance.
Пустой browser suite или недоступный Docker завершаются ошибкой.
Webhook-проверки используют получателя внутри временной Docker-сети.
Доступность входящих портов хоста и настройка firewall не являются prerequisite.

## Hooks и index

Pre-push получает от Git все отправляемые refs и выбирает проверки по файлам
во всём диапазоне отправляемых коммитов, а не только в последнем коммите.
Переименования учитываются в старой и новой области, удаления и force-push
тоже учитываются. Для новой ветки исключаются коммиты, уже известные на remote
по локальным tracking refs; при отсутствии таких refs проверяется вся история.
Если диапазон определить нельзя, push отклоняется.
Ручной `bun run check:push` сравнивает HEAD с upstream текущей ветки;
без upstream он завершается ошибкой. Index и незакоммиченные изменения
не участвуют в выборе проверок. Сами проверки читают текущий checkout, поэтому
перед push нескольких веток проверяйте их в соответствующих checkout.

Области проверок:

- Markdown и документация: форматирование изменённых существующих файлов.
  Изменение одного `AGENTS.md` не требует запуска приложения.
- API и CMS: PHP format-check, анализ и unit-тесты только своего приложения.
- TS-приложения и пакеты: lint, typecheck и существующие suites своей области.
  Общие UI, API-клиент и runtime двойников также проверяют своих потребителей.
- OpenAPI: lint контрактов и проверки потребителей соответствующего API.
  EventHub также требует свежести generated клиента; контракты платёжного
  и партнёрского двойников не запускают генерацию EventHub.
- Общие TS presets: TS-области и tooling, без PHP. Общие настройки formatter
  и linter проверяют все файлы соответствующего инструмента.
- Runner'ы проверок, Lefthook и tooling-тесты: lint/typecheck tooling и его
  регрессионные тесты, без запуска продуктового PHP runtime.
- Root `package.json`, `bun.lock`, `bunfig.toml`: весь базовый набор проверок
  и регрессии tooling. Инфраструктура: tooling и integration suites.

Карта зависимостей и владельцев находится в `scripts/check-scope.ts`;
при добавлении workspace или зависимости между областями обновляйте её и тесты.
Отказ выбранной проверки останавливает цепочку. Отсутствие prerequisites
не считается успешной проверкой и не приводит к пропуску приложения.

`bun run check` сначала требует Docker/Compose, затем без фильтра по изменениям
запускает `fmt:check`, `fmt:php:check`, `lint`, `lint:php`, `typecheck`,
`lint:contracts`, `generate:check`, `test:unit`, `test:php:unit`, `test:browser`
и `test:integration`, `test:php:integration`, `test:product:smoke`,
`test:product:https`, `test:e2e`.
Тяжёлые suites создают runtime/cache и одноразовые инфраструктурные ресурсы;
они не должны изменять исходники или index. Проверки webhook не создают
получателя на хосте и не требуют системной авторизации для настройки сети.

`test:product:config` проверяет поставленную API product Compose-модель;
`test:product:preflight` проверяет готовность restore set на четырёх изолированных
PHP-сценариях без CMS. `test:product:smoke` добавляет этот preflight и настоящий
API HTTP smoke владельца backend.
Он запускает раздельные API workers в своём проекте, проверяет операторские
команды и останавливает стенд без удаления томов. Отдельный
`bash apps/api/bin/test-unleash.sh` требует OpenSSL и API vendor из закреплённого
lockfile; он проверяет настоящий Unleash в собственной сети и PostgreSQL.
Порядок выпуска, резервного копирования и ограничения приёмки см. в
[API release runbook](../apps/api/docs/release-runbook.md).
`test:e2e` собирает Web и запускает его Playwright suite с fixture API.
`test:product:https` запускает переданный backend runner в одноразовых projects:
настоящий production Web с generated клиентом формы, SSR двух независимых
сессий и гостя, CORS/CSRF/cookie checks, две API replicas,
failover и сохранность API после обычного dependency и product down/up. Test-only observer
сравнивает SHA-256 переданных session cookies и реальных FPM upstream;
проверяется та же браузерная сессия при SSR после остановки одного API.
Raw SID/token не сохраняются в observer; browser state живёт только в закрытом
одноразовом каталоге runner. Chromium из закреплённого Playwright image работает
в собственной edge-сети. Для подтверждённого тестового аккаунта проверяются
login rotation, отклонение старого CSRF, браузерный preflight с `Idempotency-Key`
и повтор принятого заказа. Fixture снимка не заменяет CMS. По умолчанию нужен
свободный loopback TLS port 18443; другой задаётся через `ACCEPTANCE_HTTPS_PORT`.
Тома после остановки не удаляются.
Runner не запускает и не устанавливает CMS. Проверка восстановленной CMS,
её login/logout и persistence требует согласованного окна с владельцем.
Успех smoke/fixture E2E **не** закрывает общую Web/API/CMS acceptance.
Независимые HTTPS-пробы и профиль будущего полного прогона описаны в
[оснастке приёмки](production-acceptance.md).

Pre-commit последовательно вызывает те же `fmt`, `lint` и contracts lint.
Изменения YAML/JSON в `packages/contracts/**`, включая Redocly config,
запускают полный Redocly lint всех API. Изменения Markdown его не запускают.
Удалённые файлы не передаются форматтерам.
oxfmt сохраняет форматирование OpenAPI, generated и поддерживаемых конфигов;
новых исключений этих каталогов нет. PHP CS Fixer получает только staged PHP
API/CMS и API `bin/console`, использует app-local config и `--path-mode=intersection`:
собственные Finder exclusions сохраняются. Удалённые файлы и Fixtures пропускаются,
symlink за пределы приложения отклоняется. Сначала выполняется dry-run проверки
синтаксиса, затем автоисправление; при полном запуске явно передаётся `.` для discovery.
Изменения Composer/PHPStan/CS Fixer config дополнительно требуют полного PHP
format-check и анализа соответствующего приложения, а не обоих сразу.
Ядро CMS, vendor и загрузки не форматируются.
Commit-msg использует conventional preset commitlint; русский subject разрешён,
например `feat: добавить проверку`. Сообщение не переписывается.

Lefthook закреплён на 2.2.2. Его штатная поддержка partial staging скрывает
unstaged hunks, `stage_fixed` добавляет форматирование staged-версии в index,
после чего Lefthook восстанавливает unstaged работу. Имена файлов с пробелами
передаются отдельными аргументами, formatter и lint не запускаются параллельно.
В командах `bun run fmt -- -- {staged_files}` и `bun run lint -- -- {staged_files}`
первый `--` поглощает Bun, второй завершает разбор опций formatter/linter:
даже имя `--check.ts` передаётся как путь, а не как CLI-флаг.

При отказе сначала прочитайте вывод. Если форматирование пересеклось с unstaged
hunk, Lefthook отклоняет hook и восстанавливает прежние index и worktree.
Не следуйте общему совету `git add -A`, если нужна выборочная подготовка.
Проверьте `git diff --cached` и `git diff`, исправьте синтаксис/lint или
подготовьте желаемые hunks через `git add -p`, затем повторите коммит.
Исправления форматтера при успешной команде могут остаться staged, даже если
следующая проверка отклонила коммит; просмотрите оба diff перед повтором.
Если процесс был аварийно прерван, сохраните копии изменённых файлов и проверьте
`git stash list` и `git rev-parse --git-path info/lefthook-unstaged.patch`;
не удаляйте резервные данные и не выполняйте reset/checkout поверх своей работы.

Воспроизведение штатного восстановления, установки/удаления hooks и отказов
без изменения текущего index:
`bunx --no-install vitest run --project integration infra/tests/quality-tooling.test.ts`.
Тесты создают одноразовые репозитории в системном temp и удаляют только их.
При ограничениях sandbox вложенным CLI может требоваться запуск вне sandbox.

Документация: [Lefthook stage_fixed](https://github.com/evilmartians/lefthook/blob/v2.2.2/docs/configuration/stage_fixed.md),
[регрессия восстановления при конфликте](https://github.com/evilmartians/lefthook/blob/v2.2.2/tests/integration/restore_unstaged_on_conflict_with_stage_fixed.txt).

## PHP и runtime prerequisites

- Нужны доступный Docker daemon и локальные образы: API
  `eventhub-scaffold-backend-php:8.5.12` (или явный `API_IMAGE`) и CMS PHP 8.4,
  закреплённый digest в `apps/cms/bin/cms.sh`. Formatter использует `--pull=never`
  и `--network none`, не скачивает runtime во время коммита.
- Установите app-local vendor строго из соответствующего `composer.lock`,
  в PHP runtime владельца; см. [API README](../apps/api/README.md) и
  [CMS README](../apps/cms/README.md). Host PHP fallback не используется.
  Formatter-check монтирует приложение и vendor read-only, отключает cache.
- `lint:php` требует API dev XML. Прогрев:
  `bash apps/api/bin/runtime.sh php bin/console cache:warmup --env=dev`.
  Затем нужны private `CMS_ENV_FILE`, подготовленное ядро, Composer tools
  и один запущенный `cms-php` своего app-local runtime. Root проверяет `/app`
  mount текущего worktree и отказывает при чужом runtime; private env не печатается.
  Не заимствуйте контейнер соседней ветки и не запускайте bootstrap/license автоматически.
- `test:php:unit` запускает реальные API/CMS unit suites в отдельных PHP-контейнерах,
  без CMS core/DB. `test:php:integration` сначала проверяет свой CMS runtime,
  затем запускает API `test:isolated` с уникальными DB/SMTP/Compose projects и
  CMS `test:integration` / `test:runtime`. CMS требует выделенную test DB
  согласно README; product DB использовать нельзя.
- Для одной PHP-области: `bun run lint:php api`, `bun run test:php:unit cms`,
  `bun run fmt:php:check --app api`. Без ограничения сохраняется проверка обоих
  приложений. Выбор области не отменяет её собственные prerequisites.
- Для Web build/typecheck/E2E задайте значения из `.env.example`, например
  `NEXT_PUBLIC_API_URL=https://api.eventhub.example.test` и
  `API_INTERNAL_URL=http://api:8080`. Browser suites требуют установленный Chromium.

Целевые PHP/tooling regression без тяжёлого foundation suite:
`bunx --no-install vitest run --project integration infra/tests/php-hooks.test.ts infra/tests/php-command.test.ts infra/tests/check-command.test.ts`.
PHP hook fixtures используют реальные локальные образы и app-local vendor;
dispatch fixtures проверяют отказ prerequisites/маршрутизацию, но не заменяют PHPStan CMS.
