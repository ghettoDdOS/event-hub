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
