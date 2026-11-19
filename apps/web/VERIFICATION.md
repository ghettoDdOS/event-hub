# Проверки независимого web-фундамента

Дата: 2026-11-17. Worktree `scaffold-web`, ветка `feat/scaffold-web`, HEAD содержит
`e19bfd7795f56ea92882b498fa54a7a87479a25d`. Основной checkout использован только
для чтения планов/skills. Собственный OpenSpec change перенесён через apply_patch;
смысл planning artifacts сохранён, меняются только проверенные checkbox.

## Выполненные проверки

| Требование                       | Проверка                                                                      | Результат                                                                                                                      |
| -------------------------------- | ----------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------ |
| Стек и FSD                       | app-local production build, Next typegen + TypeScript                         | Успех; маршруты `[locale]` и `[locale]/technical`, без доменных слоёв                                                          |
| Отсутствующие/невалидные env     | `test:unit`, env schema cases                                                 | 10 env cases, отсутствие и неверный URL отклоняются                                                                            |
| Путь и query                     | `test:unit`, languageHref                                                     | 2 cases, вложенный путь, повторяющиеся и кодированные параметры                                                                |
| Разделение env                   | временный Client Component импортировал `server.ts`, запущен production build | Ожидаемый exit 1: `'server-only' cannot be imported from a Client Component module`; probe удалён, обычный build снова успешен |
| Runtime env                      | start без `API_INTERNAL_URL`                                                  | Ожидаемый exit 1, понятная ошибка env до listen                                                                                |
| Метки переключателя              | Vitest Browser Mode / Chromium                                                | 1 тест, доступное имя nav, href, lang и aria-current                                                                           |
| Locale routing                   | production Playwright E2E                                                     | RU/EN direct URL, серверный HTML `lang`, default RU при EN header/cookie, root и nested redirects                              |
| Сохранение навигации             | production Playwright E2E                                                     | RU → EN → RU, query/path и reload на обоих языках, без pageerror                                                               |
| Неизвестный язык/технические URL | production Playwright E2E                                                     | `/de`, `/fr/technical`, `/pt-BR/technical`, `/api/missing`, missing asset и `_next` дают 404 без redirect                      |
| Layout и клавиатура              | production Playwright E2E desktop + mobile Chromium                           | Нет горизонтального overflow, Tailwind CSS загружен; desktop Tab/Enter, skip link, visible focus                               |
| Browser bundle                   | 10 `.next/static/**/*.js` файлов                                              | Нет `API_INTERNAL_URL` и sentinel `api-internal.example.test`                                                                  |
| Production контейнер             | Dockerfile target production, изолированный порт 3219                         | Запуск standalone, EN HTML 200, корректный lang/heading, CSS asset 200                                                         |
| Dev runtime                      | Next 16.4.5 Turbopack, порт 3218, agent-browser 0.43.0                        | RU/EN видны, query сохранён; React tree подтверждает серверные layout/page и клиентский переключатель                          |
| Next dev MCP                     | tools/list, get_routes, get_compilation_issues, get_errors                    | Оба маршрута найдены, issues/configErrors/sessionErrors пусты                                                                  |

Playwright: 5 сценариев × 2 viewport = 10 passed, 0 skipped, 0 retries; около 3 секунд.
Browser Mode: 1 passed, около 0.9 секунды. Unit: 12 passed, около 0.2 секунды.
Проверки запускаются из `apps/web` через команды README. Скриншотная регрессия
не использовалась. Проверка screen reader и реальные мобильные устройства не проводилась.

## Обнаруженные ограничения и исправления

- Добавлен regression case `/eng/technical`: исходно 307 вместо 404;
  расширение проверки неизвестных locale на трёхбуквенные коды устраняет redirect.
- Development target также проверен на порту 3220: RU HTML 200 с корректным lang/heading.
- Первый Browser Mode столкнулся с sandbox `listen EPERM`; прогон вне sandbox
  выполнен. Первое разрешение нового browser dependency вызвало Vite reload;
  зависимость добавлена в optimizeDeps, повторный прогон прошёл без reload.
- Первый production-контейнер не находил env-nextjs у runtime-скрипта: Next
  встраивает пакет в bundle. Runtime env validation теперь собирается отдельно
  Bun для Node; контейнерный запуск повторно проверен.
- Stryker 10.1.1 core/vitest-runner заявляет Vitest >=2 и Node >=22, но пробный
  запуск с TypeScript 7.0.2 падает до dry run: `ts.parseConfigFileTextToJson is not a function`.
  Mutation score не получен, запуск не считается успешным. Неработающие dependencies
  и configs удалены; TypeScript не понижен. Дальнейшая совместимость — tooling work.
- В Playwright окружение выдаёт предупреждение о FORCE_COLOR/NO_COLOR; тестовые
  assertions проходят, retries не использовались для сокрытия ошибок.
- Общий lint/hook pipeline принадлежит quality. Runtime API/HTTPS/security suites
  не запускались: UI/API-client/backend отсутствуют. Никаких fake интеграций нет.

Это проверка самостоятельного shell, а не полный DoD `scaffold-web`.

## Повторная проверка после fork

Дата: 2026-11-17. Исходные ограничения сохранены: только текущий worktree
`feat/scaffold-web`, без переноса кода соседних веток, коммитов и push.
`packages/ui`, `packages/api-client` и `apps/api` в текущем checkout отсутствуют.
Прогресс OpenSpec остаётся 5/15; зависимые задачи не отмечены выполненными.

- `fmt:check`: 37 файлов, успешно.
- `test:unit`: 12 passed, 2 файла, 158 мс.
- `test:browser`: 1 passed, 721 мс, вне sandbox. Первый запуск внутри sandbox
  остановился до выполнения тестов из-за `listen EPERM`.
- Production build и `typecheck` с обязательными env: успешно.
  Первый build внутри sandbox получил `EPERM` при обработке CSS; повтор вне
  sandbox воспроизвёл ошибку. После переноса только generated-кеша
  `.next/cache/turbopack` в `/tmp/eventhub-scaffold-web-turbopack-20261117-1736`
  сборка вне sandbox прошла. Это наблюдение, не исправление исходников Next.
  По документации установленной версии и Context7 cache сохраняется между build.
- Production E2E на порту 3217: 10 passed, 2.4 с, без retries и skipped;
  временный сервер завершён раннером.
- Browser JS повторно проверен на `API_INTERNAL_URL` и
  `api-internal.example.test`: совпадений нет.
- Production start без `API_INTERNAL_URL`: ожидаемый exit 1 до открытия порта.
  Первый `typecheck` без env также отклонён валидатором; с env прошёл.
- Dev восстановлен на `http://127.0.0.1:3218/ru`; лог процесса:
  `/tmp/eventhub-scaffold-web-dev-3218.log`.
  Next MCP возвращает оба маршрута, пустые `issues`, `configErrors`
  и `sessionErrors`. React tree подтверждает серверные `LocaleLayout`/
  `TechnicalPage` и клиентский `LanguageSwitcher`.

Docker smoke и мутационный запуск в этом продолжении не повторялись.
Исторические результаты выше не заменяют проверку будущей UI/API-интеграции.

## Согласование API origin

Дата: 2026-11-17. После уведомления `setup-contract-codegen` выполнена локальная
подготовка env, без переноса пакета, чужого lockfile и изменений чужого worktree.
Для public/internal адресов используется общая схема HTTP(S) origin без
credentials, пути кроме `/`, query и fragment; значение не преобразуется.

- Сначала добавлены тесты: 12 новых отрицательных случаев упали, потому что
  прежняя URL-проверка принимала несовместимые с клиентом адреса.
- После исправления: 32 unit passed, включая 12 отрицательных и 8 положительных
  случаев public/internal origin, локальные имена, IPv4/IPv6, порт и корневой `/`.
- `fmt:check`: 38 файлов; production build и typecheck с валидными env успешны.
- Browser Mode: 1 passed, около 1.1 с. Production E2E: 10 passed, 2.5 с,
  без retries/skipped. Предупреждение FORCE_COLOR/NO_COLOR сохраняется.
- Production start с credentials в public URL и с `/v1` во внутреннем URL:
  ожидаемый exit 1 до listen, значения конфигурации не раскрываются.
  Первый вспомогательный subprocess-probe требовал отдельный текст refinement
  в captured output и упал на этом assertion; прямой запуск подтвердил сообщение,
  повторная проверка обоих env через package start подтвердила отказ и exit code.
- Повторный аудит 10 browser JS файлов: нет `API_INTERNAL_URL` и
  `api-internal.example.test`.

API factories, формы, SSR session fixtures, Sentry и настоящий backend не
подключены. OpenSpec остаётся 5/15. Изменение устраняет обнаруженное расхождение
конфигурации, но не подтверждает runtime-интеграцию `@eventhub/api-client`.

## Checkpoint перед промежуточными коммитами

Дата: 2026-11-17. После fast-forward ветки `feat/scaffold-web` базовый HEAD:
`45e1660c98457a3b9091af9406b1b1cdd6dbdaa9`. Пользователь разрешил локальные
implementation commits; прежний запрет на коммиты относится к предыдущим этапам.
Сборку `integration/boilerplate` выполняет координатор отдельно. Соседние
реализации и lockfiles не переносились, merge других feature-веток и push
не выполнялись. Спека не закрывается и не архивируется.

Повторно выполнены команды из README в текущем checkout:

| Проверка                                         | Свежий результат                                                                                                                                                               |
| ------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `bun install --frozen-lockfile --ignore-scripts` | 193 installs, 331 packages, no changes; собственный lockfile воспроизводим                                                                                                     |
| `fmt:check`                                      | 38 файлов, успешно до обновления этого отчёта                                                                                                                                  |
| `test:unit`                                      | 32 passed, 2 файла, 165 мс                                                                                                                                                     |
| `test:browser`                                   | Chromium, 1 passed, 949 мс                                                                                                                                                     |
| `build`                                          | Turbopack production standalone и runtime env bundle успешно собраны                                                                                                           |
| `typecheck`                                      | Next typegen и `tsc --noEmit` успешно                                                                                                                                          |
| `test:e2e`                                       | Production на отдельном порту 3217, 10 passed, 3.1 с; desktop/mobile Chromium, без retries/skipped                                                                             |
| Отрицательный production start                   | Нет internal origin, credentials в public origin, path во внутреннем origin: каждый раз exit 1 до listen, значения URL в вывод не попадают                                     |
| Browser bundle                                   | В 10 JS-файлах нет `API_INTERNAL_URL` и sentinel `api-internal.example.test`                                                                                                   |
| Аудит перед staging                              | Нет обнаруженных ключей/токенов/private keys или generated output среди будущих commit-файлов; найденные credentials относятся только к отрицательному тесту на `example.test` |

Перед production build остановлен только ранее запущенный собственный dev-сервер
на 3218. Кеш `.next` не удалялся и не переносился. Browser, build, typecheck,
install и production E2E выполнены вне sandbox; E2E-сервер завершён раннером.
Предупреждение FORCE_COLOR/NO_COLOR сохраняется, assertions проходят.

Исторические Docker smoke, server-only import probe и Next dev MCP выше в этом
checkpoint не повторялись; мутационная проверка остаётся с ранее описанной
несовместимостью. API-client/UI/backend отсутствуют в текущем checkout.
Прогресс tasks остаётся 5/15: 2.4 требует повторной проверки после подключения
реального UI; 2.1, 3.1–3.5, 4.1–4.3 остаются открытыми. Результаты standalone shell
не означают готовность интеграционных или бизнес-сценариев.

### Совместимость app-local Vitest с root tooling

Уточнение координатора учтено до коммитов. Раньше проекты назывались
`unit`/`browser`, а запуск собственного конфига из root cwd завершался
`No test files found`; фильтр `web:unit` не находил проект. Оба отказа
воспроизведены до исправления.

Теперь имена проектов `web:unit` и `web:browser`, package scripts обновлены.
Абсолютный root вычисляется относительно `import.meta.url` и задан как для
контейнера конфига, так и для каждого inline проекта. Root configs и другие
пакеты не менялись. После исправления:

- Root cwd: `bunx --no-install vitest run --config apps/web/vitest.config.ts`
  выполняет 33 теста в 3 файлах, 1.15 с, без пропусков.
- App cwd: `bun run test:unit` выполняет 32 теста, 180 мс;
  `bun run test:browser` выполняет 1 Chromium-тест, 700 мс.
- Внешний `/tmp/eventhub-web-aggregate-vitest.config.mts` подключает собственный
  конфиг как вложенный рядом с пустыми fallback `unit`/`browser`: 33 passed,
  3 файла, 1.36 с; конфликтов имён и повторного выполнения нет. Это изолированный
  compatibility harness, не результат будущей общей root-конфигурации.
- Next typegen и TypeScript после изменения конфига успешны.

Read-only ревью не обнаружило блокирующих ошибок standalone foundation или
секретов. Неблокирующее замечание о generated `next-env.d.ts` учтено:
файл исключён app-local `.gitignore`, оставлен на диске и не входит в коммит.
Первый format check новой правки Vitest ожидаемо выявил порядок imports;
применён formatter. Повторный `fmt:check` успешен: 37 файлов, generated
`next-env.d.ts` больше не учитывается.

После compatibility-правки production build повторён успешно; финальный E2E
на 3217: 10 passed, 2.4 с, без retries/skipped. Второе read-only ревью локального
конфига также не обнаружило блокирующих проблем.

Реализация, тесты, README и собственный `bun.lock` зафиксированы локальным
коммитом `f46ce676e30c276c79fbeb0619b8f612d6ffbcf7`. SHA-256 lockfile совпадает
с backup до sync. Staged diff проверен на whitespace, секреты и generated output;
единственное совпадение credentials-паттерна — отрицательный тест с
`user:password@api.example.test`. Generated output и настоящие `.env` не staged.
Lefthook при коммите сообщил об отсутствии config в этом checkout; это не
успешный общий lint/hook pipeline. Целевые проверки выполнены явно, vulnerability
audit зависимостей в этом checkpoint не проводился.

## UI/client/SSR checkpoint на общей базе

Дата: 2026-11-17. Ветка `feat/scaffold-web`, исходный HEAD
`e34b4fcff4fc0ef858ce113e933b1eaa2ed62e9e`. Этот раздел описывает текущую
интеграцию и заменяет исторические утверждения выше об отсутствии shared пакетов.
Работа продолжена с сохранённых dirty-файлов в том же worktree после перезапуска
терминалов. Соседние реализации не копировались, merge/push/archive не выполнялись.
Root scripts/configs, shared пакеты и Compose не менялись.

### Реализация

- Реальные `@eventhub/ui` Button/Input/Field и CSS подключены к странице без копий.
  Форма на TanStack Form 1.33.5 + Zod, без Query. Одна UI-only схема request ID,
  явный parse trimmed значения перед GET readiness с `X-Request-ID`.
- Browser factory использует public origin и generated credentialed transport.
  Problem Details переводятся в локальные RU/EN ошибки поля/формы без upstream text.
  Pending блокирует кнопку и редактирование, ввод сохраняется после отказа,
  невалидная отправка фокусирует поле, unmount отменяет запрос.
- Server-only factory читает async Next cookies для текущего запроса, передаёт
  только `eventhub_session` внутреннему API. Authorization, CMS cookies и
  forwarded headers не копируются. Generated transport остаётся реальным:
  `cache: no-store`, `redirect: error`, schema/status validation не ослаблена.
- Гость без cookie не вызывает API и не создаёт сессию. Для существующей cookie
  `/api/csrf` даёт только available/unavailable; token и Set-Cookie отбрасываются.
  Это не проверка authenticated identity. Общего per-user клиента/кеша нет.
- Новые source/config/tests/fixtures написаны на TypeScript/TSX. Временный
  `tests/fixtures/api.mjs` заменён на `api.ts`, запускается `node` и входит в typecheck.
  Fixture routes живут только в отдельном loopback test server, не в Next routes.
- Изменение `bun.lock` содержит только собственные workspace dependencies и
  шесть TanStack-записей, включая react-form. Исходный lock сохранён в
  `/tmp/eventhub-web-base-e34b4fc.bun.lock`; чужие lockfiles не переносились.
  Финальный общий lock остаётся задачей tooling.
- Существующие файлы `apps/web/.vitest` сохранены, не удалялись; каталог добавлен
  в app-local ignore и не включается в коммиты. Screenshot baselines не создавались.
  Два артефакта собственного failed root-discovery прогона перенесены из корневого
  `.vitest` в `/tmp/eventhub-web-root-vitest-20261117`, не удалены.

### Свежие результаты

Node 26.13.1, Bun 1.4.4, Next 16.4.5. Production build:
`NEXT_PUBLIC_API_URL=https://api.eventhub.example.test`,
`API_INTERNAL_URL=http://api-http:8080`. E2E заменяет только runtime internal
origin на loopback fixture; public origin в browser bundle не меняется.

| Проверка                                                        | Результат                                                                                            |
| --------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------- |
| `bun install --frozen-lockfile --ignore-scripts`                | 487 installs / 738 packages, no changes; hooks не переустанавливались                                |
| App `fmt:check` и root `lint -- apps/web`                       | Успешно, 49 форматируемых файлов                                                                     |
| App `test:unit`                                                 | 41 passed в 4 файлах, 249 мс                                                                         |
| App `test:browser`                                              | 8 passed в 2 файлах, Chromium, 1.60 с                                                                |
| Собственный Vitest config из root cwd                           | 49 passed в 6 файлах, 1.65 с                                                                         |
| Общий root discovery с фильтрами `*web*unit*` / `*web*browser*` | 49 passed в 6 файлах, 1.62 с; без изменения root config                                              |
| `build`                                                         | Standalone и env validator собраны; оба locale route динамические, не static prerender               |
| `typecheck`                                                     | Next typegen + TypeScript успешно, включая TS fixture                                                |
| Финальный production `test:e2e`                                 | 14 passed, 4.4 с, desktop/mobile Chromium, 2 workers, 0 retries/skips                                |
| Browser JS scan                                                 | Public origin присутствует; нет `API_INTERNAL_URL`, `api-http:8080`, fixture/token sentinels         |
| Secret/generated audit                                          | В собственных source/diff нет обнаруженных private keys/реальных токенов; generated output не staged |

Production E2E проверяет настоящие build/start/hydration Next и реальный
generated client. В браузерном сценарии перехватывается только upstream HTTP:
невалидный ввод без запроса, parsed header, pending, 422, сохранение ввода,
retry success; нет pageerror или не-сетевых console errors. Проверены named
controls, связанная ошибка, Tab/Enter, видимый 3px focus ring, touch height >=48px,
input font 16px и отсутствие горизонтального overflow на обоих viewport.
RU/EN direct URLs, redirects, query, reload и actual404 остаются зелёными.

SSR E2E использует два независимых browser context с разными session cookies:
параллельное открытие, запись allowlisted cookie на upstream, отсутствие чужих
headers, затем изменение состояния только Bob на 503 и reload обоих.
Alice остаётся available, Bob становится unavailable, у каждого два upstream
запроса. Гость с посторонней CMS cookie не вызывает API. HTML имеет no-store,
не содержит token/session/internal origin; upstream Set-Cookie не проксируется.
Это проверка CSRF-контекста через контрактную fixture, не реальных аккаунтов.

Dev на отдельном 3218 также проверен через agent-browser и Next MCP:
RU/EN accessibility tree, validation feedback, server `TechnicalPage`,
client `ApiCheckForm` и настоящие shared primitives в React tree.
`get_compilation_issues` вернул пустой issues, `get_errors` — пустые
configErrors/sessionErrors; browser errors пусты. Собственный dev и browser
завершены перед финальными production проверками, E2E-серверы закрывает раннер.

### Найденное и исправленное

- Первое browser suite import падало на `process is not defined`: Vite не делает
  Next public-env replacement. App-local Browser Mode теперь подставляет только
  тестовый `NEXT_PUBLIC_API_URL`, не server env. Prebundle `react-dom` устраняет reload.
- Первые production 12/14 выявили ошибку fixture: без expose `X-Request-ID`
  Chromium скрывал header и client справедливо возвращал schema error.
  Исправлена только fixture, production validation не ослаблена.
- Дополнительная проверка focus сначала читала CSS во время transition.
  Теперь web-first `toHaveCSS` ждёт конечный 3px ring без fixed sleep.
  В том же промежуточном запуске один worker завершился SIGKILL, причина не
  установлена. Финальные полные прогоны прошли с прежними 2 workers и без retries.
- Усиленный browser assertion выявил второй native `requestSubmit` во время
  pending, несмотря на disabled кнопку. Добавлен guard `form.state.isSubmitting`;
  после завершения запрос по-прежнему ровно один. Повтор из app и root прошёл.
- Ручная мутация `schema ===` в error mapping на `!==` дала ожидаемый unit
  failure (40 passed / 1 failed). Условие восстановлено, 41/41 снова прошли.
  Это точечный тест чувствительности, не mutation score; Stryker не запускался.
- Сохраняются Node DEP0205 в root Vitest и FORCE_COLOR/NO_COLOR в Playwright.
  Независимое повторное agent-review не получено: прежний reviewer недоступен,
  новый агент не запускался согласно ограничению пользователя. Собственный
  diff/code review выполнен; dependency vulnerability audit не проводился.
- Повторная проверка перед коммитом внутри sandbox упёрлась в запрет локального
  порта: Browser Mode получил EPERM, Turbopack PostCSS — Operation not permitted.
  Browser Mode прошёл вне sandbox. Turbopack сохранил ошибку в generated cache;
  каталог сохранён в `/tmp/eventhub-web-turbopack-20261117-2207`, после чего build
  вне sandbox и production E2E прошли без изменения исходников. Пользовательские
  файлы не удалялись, обход sandbox внутри тестов не добавлялся.

Реализация и тесты зафиксированы в
`14f474b1b29ecb719cbef085fa09f89dc8e0df52`.
Обычные hooks прошли: staged format, lint и commitlint; hooks не обходились.
README, env example, этот отчёт и tasks оформляются отдельным docs checkpoint.

### Remaining для координатора

Tasks теперь 11/15: закрыты 2.1, 2.4, 3.1–3.4. Открыты 3.5 и 4.1–4.3.
Sentry browser/server SDK ещё не подключён. 4.3 оставлен до окончательной
проверки полной конфигурации после Sentry/runtime integration, хотя текущий
bundle и целевые проверки уже проверены.

Реальный Symfony HTTPS/CORS/CSRF/API2 isolated smoke сообщил backend-владелец;
в этом worktree он не повторялся и не считается acceptance этой версии Web.
Backend остановлен на `692bc20fb5f73f4e4f8eaea86db33f98ee55efcb`
(`45b9739` + `692bc20`), его 5.2 остаётся открыт до Git integration нового SSR.
После Git integration нужны Web browser -> настоящий API и SSR текущей сессии,
CSRF acceptance/rejection, Cookie Domain `eventhub.example.test`, CMS isolation,
две API replicas с PostgreSQL sessions и production fixture404.
Три публичных GET операции клиента не содержат identity/мутации; production Web
не обращается к test-only `/_test/session`. Эти проверки требуют test harness
на согласованной общей базе, не выдуманного production endpoint.
Build/runtime handoff: public API с TLS port при необходимости,
internal `http://api-http:8080`. Shared packages/Compose/root tooling — вне ownership Web.
Спека не закрыта и не архивирована; бизнес-сценарии готовыми не объявляются.

## Опциональный Sentry checkpoint

Дата: 2026-11-18. Исходная общая база
`98f236e87bf23e5b5afd4c6baad475023c598212`, ветка `feat/scaffold-web`.
OpenSpec apply: schema `spec-driven`, работа ограничена задачей 3.5.
Согласованный design сохранён; runtime tasks 4.1–4.3 здесь не закрываются.
Реальная HTTPS Web/API acceptance уже PASS по разделу «Вторая интеграция» в
`docs/boilerplate-integration-verification.md`; она не повторялась, как и
foundation/Compose проверки.

### Реализация и границы

- Точная единственная прямая зависимость: `@sentry/nextjs` 11.14.0, MIT.
  npm peer range допускает Next 16 и React 19; Node 26.13.1 подходит engines.
  Изменены только `apps/web`, собственные tasks/report и механический `bun.lock`.
- Прочитаны `apps/web/AGENTS.md`, installed Next guides/reference для
  instrumentation/server/client/global-error. Context7 вне sandbox: сначала
  library, затем два docs-запроса к `/getsentry/sentry-docs` о manual setup
  и build options; всего три команды. SDK typings 11.14.0 уточнили
  `dataCollection` вместо устаревшего `sendDefaultPii`, без type casts.
- Browser: `instrumentation-client.ts` загружает app-owned monitoring entry.
  Только непустой trimmed `NEXT_PUBLIC_SENTRY_DSN` запускает dynamic SDK import.
  Включается только global handlers integration, React global-error capture
  ждёт готовности SDK. Отказ optional chunk перехватывается. Native errors
  до завершения async import могут быть пропущены; hydration не блокируется.
- Node: `instrumentation.ts` создаёт SDK только с непустым runtime `SENTRY_DSN`.
  `onRequestError` передаёт ошибки Next/RSC стандартному SDK hook.
  Edge/proxy не инструментирован. Глобальный персональный context не добавлен.
- Общая typed error-only policy отключает default integrations, client reports,
  trace propagation, user info, cookies, HTTP headers/body, query params,
  stack locals/source context. Tracing sampling не задаётся; replay, sessions,
  profiling, logs и metrics не подключены. Сообщения/stack ошибок не являются
  автоматически безопасными: перед реальным opt-in нужен data-policy review.
- Нет Sentry build wrapper, upload source maps, tunnel, auth token, project/org,
  обязательного аккаунта или сервиса. `.env.example` содержит только пустые
  optional значения; Dockerfile принимает пустой по умолчанию browser build arg.
  Compose/root tooling/shared пакеты не менялись.

### Проверки

Реальные или фиктивные DSN для отправки не задавались. Enabled wiring unit
использует только module double и невалидную строку `unit-only-no-transport`,
которая никогда не достигает настоящего SDK/transport. Production build/start
выполнялись с `SENTRY_DSN=` и `NEXT_PUBLIC_SENTRY_DSN=`.

| Проверка                         | Результат                                                                                   |
| -------------------------------- | ------------------------------------------------------------------------------------------- |
| Frozen install до изменений      | 487 installs / 738 packages, no changes, `--ignore-scripts`                                 |
| Установка Sentry                 | `bun install --ignore-scripts`, 47 packages installed; hooks не переустанавливались         |
| Финальный frozen install         | 523 installs / 816 packages, no changes, `--ignore-scripts`                                 |
| Структурная сверка lock с backup | Только workspace `apps/web`, 80 новых package records; 0 изменений/удалений прежних records |
| Собственный config из root cwd   | 59/59: 51 unit + 8 Chromium browser, 7 файлов, 1.84 с                                       |
| App Browser Mode                 | 8/8, 2 файла, 2.82 с                                                                        |
| Production build                 | exit 0, standalone + env validator, locale routes остаются dynamic                          |
| Typecheck после build            | exit 0, Next typegen + TypeScript                                                           |
| Production start/hydration E2E   | 16/16, desktop/mobile, 4.4 с, 2 workers, 0 retries/skips                                    |
| Format / lint / diff check       | exit 0, 56 форматируемых app-файлов                                                         |
| Browser bundle scan              | Нет private origin, server DSN access или fixture/unit sentinels                            |

Десять новых unit cases проверяют absent/empty/whitespace DSN без SDK load,
trimmed opt-in и единственную browser init, React capture после init,
отказ chunk, error-only privacy options, Node request hook и Edge guard.
SDK заменён только на внешней границе; доставки событий эти тесты не доказывают.
Новый production сценарий на обоих viewport запрещает любые внешние browser
requests, подтверждает validation после hydration, отсутствие SDK global и
pageerrors. Существующие RU/EN, формы и request-scoped SSR fixtures прошли.
Новых production fixture routes и screenshot baselines нет.

Сначала новые unit упали из-за отсутствующей реализации. Затем typecheck
выявил несовместимые legacy options и лишнее поле Next context; исправлено по
installed typings. Два policy assertions перед исправлением были красными.
Ручная мутация browser DSN guard дала ожидаемые 4 failed / 47 passed;
guard восстановлен, финальные 59/59 снова прошли. Это focused sensitivity
check, не Stryker score. Первый format check выявил один новый файл;
formatter применён, итоговый check зелёный.

Lock backup: `/tmp/eventhub-web-before-sentry-20261118.bun.lock`.
Никаких чужих lockfiles, private env или артефактов в staged diff не переносится.
Пользовательские `.vitest` файлы сохранены. В Playwright остаётся прежнее
FORCE_COLOR/NO_COLOR warning. Dependency vulnerability audit, реальная доставка
Sentry events и включённый production monitoring не проверялись.
Независимый агент не запускался; собственное code/diff review выполнено.

Задача 3.5 закрыта: OpenSpec 12/15, оставлены 4.1–4.3 для отдельной сверки
координатором. Нет push, merge в master или архивирования спеки.

Implementation checkpoint:
`84065e73ee9c943223d50b38cba96c57af35cc8d`.
Обычные staged format/lint и commitlint hooks прошли, не обходились.
После уточнения языка стандартного Next global-error fallback повторены
production build и весь disabled E2E: 16/16, 4.4 с. Tasks/report/README и пустые
optional env значения фиксируются отдельным документационным коммитом.
