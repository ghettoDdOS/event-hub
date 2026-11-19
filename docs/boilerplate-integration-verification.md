# Boilerplate Integration Checkpoint

Итог 18 ноября 2026 года: все семь changes реализованы и проверены,
**117/117 задач**. Полный `bun run check` и безопасный возврат исходной CMS
прошли; результаты заключительного прогона приведены в конце.
Сборка остаётся в `integration/boilerplate`, не в `master`.

Текущий критерий от 18 ноября 2026 года: пользователь исключил проверку
доступности host callback-порта. Автоматические webhook-тесты взаимодействуют
только между контейнерами; host ingress и изменение firewall не требуются.
Упоминания UFW как blocker ниже описывают историю до этого решения.

Исторический checkpoint: 2026-11-17. Ветка `integration/boilerplate`;
`master` не изменён. Тогда это была промежуточная база, а не завершение changes.

## Включённые Checkpoints

| Владелец                  | Feature HEAD | Merge     |
| ------------------------- | ------------ | --------- |
| Quality tooling           | `19dd032`    | `8d0cbb9` |
| Contracts / API client    | `144912e`    | `e89e171` |
| Web                       | `c33cc54`    | `e7bc9cf` |
| UI / Storybook            | `351e80c`    | `cf86229` |
| Symfony / product Compose | `dd64d0f`    | `c1fa170` |
| Bitrix CMS                | `e65c29c`    | `0408c85` |

Код перенесён через Git, без копирования файлов соседних worktree. Конфликты
были только в `bun.lock`: зависимости добавлялись из объединённых manifests
поверх проверенных разрешений общей базы, без обновления посторонних пакетов.
Окончательный lock учитывает все workspaces; feature-lock не принят целиком.

## Review И Исправления

Независимое review выполнено для tooling/client, frontend и PHP/runtime.
Повторное review закрыло замечания в четырёх областях:

- `351e80c`: реальные `data-orientation` Separator и callback `Button.className`;
  SSR/browser regressions. При интеграции children переданы отдельным аргументом
  `createElement`, чтобы сохранить общий `react/no-children-prop`.
- `dd64d0f`: native PDO connect/startup timeout PostgreSQL; regression принимает
  TCP/startup и задерживает ответ, проверяет безопасный 503 в test/prod.
- `e65c29c`: native CMS session cookie получила Secure; проверяются реальные
  заголовки nginx/FPM, HttpOnly, SameSite=Lax и отсутствие Domain.
- `61b4d58`: root Vitest selectors учитывают суффиксы nested project names;
  regression вызывает настоящие unit/browser/Storybook/integration scripts.
  До исправления три новых сценария падали, после исправления прошли.

При подключении codegen также убрано избыточное экранирование regex cookie:
все 256 однобайтовых символов дали прежний результат, 40 тестов клиента прошли.
Поддерживаемые API/CMS JSON/YAML/Markdown файлы отформатированы общим oxfmt.
Hooks при integration-коммитах не отключались: pre-commit и commit-msg прошли.

## Свежая Проверка Общей Базы

- `bun install --frozen-lockfile --ignore-scripts`: exit 0, без изменений lock.
  SHA-256 до/после: `fc8243ba919f3f0089029a1259371a1c05eba66fdd5eba7a9372b5aa697b8428`.
- `bun run check:push`: exit 0 с Web env из `.env.example`;
  format, lint, все workspace/root/infra typechecks и три Redocly API прошли.
  Существующие 17 Redocly ignores не изменены.
- Root unit: 8 файлов, 91 тест. Root browser/Storybook: 6 файлов, 16 тестов.
  `vitest list --filesOnly --json` подтвердил каждый файл ровно один раз:
  Web 2 unit + 1 browser, client 3 unit, UI 2 unit + 5 stories, legacy 1 unit.
- Targeted infra quality/typecheck/discovery: 3 файла, 21 тест, exit 0.
  Docker lifecycle/webhook suite в эту команду не входил.
- `packages/api-client generate:check`: 23 generated-файла актуальны, exit 0.
- OpenSpec strict validation: все 7 активных changes прошли.
- Изолированный API suite из integration cwd: Pest 37/37, 232 assertions;
  PHPStan max и CS Fixer прошли. Миграция up/down/up, DB/AMQP/SMTP,
  concurrency, dev/prod cache и negative tooling fixtures прошли.
  Удалены только ресурсы созданных этим прогоном одноразовых проектов.
- API Compose dev/prod/dependency config и Composer strict validate прошли;
  после oxfmt повторены Compose/Composer checks, изменения были форматными.
- CMS Compose с фиктивными env и без принятия лицензии: config exit 0.
  Независимый запрос к существующему app-local CMS подтвердил HTTP 200 и
  Secure/HttpOnly/SameSite=Lax/host-only native cookie без вывода session ID.
  Повторная установка CMS в integration не выполнялась. Полный CMS Pest 8/61
  остаётся результатом владельца из его app-local runtime, не общей acceptance.

Сохраняется Node warning `DEP0205`; проверкам он не препятствовал.

Аудит `commitlint --from 45e1660 --to HEAD` выявил 13 feature-коммитов со
строками body длиннее 100 символов: в этих worktree на момент commit не было
общего конфига. Их русские Conventional Commit subjects корректны. Это не
успешный history lint: новые integration-коммиты проходят commit-msg, но старая
локальная история не переписывалась и правила ради неё не ослаблялись.

## Что Остаётся

- Web должен подключить реальные UI/client, TanStack Form и выполнить SSR /
  browser acceptance с API. Сейчас эти пакеты доступны в общей Git-базе.
- Backend владеет объединённым product Compose / HTTPS и проверкой двух API
  instances, CORS/CSRF/cookie и сохранности API/CMS после dependency reset.
- CMS владеет согласованным down/up/restore и своей частью product acceptance.
  Существующие runtime, данные, private env и vendor artifact сохранены.
- Tooling владеет root scripts/hooks для реальных PHP/codegen/product проверок
  и итоговым lockfile следующей итерации. Текущий `check:push` ещё не включает
  PHP, freshness и product E2E: выше они проверены отдельно, где это указано.
- UI/client помогают своим потребителям; не дублируют изменения Web/Compose.

Известный foundation Docker-to-host webhook timeout не исправлен и тяжёлый
suite не повторялся. Общие HTTPS/SSR/browser isolation не объявляются пройденными.
Push, merge в master и архивирование OpenSpec не выполнялись.

## Передача Владельцам

Все шесть чистых feature-веток обновлены fast-forward до checkpoint `8989660`.
Их собственные implementation-коммиты остались в истории, общие исходники
и manifests теперь одинаковы. Runtime, private env и данные не сбрасывались.
Следующая итерация распределена по владельцам выше, без ожидания публикации
соседнего кода: Web и product Compose могут развиваться параллельно, tooling
подключает уже существующие команды, CMS завершает app-local recovery.

## Вторая Интеграция: 17 Ноября 2026

Этот раздел обновляет состояние первой сборки выше. В `integration/boilerplate`
поверх общей базы `e34b4fc` объединены новые проверенные checkpoints:

| Область           | Feature checkpoint | Merge     |
| ----------------- | ------------------ | --------- |
| Tooling / hooks   | `d9b6396`          | `f1c401c` |
| Web               | `eb62f9e`          | `fa357a4` |
| Bitrix CMS        | `0a2ddb5`          | `cd13613` |
| Backend / product | `0068cb0`          | `ec23c03` |

UI/client уже присутствовали в общей базе. Git-конфликтов не было; замороженная
установка после объединения manifests не изменила lock. Его SHA-256:
`39065a73c5268dd762b3aa5f8c6c90129ec354d7ff39afaa134a619808305359`.
Feature-worktree пока не обновлены до этой второй сборки: перед fast-forward
нужно проверить отсутствие активной записи и локальных изменений у владельцев.

### Review И Общая Связка

Независимое review обнаружило ошибку product preflight: у `cms-php` наследовался
entrypoint `php-fpm`, поэтому проверка через `php -r` не выполнялась как задумано.
Владелец исправил запуск на `--entrypoint php` в `0068cb0` и добавил настоящий
изолированный regression для четырёх состояний restore set. Повторное review
закрыло замечание до merge.

Координатор подключил переданные HTTPS/preflight runners к root scripts и общей
проверке. Regression проверяет порядок, доставленный runner и fail-fast при его
ошибке: до wiring три сценария падали, после изменения все пять проходят.
Pre-push не получил тяжёлых product side effects.

Реальная HTTPS acceptance расширена проверкой формы с generated клиентом,
гостевого SSR и SSR CSRF-контекста двух независимых браузерных сессий.
Проверяются raw HTML/RSC на утечку session ID и рандомизированных CSRF tokens,
отказ чужого CSRF token и отсутствие hydration errors. Review выявило, что
поиск только старого token пропускает его новую маску; проверка исправлена,
негативные assertions распознают оба настоящих token. Повторное review
не оставило P1/P2 в этой связке.

SSR `available` означает доступность CSRF-контекста, а не authenticated identity
или доказательство передачи конкретного SID. Публичного identity-контракта
пока нет, поэтому такая acceptance здесь не заявляется.

### Свежая Проверка Второй Сборки

| Проверка                                 | Результат                                     |
| ---------------------------------------- | --------------------------------------------- |
| Frozen Bun install                       | exit 0, lock без изменений                    |
| Root unit                                | 100/100, 10 файлов                            |
| Root browser / Storybook                 | 23/23, 7 файлов                               |
| Targeted infra / tooling / hooks         | 45/45, 8 файлов                               |
| Workspace / root / infra typecheck       | exit 0                                        |
| Root oxfmt / oxlint                      | exit 0, 320 форматируемых файлов              |
| Redocly                                  | 3 API, существующие 17 ignores без изменений  |
| Kubb freshness                           | 23 generated-файла актуальны                  |
| OpenSpec strict validation               | 7 changes прошли                              |
| PHP unit                                 | API 4/4, 16 assertions; CMS 1/1, 4 assertions |
| API PHPStan                              | exit 0                                        |
| PHP CS Fixer read-only                   | API 37 / CMS 26 файлов, без исправлений       |
| CMS recovery guards                      | exit 0, CMS не запускалась                    |
| Storybook / Next production build        | exit 0                                        |
| Production fixture Web E2E               | 14/14 desktop/mobile, без skips/retries       |
| Browser bundle boundary                  | private origin / fixture markers не найдены   |
| Product Compose config / safety refusals | exit 0                                        |
| Изолированный настоящий CMS preflight    | 4/4, без CMS                                  |
| Production API HTTP smoke                | exit 0                                        |
| Production Web/API HTTPS acceptance      | exit 0                                        |

Production HTTP smoke проверил закрытый fixture route, cookie/CORS/health и
сохранность runtime/volume. Финальный лог:
`/tmp/eventhub-integration-api-prod-20261117.log`.

HTTPS runner использовал настоящий production Web Docker image и API, две
replicas с общей PostgreSQL-сессией, credentialed CORS/CSRF/cookie boundary,
отключение одной replica и сохранность API после dependency reset и product
down/up. Финальный лог:
`/tmp/eventhub-integration-https-final-20261117.log`.
Удалены только одноразовые ресурсы этого прогона. CMS не запускалась.

Сохраняются предупреждения Storybook о размере chunk и Vite `use client`;
они не подавлялись. CMS dev dependencies установлены из существующего
`composer.lock`, без установки ядра или принятия лицензии. API/CMS Composer
locks не изменены.

### Открытые Gates И Действия

`bun run check:push` завершился exit 1 на `lint:php`: нет подготовленного
собственного CMS runtime / `CMS_ENV_FILE` для integration checkout. Форматирование
и JS lint до отказа прошли. Digest исходников и Git index до/после одинаковый:
read-only поведение подтверждено, но вся цепочка не объявляется зелёной.
Полный `bun run check` не запускался; отдельные успешные suites выше его
не заменяют.

1. **CMS runtime:** владелец должен подготовить согласованный restore в новые
   изолированные volumes с `/app`, указывающим на этот `apps/cms`, передать
   совместимый private env вне Git и настроить `CMS_ENV_FILE` /
   `CMS_PROJECT_NAME`. Для integration tests нужна отдельная БД `_test`.
   Guard нельзя обходить runtime соседнего worktree.
2. **CMS HTTPS / admin / persistence:** согласовать короткое окно с владельцем:
   остановить исходную CMS перед запуском восстановленной и остановить цель
   перед возвратом исходной. Одновременные лицензированные копии не запускать.
   Порядок описан в `apps/cms/research/product-handoff.md`. Владелец ранее
   проверил app-local cold recovery; это не общая product acceptance.
   Его private restore set находится в `/tmp/eventhub-cms-cold-backup-20261117d`;
   постоянное безопасное хранилище нужно выбрать отдельно, `/tmp` не архив.
3. **Foundation host-webhook:** остаётся timeout Docker-to-host
   `172.17.0.1:18083`. Нужна целевая диагностика доступности и согласованное
   исправление host networking/firewall, без ослабления hooks. Тяжёлый
   foundation suite здесь повторно не запускался.
4. **Web Sentry:** необязательная задача 3.5 остаётся нереализованной; она
   не блокирует Git-интеграцию. Владельцам также нужно сверить оставшиеся
   OpenSpec checkboxes с общей acceptance, не закрывая CMS gates по smoke.

Push, merge в master, архивирование OpenSpec, копирование private env и сброс
ресурсов владельцев не выполнялись. Исходный CMS runtime сохранён.

## Автономное Продолжение: 18 Ноября 2026

Раздел обновляет статусы предыдущих сборок, не заменяя их исторические результаты.
Все шесть feature-worktree после проверки idle/clean получили `98f236e`
fast-forward. Private env, vendor artifact и данные владельцев сохранены.

### Web И Реальная SSR-Сессия

В integration объединён Sentry checkpoint `762cb85` через merge `dfab75a`.
SDK опционален: пустые DSN не загружают browser SDK и не отправляют события.
Реальные Sentry events не отправлялись; opt-in требует отдельного решения
о допустимых error messages/stack. Независимое review не оставило P1/P2.

Acceptance `c5e3d71` добавляет observer только в test Compose. Он передаёт
GET `/api/csrf` настоящему API и сохраняет SHA-256 session cookie и конечного
FPM upstream, имена cookies и HTTP status. Raw SID/token не записываются;
контрольный endpoint опубликован на случайном loopback port.

Проверены собственная сессия A и B по отдельности, их параллельные SSR reload,
cookie allowlist, отсутствие API-вызова гостя, прохождение одной сессии через
две настоящие API replicas. После остановки одного API новый browser context
с тем же закрытым storage state получает свой SSR-контекст и fixture value 1.
HTML/RSC не содержат SID/CSRF token; production API routes проверены отдельно.
Исправлена pipefail-ошибка выбора первой replica без `head`, вызывавшая exit 255.

Независимое review выявило ошибку обработки отказа чтения upstream body:
заголовки отправлялись до чтения. Теперь body читается прежде `writeHead`;
safe VM regression воспроизвёл старую ошибку и подтвердил чистый 502 с последующим
успешным запросом. Финальное review пяти acceptance-файлов: P1/P2 нет.
Production Web cookie forwarding и публичные контракты не менялись.

### Свежие Проверки Общего Кода

| Проверка                                       | Результат                                                                 |
| ---------------------------------------------- | ------------------------------------------------------------------------- |
| Frozen Bun install после Sentry                | exit 0, без lifecycle scripts/изменения lock                              |
| Root unit                                      | 110/110, 11 файлов                                                        |
| Root browser / Storybook                       | 23/23, 7 файлов                                                           |
| Targeted infra / tooling / hooks               | 45/45, 8 файлов                                                           |
| Workspace / root / infra / Product TS          | exit 0                                                                    |
| Root oxfmt / oxlint                            | exit 0                                                                    |
| Redocly / Kubb freshness                       | 3 API; прежние 17 ignores; 23 файла актуальны                             |
| OpenSpec strict                                | 7 changes, exit 0                                                         |
| API isolated / PHPStan / CS Fixer              | 37 тестов, 232 assertions; exit 0                                         |
| Product dev/prod/full config и safety refusals | exit 0; CMS не запускалась                                                |
| Production Web build / disabled Sentry E2E     | exit 0; 16/16 desktop/mobile, без retries                                 |
| Browser bundle boundary                        | 15 JS-файлов; public API есть, private origin/fixture markers отсутствуют |
| Настоящий Web/API HTTPS / SSR / API failover   | exit 0                                                                    |

API suite проверил миграции, DB/queue/SMTP, concurrency и production route
collection. Лог: `/tmp/eventhub-api-isolated-20261118.log`.
HTTPS runner также подтвердил API persistence после dependency reset и обычного
product down/up. Лог: `/tmp/eventhub-integration-ssr-failover-20261118.log`.
Удалены только disposable ресурсы этих прогонов. CMS не запускалась.

Финальный Web E2E повторён с отличающимся build-time internal origin
`http://api-private-boundary.example.test:8080`; public origin был loopback API.
Private origin и server DSN access отсутствуют в browser JS. Проверка только
одинаковых public/internal значений не использовалась как доказательство границы.
Node DEP0205 и Playwright FORCE_COLOR/NO_COLOR warnings сохраняются.

Оба Composer lock и shared hooks побайтово не изменены. Новый Bun SHA-256:
`4fa60d3afed62d597f428eebdd1c388a8db16e995c70cadbefa228414889f60b`;
изменение связано с Sentry, существующие dependency records не обновлялись.

### CMS И Общий Pipeline

Владелец CMS на общей базе `98f236e` выполнил реальный `check:push` из своего
cwd с собственным runtime и `/app` mount: exit 0. Также прошли CMS Integration
3 теста / 23 assertions, безопасный Runtime HTTP-файл 2 / 10, app-local CS Fixer
и реальные API/CMS PHPStan/unit. Это доказательство общих scripts на общей базе,
но не готовность CMS runtime в integration cwd и не результат после Sentry.
Полный Runtime suite не запускался: BootstrapTest вызывает configure/finalize.

Из integration cwd повторный `check:push` по-прежнему вернул exit 1 на отсутствии
собственного `CMS_ENV_FILE`. Source и index SHA-256 до/после совпали. Лог:
`/tmp/eventhub-check-push-20261118.log`. Отрицательный read-only gate подтверждён;
весь `check` не запускался и успешным не объявляется.

CMS checkpoints `0f6289d` / `7b97301` готовят pinned provenance и offline
four-volume staging с явным подтверждением нового project. Настоящий `--check`
прошёл без создания ресурсов. Успешный `--stage` не запускался.
Независимое review нашло P2: diagnostics могли попасть в соседний Git worktree.
Исправление `fac52e2` проверяет существующего ancestor любого Git checkout
до provenance/Docker; synthetic repo и linked worktree regression дают red/green.
Повторное независимое review: findings нет, guard suite и shell syntax прошли.
CMS checkpoints объединены через `bc1c1b0`; настоящий stage не выполнялся.

После fast-forward собственного CMS worktree до `bc1c1b0` владелец повторил
frozen install и полный `check:push` на финальном общем коде с Sentry/SSR:
exit 0, root unit 110/110, browser/Storybook 23/23, API/CMS PHPStan,
CS Fixer 37/26 и PHP unit 4/16 + 1/4. Проверены все остальные обязательные
pre-push stages. Source/index/locks/shared hooks до/после побайтово совпали
(`CHANGED_FINGERPRINTS=[]`). Приватный лог mode 0600:
`/tmp/eventhub-final-common-prepush-20261118.log`.
Это успешный pre-push общего кода в подготовленном cwd владельца, не full check
и не обход отсутствующего CMS runtime в integration cwd. После него менялись
только отчёты и tasks; sources/configs/locks остались теми же.

### Что Требует Согласования

1. **CMS product acceptance:** короткое окно с остановкой оригинала до запуска
   восстановленной CMS, совместимый target private env, HTTPS login/logout
   и persistence после dependency reset/down/up. Порядок и guards описаны в
   `apps/cms/research/product-handoff.md`. Backend 5.4 и CMS 4.4 остаются открытыми.
2. **Foundation webhook:** одноразовый probe подтвердил DNS `172.17.0.1`, доступ
   с хоста и отказ из Docker. Kernel journal за 18 ноября 00:21:45 содержит
   `[UFW BLOCK]`, source `192.168.0.2` из `192.168.0.0/20`, destination
   `172.17.0.1:18083`. Все probe resources убраны; firewall не менялся.
   Нужен согласованный узкий host rule под фактическую сеть следующего прогона
   либо согласованная настройка сети, не историческое разрешение `172.18.0.0/16`.
3. **Backup:** trusted private set остаётся в `/tmp`; постоянное защищённое
   хранилище пока не выбрано. В Git ничего приватного не переносилось.

UI-kit 12/12 и codegen 13/13 сверены в `8ec8347`; Web теперь 15/15,
backend 20/21, CMS 13/14, tooling 11/13. Tooling 1.3/3.3 остаются открытыми
до полного согласованного набора, foundation сохраняет 27/29.
Это boilerplate acceptance, не authenticated identity,
zero-downtime релиз или готовность бизнес-сценариев.
Push, merge в master, OpenSpec archive, изменение firewall и остановка
исходной CMS не выполнялись.

## Согласованная Приёмка CMS: 18 Ноября 2026

Этот результат обновляет предыдущий список блокеров после явного разрешения
пользователя на окно и rollback. Проверенный исходный код: `3ee4d6e`, integration
checkout; ни installer/configure, ни product reset, ни изменение пароля/лицензии
не выполнялись. Исходную тестовую CMS останавливал её владелец; recovery C/D
не запускались.

Для `eventhub-scaffold-bitrix-cms-product-acceptance-20261118a` созданы четыре
новых CMS volumes. Pinned provenance, checksums и настоящий offline `--stage`
прошли; каждое дерево совпало с inventory до первого DB start. Target env
подготовлен владельцем вне Git с прежними DB/admin credentials. Full product
использовал production Web/API, две API replicas, закрытую CMS network/DB и
собственный dependency project; наружу опубликован только loopback HTTPS 19443.

| Проверка                                    | Результат                                                                       |
| ------------------------------------------- | ------------------------------------------------------------------------------- |
| Full product config, mounts, networks, API2 | exit 0                                                                          |
| Offline four-volume stage / inventory       | exit 0                                                                          |
| Web/API ready/CMS admin HTTPS               | доверенный сертификат, три SAN, exit 0                                          |
| Реальный браузер                            | isolated HOME/NSS/profile; TLS verification включена                            |
| EventHub session boundary                   | `/api/csrf` создаёт session; CMS требует отдельный вход; cookie не отправляется |
| CMS native cookie                           | Secure, HttpOnly, SameSite=Lax, Path=/, host-only                               |
| После dependency reset                      | ready/admin/persistence и native login/reload/logout прошли                     |
| После product down/up                       | ready/admin/persistence и native login/reload/logout прошли                     |
| Root check:push из integration              | exit 0; 110 unit, 23 browser, API 4/16 и CMS 1/4 PHP unit                       |

Persistence probe подтвердил контрольные DB/upload/state, прежний password hash,
один `eventhub.content` и приватные settings/symlinks. API persistence и doubles
без product env/artifact подтверждены предыдущими отдельными прогонами выше,
а не приписаны новому CMS browser test. Этого достаточно для backend 5.4: 21/21.

Первый browser login прошёл, но text selector «Выход» не нашёл реальное «Выйти».
Его закрытие браузера не считается server logout. Два последующих полных
сценария через штатный `#bx-panel-logout` прошли. Auth failures, CAPTCHA/MFA,
смены пароля и повторов после неверных credentials не было.

Первый integration pre-push корректно остановился на missing `API_INTERNAL_URL`;
после передачи обязательного Web env прошли все stages, включая реальные
API/CMS PHPStan и CS Fixer 37/26. Успешный приватный лог mode 0600:
`/tmp/eventhub-cms-product-20261118a/integration-prepush-1795005767424.log`.
Git status после pipeline чистый. Полный root check с CMS Runtime configure/
finalize не запускался и успешным не объявляется; tooling 1.3/3.3 остаются открыты.

Target product и его dependency project остановлены обычным down; все их тома
сохранены, исходный backup не удалялся. Private env/TLS/browser profile/scripts
и диагностика остаются вне Git в `/tmp`, без HAR/traces/filled screenshots или
публикации SID/token/паролей. Системное trust store и firewall не менялись.

Владелец независимо подтвердил отсутствие target, затем вернул исходный runtime1
штатным up и получил ready/verify-admin/persistence exit 0. DB/PHP/web работают,
PHP healthy; прежний env, пароль и все четыре исходных тома сохранены. Координатор
также подтвердил, что из тестовых CMS работает только runtime1; recovery C/D
и acceptance target не работают. Окно и согласованный rollback завершены.

CMS 4.4 остаётся открытой: HTTPS/auth/persistence подтверждены, но её буквальный
post-integration fresh install ещё не выполнен. App-local clean installs 17 ноября
и restore на новые тома не заменяют этот сценарий. Нужен отдельный согласованный
fresh-install acceptance либо явное изменение планового критерия пользователем.
Foundation webhook/UFW и durable backup storage остаются прежними блокерами.
Master, push и OpenSpec archive не затрагивались.

## Fresh-Install Acceptance: 18 Ноября 2026

Этот раздел обновляет прежний CMS blocker. Пользователь отдельно разрешил чистую
установку/настройку на новых изолированных томах и временную остановку проекта
`eventhub` из `/home/user/Work/eventhub` с обязательным возвратом. Исходный код:
integration checkout `fe33c27`; перед обновлением этих отчётов tracked diff пуст.

После перезагрузки прежний trusted backup
`/tmp/eventhub-cms-cold-backup-20261117d` отсутствует. Runtime1 и recovery C/D
остались остановленными, их запуск для этой приёмки не выполнялся.
Официальный Start artifact получен повторно с проверкой прежнего SHA-256
`ac3e80ba2f02d00b9a14a5f74423832154f5517f9e72cca4818529fba1ad2f01`.
Composer PHAR взят read-only из сохранённого runtime1 state и сверен с cache:
это не новый независимо аутентифицированный download Composer.

На target `eventhub-scaffold-bitrix-cms-fresh-20261118b-3b0141` до установки
отсутствовали четыре CMS volumes. Настоящий installer завершил все этапы,
CMS main 26.150.0 стала ready; повторный bootstrap сохранил password hash,
контрольные DB/upload/state/settings и один `eventhub.content`.
Далее запущен full-production Web/API2/CMS с отдельными dependency project
и CMS network/DB, только loopback HTTPS 19443.

| Проверка                               | Результат                                                            |
| -------------------------------------- | -------------------------------------------------------------------- |
| Чистый installer / повторный bootstrap | exit 0 на новых CMS volumes                                          |
| CMS Unit / Integration / Runtime       | 1/4, 3/23, 4/34 tests/assertions; exit 0                             |
| CMS PHPStan / CS Fixer                 | exit 0                                                               |
| Web/API/CMS HTTPS                      | доверенный сертификат, проверка TLS включена                         |
| Native browser auth                    | login, authenticated reload, штатный UI logout, повторный login gate |
| EventHub / CMS boundary                | реальная EventHub session не авторизует CMS; cookie не отправляется  |
| CMS native cookie                      | Secure, HttpOnly, SameSite=Lax, Path=/, host-only                    |
| Root check:push из integration         | exit 0; unit 110, browser/Storybook 23, PHP API 4/16 и CMS 1/4       |
| Product down/up                        | все шесть volumes сохранены, readiness/admin/persistence exit 0      |
| После перезапуска                      | HTTPS/browser auth и полный CMS Runtime 4/34 прошли                  |

Приёмка не была одним непрерывным успешным прогоном. Первый отдельный fresh
target остановился на неоднозначном USER_LOGIN selector до ввода credentials.
На текущем target следующий browser run достиг native logout control, но упал
на преждевременной проверке username controls; его logout успешным не считается.
После уточнения assertions browser прошёл, а root check:push остановился на
отсутствующем NEXT_PUBLIC_API_URL. Последний guarded continue передал обязательный
Web env, использовал тот же установленный target без повторного installer
и завершил все gates, включая browser после product down/up. Каждый выход
выполнил cleanup/возврат исходного проекта. Dependency reset на свежем target
не повторялся: его CMS persistence подтверждена предыдущей restore-приёмкой.

Финальный rollback: target/dependencies остановлены, volumes не удалялись;
четыре исходных контейнера `eventhub` healthy, IDs/images/mounts прежние,
loopback HTTP readiness прошёл. Независимая проверка Docker подтвердила состояние.
Runtime1 и recovery C/D остановлены. Четыре read-only inventory runtime1
до/после одинаковы: это сохранность файлов/метаданных, не гарантия восстановления
БД. Новый recovery-grade backup не создавался; старый `/tmp` set утрачен.

Приватные результаты `acceptance.json`, `rollback.json`, stage logs и
operator/env/TLS/browser находятся вне Git в
`/home/user/.local/state/eventhub-cms-fresh-20261118c` (каталог 0700,
env/логи 0600). Финальная phase — complete, cleanupErrors пуст.
Никакие credentials, SID/token, HAR/traces или заполненные screenshots
не включены в Git. Системное trust store и firewall не менялись.

CMS 4.4 закрыта: 14/14; backend 21/21, Web 15/15, UI 12/12, codegen 13/13.
Tooling остаётся 11/13, foundation 27/29. Полный root check не выполнялся:
успешный check:push и полный CMS Runtime его не заменяют. Foundation host-webhook/UFW
остаётся отдельным blocker без разрешения менять firewall. Feature-worktree
сохраняют `3ee4d6e`; master, push и OpenSpec archive не затрагивались.

## Постоянные Offline-Снимки: 18 Ноября 2026

После fresh-install acceptance сохранён новый приватный комплект:
`/home/user/.local/state/eventhub-cms-snapshots/20261118-offline-8Jy33m`.
Каталоги имеют mode 0700, все 70 файлов и внешний манифест — 0600.
Исходные тома смонтированы только read-only с `volume-nocopy`; helpers выполняли
fingerprint/inventory и tar без сети и запуска DB/PHP-FPM/web. Ни один сервер
не останавливался и не запускался; исходный проект `eventhub` оставался healthy.

| Набор                    | Результат и граница проверки                                                                                         |
| ------------------------ | -------------------------------------------------------------------------------------------------------------------- |
| `runtime1-post-crash`    | Четыре архива; post-crash salvage, source revision неизвестна                                                        |
| `accepted-fresh-offline` | Четыре архива; source revision `fe33c27` из acceptance evidence; строгий inventory и штатный archive verifier прошли |
| Оба источника            | Before/after fingerprints всех восьми томов совпали; tar listing прошёл                                              |
| Весь комплект            | SHA-256 внешнего манифеста всех 70 artifacts, включая env и metadata, проверены                                      |

Текущий capture checkout `7163635` записан отдельно и не выдаётся за source
provenance. Старый `/tmp` backup не восстановлен и не заменён фиктивным trusted
set: socket metadata runtime1 сохранены как salvage, строгий snapshot-helper
не ослаблялся. Env и содержимое inventories/архивов в Git не включены.
Это локальное постоянное хранение на том же диске, не независимая off-machine
копия. Извлечение с сопоставлением inventory, DB recovery и runtime restore
не проверялись; оба capture явно содержат соответствующие false-флаги.

Host callback отдельно повторён на текущем checkout:
`EVENTHUB_TEST_HOST_WEBHOOK_PORT=18083 bunx --no-install vitest run --project integration apps/payment-gateway/tests/webhooks.test.ts -t 'host callback address is reachable'`.
Результат — exit 1, timeout `172.17.0.1:18083`, один FAIL и три отфильтрованных
теста. Это targeted diagnostics, не полный suite. Текущая source CIDR не
подтверждена: test network уже удалена штатным teardown. Историческое правило
для `172.18.0.0/16` нельзя применять вслепую.

`sudo -n ufw status numbered` потребовал пароль. `pkexec ufw status numbered`
не получил авторизацию и был явно завершён; pending запроса не осталось.
Firewall/routing/Docker daemon не изменены. На этом checkpoint новое окно
остановки здорового CMS ради полного root check не открывалось. Тогда продолжение
связывалось с временным UFW-правилом; позднее пользователь исключил host callback
из приёмки. Системная авторизация и открытие этого порта больше не требуются.

Свежие независимые проверки этого checkpoint: root unit 110/110 и строгая
валидация всех семи OpenSpec changes прошли. Полный root check по-прежнему
не выполнен; foundation 7.2/7.3 и tooling 1.3/3.3 не отмечаются завершёнными.
Root oxfmt, oxlint и workspace/tooling typecheck прошли. Первый typecheck
остановился на отсутствующем Web env; успешный повтор получил только
`NEXT_PUBLIC_API_URL` и `API_INTERNAL_URL` из `apps/web/.env.example`.
Пользовательский `.env` не создавался и не изменялся.
Дочерние worktree обновляются только fast-forward после проверки чистого Git
и idle terminal screen; это не merge в master, push или OpenSpec archive.

## Приёмка Без Host Ingress

Позднее 18 ноября пользователь исключил потребность проверки входящего
callback-порта хоста. Foundation proposal/design/spec/tasks и tooling design
обновлены согласованно: доставка webhook проверяется только между контейнерами.
Вместо host listener тест проверяет signed event на `http://webhook:9090/events`,
ACK 204, первую попытку и отсутствие pending outbox. Повторы, подпись, ID события,
дубли и лимит попыток остались обязательными; skips/retries не добавлялись.

На базе `ab2b1d3` с текущими правками полный root Vitest завершился exit 0:
210/210 тестов, 33 файла, 342.04 с. Отдельный webhook suite прошёл 4/4 за 65.88 с;
`make smoke` — exit 0. Typecheck с Web URL из примера, oxlint, Redocly трёх API
и strict validation семи changes также прошли. Тестовые контейнеры, сети и тома
после cleanup отсутствуют; исходные четыре контейнера `eventhub` healthy.
Firewall, routing и Docker daemon configuration не менялись.

Format-check и независимое review прошли, открытых P1/P2 нет.
Foundation 7.2/7.3 подтверждены: 29/29; tooling 1.3 подтверждена: 12/13.
Полный `bun run check` с PHP/product/E2E
здесь не запускался; tooling 3.3 остаётся открытой, но UFW prerequisite снят.
Master, feature branches, push и OpenSpec archive в этой правке не затрагивались.

## Итоговая Приёмка Boilerplate

18 ноября 2026 года выполнен настоящий полный `bun run check` из integration
checkout (`ab2b1d3` с контейнерным webhook diff): 15 stages, 489 секунд, exit 0.
TS unit 110/110, browser/Storybook 23/23, integration 77/77; PHP unit API 4/16
и CMS 1/4 tests/assertions, isolated API Pest 37/232, CMS Integration 3/23
и Runtime 4/34. Formatter/lint/PHPStan/typecheck/Redocly/freshness прошли;
product config, negative preflight, production HTTP/HTTPS, Web build и
desktop/mobile E2E 16/16 также прошли. Подробности: `quality-tooling-verification.md`.

| Change                        | Завершённые задачи |
| ----------------------------- | ------------------ |
| establish-eventhub-foundation | 29/29              |
| setup-quality-tooling         | 13/13              |
| setup-contract-codegen        | 13/13              |
| scaffold-ui-kit               | 12/12              |
| scaffold-web                  | 15/15              |
| scaffold-backend              | 21/21              |
| scaffold-bitrix-cms           | 14/14              |

Для PHP-проверок использована установленная тестовая CMS на отдельной `_test`
БД с собственным integration mount, без повторной установки/configure вне Runtime
suite. Ready/admin/persistence прошли до и после pipeline. HTTPS runner проверял
Web/API2/SSR/CSRF/cookies/failover/persistence, а не запускал CMS; её полная
HTTPS/fresh-install acceptance подтверждена отдельными предыдущими этапами.

Rollback завершён: тестовый target down без удаления сохранённых volumes,
исходные четыре контейнера healthy, их IDs/images/mounts прежние, HTTP health
прошёл. Runtime1 не запускался; четыре read-only fingerprints до/после совпали.
Ошибок cleanup нет; firewall/routing/daemon configuration не менялись.
Приватные результаты: `/home/user/.local/state/eventhub-final-check-20261118`,
0700/0600, phase complete, fullRootCheck/passed true. Новых изменений исходников
во время полного pipeline не потребовалось; далее меняются только отчёты/tasks.

Незавершённых implementation gates boilerplate больше нет. Проверка восстановления
offline-снимков в runtime и независимое off-machine хранение остаются отдельными
эксплуатационными задачами, не доказанными этим pipeline. Это готовность scaffold,
а не реализация бизнес-сценариев продукта. Merge в master, push и OpenSpec archive
требуют отдельного решения пользователя и здесь не выполнялись.
