# Boilerplate Integration Plan

**Goal:** собрать проверенные промежуточные реализации шести OpenSpec changes в
`integration/boilerplate`, не переносить незавершенный продукт в `master`.

**Architecture:** владельцы фиксируют свою работу в feature-ветках; координатор
последовательно объединяет их через Git. Общая база затем поступает владельцам
для продолжения оставшихся задач без копирования файлов соседних worktree.

**Tech Stack:** Bun workspaces, Vitest, Lefthook, OpenAPI/Kubb, Next.js/Base UI,
Symfony/Pest и отдельный runtime Битрикса.

**Spec:** шесть каталогов в `openspec/changes`: `setup-quality-tooling`,
`setup-contract-codegen`, `scaffold-ui-kit`, `scaffold-web`, `scaffold-backend`,
`scaffold-bitrix-cms`.

## Global Constraints

- Conventional Commits с русскими subject; push и merge в master не выполнять.
- Не архивировать changes и не закрывать задачи без фактической проверки.
- Root scripts/configs и итоговый bun.lock принадлежат tooling; product Compose
  принадлежит backend; приложения и пакеты остаются у своих владельцев.
- Секреты, ядро/vendor Битрикса и приватные env не включать в Git.
- Не менять firewall и не сбрасывать Docker-ресурсы соседних worktree.
- Форматтеры исправляют staged-файлы; pre-push остается read-only.

## Review Focus

- Vitest находит package-local unit/browser/Storybook ровно один раз из root cwd.
- Общий lockfile учитывает все manifests, frozen install не меняет его.
- Server-only API origin и cookie не попадают в browser bundle или общий кеш.
- Dependency reset и обычный product down не удаляют API/CMS данные.
- Незавершенные HTTPS/CSRF/SSR acceptance не подменяются standalone smoke.

## Tasks

- [x] Владельцы проверили diff и создали промежуточные feature-коммиты;
      результаты и ограничения сохранены в verification reports.
- [x] Проведено независимое review tooling/client, frontend и PHP/runtime.
- [x] Шесть зафиксированных версий объединены в integration через Git.
- [x] Согласованы manifests; bun.lock пересобран из общей базы, без выбора
      одного feature-lockfile как окончательного результата.
- [x] Проверены frozen install, format, lint, typecheck, Redocly,
      codegen freshness, unit и browser discovery; результаты записаны отдельно
      от известного foundation host-webhook failure.
- [x] Общая база передана владельцам. Web подключает UI/client, backend
      собирает HTTPS/product runtime, tooling завершает реальные root checks,
      CMS продолжает bootstrap/recovery acceptance.

Независимые локальные проверки допускаются параллельно. Записи в общий
integration worktree выполняет только координатор; владельцы продолжают в своих
feature-worktree после получения общей базы.

Результаты сборки и границы acceptance: `docs/boilerplate-integration-verification.md`.

## Вторая Итерация

Ниже список второй итерации, доведённый до завершения 18 ноября 2026 года.
Исторические checkpoints и актуальные результаты — в integration verification report.

- [x] Выполнено независимое review checkpoints tooling, Web, CMS и backend.
- [x] Исправлен и повторно проверен настоящий CMS preflight entrypoint.
- [x] Четыре checkpoints объединены в integration без конфликтов.
- [x] Подключены реальные HTTPS/preflight runners и fail-fast regressions.
- [x] Проверены настоящий Web/API HTTPS, guest / two-session SSR CSRF context,
      generated client формы, cookie boundary, replicas и сохранность API.
- [x] Повторены frozen install, сборки, typechecks, package-local тесты,
      targeted infra, lint, contracts, freshness и PHP unit / format checks.
- [x] Проверен read-only pre-push; записан фактический отказ на CMS runtime,
      а не заявлен успешный общий pipeline.
- [x] Владелец подготовил собственный CMS runtime / private env / `_test` DB
      для объединённого checkout и повторил CMS PHP-проверки.
- [x] Согласовано окно без одновременных CMS copies; выполнена общая
      CMS HTTPS / admin / persistence acceptance.
- [x] По решению пользователя исключена host-port проверка, подтверждены контейнерные
      webhook-сценарии и повторён full check без настройки firewall.
- [x] Владельцы получили вторую общую базу после проверки idle / clean состояния.

На прежнем checkpoint последние четыре пункта оставались открытыми.
Позднее подтверждены отдельная CMS acceptance, передача базы `ab2b1d3` шести
idle/clean владельцам и полный `bun run check` без host ingress (exit 0, 489 с).
Все семь changes имеют 117/117 выполненных задач. Эти результаты не разрешают
merge в master, push или архивирование без отдельного решения пользователя.

## Автономное Продолжение 18 Ноября

Согласованный объём: закончить доступные проверки и scaffold-задачи, не
останавливая исходную CMS и не меняя host firewall. Дизайн приложений сохраняется.

- [x] Проверены idle / clean состояния, шесть feature-worktree обновлены
      fast-forward до `98f236e`; private env, runtime и volumes не менялись.
- [x] Web-владелец завершил опциональный Sentry с default-off / no-DSN acceptance.
- [x] Сверены UI/codegen checkboxes с общими доказательствами, без ложного
      объявления успешного pre-push или полной CMS acceptance.
- [x] Изолированным probe уточнён host-webhook blocker без изменения firewall.
- [x] SSR acceptance дополнена test-only наблюдением фактической cookie на пути
      Web -> настоящий API; параллельные запросы используют разные сессии,
      гость не обращается к API. Production маршруты / контракт не расширяются.
- [x] CMS-владелец проверил backup / provenance и подготовил безопасный следующий
      handoff без остановки оригинала, запуска клона или публикации credentials.
- [x] Выполнены review, общие доступные проверки и логические коммиты.

Независимое review закрыто для Sentry, SSR tests, CMS helpers и task reconciliation.
После FF собственного CMS worktree до `bc1c1b0` настоящий final `check:push`
на общем коде прошёл целиком, fingerprints source/index/locks/hooks не изменились.
Тогда integration cwd ещё не имел собственного CMS runtime; успешный cwd владельца
не подменял этот prerequisite. Позднее CMS acceptance выполнена, а потребность
проверять host callback-порт отменена пользователем. UFW больше не является gate.

SSR observer принадлежит только `apps/api/tests/Product` и acceptance Compose:
передаёт GET `/api/csrf` настоящему API, сохраняет только SHA-256 session cookie
и результат ответа; не сохраняет SID/token или персональные headers. Контрольный
endpoint доступен только через loopback одноразового test project. Browser
acceptance проверяет два различных cookie hashes после одновременных SSR reload,
отсутствие вызова для гостя и отсутствие serialized SID/token в raw HTML/RSC.
Это доказательство транспорта сессий, не продуктовой авторизации.
