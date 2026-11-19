# Проверка Scaffold Backend

Дата: 2026-11-17. Checkout: `scaffold-backend`, ветка `feat/scaffold-backend`.
Результаты относятся к самостоятельному API-фундаменту, не ко всему продукту.
Общая база принята fast-forward до `45e1660c98457a3b9091af9406b1b1cdd6dbdaa9`
с сохранением всех 80 dirty/untracked файлов и их mode/hash.
Backup вне репозитория: `/tmp/eventhub-scaffold-backend-sync-yv7sQudm`.
Для текущего checkpoint пользователь разрешил локальные implementation commits
в собственной ветке. Push, сборка `integration/boilerplate` и архивирование
change не выполнялись.

## Исправление P2: PostgreSQL Startup Timeout

Независимое review выявило пробел в прежнем readiness test: отказ по закрытому
TCP-порту не доказывал ограничение lazy connect/startup. Первое `SET` в
`Readiness` само открывает соединение, а серверный SQL timeout ещё не действует.

Проверен именно установленный стек: DBAL 4.6.0, DoctrineBundle 3.4.2, PHP 8.5.12
с PDO PgSQL, без замены драйвера или обновления lock.

- Context7: `library 'Doctrine DBAL'`, затем `docs /doctrine/dbal` о constructor
  driver options. Полученная официальная документация ветки 4.5.x описывает
  передачу `driverOptions` четвёртым аргументом PDO; наличие механизма отдельно
  сверено с установленным 4.6.0, а не предположено по другой версии.
- В установленном `vendor/doctrine/dbal/src/Driver/PDO/PgSQL/Driver.php`
  `connect()` передаёт driver options в PDO, но `constructPdoDsn()` не добавляет
  URL-параметр `connect_timeout`.
- DoctrineBundle преобразует `doctrine.dbal.options` в `driverOptions`.
- Официальный PHP source точного тега `php-8.5.12`,
  `ext/pdo_pgsql/pgsql_driver.c`, строки 1406, 1428-1437, 1449: constructor option
  `PDO_ATTR_TIMEOUT` преобразуется в libpq `connect_timeout` до `PQconnectdb`;
  без option PDO устанавливает 30 секунд.

Источники для воспроизведения:

```text
https://github.com/doctrine/dbal/blob/4.5.x/docs/en/reference/configuration.rst
https://github.com/doctrine/dbal/blob/1b56fbfb22704712786fea81ff4bb156fcc6427e/src/Driver/PDO/PgSQL/Driver.php
https://github.com/php/php-src/blob/php-8.5.12/ext/pdo_pgsql/pgsql_driver.c
```

Минимальный production fix: в общем `config/packages/doctrine.yaml` добавлен
`options: { PDO::ATTR_TIMEOUT: 3 }` с YAML `!php/const`; test наследует option.
`Readiness.php`, SQL timeouts, Compose и HTTP-контракт не менялись.
Это connection/startup timeout для настроенного host, не общий deadline DNS,
нескольких hosts или всех последующих SQL/AMQP операций.

Regression выполняет реальный Symfony readiness в `test` и `prod`. Отдельный
PHP-процесс принимает TCP, проверяет PostgreSQL startup protocol 3.0 и молчит
10 секунд; assertion требует безопасный 503 менее чем за 6 секунд без cookie
и утечки DSN. В URL намеренно остаётся `connect_timeout=1`, чтобы прежняя
неработающая настройка не могла незаметно считаться исправлением.

- RED до изменения config: оба случая упали на duration assertion,
  10.380 и 10.005 секунды; startup был получен, status был 503.
- GREEN после изменения config и пересборки prod cache: 2 passed,
  14 assertions; длительность случаев 3.45 и 3.03 секунды.
- Полный свежий `bash apps/api/bin/test-isolated.sh`: exit 0,
  Pest 37 passed / 232 assertions; handshake случаи 3.02 и 3.03 секунды.
- В том же полном прогоне: PHPStan max (12 файлов) без ошибок, CS Fixer
  (37 файлов) без исправлений; negative fixtures, миграция up/down/up,
  dev/prod cache и DB/queue/SMTP/session concurrency успешны.
- Одноразовые projects `eventhub-api-test-eventhub-api-test-yh5ryioj`
  и его `-deps` удалены штатным harness вместе со своими томами и сетями.

Tasks остаются 18/21; сквозные 5.1, 5.2 и 5.4 не закрыты. Изменение предназначено
для отдельного локального `fix(api)` поверх checkpoint, без merge/push/archive
и без изменения соседних worktree/ресурсов.

## Свежий Pre-Commit Checkpoint

Повторная проверка 2026-11-17 после синхронизации общей базы:

| Команда                                                                  | Фактический результат                                                                                |
| ------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------- |
| `bash apps/api/bin/test-isolated.sh`                                     | Exit 0; Pest 35 passed, 218 assertions                                                               |
| Composer install/check-platform-reqs и `extension_loaded` внутри suite   | Успешны; lock не менялся, реальные PHP extensions загружены                                          |
| Doctrine migration up/down/up, dev/prod cache внутри suite               | Все шаги успешны                                                                                     |
| PHPStan max внутри suite                                                 | 12 файлов, ошибок нет                                                                                |
| CS Fixer check внутри suite                                              | 36 файлов, исправлений нет                                                                           |
| Negative tooling fixtures внутри suite                                   | Ожидаемые отказы PHPStan 1 и CS Fixer 8; harness exit 0                                              |
| `bash apps/api/bin/test-product-config.sh`                               | Exit 0; dev/prod/dependency проверки true                                                            |
| `bash apps/api/bin/runtime.sh composer validate --strict`                | Exit 0; `composer.json is valid`                                                                     |
| `bash -n` всех семи собственных shell scripts                            | Exit 0                                                                                               |
| Diff dependency Compose/scripts и root manifests относительно общей базы | Пустой                                                                                               |
| Read-only scan 76 изменённых/новых файлов                                | Сигнатур ключей/token literals, credential-bearing HTTP URLs, binary/large/temp/local-env файлов нет |

Suite использовал только новые projects
`eventhub-api-test-eventhub-api-test-t09uzgqz` и одноимённый `-deps`.
Их контейнеры, сети и тома удалены штатным trap; ранее оставленный codegen-стенд
и ресурсы коллег не изменялись. Тест конкуренции снова прошёл с реальными
HTTP-процессами и внешним трёхсекундным запросом.

Review охватил исходники, конфиги, тесты и shell harness. Найденные secret-like
значения относятся к явно помеченным `local-example` и отрицательным fixtures;
рабочих credentials/private keys/token literals не обнаружено. Собственный
Composer lock содержит 142 пакета с source/dist только на GitHub/API GitHub.
`vendor`, `var`, generated reference и tooling cache исключены через `.gitignore`;
локальные env не включаются. Это локальный review, не внешний аудит безопасности.

Тяжёлый production FPM/nginx/worker smoke и настоящий generated-client smoke
ниже относятся к предыдущему успешному прогону этого же implementation.
В этом checkpoint они не повторялись: runtime/source/Compose не менялись.
Ни browser HTTPS, ни Web/CMS integration не объявляются проверенными.
Tasks актуализированы по доказательствам: 18/21, открыты 5.1, 5.2 и 5.4.

Первый локальный implementation commit:
`bfb856eea9f847e1af165a7bad53b0fab4e0b8b7` (`apps/api`, 70 файлов).
При commit общий установленный hook вызвал Lefthook и сообщил об отсутствии
config в этой ветке; commit завершился успешно. Hook не отключался, но это
не считается прохождением quality hooks: доказательства получены явными
командами выше. Product Compose/scripts и этот отчёт фиксируются следующим
локальным commit; перенос соседних приложений не выполняется.

## Контракт

Read-only сверены source и coverage владельца `setup-contract-codegen`:

- `packages/contracts/eventhub/openapi/openapi.yaml`, OAS 3.1.1, alias `eventhub@v1`;
- `packages/contracts/eventhub/coverage.md`;
- операции, status/body/header schemas, session cookie и CORS/CSRF boundary.

Расхождений в реализованных технических операциях после уточнения Cache-Control
не обнаружено. Стандартный Symfony ResponseHeaderBag не изменён. Фактический
`max-age=0, must-revalidate, no-store, private` принят generated schema штатного
клиента на настоящем HTTP-ответе Symfony. Отдельный transport regex не добавлялся.
Source, generated output и lockfile другого владельца не менялись.

## Ранее Выполненные Команды

| Проверка                                           | Фактический результат                                                        |
| -------------------------------------------------- | ---------------------------------------------------------------------------- |
| `bash apps/api/bin/test-isolated.sh`               | Exit 0; Pest 35 passed, 218 assertions                                       |
| Composer install/check-platform-reqs               | Установка из собственного lock, без ignored requirements                     |
| Проверка `extension_loaded`                        | amqp, pdo_pgsql, intl, mbstring, pcntl, ctype, dom, xml, xmlwriter загружены |
| Doctrine migration up/down/up                      | Все три шага успешны на отдельной `eventhub_test`                            |
| Dev cache warmup / prod cache clear+warmup         | Успешны                                                                      |
| PHPStan level max, Symfony/Doctrine extensions     | 12 файлов, ошибок нет; baseline отсутствует                                  |
| CS Fixer check                                     | 36 файлов, исправлений не требуется                                          |
| Negative tooling fixtures                          | PHPStan exit 1 с file error, CS Fixer exit 8                                 |
| `bash apps/api/bin/test-product-config.sh`         | Три структурных jq-проверки true                                             |
| `bash apps/api/bin/test-product-smoke.sh`          | Exit 0; настоящий production FPM/nginx/worker                                |
| `composer validate --strict` через runtime wrapper | `composer.json is valid`                                                     |
| Bash syntax check собственных scripts              | Exit 0                                                                       |
| Diff dependency Compose/scripts и root manifests   | Пустой                                                                       |

Проверенный runtime: PHP 8.5.12, Composer 2.10.3, Symfony 8.1.11,
Doctrine ORM 3.8.0, Pest 5.3.7, PHPUnit 13.4.7.
Compose: product PostgreSQL/RabbitMQ не публикуют порты, имеют два собственных
тома и внутреннюю сеть; API/worker подключены к external dependency network.
Dependency-only модель сохранила пять сервисов и три тома.

В production container inspection подтвердил `www-data`, read-only root,
tmpfs `/tmp` и `/app/var:uid=33,gid=33,mode=0750`, отсутствие source bind mounts
у API/worker. После обычного product down оба product volumes остались;
только затем одноразовый harness удалил свои тома.

## Проверенные Сценарии

- Liveness при неработающих DB/broker не подключается к БД и не создаёт cookie.
- Readiness проверяет DB/broker/migration metadata; недоступная зависимость
  и pending migration дают безопасный 503 с request ID.
- RFC 9457 для 404/422/500; безопасные validation errors, отсутствие DSN,
  stack trace, Authorization, cookie, CSRF и body secrets в ответах/Monolog.
- Cookie Domain/HttpOnly/Secure/SameSite/Path; BrowserKit не отправляет её
  sibling CMS host. Настоящее браузерное HTTPS acceptance ещё не выполнено.
- Exact-origin credentialed CORS и session-bound synchronizer token:
  trusted preflight без сессии; чужой/пустой Origin, отсутствующий/чужой token
  отклоняются без изменения session fixture.
- Общая PostgreSQL session между независимыми handlers и двумя PHP HTTP
  процессами; TTL/истечение/cleanup, отсутствие зависимости от local session files.
- Во время настоящего трёхсекундного внешнего HTTP-запроса два изменения той
  же сессии на втором процессе завершаются менее чем за 1.5 секунды.
  Оба процесса видят value 2; другая сессия видит value 0.
- Мутационная проверка: удаление save перед внешним запросом в test-only slow
  fixture делает concurrency test красным; save восстановлен, полный suite зелёный.
- Реальное AMQP-сообщение обработано worker, idle worker завершился по SIGTERM.
- Mailer доставил техническое письмо через SMTP Toxiproxy в Mailpit;
  управляемый отказ SMTP воспроизведён, содержимое письма не попало в логи.
- Production routes содержат три контрактные операции и не содержат test
  fixtures; HTTP fixture URL возвращает 404 Problem.

Проверки выявили и исправили две проблемы сборки/проверки: YAML flow-list
разбивал tmpfs options по запятым; production runtime пытался открыть отсутствующий
`.env`. Tmpfs entry заключён в кавычки, prod использует штатный `disable_dotenv`.
Перед HTTP suites теперь пересобирается prod cache, чтобы не проверять старый
контейнер после изменения кода. Межпроцессный тест использует штатный test/debug
cache, а не оставшийся ранее test/non-debug cache.

## Настоящий Client Smoke

```sh
API_SMOKE_ORIGIN=http://127.0.0.1:33547 \
  API_CLIENT_ENTRY=/home/user/orca/workspaces/event-hub/setup-contract-codegen/packages/api-client/src/index.ts \
  bash apps/api/bin/test-client-smoke.sh
```

Exit 0. Проверены public browser/server factories штатного generated client:
liveness, readiness, CSRF, request correlation, CORS response headers,
generated header validation и SSR allowlisted cookie reuse без нового Set-Cookie.
Bundle строится только во временном `/tmp` и удаляется; установка зависимостей
или запись в чужой worktree не выполняется.

Исполнение fetch: Node 26.13.1. Отдельно воспроизведено, что Bun 1.4.4
показывает credentials `include` уже при `new Request` с явным cookie и `omit`;
поэтому credentials assertions выполнены в Node, без правки клиента.
Это transport/client smoke вне браузера, не замена HTTPS/SSR acceptance Next.

Для независимой проверки codegen-владельцу оставлен собственный loopback-стенд:
`http://127.0.0.1:33547`, projects `eventhub-api-product-jolwxlch` и
`eventhub-api-product-jolwxlch-deps`. Secure cookie не ослаблена.
Удаление только этого стенда из корня backend checkout:

```sh
docker compose --env-file apps/api/.env.product.example -p eventhub-api-product-jolwxlch \
  -f compose.product.yaml -f compose.product.prod.yaml down --volumes
docker compose --env-file .env.example -p eventhub-api-product-jolwxlch-deps \
  -f compose.yaml -f compose.override.yaml down --volumes
```

## Уведомления И Остаток

Codegen terminal принял уведомление о согласовании и доступном Symfony
(`ba7e61c7-e34a-4fed-abb2-14dbb3b2b125`), затем Node smoke result
(`5988f466-c994-4aee-a283-3ba62ed33260`).
Quality-tooling terminal принял standalone-команды и результаты
(`3ca0c88a-5a2a-4884-8bdd-0fd28b419378`).
Это подтверждения input acceptance, не независимой проверки получателем.
Уведомления явно не передают ownership и не разрешают перенос чужих changes.

Не выполнены и остаются unchecked:

- 5.1: последовательное принятие web/CMS app-local конфигов в product dev/prod,
  полный HTTPS edge и отдельная CMS DB в общей модели.
- 5.2: настоящий браузер/Next SSR, два API release instances и переключение.
- 5.4: сохранность контрольных API/CMS данных после dependency reset в полном
  одноразовом стенде. Проверены только неизменная dependency модель и retention
  собственных API volumes после обычного down.

Root hooks/scripts/lockfile и основной checkout не изменены. Общая интеграция
не начата. Outbox, Unleash, бизнес-сценарии и полный zero-downtime не заявляются.

## Product HTTPS Checkpoint На Общей Базе

Дата: 2026-11-17. База `e34b4fc`, своя ветка `feat/scaffold-backend`.
Первый локальный implementation commit: `45b9739`
(`feat(product): подключить Web и CMS к HTTPS-модели`).
Этот раздел обновляет интеграционный статус предыдущего standalone-отчёта;
общий отчёт `docs/boilerplate-integration-verification.md` не переписывался.

Реализованы отдельные full dev/prod layers поверх сохранённой API-only модели.
Настоящий Web использует свой Dockerfile с root build context, публичным build/runtime
origin и внутренним `http://api-http:8080`. CMS services наследуются через `extends`
из app-local Compose без копирования её runtime; config test проверяет разрешённые
пути mounts. У CMS отдельные internal network/Percona DB и четыре product volumes.
Edge маршрутизирует TLS по трём согласованным hosts; прямые API/CMS HTTP ports сняты.
Prod layers не включают dev layers и Web/API source bind mounts.

Полный `scripts/product.sh up` не устанавливает CMS: нужны четыре уже согласованно
восстановленных тома выбранного product project, ready marker, private settings
и отсутствие install-started. Отсутствующий restore set отклоняется до запуска
dependency project и без создания CMS volumes. CMS env передаёт владелец отдельно,
лицензия не принимается, bootstrap/configure и сброс пароля не вызываются.
Самостоятельный режим `PRODUCT_STACK=api` не требует CMS env/artifact/TLS.
README содержит обе последовательности запуска и безопасного останова.

### Проверки И Фактические Результаты

- `test-product-config.sh`: exit 0. API-only dev/prod, full dev/prod,
  положительный wrapper config, пять отрицательных host/origin/cookie cases,
  fail-closed up без CMS restore volumes, прежняя dependency-only модель 5 services /
  3 volumes. Конфигурационные проверки не доказывают настоящий CMS up.
- Guard RED: wrapper принимал `API_HOST=api.unrelated.test`; после исправления
  согласованности hosts/origins/cookie-domain этот и остальные unsafe cases отклонены.
- После перезапуска терминалов старый exec session `40693` недоступен.
  Конечный exit/log именно того прогона не восстановлен, его результат не засчитан.
  Один повтор `test-isolated.sh` с постоянным логом завершился exit 0:
  **37 tests / 232 assertions**, PHPStan max без ошибок, CS Fixer 0/37,
  platform requirements, migration up/down/up, dev/prod cache и negative fixtures.
  PostgreSQL stalled-startup regression прошёл в test/prod примерно за 3.03 s.
  Лог: `/tmp/eventhub-backend-isolated-checkpoint-20261117.log`.
  Одноразовые projects `eventhub-api-test-eventhub-api-test-066fpnrf` и его `-deps`
  удалены собственным EXIT cleanup.
- `test-product-https.sh`: финальный exit 0, project
  `eventhub-product-https-alwt5d3v` и отдельный `-deps`.
  Настоящий Web production build из общей базы, TLS с SAN трёх hosts;
  curl проверяет сертификат через собственный `--cacert`, Chromium использует
  isolated context с `ignoreHTTPSErrors`, без изменения системного доверия.
  Browser acceptance написан на TypeScript (`browser.mts`) с рабочим native Node
  runner и отдельным `tsconfig.json`; нового JavaScript test/config нет.
- Chromium из настоящего Web origin: credentialed cross-origin CSRF context,
  missing/wrong CSRF => 403 без изменения fixture, valid CSRF => mutation;
  cookie Domain/Secure/HttpOnly/SameSite=Lax, отсутствие EventHub cookie как в cookie
  selection для CMS, так и в настоящих headers навигационного запроса к CMS host;
  CMS origin не получает credentialed CORS доступ. CMS host в этом тесте не является
  установленной CMS: её upstream не запускается, это только boundary probe.
- Одна cookie/token использована через два разных FPM upstream адреса.
  Затем остановлена одна собственная API replica: сохранены session и CSRF,
  mutation на оставшейся replica успешна. Это не два разных релиза и не SSR.
- Расширение smoke выявило RED: после остановки replica запрос превышал 10 s
  (project `eventhub-product-https-yliphhj3`, exit 4). Исправлен реальный
  `apps/api/docker/nginx.conf`: FastCGI connect timeout 2 s, error/timeout failover
  не более двух attempts, без `non_idempotent` replay после отправки POST.
  Test override теперь добавляет только диагностический header на HTTP context,
  а не заменяет рабочий nginx config; header не входит в production.
- После reset только собственного dependency project API session value 2 сохранилось.
  После обычного product down оба API volumes сохранились; после up session value 2
  снова прочитано. Затем EXIT trap удалил только тестовые product/dependency ресурсы.
  Финальный HTTPS лог: `/tmp/eventhub-backend-https-checkpoint-20261117.log`.
- Targeted TypeScript typecheck, oxlint и Bash syntax checks прошли.
  `bun install --frozen-lockfile --ignore-scripts` прошёл без изменения lockfile
  и переустановки shared hooks.
- Свежий standalone `test-product-smoke.sh` после FastCGI fix: exit 0.
  Production HTTP/liveness/readiness/CSRF, fixture 404, отсутствие test-only
  upstream header и retention двух API volumes прошли; project
  `eventhub-api-product-nfvu28ql` и его `-deps` удалены собственным cleanup.
  Лог: `/tmp/eventhub-backend-prod-checkpoint-20261117.log`.

Технические решения сверены через Context7 с Docker Compose (`/docker/compose`:
explicit `-f`, relative paths, project-scoped volumes), Node (`/nodejs/node/v26.0.0`:
native erasable TypeScript, отдельный typecheck) и NGINX (`/websites/nginx_en`:
FastCGI timeout/tries и HTTP-context add_header inheritance). В acceptance
используются настоящие config/runtime, а не копия production location.

### Что Не Принято

Задачи 5.1/5.2/5.4 остаются unchecked в непроверенной части:

- Нужен согласованный CMS consistent restore handoff, настоящий full dev/prod up,
  HTTPS CMS/admin, независимая авторизация и CMS контрольные данные после dependency
  reset и product down/up. Ни лицензия, ни установка CMS за владельца не выполнялись.
- Нужна последовательная Git-интеграция нового Web client/SSR consumer координатором,
  затем browser/SSR acceptance через две API replica. Текущий Web из `e34b4fc`
  проверен как настоящий runtime, но его ещё не поставленные consumer flows не
  подменены тестовой реализацией.
- Dependency smoke запускал mailpit/toxiproxy без product env/CMS artifact; полная
  бизнес/webhook foundation suite не повторялась. Состав dependency model не изменён.

`apps/web`, `apps/cms`, root tooling/hooks/lockfile и чужие worktree не менялись.
Операций над CMS/коллег volumes/env/runtime и firewall не выполнялось.
Push/merge/master/archive и обещание полного zero-downtime в checkpoint не входят.

## Исправление CMS Preflight Entrypoint

Дата: 2026-11-17. Независимый pre-merge review выявил P1 в `scripts/product.sh up`.
При существующих четырёх CMS volumes позиционные `php -r` заменяли только command,
но сохраняли унаследованный `php-fpm -F ...` entrypoint. PHP guard не исполнялся.
Прежний missing-volumes test завершался раньше и не покрывал эту ветку.
Поэтому прежнее описание проверки ready/settings/install-started не являлось
доказательством её работоспособности; настоящий full CMS up не был принят.

Минимальное исправление: `run --rm -T --no-deps --entrypoint php cms-php -r ...`.
Сам guard, CMS Compose, bootstrap и данные не менялись. Семантика entrypoint/command
сверена через Context7 `/docker/compose`, включая официальные `compose_run.md`,
`pkg/compose/run.go` и `cmd/compose/run.go`.

Новый `bash apps/api/bin/test-product-preflight.sh` запускает настоящий product
wrapper. CLI routing double допускает все четыре volume inspections, отдаёт
настоящую resolved product config, а preflight передаёт настоящему Compose.
Одноразовая модель сохраняет entrypoint/user из resolved CMS service, использует
локальный PHP/FPM image `eventhub-scaffold-backend-php:8.5.12`, `network_mode: none`
и только временные read-only bind mounts. Никаких настоящих CMS volumes/env,
vendor bootstrap, установки или принятия лицензии нет. После успешного guard
double останавливает wrapper на входе в dependency stage с отдельным exit 73;
никакие зависимости/build/up не исполняются. Неожиданные вызовы отклоняются.

Проверки:

- RED до исправления: все четыре сценария отклонены с exit 64 и usage PHP-FPM,
  а не выполненным PHP guard. Valid set не достиг dependency stage; остальные
  не получили ожидаемые exit 2 и сообщение guard. Начальный запуск самого test
  runner выявил неподдерживаемый `run --no-build`; флаг удалён до засчитанного RED.
- GREEN после исправления: valid set достиг остановленного dependency stage;
  missing ready, missing settings и install-started получили exit 2 от настоящего
  PHP guard до dependencies. Весь targeted regression: exit 0, 4/4.
- Свежий `bash apps/api/bin/test-product-config.sh`: exit 0, dev/prod API/full,
  host/origin/cookie negative cases, missing-volume guard и dependency-only config.
- `bash -n` для product wrapper, обоих новых shell fixtures и config test: exit 0.
  `git diff --check`: exit 0.
- Review fix/test: проверены command/entrypoint boundary, fail-closed routing,
  отсутствие сетевого доступа/настоящих CMS mounts и project-scoped cleanup.
  Новые JS tests/config, зависимости, root tooling и lockfile не добавлялись.

Pest/PHPStan/CS Fixer и тяжёлая foundation suite в этом shell-only исправлении
не повторялись; прежние результаты не выдаются за свежие. Настоящий CMS restore,
full dev/prod up и сквозные 5.1/5.2/5.4 остаются открытыми. Общую integration базу
не merge/sync; Web/CMS consumer и соседние worktree не менялись.
