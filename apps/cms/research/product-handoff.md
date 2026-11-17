# Подключение CMS К Product

Владелец product Compose/HTTPS — backend. Этот документ задаёт требования
со стороны CMS; он не реализует и не подтверждает product-интеграцию.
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
