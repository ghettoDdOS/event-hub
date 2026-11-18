# EventHub CMS

Собственный модуль classic CMS, отдельная БД MySQL и app-local runtime.
Входной исследовательский gate прошёл два чистых CLI install; подробности,
checksum и результаты продолжения: [installation-gate.md](research/installation-gate.md).

**App-local runtime и общая product-интеграция проверены на тестовых CMS.**
Чистая установка, повторный bootstrap и HTTP/FPM первоначально прошли на `runtime1`.
Отдельный integration acceptance подтвердил безопасный отказ после реального
SIGTERM между этапами установки без сброса БД и изменения installer state.
Обычный down/up и согласованное cold restore четырёх томов проверены отдельно,
с прежним паролем и контрольными данными. 18 ноября из integration checkout
подтверждены fresh install на новых томах, full-production Web/API2/CMS,
доверенный HTTPS, отдельный browser login/logout и сохранность после product down/up.
CMS change: 14/14; это не полный root check и не production deployment.
Актуальные результаты и состояние исходных окружений:
[product-handoff.md](research/product-handoff.md); app-local история:
[verification.md](research/verification.md).

## Поставка

В Git входят `local/modules/eventhub.content`, bootstrap, тесты, конфиги и lock.
В Git не входят ядро, дистрибутив, uploads, generated settings и пароли.
Модуль не содержит бизнес-контента, API, инфоблоков или собственного migration engine.

| Том            | Содержимое                                                       |
| -------------- | ---------------------------------------------------------------- |
| `cms-core`     | Проприетарное ядро и generated root entrypoint                   |
| `cms-upload`   | Загруженные файлы                                                |
| `cms-state`    | Приватные settings/dbconn, защищённая диагностика, Composer PHAR |
| `cms-database` | Собственная Percona/MySQL БД                                     |

Собственный `local` подключён read-only. Bootstrap переносит сгенерированные
settings/dbconn в `cms-state`, оставляя ссылки в ожидаемых ядром путях.
Во время незавершённой установки settings ещё могут находиться в `cms-core`.
Эти тома вместе с БД составляют единый набор восстановления.

## Подготовка И Запуск

Нужны Bash, flock, Docker/Compose, sha256sum и правомерно полученный artifact.
Параметры из `.env.example` заполнить в приватном файле вне checkout.
Для нового окружения нужны уникальные пароли, валидный admin email и
`CMS_ACCEPT_LICENSE=yes` только после принятия применимых условий.
Никакие регистрационные персональные данные не отправляются автоматически.

Из `apps/cms`:

```sh
export CMS_ENV_FILE=/absolute/private/cms.env
# Необязательно: по умолчанию project name содержит хеш абсолютного пути worktree.
export CMS_PROJECT_NAME=eventhub-scaffold-bitrix-cms-runtime-test
bash bin/cms.sh bootstrap /absolute/private/start_encode.tar.gz
bash bin/cms.sh ready
bash bin/cms.sh verify-admin
bash bin/cms.sh up
bash bin/cms.sh stop
bash bin/cms.sh down
```

Artifact должен соответствовать SHA-256 из отчёта. Отсутствующий/неверный архив
отклоняется до запуска контейнеров. Bootstrap проверяет реальное состояние БД,
готовность main, активного администратора и Loader своего модуля.
Повторный запуск не меняет пароль существующего администратора. Несоответствие
переданного пароля означает ошибку проверки, а не его перезапись.

`install-started` используется только для безопасной диагностики прерванного
installer: частичная установка останавливается без удаления данных.
Readiness не доверяет одному marker-файлу: CLI healthcheck загружает main,
проверяет БД, администратора и регистрацию/D7-загрузку модуля.
Никакие сбросы БД автоматически не выполняются.

`CMS_HTTP_PORT` должен быть свободен и уникален для worktree.
HTTP listener привязан только к 127.0.0.1 и предназначен для product TLS proxy.
Для нативной PHP session cookie `EVENTHUB_CMS_SID` PHP-FPM явно получает
`session.cookie_secure=1`, `session.cookie_httponly=1`, `session.cookie_samesite=Lax`.
Настройки Bitrix cookie objects в `settings-extra.php` не заменяют эти параметры.
HTTP regression проверяет реальный `Set-Cookie`: Secure, HttpOnly, SameSite=Lax,
path=/ и отсутствие Domain (host-only), не публикуя session ID.
Secure не ослабляется ради plain HTTP; полноценная работа admin UI требует
HTTPS через интеграторский proxy. Локальная форма входа проверена через
`http://127.0.0.1:18763/bitrix/admin/` с Host `cms.scaffold-bitrix-cms.test`;
это не публичный HTTPS URL и не доказательство полноценной browser-auth.

## Данные И Восстановление

Обычный `down` не содержит `--volumes`. На собственном `runtime1` подтверждены
down/up с сохранением всех четырёх томов, прежнего admin password hash,
контрольной записи БД, upload/state и одной регистрации `eventhub.content`.

Явный destructive reset только disposable окружения требует точного project name:

```sh
bash bin/cms.sh reset eventhub-scaffold-bitrix-cms-runtime-test
```

Reset удаляет все четыре тома выбранного CMS project. Не применять к чужому
окружению или данным, которые необходимо сохранить.

При partial install сохранить тома и приватные `install-state.json` /
`install-last.html`, не публикуя их: там могут быть пароли. Не совмещать старую БД
с settings другого snapshot и не вызывать bootstrap/reset ради восстановления.

Проверенный host-side acceptance для уже установленного собственного test runtime:

```sh
export CMS_PROJECT_NAME=eventhub-scaffold-bitrix-cms-runtime1
bash tests/Support/check-recovery.sh \
  /absolute/private/NEW_BACKUP_DIRECTORY \
  eventhub-scaffold-bitrix-cms-recovery-UNIQUE_SUFFIX
bash tests/Support/verify-recovery.sh /absolute/private/NEW_BACKUP_DIRECTORY
```

Заменить `UNIQUE_SUFFIX` строчными латинскими буквами/цифрами. Нужны существующие
private env, persistence fixture (`probe-persistence.php`) и согласованное окно
остановки. При отсутствии fixture тест отказывает до остановки; не перезаписывать
её поверх имеющихся контрольных данных. Эти команды не предназначены для продукта.

Acceptance чисто останавливает DB/PHP/web, создаёт offline архивы всех четырёх томов,
инвентаризацию и checksums вне Git (каталог 0700, файлы 0600), проверяет полный set
до down/restore. Затем проверяет обычный down/up и восстанавливает только новые
пустые project-scoped тома. До первого запуска восстановленной БД сравниваются
хеши содержимого, UID/GID, modes, mtimes и symlinks всех четырёх деревьев.
После запуска проверяются readiness, прежний admin password/control data и
HTTP-форма входа и Secure/HttpOnly/Lax/host-only заголовки native cookie.

Во время проверки клона оригинал остановлен. На выходе клон останавливается,
его тома остаются, исходный runtime запускается и повторно проверяется.
Если остановка клона не удалась, оригинал автоматически не запускается рядом
с ним: требуется проверить только эти два собственных проекта и protected log.
SIGKILL/перезагрузка не гарантируют выполнение EXIT trap; после прерывания сначала
проверить состояние проектов и locks, не запускать второй acceptance вслепую.
Исходные тома никогда не очищаются и не перезаписываются.

Это physical backup конкретного Percona image, не SQL dump и не upgrade.
Snapshot DB с symlinks отклоняется; внешние tablespaces/encryption/keyring требуют
отдельного анализа. SHA-256 проверяет целостность, но не автора set.
Для product использовать согласованный порядок и ограничения из
[product-handoff.md](research/product-handoff.md), а не тестовый wrapper.

## Качество

Composer project зафиксирован под PHP 8.4, независимо от PHP API.
`test:unit` через wrapper не требует БД, env или установленного ядра, но требует
уже установленный `vendor`. Integration запускается только на отдельной `_test`
БД или исследовательской `cms_gate`, никогда на продуктовой CMS.

```sh
bash bin/cms.sh install-tools /absolute/private/verified-composer.phar
bash bin/cms.sh test:unit
bash bin/cms.sh test:integration
bash bin/cms.sh test:runtime
bash bin/cms.sh lint
bash bin/cms.sh format:check
bash tests/Support/check-artifacts.sh
bash tests/Support/check-recovery-guards.sh
```

Проверка реального прерывания требует нового disposable project без существующих
томов, того же private env с отдельной `_test` БД и явного принятия vendor EULA:

```sh
CMS_PROJECT_NAME=eventhub-scaffold-bitrix-cms-interruption-UNIQUE_SUFFIX \
  bash tests/Support/check-interruption.sh /absolute/private/start_encode.tar.gz
```

Суффикс состоит из строчных латинских букв и цифр; заменить `UNIQUE_SUFFIX`.
Тест использует `BASH_ENV` только для SIGTERM между завершёнными vendor-шагами,
затем запускает обычный bootstrap без test hook. Он сверяет таблицы, число
модулей/пользователей и checksum settings/installer state до и после отказа.
После проверки контейнеры останавливаются, тома и приватные diagnostics сохраняются.
Это host-side integration acceptance, отдельно от восьми Pest-тестов.

Suite Runtime требует поднятый `cms-web` и отдельную `_test` БД.
Внутри PHP-контейнера из `/app` доступны Composer scripts `test`, `test:unit`,
`test:integration`, `test:runtime`, `lint`, `format:check`, `format`.
PHPStan level 6 анализирует модуль/bootstrap/public, а main использует только
для discovery symbols. CS Fixer не форматирует ядро. Coverage ограничен своим
кодом. Преднамеренно неверная `tests/Fixtures/invalid-return.php` вне обычных
analysis paths должна давать PHPStan `return.type` при отдельном прогоне.

`package.json` объявляет app-local workspace scripts для tooling-владельца.
Общие root hooks, lock и команды этого checkout не изменялись.
Wrapper-команды `test`, `lint`, `format:check` проверены на новом runtime.
Общие команды и workspace-вызовы ещё не проверены.

## Передача Интегратору

Декларация сервисов находится в `compose.yaml`: `cms-db`, `cms-php`, `cms-web`,
четыре project-scoped тома, без `container_name`, общих volume names и внешней БД API.
Точные PHP/DB digests совпадают с исследованным gate. Nginx digest зафиксирован,
реальная форма входа через FPM/HTTP проверена. PHP и nginx работают под одинаковым
непривилегированным UID/GID: installer создаёт часть каталогов с правами 0700.

Backend-владелец переносит/подключает декларацию в явно выбираемый product Compose,
адаптируя относительные bind paths к `apps/cms`. У `cms-web` убрать host port
при внутренней маршрутизации и передать HTTPS от доверенного product proxy.
DB не публикуется и не подключается к dependency network.
`CMS_ENV_FILE` wrapper не является общей product env политикой.
Точные ограничения Compose, private restore set, сохранённые изолированные
ресурсы и порядок передачи: [product-handoff.md](research/product-handoff.md).

Внешний адрес: `cms.<my_domain>.<zone>`, соседний с `eventhub.<my_domain>.<zone>`,
а не поддомен EventHub. Настроены отдельные CMS accounts, prefix `EVENTHUB_CMS`,
host-only cookie, HttpOnly/Secure/Lax; SSO нет.
Это конфигурационное намерение: HTTPS, браузерная изоляция cookie и отсутствие
входа через EventHub session должны быть доказаны после product-интеграции.
