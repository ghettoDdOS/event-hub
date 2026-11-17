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
