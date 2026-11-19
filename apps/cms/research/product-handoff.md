# Подключение CMS К Product

Владелец product Compose/HTTPS — backend. Этот документ задаёт требования
со стороны CMS и сохраняет историю handoff; актуальный результат приёмки находится
в последнем разделе. После перезагрузки 18 ноября прежний backup
`/tmp/eventhub-cms-cold-backup-20261117d` отсутствует. Команды с этим путём ниже
исторические: до нового restore требуется новый проверенный recovery set,
а не обход provenance/inventory guards.
Проверенная общая база: `e34b4fc`, main 26.150.0. Домены интегратора:
`cms.example.test`, `eventhub.example.test`, `api.eventhub.example.test`.

По сообщению backend, его чистый checkpoint:
`692bc20fb5f73f4e4f8eaea86db33f98ee55efcb` (после `45b9739`).
Он подготовил full product через extends, закрытую CMS network, четыре тома
и fail-closed запуск без bootstrap/configure. Эти изменения здесь не копировались,
не сливались и не проверялись как product runtime. После Git-интеграции
координатором нужен согласованный restore/HTTPS/persistence acceptance;
backend 5.1/5.4 и CMS 4.4 этим сообщением не закрываются.

## Сервисы И Изоляция

| Сервис    | Внутренний адрес | Доступ                          |
| --------- | ---------------- | ------------------------------- |
| `cms-db`  | `cms-db:3306`    | Только CMS PHP, без host port   |
| `cms-php` | `cms-php:9000`   | Только CMS nginx, без host port |
| `cms-web` | `cms-web:8080`   | Только доверенный HTTPS proxy   |

При `extends` сохранить закреплённые PHP/Percona/nginx digests, все PHP-FPM
`-d` параметры, healthcheck и nginx deny rules. Отдельная CMS network не должна
давать API/dependency-сервисам доступ к CMS DB/FPM. Только `cms-web` может
дополнительно входить в proxy network. Не наследовать наружный app-local port
`127.0.0.1:CMS_HTTP_PORT:8080`: product принимает трафик через TLS proxy.

Проверить итоговую resolved Compose-модель: относительные bind paths должны
указывать на `apps/cms`, а не на каталог product Compose. Не публиковать expanded
config/inspect/env: в них есть credentials. Config validation не является
разрешением запуска installer или принятием лицензии.

## Данные И Собственный Код

Обязателен единый recovery set из четырёх project-scoped persistent volumes:

| Том            | Путь в PHP              | Путь в nginx           |
| -------------- | ----------------------- | ---------------------- |
| `cms-database` | `/var/lib/mysql` в DB   | Не подключать          |
| `cms-core`     | `/var/www/html`         | Тот же путь, read-only |
| `cms-upload`   | `/var/www/html/upload`  | Тот же путь, read-only |
| `cms-state`    | `/var/lib/eventhub-cms` | Тот же путь, read-only |

`local` монтируется read-only в `/var/www/html/local`. Собственный код должен
быть доступен в `/app`: `.settings_extra.php` ссылается на
`/app/bootstrap/settings-extra.php`. Не менять эти пути без отдельного
согласованного преобразования backup. PHP и nginx используют одинаковый
UID/GID; сохранить владельцев, права 0700/0600 и symlinks, не применять chmod 777.

Тома CMS не входят в dependency reset API/PostgreSQL/RabbitMQ. Общий `down -v`
продуктового проекта недопустим как dependency reset, если он удаляет CMS.
Не переиспользовать тома работающего app-local runtime как external volumes
и не подключать один DB volume к двум mysqld.

## Получение Restore Set

CMS acceptance `tests/Support/check-recovery.sh` создаёт приватный offline set:
`cms-{database,core,upload,state}.tar.gz`, четыре JSON inventory, `runtime.txt`
и `SHA256SUMS`. Лог и последующие restored inventory не являются частью исходного
set. Каталог имеет права 0700, файлы 0600. Set содержит проприетарное ядро,
generated credentials, administrator hashes и может содержать исходный artifact:
он не предназначен для Git, публичного отчёта или source artifact.

Перед получением set согласовать с координатором окно и допустимый экземпляр.
Restore не означает принятие дополнительных лицензий и не разрешает
одновременно обслуживать исходный и дополнительный экземпляр CMS.
Тест CMS останавливает исходный runtime, пока проверяет восстановленный.
Backend не должен останавливать CMS runtime или читать/менять его private env
самостоятельно. Передача совместимых секретов — отдельная приватная операция
владельца/пользователя, а не копирование env в чужой worktree.

Безопасный порядок:

1. Проверить целостность set локально:
   `bash apps/cms/tests/Support/verify-recovery.sh /absolute/private/backup`.
   Сверить trusted provenance и `runtime.txt` с согласованным checkpoint.
   SHA-256 обнаруживает повреждение, но не удостоверяет автора backup.
2. Сохранить точные DB/PHP images из metadata. Это cold physical Percona backup,
   не SQL dump и не перенос между версиями/архитектурами/СУБД.
   Первая проверка не должна одновременно обновлять ядро, DB или собственный код.
3. Создать новый backend-owned project и четыре заведомо отсутствующих ранее
   тома. Отказать, если любой target volume/container уже существует.
   Не очищать, не перезаписывать и не удалять никакие существующие тома.
4. До запуска DB/FPM/web извлечь каждый архив только в соответствующий пустой
   target volume, без сети, с сохранением numeric UID/GID, modes, mtimes и links.
   Восстанавливать полный set, а не смешивать DB и settings разных snapshots.
5. До запуска сравнить каждый target с соответствующим JSON inventory через
   read-only `snapshot-volume.php`: содержимое файлов, UID/GID, modes, mtimes,
   symlink targets должны совпасть. Не запускать DB при любом несовпадении.
6. Первая DB-конфигурация сохраняет исходные DB name/user/password и hostname
   `cms-db`, записанные в generated settings. `CMS_DB_*` env должны им
   соответствовать. Передать прежние admin credentials для `verify-admin`;
   не менять пароль ради acceptance. Значений секретов в этом документе нет.
7. Установить в своём private env `CMS_HOST=cms.example.test`. Запустить только
   восстановленный набор сервисов, дождаться настоящего readiness, проверить
   `verify-admin`, один `eventhub.content`, control data и symlinks/settings.
   Не вызывать bootstrap/install/reset как способ починить несовпадение.

App-local acceptance рассчитан только на собственный namespace и `_test` БД.
Не направлять `check-recovery.sh` на продукт: backend воспроизводит порядок
в своём Compose и проверяет собственные target mounts. При неудаче остановить
target и сохранить исходный backup/volumes/логи; не выполнять автоматический reset.

Проверенная storage-модель DB: datadir `/var/lib/mysql/`, default encryption OFF,
стандартные data/undo paths, relay log внутри datadir. Анонимный `/var/log/mysql`
содержит диагностические логи, не входит в recovery set. При внешних tablespaces,
keyring/encryption или других storage overrides эта процедура требует нового
анализа; DB symlinks в CMS acceptance отклоняются.

## Согласованный Checkpoint Восстановления

2026-11-17: acceptance прошёл на новом наборе
`/tmp/eventhub-cms-cold-backup-20261117d`. Это локальный приватный путь на этой
машине, не переносимый source artifact. Перед использованием повторить verifier.
`/tmp` не является долговременным хранилищем: до перезагрузки владелец должен
согласовать приватное durable хранение, если set нужен дольше текущей проверки.
Автоматического переноса или публикации этого набора нет.
SHA-256 самого `SHA256SUMS` для сверки provenance с этим отчётом:

```text
079a5fea4f72db8cfc1a79e22de0a288681672e55cee22063bfcce906584ae7a
```

Metadata ссылается на базу `e34b4fc` и деревья собственного local/bootstrap;
этот checkpoint добавляет только acceptance/документацию, без изменения этих
деревьев, Composer lock, образов или generated settings.
До старта все четыре восстановленных дерева точно совпали с inventory.
Затем прошли ready, verify-admin, persistence probe и HTTP form/cookie tests.
Это GET формы входа и заголовки, не HTTP authenticated session/logout.

Сохранённый CMS-owned проект:
`eventhub-scaffold-bitrix-cms-recovery-20261117d`.
Его сервисы `cms-db`, `cms-php`, `cms-web` остановлены; четыре тома сохранены:

```text
eventhub-scaffold-bitrix-cms-recovery-20261117d_cms-database
eventhub-scaffold-bitrix-cms-recovery-20261117d_cms-core
eventhub-scaffold-bitrix-cms-recovery-20261117d_cms-upload
eventhub-scaffold-bitrix-cms-recovery-20261117d_cms-state
```

После acceptance эти тома уже содержат runtime-записи (в том числе новые сессии).
Исходные архивы и inventory неизменны; не ожидать побайтного совпадения
работавшей БД с cold inventory. Для независимого backend restore использовать
архивы и новые backend-owned пустые тома по порядку выше, не перезаписывать эти.
Также оставлен остановленный успешный проект `recovery-20261117c`; он не нужен
для первого product acceptance. Не удалять ни один набор без решения владельца.

Оригинал `eventhub-scaffold-bitrix-cms-runtime1` снова работает на своих прежних
томах с прежним паролем и контрольными данными. Backend может подготовить offline
target из set, но первый запуск восстановленной CMS требует согласовать окно:
владелец CMS останавливает оригинал, подтверждает отсутствие работающего клона
и privately передаёт совместимые credentials. Только после этого backend
поднимает свой target с `CMS_HOST=cms.example.test` и HTTPS proxy.
После проверки backend останавливает target и подтверждает остановку, затем
владелец CMS возвращает оригинал и проверяет persistence. При передаче ownership
для постоянной работы оригинал не запускать параллельно без отдельного решения.
Новые лицензии или разрешение на одновременные экземпляры здесь не принимаются.

## HTTPS И Проверки Приёмки

Proxy должен сохранить Host `cms.example.test`, терминировать TLS и передавать
трафик в закрытый nginx CMS. Его FastCGI `HTTPS on` предполагает доверенный TLS
вход, а не произвольный публичный plain HTTP или клиентские forwarded headers.
Сохранить native `EVENTHUB_CMS_SID`, `session.cookie_secure=1`,
`session.cookie_httponly=1`, `session.cookie_samesite=Lax` и Bitrix cookie prefix
`EVENTHUB_CMS` без Domain. Не ослаблять Secure ради тестового HTTP.

Backend совместно с CMS должен подтвердить:

- Реальный HTTPS CMS host, доверенный сертификат и загрузку login form.
- Фактический native session `Set-Cookie`: Secure, HttpOnly, SameSite=Lax,
  path=/, без Domain. Не публиковать session IDs.
- Вход/выход отдельного CMS account; EventHub session не авторизует CMS.
- Отсутствие EventHub cookie на CMS в браузере; домены указаны выше.
- Сохранность CMS DB/core/upload/state и пароля после обычного product down/up
  и отдельно после dependency reset; отсутствие двойного подключения DB volume.

Эти product-пункты остаются задачей 4.4. App-local cold restore и HTTP headers
не являются их заменой. Root hooks/workspace scripts принадлежат tooling.

## Готовность После Интеграции 18 Ноября

Актуальная база этого этапа — `98f236e`. Backend checkpoint уже включён
координатором; историческое сообщение выше не описывает текущее состояние Git.
Прочитан последний раздел `docs/boilerplate-integration-verification.md`.
CMS runtime-код, local/bootstrap, Composer lock, app-local Compose и nginx
не отличаются от backup baseline `e34b4fc`. Изменились общая обвязка и тесты,
а не контракт данных CMS. Provenance проверяется без чтения env:

```sh
bash apps/cms/tests/Support/verify-recovery-provenance.sh \
  /tmp/eventhub-cms-cold-backup-20261117d
```

Этот helper фиксирует trusted SHA-256 manifest из checkpoint выше, проверяет
полный set и отказывает при изменении runtime-кода/образов/settings contract.
Metadata не исполняется как shell. Произвольный новый set не принимается
передачей нового checksum из самого set: нужна отдельная проверка владельца.

### Prerequisites До Окна

- Пользователь согласовал окно, единственный работающий экземпляр и rollback.
  Оригинал и C/D пока не переключать. `/tmp` не переносить без его решения.
- Координатор выбрал чистый integration checkout и новый project
  `eventhub-scaffold-bitrix-cms-product-acceptance-SUFFIX`, suffix — `[a-z0-9]+`.
  До staging у него нет containers/volumes. Не использовать общий default project.
- Владелец приватно подготовил **целевой**, а не скопированный исходный env:
  прежние `CMS_DB_NAME`, `CMS_DB_USER`, `CMS_DB_PASSWORD`, `CMS_DB_ROOT_PASSWORD`,
  `CMS_ADMIN_LOGIN`, `CMS_ADMIN_PASSWORD`; `CMS_DB_HOST=cms-db`,
  `CMS_HOST=cms.example.test`, UID/GID 1000:1000. Значения здесь не приводятся.
  `CMS_ACCEPT_LICENSE` сохраняет только ранее согласованное разрешение:
  не подставлять новое `yes` ради прохождения Compose.
  Также заданы `CMS_ADMIN_EMAIL` и свободный `CMS_HTTP_PORT`: последний нужен
  для interpolation app-local extends, но product не публикует этот HTTP port.
- `CMS_DB_NAME` сохраняется из set и оканчивается на `_test`; иначе lifecycle
  suite запрещён. Source backup не преобразовывать ради тестов.
- `PRODUCT_ENV_FILE`, `CMS_ENV_FILE`, `DEPENDENCY_ENV_FILE` существуют вне Git,
  закрыты 0600 и передаются владельцами. Distinct dependency project принадлежит
  только этому acceptance; его reset не затрагивает соседей.
- Backend подготовил API/Web images, API prerequisites, свободный HTTPS port,
  три домена, публичный CA/certificate с подходящими SAN и приватный TLS key.
  Для браузера нужен отдельный профиль с доверенным CA, без bypass TLS errors.
  Системное trust store в рамках CMS подготовки не изменяется.
- В `apps/cms/vendor` стоят зависимости из текущего lock. Shared Bun install
  только `--frozen-lockfile --ignore-scripts`, hooks не переустанавливать.
- Есть место под четыре новых тома и private diagnostics. Никакой автоматической
  очистки частично восстановленного набора нет.

### Команды После Согласования

Из выбранного integration checkout, без `set -x`. Имена private env/TLS файлов
вводятся владельцами; не выводить env или expanded Compose config.

```sh
export MODE=prod PRODUCT_STACK=full
export PRODUCT_PROJECT=eventhub-scaffold-bitrix-cms-product-acceptance-SUFFIX
export CMS_PROJECT_NAME="$PRODUCT_PROJECT"
export DEPENDENCY_PROJECT="${PRODUCT_PROJECT}-deps"
export DEPENDENCY_NETWORK="${DEPENDENCY_PROJECT}_default"
support=apps/cms/tests/Support
backup=/tmp/eventhub-cms-cold-backup-20261117d
diagnostics=/absolute/private/NEW_STAGING_DIAGNOSTICS
bash "$support/stage-product-restore.sh" --check "$backup" "$PRODUCT_PROJECT"
bash scripts/product.sh config
```

`--check` только читает backup/Git, target inventory и наличие helper image.
Ничего не создаёт, не читает private env и не запускает CMS.
Далее владелец останавливает оригинал **только в согласованное окно** и подтверждает,
что `runtime1`, recovery C/D и иные согласованные копии не обслуживаются.
После этого:

```sh
CMS_STAGE_RESTORE_CONFIRM="$PRODUCT_PROJECT" \
  bash "$support/stage-product-restore.sh" --stage \
  "$backup" "$PRODUCT_PROJECT" "$diagnostics"
dc=(docker compose --env-file "$PRODUCT_ENV_FILE" --env-file "$CMS_ENV_FILE"
  -p "$PRODUCT_PROJECT" -f compose.product.yaml -f compose.product.prod.yaml
  -f compose.product.full.yaml -f compose.product.full.prod.yaml)
umask 077
bash scripts/product.sh up >/dev/null 2>&1 || {
  printf 'Product start failed; preserve target, do not reset or publish raw diagnostics.\n'
  exit 1
}
"${dc[@]}" exec -T cms-php php -d short_open_tag=1 /app/bootstrap/cms.php ready
"${dc[@]}" exec -T cms-php php -d short_open_tag=1 /app/bootstrap/cms.php verify-admin
"${dc[@]}" exec -T cms-php php -d short_open_tag=1 \
  /app/tests/Support/probe-persistence.php verify
```

`--stage` требует точного подтверждения project, создаёт только новые тома,
распаковывает без сети и сравнивает четыре дерева до первого DB start.
Ни `--stage`, ни `--check` не вызывают Compose/bootstrap/install или lifecycle
исходной CMS. Диагностика создаётся 0700/0600 вне Git и вне source backup.
При ошибке сохраняются partial target и лог; не запускать CMS, не повторять
staging поверх существующих томов и не делать reset. Проверка raw inventory
после работы БД не заменяет сравнение **до** её запуска.

Для product lifecycle использовать только `scripts/product.sh` / массив `dc`.
App-local `cms.sh up/down/reset` для этого project не использовать.
Его `compose ps/exec`, вызываемые root PHP runner, допустимы только после проверки,
что `/app` target указывает именно на `apps/cms` выбранного checkout.
После подготовки API prerequisites координатор выполняет root PHP lint/tests;
не подменяет target runtime соседним worktree. На общей базе `98f236e` эти команды
и полный `check:push` уже прошли в CMS worktree с его собственным `/app`.
Это доказательство для 4.3, не готовность runtime в integration cwd:
там guard должен заново подтвердить соответствие mounts выбранному checkout.

### HTTPS Login/Logout И Persistence

1. Проверить TLS с предоставленным CA через `curl --cacert "$TLS_CERT_FILE"`
   и `--resolve` для каждого согласованного host/port. Только status/readiness,
   body/headers не сохранять и не печатать; `-k` и TLS bypass запрещены.
2. В отдельном браузерном профиле открыть Web, создать настоящую EventHub session
   через существующий CSRF flow. При открытии `/bitrix/admin/` CMS остаётся
   неавторизованной: видны `USER_LOGIN` / `USER_PASSWORD`, EventHub cookie
   не отправляется на CMS. Это session boundary, не доказательство identity API.
3. Сверить реальный native `EVENTHUB_CMS_SID`: Secure, HttpOnly, SameSite=Lax,
   Path=/, host-only. Не копировать значения, HAR, traces, storage state,
   заполненные формы или raw Set-Cookie в лог/скриншоты/отчёт.
4. Ввести прежние CMS credentials через настоящую форму один раз, без remember-me.
   После submit/reload форма отсутствует, доступен административный интерфейс.
   Никакого CLI login, ручного добавления CMS cookie или изменения пароля вместо
   этой проверки. CAPTCHA/MFA/ошибка — явный blocker, без автоматических повторов.
5. Нажать штатный «Выход»/Logout в CMS UI; повторное открытие admin снова требует
   входа. Использовать существующий UI с его CSRF, не придумывать logout URL.
   Повторить вход прежним паролем после lifecycle-проверок и завершить logout.
6. Выполнить только для выделенного dependency project:
   `PROJECT="$DEPENDENCY_PROJECT" ENV_FILE="$DEPENDENCY_ENV_FILE" MODE=prod bash scripts/dependencies.sh reset`,
   затем `bash scripts/product.sh up` без вывода raw diagnostics. Повторить ready,
   verify-admin и persistence probe. Тома CMS и контрольные данные сохранились.
7. Выполнить обычный `bash scripts/product.sh down`, затем `up` без raw diagnostics;
   повторить три проверки и HTTPS browser login/logout. Никакого product reset,
   `down -v`, удаления томов или повторной установки.
8. Backend останавливает CMS target и подтверждает остановку всех его CMS
   containers. Только затем владелец возвращает оригинал и проверяет persistence.
   При непонятной остановке target оригинал параллельно не запускать.

Это операторный browser checklist на существующих формах, не новая auth API
и не непроверенная автоматизация по выдуманным селекторам. Новая разработка
для перечисленных действий не требуется. Согласование окна, private env/TLS
и фактический общий результат остаются обязательными внешними gates.
На этапе подготовки ни staging, ни остановка оригинала, ни product CMS start,
ни HTTPS authenticated session/logout не выполнялись. Свежие общие проверки
для 4.3 описаны в `verification.md`; 4.4 остаётся открытой.

## Результат Согласованного Окна 18 Ноября

После явного разрешения пользователя выполнена операторная приёмка на общей
базе `3ee4d6e` из integration checkout. Владелец остановил `runtime1` до запуска
target; recovery C/D оставались остановленными. Новая область:
`eventhub-scaffold-bitrix-cms-product-acceptance-20261118a`.
Настоящий `--stage` прошёл: все четыре offline inventory совпали до первого
запуска DB. Backup и исходные тома не изменялись процедурой восстановления.

Full production product запущен с настоящими Web/API2/CMS и отдельным dependency
project. Все три HTTPS host проверены с предоставленным сертификатом.
Изолированный Chromium использовал собственные HOME/NSS/profile с доверенным
сертификатом и `ignoreHTTPSErrors: false`; системное хранилище не менялось.
Настоящая EventHub session создавалась через `/api/csrf`, но не авторизовала CMS
и не отправлялась её host. Native CMS cookie: Secure, HttpOnly, SameSite=Lax,
Path=/, host-only.

После dependency reset и отдельно после обычного product down/up прошли ready,
verify-admin, persistence probe и реальные form login/authenticated reload/
штатный UI logout с повторным требованием входа. Контрольные DB/upload/state,
прежний пароль, приватные settings/symlinks и один `eventhub.content` сохранились.
Первый browser login был успешен, но logout selector по тексту «Выход» не нашёл
реальное «Выйти»: этот прогон не считается успешным logout. Два последующих
полных сценария использовали штатный `#bx-panel-logout` и прошли; auth errors,
CAPTCHA/MFA и перебора паролей не было.

Root check:push из integration cwd с собственным target `/app` прошёл: unit 110,
browser/Storybook 23, PHP unit API 4/16 и CMS 1/4, PHPStan/CS Fixer и остальные
stages. Первый запуск остановился на отсутствующем `API_INTERNAL_URL`; повтор
получил обязательный Web env и завершился exit 0. Полный Runtime suite с
configure/finalize не запускался, это не полный root check.

Target product и его dependencies остановлены обычным down с сохранением томов.
После независимой проверки отсутствия target владелец вернул исходный runtime1:
DB/PHP/web работают, PHP healthy; ready, verify-admin и persistence прошли exit 0.
Все четыре исходных тома и прежний env сохранены; recovery C/D остановлены.
Private env/TLS, операторные TypeScript scripts и логи находятся вне Git в `/tmp`;
это не долговременное хранилище. Backend 5.4 закрывается, CMS 4.4 остаётся
открытой только для буквального post-integration fresh install: исторические
чистые установки и новый restore не объединяются в неподтверждённый сценарий.
Повторный installer/configure и новая лицензия в рамках окна не разрешались.

## Чистая Установка После Интеграции

Позднее 18 ноября пользователь отдельно разрешил fresh-install acceptance
и временную остановку проекта `eventhub` из `/home/user/Work/eventhub`.
Проверенный integration revision: `fe33c27`. Оригинальный тестовый `runtime1`
после перезагрузки уже был остановлен; он и recovery C/D не запускались.

Target `eventhub-scaffold-bitrix-cms-fresh-20261118b-3b0141` получил четыре
заведомо отсутствовавших CMS volumes, настоящий installer pinned Start artifact
с SHA-256 `ac3e80ba2f02d00b9a14a5f74423832154f5517f9e72cca4818529fba1ad2f01`
и повторный bootstrap с проверкой прежнего пароля/контрольных данных. Затем
проверен full-production Web/API2/CMS, HTTPS трёх hosts, native cookie и отдельный
form login/authenticated reload/UI logout без EventHub cookie на CMS.

После операторных ошибок browser assertions и отсутствующего Web env приёмка
продолжена на том же target без повторной установки. Root check:push прошёл,
обычный product down/up сохранил все шесть product volumes, данные/settings/пароль
и один `eventhub.content`; повторные HTTPS/browser и полный Runtime 4/34 прошли.
CMS Unit 1/4, Integration 3/23, Runtime 4/34, PHPStan и CS Fixer прошли.
Dependency reset подтверждён предыдущей restore-приёмкой, здесь не повторялся.

Автоматический rollback остановил target/dependencies без удаления томов,
вернул четыре исходных контейнера `eventhub` с прежними IDs/images/mounts,
подтвердил health и HTTP readiness. Runtime1 остался остановленным; четыре его
read-only inventory совпали с baseline. Это неизменность файлов/метаданных,
не доказательство восстановимости БД и не новый backup. Старый `/tmp` recovery set
утрачен; новый recovery-grade set не создавался. Существующие guards не ослаблялись.

Приватные operator/env/TLS/browser/логи сохранены вне Git в
`/home/user/.local/state/eventhub-cms-fresh-20261118c` (каталог 0700,
env/логи 0600). Системное trust store и firewall не менялись.
CMS 4.4 закрыта: 14/14. Tooling 11/13 и foundation 27/29 остаются открытыми;
полный root check, merge в master, push и OpenSpec archive не выполнялись.

## Постоянное Хранение Offline-Снимков

18 ноября создан приватный каталог
`/home/user/.local/state/eventhub-cms-snapshots/20261118-offline-8Jy33m`
с двумя отдельными наборами четырёх CMS volumes. `runtime1-post-crash` — только
post-crash salvage с неизвестной source revision; `accepted-fresh-offline` —
offline archive установленного target из acceptance evidence `fe33c27`.
Текущий checkout capture `7163635` не приписывается исходным данным.

Read-only before/after fingerprints всех восьми томов совпали. Проверены
tar listing, checksums, строгие inventories fresh-набора и штатный verifier;
дополнительный внешний SHA-256 manifest покрывает все 70 artifacts, включая
private env и metadata. Каталоги 0700, файлы/манифест 0600, секреты вне Git.
DB/PHP-FPM/web не запускались, исходный работающий `eventhub` не останавливался;
runtime1 и recovery C/D остались остановленными.

Это не recovery-grade certification: извлечение и runtime restore не проверены,
консистентность БД не подтверждена. Старый `/tmp` set остаётся утраченным;
snapshot-helper и socket/provenance guards не ослаблялись. Хранение переживает
перезагрузку, но копия на том же диске не защищает от потери самого диска.
Следующий recovery probe допустим только на новых clone volumes, не на исходных.
