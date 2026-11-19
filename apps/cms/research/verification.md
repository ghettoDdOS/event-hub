# Проверка Продолжения

Дата: 2026-11-17, worktree `feat/scaffold-bitrix-cms`.
После прямого разрешения пользователя новая app-local установка выполнена
в проекте `eventhub-scaffold-bitrix-cms-runtime1`. Прежний отказ gate3 не обходился.

## Проверено На Новом Runtime

- Чистый `bin/cms.sh bootstrap` из закреплённого Start artifact: exit 0,
  без browser wizard/ручной БД; main 26.150.0, свой модуль, admin authentication.
- Отдельные project-scoped core/upload/state/database volumes; `local` read-only.
  Settings/dbconn перенесены в state, symlink targets проверены, права 0600.
- Реальная login-форма `/bitrix/admin/` через nginx/FPM: HTTP 200.
  Regression сначала получил 403; исправлен UID nginx и его temp paths.
- Полный `bin/cms.sh test`: 7 Pest-тестов, 53 assertions, exit 0.
  Unit проверяет artifact, Integration — lifecycle/permissions/RU/EN/D7,
  Runtime — повторную конфигурацию, wrong password и partial-state readiness.
- Тест partial-state сначала поймал ложную готовность при `install-started`;
  после исправления preflight/readiness отказывают без удаления marker/данных.
  Pest моделирует marker; дополнительно выполнен реальный тест прерывания ниже.
- Host-side `tests/Support/check-interruption.sh` прошёл на новом проекте
  `eventhub-scaffold-bitrix-cms-interruption-20261117a`: bootstrap действительно
  завершён SIGTERM (exit 143) между завершёнными vendor-шагами, после создания
  непустой БД. Повторная обычная команда без hook отказала (exit 1),
  readiness тоже exit 1. Таблицы, число модулей/пользователей, settings,
  installer state и install-started не изменились; ready marker не появился.
  Тест завершился exit 0, оба контейнера остановлены, тома сохранены.
  Приватные logs: `/tmp/eventhub-cms-interruption.5p3Ra9`, не для Git/публикации.
- Повторная штатная host-команда bootstrap: exit 0, vendor installer не запускался.
  `tests/Support/probe-persistence.php verify` подтвердил неизменный password hash,
  контрольные данные в БД/upload/state, одну регистрацию модуля, private settings.
- `tests/Support/check-artifacts.sh`: отсутствие/изменение архива отклонены
  до Docker; тест сначала поймал непонятную диагностику отсутствующего artifact.
- `bin/cms.sh lint` из app cwd: PHPStan level 6, no errors, exit 0.
- Свежий `bin/cms.sh format:check` из app cwd: 25 PHP files, exit 0,
  включая persistence/interruption probes.
- Перед checkpoint повторены полный Pest (7/53), standalone Unit (1/4),
  PHPStan, CS Fixer, Composer validate --strict, shell syntax, negative artifact
  inputs и persistence verify: все exit 0.
- В staged implementation проверены scope и шаблоны секретов: 42 файла,
  только собственный `apps/cms`, без vendor/core/private env/архивов.
  Дополнительно `php -l` проверил все 27 staged PHP-файлов, exit 0.
- Git status содержит только собственные исходники/планы, без core, settings,
  upload, архивов, private env и vendor.

## Предыдущие Проверки Gate

- Composer manifest/lock: `composer validate --strict`, exit 0.
- Полный `composer test`: 4 Pest-теста, 27 assertions, exit 0.
- Suite Unit проверяет отсутствующий и изменённый artifact.
- Suite Integration проверяет install/install/uninstall/uninstall/install,
  одну регистрацию модуля, сохранение чужой настройки, RU/EN и отказ
  lifecycle без прав администратора.
- D7 autoload отдельно проверен дочерним PHP-процессом без предварительного
  require класса `EventHub\Content\Module`.
- Инверсия условия checksum заставила unit-тест упасть; после восстановления
  проверки весь набор снова зелёный.
- `composer lint`: PHPStan level 6, no errors, exit 0.
- Отдельный анализ `tests/Fixtures/invalid-return.php`: ожидаемый exit 1,
  ровно один `return.type`; штатные paths зелёные, baseline/suppressions отсутствуют.
- `composer format:check`: CS Fixer, exit 0, ядро не входит в Finder.
- `bash apps/cms/bin/cms.sh test:unit`: exit 0, без CMS env/БД/сети,
  отдельный PHP 8.4 image, 1 тест / 4 assertions.
- `bash -n` обоих shell wrappers: exit 0.
- `docker compose config --quiet` для app-local модели с фиктивными значениями
  и `CMS_ACCEPT_LICENSE=not-accepted`: exit 0, контейнеры не запускались.
- `nginx -t` в закреплённом image без сети: exit 0. Это только проверка синтаксиса,
  не FPM/HTTP acceptance.
- `openspec validate scaffold-bitrix-cms --strict`: exit 0.

Composer/Pest/PHPStan/CS Fixer запускались из `/app` в PHP 8.4.27.
Для исследовательского bind mount использован UID/GID владельца исходников;
предупреждение о правах на кеш Pest устранено без подавления ошибок.

## Checkpoint Координатора

Пользователь поручил обновить только эту feature-ветку fast-forward до общей базы
`45e1660c98457a3b9091af9406b1b1cdd6dbdaa9`, сохранить dirty/untracked код,
runtime и актуальные планы/отчёты, затем остановиться до решения интеграции.
Fast-forward выполнен, 47 локальных файлов сверены побайтно и по правам.
Затем пользователь разрешил промежуточные локальные implementation-коммиты
только своей ветки для сборки координатором в `integration/boilerplate`.
Push, архивирование OpenSpec, reset/clean и работа с чужими ресурсами запрещены.
Backup исходников и пересекающихся planning-файлов хранится вне Git;
private env, vendor и vendor artifact в него не включаются.

OpenSpec: 11/14. Дополнительно закрыты 2.1/2.2/2.3.
2.4: down/up и согласованное восстановление ещё не выполнены.
4.3: общие tooling/workspace команды не проверены.
4.4: product Compose, HTTPS, browser cookie/auth isolation не проверены.

Контрольная persistence fixture остаётся только в собственной тестовой CMS
для будущего down/up/restore; секретный snapshot не публикуется.
Контейнеры `runtime1` и все его тома сохранены. Gate1/gate2 и interruption-проект
остановлены, их тома не удалялись. Общая интеграция не выполнялась.

Implementation checkpoint: `c716fd9` (`feat(cms)`), без push.
Git hook сообщил об отсутствии конфигурации Lefthook; общие hooks/tooling
не считаются пройденными. Целевые PHP-проверки выше выполнены явно.
После отдельного docs/tasks-коммита работа останавливается для сборки
координатором в `integration/boilerplate`, без merge в этой ветке.

## Исправление Native Session Cookie

Дата: 2026-11-17. Независимое review checkpoint `dd2e410` выявило отсутствие
явного `session.cookie_secure=1` у PHP-FPM. Подтверждено свежим запросом
без Cookie к настоящей `/bitrix/admin/`: HTTP 200, нативная session cookie
без Secure, несмотря на Bitrix `cookies.secure` и FastCGI `HTTPS on`.
Предыдущее конфигурационное намерение не доказывало защиту native session.

Исправление ограничено app-local PHP-FPM entrypoint: добавлено
`-d session.cookie_secure=1`. Ядро и Bitrix cookie objects не менялись.
В `tests/Runtime/HttpTest.php` добавлен HTTP regression через настоящий nginx/FPM:
HTTP 200 и login form, ровно один `EVENTHUB_CMS_SID`, Secure, HttpOnly,
SameSite=Lax, path=/, отсутствие Domain. Запрос без Cookie и без перехода
по redirect; session ID исключается до assertions и не попадает в диагностику.

Фактически полученные заголовки, значения session ID удалены:

```http
Set-Cookie: EVENTHUB_CMS_SID=<redacted>; path=/; HttpOnly; SameSite=Lax
Set-Cookie: EVENTHUB_CMS_SID=<redacted>; path=/; secure; HttpOnly; SameSite=Lax
```

Первая строка до исправления, вторая после. Независимый HTTP-запрос с хоста
на `127.0.0.1:18763`, Host `cms.scaffold-bitrix-cms.test`, подтвердил тот же
результат, что regression из контейнера. Cookie objects Bitrix не принимались
за native session cookie.

Свежие проверки:

- RED: точечный новый Pest-тест, exit 1, ожидаемый assertion об отсутствии `secure`.
- GREEN: тот же тест после изменения FPM, exit 0, 1 тест / 8 assertions.
- Полный `bin/cms.sh test`: exit 0, 8 тестов / 61 assertion.
- `bin/cms.sh lint`: PHPStan level 6, no errors, exit 0.
- `bin/cms.sh format:check`: 25 файлов без исправлений, exit 0.
- App-local `compose config --quiet`: exit 0, private env не выводился.
- Persistence probe до и после пересоздания FPM/nginx: exit 0; прежний admin
  password hash, контрольные БД/upload/state, одна регистрация модуля и private
  settings сохранены.

Пересозданы только `cms-php` и `cms-web` проекта
`eventhub-scaffold-bitrix-cms-runtime1` с `--no-deps`, без down/reset/удаления томов.
`cms-db` остался с прежним ID `a29060799571`, все три сервиса работают,
PHP healthy. Соседние Docker-ресурсы и worktree не изменялись.
Root/lock, vendor/core/private env не входят в изменение.

Это проверка emitted headers в app-local runtime, не доказательство product TLS,
браузерного входа или отсутствия EventHub cookie на CMS. Задачи 2.4, 4.3 и 4.4
остаются открытыми, OpenSpec 11/14. После отдельного локального `fix(cms)`-коммита
работа останавливается; merge/push/архивирование и общая интеграция не выполняются.

## Согласованное Down/Up И Cold Restore

Дата: 2026-11-17. Продолжение задачи 2.4 поверх общей базы `e34b4fc`,
только в `feat/scaffold-bitrix-cms`. Четыре сохранённых новых файла после
прерывания терминалов использованы без потери. Дополнительно добавлен
`check-recovery-guards.sh`, обновлены app README и собственные tasks.
Root/lock, соседние worktree и Docker-проекты не изменялись.

### Ошибки И Восстановление После Прерывания

- Попытка A (`cold-backup-20261117a`) завершилась exit 255: read-only snapshot
  DB не мог пройти каталоги под default user PHP image. Оригинал был возвращён,
  persistence сохранился. Исправлен только isolated helper: `--user 0:0`,
  без chmod/chown исходных данных или ослабления private backup permissions.
- Попытка B (`cold-backup-20261117b`) после перезапуска терминалов не имела
  подтверждённого успешного финала. Повторный verifier подтвердил полный backup,
  но это не доказательство restore. При возобновлении активного acceptance
  не обнаружено; recovery B containers/volumes отсутствовали. У оригинала
  DB/PHP работали, web был остановлен. Выполнен только обычный `up` оригинала;
  persistence probe подтвердил прежний пароль и контрольные DB/upload/state.
- При чтении helper найден пропущенный `docker run --interactive` для подачи
  tar в stdin. Добавлен явный флаг; реальная распаковка и сравнение деревьев
  далее прошли в попытках C и D.

Неполный A и полный B не перезаписывались и не удалялись.
Private env не копировался в Git или source backup; его права остались 0600.
Ни один installer/bootstrap/reset в recovery не вызывался, нового согласия
с лицензией и новой установки не было.

### Подтверждённый Результат

Два полных прогона C и D завершились exit 0. D повторён после усиления
EXIT cleanup: при ошибке остановки клона оригинал не запускается рядом с ним.
Финальная команда из корня checkout:

```sh
CMS_ENV_FILE=/tmp/eventhub-scaffold-bitrix-cms-research/runtime.env \
CMS_PROJECT_NAME=eventhub-scaffold-bitrix-cms-runtime1 \
bash apps/cms/tests/Support/check-recovery.sh \
  /tmp/eventhub-cms-cold-backup-20261117d \
  eventhub-scaffold-bitrix-cms-recovery-20261117d
```

Порядок и наблюдения:

1. Ready и persistence до остановки: main 26.150.0, одна регистрация/Loader
   `eventhub.content`, прежний admin password hash, контрольные БД/upload/state,
   private settings 0600 и ожидаемые symlinks.
2. Чистая остановка трёх исходных сервисов: exited 0, без OOM.
   Offline read-only архивы DB/core/upload/state и полные JSON inventory
   получены при отсутствии работающих пользователей этих томов.
3. Полный set из девяти checksum entries проверен до `down` и повторно до
   restore: SHA-256 всех четырёх архивов, inventory, metadata и gzip/tar integrity.
   Каталог 0700, artifacts/SHA256SUMS 0600.
4. Обычный `down` без `--volumes`, затем `up`: все четыре исходных тома на прежних
   mount paths, ready/persistence прошли, пароль/контрольные данные сохранены.
5. Оригинал остановлен. Созданы только четыре отсутствовавших target volume
   собственного recovery namespace. Каждый архив извлечён в пустой том;
   до первого старта БД все деревья совпали по file SHA-256, UID/GID, modes,
   mtimes и symlink targets. DB symlinks запрещены.
6. На восстановленном runtime прошли ready, verify-admin и persistence.
   Реальный nginx/FPM `/bitrix/admin/`: HTTP 200/login form; native session
   Set-Cookie Secure, HttpOnly, SameSite=Lax, path=/, без Domain.
   Pest HTTP: 2 теста / 10 assertions, exit 0, session IDs не выводились.
7. Восстановленный проект остановлен, его тома сохранены. Оригинал возвращён
   и повторно прошёл ready/persistence. Финал host acceptance: exit 0.

Рабочий handoff set:
`/tmp/eventhub-cms-cold-backup-20261117d`.
SHA-256 его `SHA256SUMS`:
`079a5fea4f72db8cfc1a79e22de0a288681672e55cee22063bfcce906584ae7a`.
Приватный acceptance log и inventories остаются рядом, не публикуются.
Set содержит ядро, settings и hashes; это не source artifact для коммита.
Полный путь/порядок и изолированные ресурсы описаны в
[product-handoff.md](product-handoff.md).

Backup physical, для проверенного Percona 8.4.11 image без encryption,
внешних tablespaces/keyring/undo storage. Диагностический anonymous
`/var/log/mysql` не входит в data set. Это не general-purpose backup engine:
смена storage-модели, версии или архитектуры требует отдельной проверки.
SIGKILL и reboot могут обойти EXIT trap; после них обязательна проверка
состояния/locks до повторного запуска. Диск полного заполнения и аварийный отказ
Docker daemon отдельно не инъецировались.
Независимый read-only review не нашёл P1/P2; его замечание к формулировке
HTTP login исправлено: проверяется GET формы и native cookie, не HTTP-вход/выход.
Review не воспроизводил C/D самостоятельно и не читал приватный backup/env.
Остаются неинъецированными partial clone startup, отказ его остановки и TERM
посреди recovery, а также отрицательные сценарии nonempty target, inventory
mismatch, DB symlink и lock contention. Ранний отказ existing target проверен
отдельной host-командой, но не включён в synthetic guard suite.

### Свежие Проверки Checkpoint

- Полный CMS Pest: 8 тестов / 61 assertion, exit 0.
- Standalone Unit wrapper без private env/БД/сети: 1 тест / 4 assertions, exit 0.
- PHPStan level 6: no errors, exit 0.
- CS Fixer check: 26 собственных PHP-файлов, без исправлений, exit 0.
- PHP 8.4 lint `snapshot-volume.php`, shell syntax всех recovery helpers: exit 0.
- `check-recovery-guards.sh`: synthetic complete set принят; missing archive,
  corruption, invalid gzip с новым checksum, лишняя checksum entry, открытые
  права каталога/manifest и чужие namespace/existing backup path отклонены.
  Сначала тест manifest 0644 упал (ошибочное принятие); после явного требования
  0600 прошёл. Менялись только synthetic fixture permissions, не private backup.
- Попытка использовать существующий recovery D target отклонена до остановки
  оригинала: ожидаемый exit 1, `Refusing pre-existing recovery containers`.
- `check-artifacts.sh`: missing/altered artifact отклонены до Docker, exit 0.
- `bun install --frozen-lockfile --ignore-scripts`: exit 0, no changes;
  shared hooks не переустанавливались.
- OpenSpec strict validation: exit 0; apply подтвердил 12/14, задача 2.4 закрыта.
- Oxfmt целевых Markdown и `git diff --check`: exit 0; staged scope проверен,
  private env/core/vendor/artifact отсутствуют. Recovery helpers зафиксированы
  в `464cf36` (`test(cms)`). Hook не содержит PHP/shell-команд для этих расширений;
  PHP/shell проверки выполнены явно выше, commit-msg прошёл без обхода hooks.

Задачи 4.3/4.4 остаются открытыми: общие tooling-команды, настоящий product HTTPS,
browser login/logout и cookie/auth isolation, product down/up/dependency reset
не проверялись в этом checkpoint. Backend full product слои не переносились
и не считались готовыми. Для первого product старта нужен согласованный handoff
с остановкой оригинала владельцем и private передачей совместимых credentials.
Итоговый контроль Git/format и локальные commit SHA сообщаются координатору;
после них работа останавливается, без push/merge/master/archive.

## Подготовка На Общей Базе 18 Ноября 2026

Checkout `feat/scaffold-bitrix-cms` обновлён координатором до
`98f236e87bf23e5b5afd4c6baad475023c598212`. Последний раздел общей
`docs/boilerplate-integration-verification.md` прочитан. Этот этап ограничен
`apps/cms/**`; root/API/Compose/locks и чужие worktree не менялись.

### Backup И Runtime Без Переключения

Private cold set `/tmp/eventhub-cms-cold-backup-20261117d` повторно проверен:
четыре архива, четыре inventory, metadata, точный checksum inventory,
SHA-256 и tar/gzip integrity; каталог 0700, artifacts 0600. Trusted SHA-256
его manifest совпал с опубликованным выше checkpoint. Metadata не исполнялась
как shell, содержимое backup/env/секреты не выводились.

Новый `verify-recovery-provenance.sh` закрепляет именно этот trusted manifest,
требует ancestor `e34b4fc` и неизменный runtime-код local/bootstrap, lock,
app-local Compose/nginx. Проверка на текущем checkout прошла. Это проверка
известного локального set и совместимости, не универсальная цифровая подпись.

У оригинала `eventhub-scaffold-bitrix-cms-runtime1` DB/PHP/web работают,
PHP healthy, `/app` указывает именно на `apps/cms` этого worktree.
Recovery C/D остаются остановленными. Ready и persistence probe после тестов
подтвердили main 26.150.0, одну регистрацию модуля, прежний password hash,
контрольные DB/upload/state, private settings и symlinks. Оригинал не
останавливался; исходный env, volumes и пароль сохранены. Ни восстановленная
CMS, ни installer/bootstrap/configure/reset не запускались.
Set остаётся в `/tmp`: перенос в durable storage не разрешён и не выполнялся.

### Минимальный Product Handoff

Существующий `product-handoff.md` дополнен prerequisites и точным порядком:
новый target namespace, private целевой env с прежними credentials,
согласованное окно, остановка оригинала владельцем, offline restore,
сравнение четырёх деревьев до DB start, product start, настоящий HTTPS
browser login/logout, dependency reset и обычный product down/up, остановка
target перед возвратом оригинала. Не требуется придумывать auth API/CSRF URL
или копировать изменения backend. Лицензионное согласие не расширялось.

`stage-product-restore.sh --check` на настоящем set завершился exit 0:
target `eventhub-scaffold-bitrix-cms-product-acceptance-20261118a` свободен,
pinned helper image доступен. Эта команда только читает, resources не создаёт.
Будущий `--stage` требует точного подтверждения project и нового diagnostics
вне Git/backup, отказывает при существующих target resources, создаёт только
четыре новых тома, использует offline root helper и сверяет inventory.
При ошибке сохраняет partial target/закрытую диагностику, ничего не удаляет.

Новый успешный путь `--stage` в этом этапе **не выполнялся**; его guards и
read-only preflight проверены, но исторический recovery C/D не заменяет
фактический product restore. Нет доказательства product HTTPS, browser
login/logout, cookie isolation или product persistence. Это gate 4.4.

### Общие И Целевые Проверки

CMS vendor уже был готов; API vendor и dev XML cache отсутствовали.
В этом же worktree штатный `apps/api/bin/runtime.sh` с публичным `.env.example`
установил 142 locked packages, затем `cache:warmup --env=dev` создал
игнорируемый cache. Соседние private env/network/runtime не использовались.
Composer locks и tracked API-код не изменились. Frozen Bun install выполнен
с `--ignore-scripts`: exit 0, установлены 6 packages, lock не изменён;
shared hooks не переустанавливались.

Из корня этого worktree, с собственными `CMS_ENV_FILE`/`CMS_PROJECT_NAME`:

- `bun run lint:php`: API PHPStan и CMS PHPStan без ошибок, exit 0.
- `bun run test:php:unit`: API 4 теста / 16 assertions, CMS 1 / 4, exit 0.
- `bun run check:push`: вся штатная цепочка завершилась exit 0. PHP CS Fixer
  API 37 / CMS 26 файлов без исправлений; PHPStan API/CMS; JS format/lint,
  workspace/root/infra typecheck; Redocly 3 API с прежними 17 ignores;
  Kubb freshness 23 файлов; root unit 100/100 в 10 файлах; повторные PHP unit;
  browser/Storybook 23/23 в 7 файлах. Web origins заданы публичными значениями
  из `.env.example`. Сохранилось предупреждение Node DEP0205, не подавлялось.

Из `apps/cms` через собственный runtime:

- Integration Pest: 3 теста / 23 assertions, exit 0, только разрешённая
  собственная `_test` БД; lifecycle модуля восстановил исходное состояние.
- CS Fixer check: 26 файлов, без исправлений, exit 0.
- HTTP regression: 2 теста / 10 assertions, exit 0, настоящий GET login form
  через nginx/FPM и native Secure/HttpOnly/SameSite=Lax/Path=/ без Domain;
  значения session cookies не выводились. Это не HTTPS acceptance.
- Unit и PHPStan также прошли через workspace wrappers в общей цепочке.

Полный CMS Runtime suite сознательно не запускался: `BootstrapTest.php`
вызывает configure/finalize и создаёт install marker. На этом этапе они
запрещены. Запущен только безопасный HTTP-файл из Runtime suite, а не все
исторические 8 тестов / 61 assertion. Полный root `check`, foundation,
product smoke/HTTPS, restore/start/stop/reset не выполнялись.

Fresh recovery guard suite и shell syntax новых/изменённых helpers прошли.
Проверены неизвестный provenance, чужой namespace/action, отсутствие точного
подтверждения и diagnostics внутри source backup; ранние отказы не создали
diagnostics и не изменили backup. Happy path staging, inventory mismatch,
race/lock contention и аварийные отказы Docker здесь не инъецировались.
Устойчивость нового path regression проверена безопасной mutation только на
synthetic set: замена `&&` на `||` в запрете вложенного diagnostics дала
ожидаемый exit 1 (`wrong refusal`); после возврата guard suite снова exit 0.
Private set/Docker в mutation не использовались.

OpenSpec strict validation, targeted Markdown format и `git diff --check`
прошли. Review нового helper проверило namespace, отсутствие существующих
target volumes, pinned provenance, отсутствие lifecycle-команд, private
diagnostics и сохранение partial target при ошибке. Это собственная проверка,
не независимое review и не успешный запуск `--stage`.
Helpers зафиксированы в `0f6289d` с hooks on; commit-msg прошёл.
Pre-commit не запускает shell suites для `.sh`, поэтому они выполнены явно выше.
В staged diff только три собственных helper/test файла, без private env,
backup/artifact, vendor или ядра. Финальный `check:push` повторно прошёл exit 0.

Эти результаты дают координатору свежее доказательство для CMS 4.3 и общей
tooling 3.1 на общей Git-базе **в этом cwd**, не готовность integration cwd.
Checkboxes вне разрешённого `apps/cms/**` не редактировались: OpenSpec по-прежнему
показывает 12/14. CMS 4.4 остаётся открытой до согласованного общего прогона.

## Исправление Review Faraday 18 Ноября 2026

P2 подтверждён: guard diagnostics исключал только текущий checkout, поэтому
новый путь внутри соседнего Git worktree проходил эту проверку.
Теперь после canonicalization проверяется ближайший существующий ancestor:
если Git обнаруживает там repository, путь отклоняется до provenance,
создания diagnostics, любых Docker-команд и распаковки. Это также исключает
repository metadata. Прежние запреты текущего checkout и source backup сохранены.

Red-green выполнен только на synthetic fixture в `/tmp`:

- Добавлен отдельный Git repo с empty commit и связанный detached worktree
  с `.git`-файлом. Проверяются новые вложенные diagnostics в обоих checkout,
  отсутствие созданных каталогов и сохранение запрета текущего checkout.
- До исправления suite завершился exit 1:
  `FAIL: wrong refusal for diagnostics inside a Git worktree`.
- После исправления полный `check-recovery-guards.sh` прошёл, exit 0.
  Внешний путь вне Git дошёл до ожидаемого synthetic provenance refusal;
  прежний тест diagnostics внутри source backup также прошёл.
- `bash -n` обоих изменённых shell-файлов и `git diff --check`: exit 0.

Реальные private backup/env не читались, Docker не вызывался, стадия
распаковки не выполнялась. Исходный runtime не останавливался; restore,
bootstrap/configure и product acceptance не запускались. Общий `check:push`
в этом узком исправлении не повторялся: финальный прогон отложен до
координаторского FF на общую базу и отдельного запроса.
