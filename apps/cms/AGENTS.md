# CMS

Дополняет корневой `AGENTS.md`. Это классическая CMS Битрикс с отдельной
Percona/MySQL, PHP 8.4, Pest 4, PHPStan level 6 и CS Fixer.
Не смешивай её PHP/runtime/Composer lock с API на PHP 8.5.

## Границы кода

- Собственный модуль — `local/modules/eventhub.content/`, namespace `EventHub\Content`.
  Bootstrap — `bootstrap/`, свой entrypoint — `public/`.
- Используй D7 и Loader своего модуля, проверяй совместимость с фактическим ядром.
  Не редактируй proprietary `bitrix/`, vendor, uploads или generated settings.
- Не добавляй бизнес-контент, инфоблоки, CMS API или migration engine без задачи.
  Собственный `local` монтируется read-only; не закладывайся на runtime-запись в него.
- `install/`, `lib/`, `lang/ru` и `lang/en` принадлежат модулю.
  При изменении lifecycle/permissions сохраняй проверяемые install/uninstall
  и права доступа, не подменяй их неограниченным admin доступом.
- CMS accounts и cookie `EVENTHUB_CMS_SID` независимы от EventHub.
  Secure/HttpOnly/Lax/host-only не ослабляются; SSO здесь нет.

## Runtime и данные

Читай `README.md`, затем `research/product-handoff.md` перед операциями с runtime.
`CMS_ENV_FILE` — приватный абсолютный путь; project по умолчанию зависит от
абсолютного пути checkout, явный override — `CMS_PROJECT_NAME`.
Не используй runtime соседнего worktree.

Четыре тома образуют единый restore set:
`cms-database`, `cms-core`, `cms-upload`, `cms-state`.
Последний содержит приватные settings, credentials и диагностику.
Нельзя соединять БД одного snapshot с core/settings другого.
`down` сохраняет тома; reset уничтожает все четыре.

Новая установка, принятие лицензии, остановка оригинала и restore требуют явного
согласования. Не скачивай ядро и не выставляй `CMS_ACCEPT_LICENSE=yes`
автоматически ради lint или теста. Artifact проверяется по согласованному SHA-256.
При partial install сохраняй данные и закрытые diagnostics; не очищай
`install-started` и не запускай reset/bootstrap для обхода защиты.
Readiness должна проверять реальное ядро, БД, admin и модуль, не один marker.

Не запускай оригинал и восстановленный клон одновременно. Recovery-тест
останавливает оригинал и требует согласованного окна. Исторический backup в
`/tmp` и успешная проверка archive checksum не доказывают новый runtime restore.

## Команды и тесты

Из корня checkout:

```sh
bun run --cwd apps/cms test:unit
bun run --cwd apps/cms format:check
bun run --cwd apps/cms lint
bun run --cwd apps/cms test:integration
bun run --cwd apps/cms test:runtime
bash apps/cms/tests/Support/check-artifacts.sh
bash apps/cms/tests/Support/check-recovery-guards.sh
```

Команды делегируют `bin/cms.sh`; PHP выполняется в собственном Docker runtime.
Unit suite требует app-local vendor, но не ядро, DB или private env.
Другие wrapper-команды требуют подготовленный `CMS_ENV_FILE`; lint загружает
symbols ядра, но анализирует только свой код.
Integration допускает только отдельную БД с суффиксом `_test` или `cms_gate`;
Runtime дополнительно требует работающий `cms-web`. Product DB запрещена.
HTTP compatibility suite временно даёт файловое право только своей тестовой
группе и восстанавливает исходный ACL в `finally`. Запускай её только в
выделенном согласованном runtime; не применяй этот helper к продуктовой CMS.

Тесты: `tests/Unit`, `tests/Integration`, `tests/Runtime`, функциональный Pest.
При bootstrap/recovery правках проверь guard/artifact сценарии; реальные
interruption/recovery acceptance выполняй только на согласованном disposable runtime.
Не включай ядро в форматирование, coverage или исходники Git.
Сторонний `sprint.migration` поставляется Composer по app-local lock;
используется для discovery symbols, но не анализируется и не форматируется
как собственный код. Обычный bootstrap не должен требовать установленный vendor.
Неверный `tests/Fixtures/invalid-return.php` — намеренная negative fixture,
не исправляй его ради общего зелёного прогона.
